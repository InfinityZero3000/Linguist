<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\OperationsAudit;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AdminStore
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim(config('services.elasticsearch.host'), '/'))
            ->acceptJson()->connectTimeout(2)->timeout(8);
    }

    public function index(string $kind): string
    {
        $space = strtolower(config('services.nosql.space'));
        if (! preg_match('/^[a-z0-9][a-z0-9_-]*$/D', $space)) {
            throw new RuntimeException('Invalid role store namespace.');
        }

        return $space.'_admin_'.$kind;
    }

    public function prepare(): void
    {
        $long = ['type' => 'long'];
        $keyword = ['type' => 'keyword'];
        $date = ['type' => 'date'];
        foreach ([
            'preferences' => ['user_id' => $long, 'settings' => ['type' => 'object', 'enabled' => false]],
            'reads' => ['user_id' => $long, 'alert_id' => $long, 'read_at' => $date],
            'audits' => ['source' => $keyword, 'record' => $long, 'action' => $keyword, 'occurred_at' => $date,
                'target_type' => $keyword, 'target_id' => $keyword, 'sort_key' => $keyword],
        ] as $kind => $properties) {
            $index = $this->index($kind);
            $response = $this->http()->head($index);
            if ($response->notFound()) {
                $response = $this->http()->put($index, [
                    'settings' => ['number_of_replicas' => 0],
                    'mappings' => ['dynamic' => 'strict', 'properties' => $properties],
                ]);
            }
            $response->throw();
        }
    }

    private function write(string $kind, string $key, array $body, bool $import): void
    {
        $route = $import ? '_create' : '_doc';
        $response = $this->http()->put($this->index($kind)."/$route/$key", $body);
        if (! $import || $response->status() !== 409) {
            $response->throw();
        }
    }

    public function preferences(int $user): array
    {
        $response = $this->http()->get($this->index('preferences')."/_doc/$user");
        if ($response->notFound() && $response->json('found') === false) {
            return ['notifications' => ['operational' => true], 'ui' => []];
        }

        return $response->throw()->json('_source.settings');
    }

    public function savePreferences(int $user, array $data, bool $import = false): void
    {
        $this->write('preferences', (string) $user, ['user_id' => $user, 'settings' => $data], $import);
    }

    public function markRead(int $user, int $alert, bool $import = false, ?string $at = null): void
    {
        $this->write('reads', "$user-$alert", [
            'user_id' => $user, 'alert_id' => $alert, 'read_at' => $at ?? now('UTC')->toISOString(),
        ], $import);
    }

    public function readIds(int $user, array $alerts): array
    {
        if (! $alerts) {
            return [];
        }
        $docs = $this->http()->post($this->index('reads').'/_mget', [
            'ids' => array_map(fn ($id) => "$user-$id", $alerts),
        ])->throw()->json('docs');
        $ids = [];
        foreach ($docs as $doc) {
            if (isset($doc['error'])) {
                throw new RuntimeException('Notification read lookup failed.');
            }
            if ($doc['found']) {
                $ids[] = $doc['_source']['alert_id'];
            }
        }

        return $ids;
    }

    public function forget(int $user): void
    {
        foreach (['preferences', 'reads'] as $kind) {
            // Include writes that have not reached the search snapshot yet.
            $this->http()->send('POST', $this->index($kind).'/_refresh')->throw();
            $result = $this->http()->post($this->index($kind).'/_delete_by_query?refresh=true', [
                'query' => ['term' => ['user_id' => $user]],
            ])->throw()->json();
            if ($result['failures'] || $result['timed_out']) {
                throw new RuntimeException('Admin data cleanup incomplete.');
            }
        }
    }

    /** Search metadata only. Actor profiles, free-form details and before/after states stay in Mongo. */
    public function syncAudits(): int
    {
        $total = 0;
        $index = $this->index('audits');
        foreach (['operations' => OperationsAudit::class, 'legacy' => AuditLog::class] as $source => $model) {
            $model::query()->chunkById(500, function ($rows) use ($index, $source, &$total) {
                $body = '';
                foreach ($rows as $row) {
                    $key = "$source-$row->id";
                    $body .= json_encode(['index' => ['_id' => $key]], JSON_THROW_ON_ERROR)."\n";
                    $body .= json_encode([
                        'source' => $source, 'record' => $row->id, 'sort_key' => $key, 'action' => $row->action,
                        'occurred_at' => ($row->occurred_at ?? $row->created_at)?->toISOString(),
                        'target_type' => $row->target_type ?? $row->resource, 'target_id' => $row->target_id,
                    ], JSON_THROW_ON_ERROR)."\n";
                }
                $result = $this->http()->withBody($body, 'application/x-ndjson')->post("$index/_bulk")->throw();
                if ($result->json('errors')) {
                    throw new RuntimeException('Admin audit bulk indexing failed.');
                }
                $total += count($rows);
            });
        }
        $this->http()->send('POST', "$index/_refresh")->throw();

        return $total;
    }

    public function breakdown(): array
    {
        $result = $this->http()->post($this->index('audits').'/_search', [
            'size' => 0, 'track_total_hits' => true,
            'aggs' => ['actions' => ['terms' => ['field' => 'action', 'size' => 10]]],
        ])->throw()->json();

        return ['indexed' => $result['hits']['total']['value'], 'actions' => $result['aggregations']['actions']['buckets']];
    }

    /** The existing free-text filter also searches confidential legacy details, so it stays in Mongo. */
    public function auditPage(array $data, int $page, int $size): ?array
    {
        if (! empty($data['search']) || $page * $size > 10000) {
            return null;
        }
        $filters = [];
        if (! empty($data['action'])) {
            $filters[] = ['term' => ['action' => $data['action']]];
        }
        if (! empty($data['from'])) {
            $filters[] = ['range' => ['occurred_at' => ['gte' => $data['from'].'T00:00:00Z']]];
        }
        if (! empty($data['to'])) {
            $filters[] = ['range' => ['occurred_at' => ['lte' => $data['to'].'T23:59:59.999Z']]];
        }
        $result = $this->http()->post($this->index('audits').'/_search', [
            'from' => ($page - 1) * $size, 'size' => $size, 'track_total_hits' => true,
            'query' => ['bool' => ['filter' => $filters]],
            'sort' => [['occurred_at' => 'desc'], ['sort_key' => 'asc']],
            'aggs' => ['all_events' => ['global' => (object) []]],
        ])->throw()->json();
        if ($result['timed_out'] || $result['_shards']['failed']
            || $result['aggregations']['all_events']['doc_count'] !== OperationsAudit::count() + AuditLog::count()) {
            return null;
        }

        return ['total' => $result['hits']['total']['value'], 'ids' => array_column($result['hits']['hits'], '_id')];
    }
}
