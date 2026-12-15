<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\InterventionNote;
use App\Models\TeacherAssignment;
use Laudis\Neo4j\Contracts\TransactionInterface;

class TeacherGraph
{
    public function __construct(private GraphSyncService $graph) {}

    private function space(): string
    {
        return config('services.nosql.space');
    }

    public function prepare(): void
    {
        foreach (['Teacher', 'Learner', 'InterventionNote'] as $label) {
            $this->graph->client()->run("CREATE CONSTRAINT IF NOT EXISTS FOR (n:$label) REQUIRE (n.space, n.id) IS UNIQUE");
        }
    }

    /** Only rebuild derived edges. Catalog sync and this job must both preserve authored notes. */
    public function sync(): array
    {
        $space = $this->space();

        return $this->graph->client()->writeTransaction(function (TransactionInterface $tx) use ($space) {
            $tx->run('MATCH (:Teacher {space:$space})-[r:SUPERVISES|ASSIGNED]->(:Learner {space:$space}) DELETE r', compact('space'));
            $counts = [];
            foreach (['SUPERVISES' => TeacherAssignment::class, 'ASSIGNED' => Assignment::class] as $edge => $model) {
                $counts[$edge] = 0;
                $model::query()->chunkById(500, function ($batch) use ($tx, $space, $edge, &$counts) {
                    $rows = $batch->map(fn ($a) => [
                        'id' => (int) $a->id, 'teacher' => (int) $a->teacher_id, 'learner' => (int) $a->learner_id,
                        'status' => $a->status, 'lesson' => $a->lesson_id, 'word' => $a->vocabulary_id,
                    ])->all();
                    $tx->run('UNWIND $rows AS row
                        MERGE (t:Teacher {space:$space, id:row.teacher})
                        MERGE (l:Learner {space:$space, id:row.learner})
                        CREATE (t)-[r:'.$edge.' {id:row.id}]->(l)
                        SET r.status=row.status, r.lesson_id=row.lesson, r.vocabulary_id=row.word', compact('space', 'rows'));
                    $counts[$edge] += count($rows);
                });
            }

            return $counts;
        });
    }

    /** Intersect with the live ACL even while a revocation is still waiting for sync. */
    public function roster(int $teacher, array $allowed): array
    {
        $space = $this->space();
        $rows = $this->graph->client()->run('
            MATCH (t:Teacher {space:$space,id:$teacher})-[:SUPERVISES]->(l:Learner {space:$space})
            WHERE l.id IN $allowed
            RETURN l.id AS learner, COUNT { (t)-[:ASSIGNED]->(l) } AS assignments,
              COUNT { (t)-[:WROTE]->(:InterventionNote)-[:ABOUT]->(l) } AS notes
            ORDER BY learner', compact('space', 'teacher', 'allowed'));
        $result = [];
        foreach ($rows as $row) {
            $result[$row->get('learner')] = ['assignments' => $row->get('assignments'), 'notes' => $row->get('notes')];
        }

        return $result;
    }

    public function addNote(array $data): array
    {
        foreach (['learner_id', 'teacher_id', 'assignment_id', 'supervision_alert_id'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = (int) $data[$field];
            }
        }
        $data['id'] = InterventionNote::nextId('intervention_notes');
        $data['created_at'] = now('UTC')->toISOString();
        $this->storeNote($data);

        return $data;
    }

    public function storeNote(array $data, bool $import = false): void
    {
        $this->graph->client()->run('
            MERGE (t:Teacher {space:$space, id:$teacher})
            MERGE (l:Learner {space:$space, id:$learner})
            '.($import ? 'MERGE' : 'CREATE').' (n:InterventionNote {space:$space, id:$id})
            '.($import ? 'ON CREATE' : '').' SET n.payload=$payload, n.alert_id=$alert, n.assignment_id=$assignment
            MERGE (t)-[:WROTE]->(n) MERGE (n)-[:ABOUT]->(l)', [
            'space' => $this->space(), 'teacher' => (int) $data['teacher_id'], 'learner' => (int) $data['learner_id'],
            'id' => (int) $data['id'], 'payload' => json_encode($data, JSON_THROW_ON_ERROR),
            'alert' => isset($data['supervision_alert_id']) ? (int) $data['supervision_alert_id'] : null,
            'assignment' => isset($data['assignment_id']) ? (int) $data['assignment_id'] : null,
        ]);
    }

    public function notes(int $learner, ?int $alert = null, ?int $teacher = null): array
    {
        $space = $this->space();
        $rows = $this->graph->client()->run('
            MATCH (t:Teacher {space:$space})-[:WROTE]->(n:InterventionNote)-[:ABOUT]->(:Learner {space:$space,id:$learner})
            WHERE ($alert IS NULL OR n.alert_id=$alert) AND ($teacher IS NULL OR t.id=$teacher)
            RETURN n.payload AS payload ORDER BY n.id DESC', compact('space', 'learner', 'alert', 'teacher'));
        $notes = [];
        foreach ($rows as $row) {
            $notes[] = json_decode($row->get('payload'), true, flags: JSON_THROW_ON_ERROR);
        }

        return $notes;
    }

    public function forget(int $id): void
    {
        $this->graph->client()->run('MATCH (u {space:$space,id:$id}) WHERE u:Teacher OR u:Learner
            OPTIONAL MATCH (u)-[:WROTE|ABOUT]-(n:InterventionNote) DETACH DELETE n,u',
            ['space' => $this->space(), 'id' => $id]);
    }
}
