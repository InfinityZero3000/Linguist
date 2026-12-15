<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Topic;
use App\Models\Unit;
use App\Models\Vocabulary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Throwable;

/**
 * Dựng lại đồ thị Neo4j từ catalog MongoDB (nguồn sự thật) và truy vấn chuỗi bài tiên quyết.
 * Cypher nằm ở các hằng số để copy sang scripts/nosql/queries/queries.cypher.
 */
class GraphSyncService
{
    private const CHUNK = 500;

    public const CONSTRAINTS = [
        'CREATE CONSTRAINT course_id IF NOT EXISTS FOR (n:Course) REQUIRE n.id IS UNIQUE',
        'CREATE CONSTRAINT unit_id IF NOT EXISTS FOR (n:Unit) REQUIRE n.id IS UNIQUE',
        'CREATE CONSTRAINT lesson_id IF NOT EXISTS FOR (n:Lesson) REQUIRE n.id IS UNIQUE',
        'CREATE CONSTRAINT vocabulary_id IF NOT EXISTS FOR (n:Vocabulary) REQUIRE n.id IS UNIQUE',
        'CREATE CONSTRAINT topic_id IF NOT EXISTS FOR (n:Topic) REQUIRE n.id IS UNIQUE',
    ];

    /** Xoá catalog cũ trong cùng transaction với MERGE: node/quan hệ đã xoá hoặc đã đổi ở MongoDB không còn sót lại. */
    public const CLEAR_CATALOG = 'MATCH (n) WHERE n:Course OR n:Unit OR n:Lesson OR n:Vocabulary OR n:Topic DETACH DELETE n';

    public const MERGE_COURSES = 'UNWIND $rows AS r MERGE (c:Course {id: r.id}) SET c.title = r.title, c.status = r.status';

    public const MERGE_TOPICS = 'UNWIND $rows AS r MERGE (t:Topic {id: r.id}) SET t.name = r.name';

    public const MERGE_UNITS = 'UNWIND $rows AS r MERGE (u:Unit {id: r.id}) SET u.title = r.title, u.status = r.status '
        .'WITH u, r MATCH (c:Course {id: r.course_id}) MERGE (c)-[:HAS_UNIT]->(u)';

    public const MERGE_LESSONS = 'UNWIND $rows AS r MERGE (l:Lesson {id: r.id}) SET l.title = r.title, l.status = r.status';

    public const LINK_LESSON_UNIT = 'UNWIND $rows AS r MATCH (u:Unit {id: r.unit_id}), (l:Lesson {id: r.id}) MERGE (u)-[:HAS_LESSON]->(l)';

    /** Bài không thuộc unit nào: nối thẳng vào course. */
    public const LINK_LESSON_COURSE = 'UNWIND $rows AS r MATCH (c:Course {id: r.course_id}), (l:Lesson {id: r.id}) MERGE (c)-[:HAS_LESSON]->(l)';

    public const MERGE_PREREQUISITES = 'UNWIND $rows AS r MATCH (a:Lesson {id: r.lesson_id}), (b:Lesson {id: r.prerequisite_lesson_id}) MERGE (a)-[:REQUIRES]->(b)';

    public const MERGE_VOCABULARY = 'UNWIND $rows AS r MERGE (v:Vocabulary {id: r.id}) SET v.word = r.word, v.meaning = r.meaning';

    public const LINK_VOCAB_LESSON = 'UNWIND $rows AS r MATCH (l:Lesson {id: r.lesson_id}), (v:Vocabulary {id: r.id}) MERGE (l)-[:TEACHES]->(v)';

    public const LINK_VOCAB_TOPIC = 'UNWIND $rows AS r MATCH (v:Vocabulary {id: r.id}), (t:Topic {id: r.topic_id}) MERGE (v)-[:IN_TOPIC]->(t)';

    /** Chuỗi tiên quyết (đệ quy bất kỳ độ sâu); độ sâu lớn nhất xếp trước = nên học trước. */
    public const PREREQUISITE_CHAIN = 'MATCH (l:Lesson {id: $id}) MATCH p = (l)-[:REQUIRES*1..]->(pre:Lesson) '
        .'RETURN pre.id AS id, pre.title AS title, max(length(p)) AS depth ORDER BY depth DESC, id';

    /** Từ vựng cùng Topic với từ của bài này nhưng bài này chưa dạy. */
    public const RELATED_VOCABULARY = 'MATCH (l:Lesson {id: $id})-[:TEACHES]->(:Vocabulary)-[:IN_TOPIC]->(t:Topic)<-[:IN_TOPIC]-(v:Vocabulary) '
        .'WHERE NOT (l)-[:TEACHES]->(v) '
        .'RETURN DISTINCT v.id AS id, v.word AS word, t.name AS topic ORDER BY word LIMIT 20';

    private ?ClientInterface $client;

    /** Transaction ghi đang chạy trong sync(). */
    private ?TransactionInterface $tx = null;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client;
    }

    public function client(): ClientInterface
    {
        // Tạo lười: không mở kết nối Bolt cho tới khi thực sự cần.
        return $this->client ??= ClientBuilder::create()
            ->withDriver('default', (string) config('services.neo4j.uri'), Authenticate::basic(
                (string) config('services.neo4j.username'),
                (string) config('services.neo4j.password'),
            ))
            ->build();
    }

    /**
     * Dựng lại toàn bộ catalog; ném exception nếu Neo4j lỗi (command báo lỗi cho người chạy, đồ thị cũ giữ nguyên).
     *
     * @return array<string,int> số dòng đã MERGE theo loại
     */
    public function sync(): array
    {
        foreach (self::CONSTRAINTS as $constraint) {
            $this->client()->run($constraint);
        }

        // Một transaction ghi: người đọc thấy đồ thị cũ cho tới khi commit, không bao giờ thấy đồ thị rỗng/dở dang.
        // Cả catalog chạy trong 1 transaction — đủ cho vài chục nghìn node; lớn hơn thì chuyển sang so khác biệt theo id.
        return $this->client()->writeTransaction(function (TransactionInterface $tx): array {
            $this->tx = $tx;
            try {
                return $this->rebuild();
            } finally {
                $this->tx = null;
            }
        });
    }

    /** @return array<string,int> */
    private function rebuild(): array
    {
        $this->tx->run(self::CLEAR_CATALOG);

        $counts = [];
        $counts['courses'] = $this->chunked(Course::query(), self::MERGE_COURSES, fn ($c) => [
            'id' => $c->id, 'title' => $c->title, 'status' => $c->status,
        ]);
        $counts['topics'] = $this->chunked(Topic::query(), self::MERGE_TOPICS, fn ($t) => ['id' => $t->id, 'name' => $t->name]);
        $counts['units'] = $this->chunked(Unit::query(), self::MERGE_UNITS, fn ($u) => [
            'id' => $u->id, 'course_id' => $u->course_id, 'title' => $u->title, 'status' => $u->status,
        ]);
        $counts['lessons'] = $this->chunked(Lesson::query(), self::MERGE_LESSONS, fn ($l) => [
            'id' => $l->id, 'title' => $l->title, 'status' => $l->status,
        ], function (array $rows, $models): void {
            $withUnit = $withoutUnit = [];
            foreach ($models as $l) {
                $row = ['id' => $l->id, 'unit_id' => $l->unit_id, 'course_id' => $l->course_id];
                $l->unit_id ? $withUnit[] = $row : $withoutUnit[] = $row;
            }
            $withUnit && $this->tx->run(self::LINK_LESSON_UNIT, ['rows' => $withUnit]);
            $withoutUnit && $this->tx->run(self::LINK_LESSON_COURSE, ['rows' => $withoutUnit]);
        });
        $counts['vocabulary'] = $this->chunked(Vocabulary::query(), self::MERGE_VOCABULARY, fn ($v) => [
            'id' => $v->id, 'word' => $v->word, 'meaning' => $v->meaning,
        ], function (array $rows, $models): void {
            $lessons = $topics = [];
            foreach ($models as $v) {
                $v->lesson_id && $lessons[] = ['id' => $v->id, 'lesson_id' => $v->lesson_id];
                $v->topic_id && $topics[] = ['id' => $v->id, 'topic_id' => $v->topic_id];
            }
            $lessons && $this->tx->run(self::LINK_VOCAB_LESSON, ['rows' => $lessons]);
            $topics && $this->tx->run(self::LINK_VOCAB_TOPIC, ['rows' => $topics]);
        });

        $counts['prerequisites'] = 0;
        DB::table('lesson_prerequisites')->orderBy('lesson_id')->orderBy('prerequisite_lesson_id')
            ->chunk(self::CHUNK, function ($rows) use (&$counts): void {
                $payload = $rows->map(fn ($r) => [
                    'lesson_id' => (int) $r->lesson_id, 'prerequisite_lesson_id' => (int) $r->prerequisite_lesson_id,
                ])->all();
                $this->tx->run(self::MERGE_PREREQUISITES, ['rows' => $payload]);
                $counts['prerequisites'] += count($payload);
            });

        return $counts;
    }

    /**
     * Chuỗi bài tiên quyết + từ vựng liên quan. Trả null khi Neo4j không khả dụng (caller degrade).
     *
     * @return array{prerequisites:list<array{id:int,title:?string,depth:int}>,related_vocabulary:list<array{id:int,word:?string,topic:?string}>}|null
     */
    public function lessonPath(int $lessonId): ?array
    {
        try {
            $chain = [];
            foreach ($this->client()->run(self::PREREQUISITE_CHAIN, ['id' => $lessonId]) as $row) {
                $chain[] = ['id' => (int) $row->get('id'), 'title' => $row->get('title'), 'depth' => (int) $row->get('depth')];
            }
            $related = [];
            foreach ($this->client()->run(self::RELATED_VOCABULARY, ['id' => $lessonId]) as $row) {
                $related[] = ['id' => (int) $row->get('id'), 'word' => $row->get('word'), 'topic' => $row->get('topic')];
            }

            return ['prerequisites' => $chain, 'related_vocabulary' => $related];
        } catch (Throwable $e) {
            Log::warning('Neo4j unavailable: '.$e->getMessage());

            return null;
        }
    }

    /** chunkById(500) + UNWIND theo lô; $link chạy thêm cho từng lô để tạo quan hệ. */
    private function chunked($query, string $cypher, callable $toRow, ?callable $link = null): int
    {
        $total = 0;
        $query->chunkById(self::CHUNK, function ($models) use ($cypher, $toRow, $link, &$total): void {
            $rows = $models->map($toRow)->all();
            $this->tx->run($cypher, ['rows' => $rows]);
            $link && $link($rows, $models);
            $total += count($rows);
        });

        return $total;
    }
}
