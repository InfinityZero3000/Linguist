<?php

namespace App\Services;

use App\Models\LearningEvent;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * Column-based Store (Apache Cassandra) qua giao thức nhị phân CQL v4 (TCP 9042).
 * Không cần C extension ngoài; chạy trực tiếp trên PHP 8.3/8.5 Alpine.
 */
class CassandraService
{
    private const VERSION_REQUEST = 0x04;

    private const OPCODE_ERROR = 0x00;

    private const OPCODE_STARTUP = 0x01;

    private const OPCODE_READY = 0x02;

    private const OPCODE_AUTHENTICATE = 0x03;

    private const OPCODE_QUERY = 0x07;

    private const OPCODE_RESULT = 0x08;

    private const OPCODE_AUTH_RESPONSE = 0x0F;

    private const OPCODE_AUTH_SUCCESS = 0x10;

    private const CONSISTENCY_ONE = 0x0001;

    private const RESULT_ROWS = 0x0002;

    private const TYPE_BIGINT = 0x0002;

    private const TYPE_BOOLEAN = 0x0004;

    private const TYPE_DOUBLE = 0x0007;

    private const TYPE_FLOAT = 0x0008;

    private const TYPE_INT = 0x0009;

    private const TYPE_TEXT = 0x000A;

    private const TYPE_TIMESTAMP = 0x000B;

    private const TYPE_VARCHAR = 0x000D;

    /** @var resource|null */
    private $socket = null;

    private int $stream = 0;

    private bool $schemaEnsured = false;

    public function __destruct()
    {
        $this->disconnect();
    }

    public function isConfigured(): bool
    {
        return trim((string) config('services.cassandra.host')) !== '';
    }

    public function ping(): bool
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('CASSANDRA_HOST is not configured.');
        }

        $rows = $this->execute('SELECT release_version FROM system.local');

        return $rows !== [];
    }

    public function ensureSchema(bool $force = false): void
    {
        if ($this->schemaEnsured && ! $force) {
            return;
        }

        $keyspace = $this->sanitizedKeyspace();

        $this->execute(sprintf(
            "CREATE KEYSPACE IF NOT EXISTS %s WITH replication = {'class': 'SimpleStrategy', 'replication_factor': 1}",
            $keyspace
        ));

        $this->execute(<<<SQL
CREATE TABLE IF NOT EXISTS {$keyspace}.learning_events_by_user (
    user_id bigint,
    event_month text,
    occurred_at timestamp,
    id bigint,
    learning_session_id bigint,
    event_type text,
    is_correct boolean,
    hint_level int,
    pronunciation_score float,
    duration_ms int,
    PRIMARY KEY ((user_id, event_month), occurred_at, id)
) WITH CLUSTERING ORDER BY (occurred_at DESC, id DESC)
SQL);

        $this->schemaEnsured = true;
    }

    public function recordEvent(LearningEvent $event): void
    {
        $this->ensureSchema();
        $this->insertEvents([$this->formatEventRow($event)]);
    }

    /**
     * Đồng bộ sự kiện học tập từ MongoDB (Source of Truth) sang Cassandra (Wide-Column).
     */
    public function syncFromMongo(bool $fresh = false): int
    {
        $this->ensureSchema(force: true);
        $keyspace = $this->sanitizedKeyspace();

        if ($fresh) {
            $this->execute("TRUNCATE {$keyspace}.learning_events_by_user");
        }

        $synced = 0;

        LearningEvent::query()
            ->orderBy('id')
            ->chunk(100, function ($events) use (&$synced): void {
                $rows = [];
                foreach ($events as $event) {
                    $rows[] = $this->formatEventRow($event);
                }

                $synced += $this->insertEvents($rows);
            });

        return $synced;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function insertEvents(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $keyspace = $this->sanitizedKeyspace();
        $statements = [];

        foreach ($rows as $row) {
            $statements[] = sprintf(
                'INSERT INTO %s.learning_events_by_user (user_id, event_month, occurred_at, id, learning_session_id, event_type, is_correct, hint_level, pronunciation_score, duration_ms) VALUES (%d, %s, %s, %d, %s, %s, %s, %s, %s, %s);',
                $keyspace,
                (int) $row['user_id'],
                $this->cqlString((string) $row['event_month']),
                $this->cqlString((string) $row['occurred_at']),
                (int) $row['id'],
                $row['learning_session_id'] !== null ? (string) ((int) $row['learning_session_id']) : 'null',
                $this->cqlString((string) $row['event_type']),
                $row['is_correct'] !== null ? ($row['is_correct'] ? 'true' : 'false') : 'null',
                $row['hint_level'] !== null ? (string) ((int) $row['hint_level']) : 'null',
                $row['pronunciation_score'] !== null ? (string) ((float) $row['pronunciation_score']) : 'null',
                $row['duration_ms'] !== null ? (string) ((int) $row['duration_ms']) : 'null'
            );
        }

        $batch = "BEGIN UNLOGGED BATCH\n".implode("\n", $statements)."\nAPPLY BATCH";
        $this->execute($batch);

        return count($rows);
    }

    /**
     * Đọc các sự kiện gần nhất của một học viên theo Partition Key (user_id, event_month).
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentEventsForUser(int $userId, ?string $eventMonth = null, int $limit = 50): array
    {
        $keyspace = $this->sanitizedKeyspace();
        $month = $eventMonth ?: now('UTC')->format('Y-m');
        $limit = max(1, min(200, $limit));

        return $this->execute(sprintf(
            'SELECT id, user_id, event_month, occurred_at, event_type, is_correct, hint_level, pronunciation_score, duration_ms FROM %s.learning_events_by_user WHERE user_id = %d AND event_month = %s LIMIT %d',
            $keyspace,
            $userId,
            $this->cqlString($month),
            $limit
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function execute(string $cql): array
    {
        $this->connect();
        $response = $this->sendAndReceive(self::OPCODE_QUERY, self::buildQueryBody($cql));

        if ($response['opcode'] !== self::OPCODE_RESULT) {
            throw new RuntimeException('Unexpected Cassandra response opcode: '.$response['opcode']);
        }

        return self::parseResultRows($response['body']);
    }

    public static function buildFrame(int $opcode, string $body, int $stream = 1): string
    {
        return pack('CCnCN', self::VERSION_REQUEST, 0x00, $stream, $opcode, strlen($body)).$body;
    }

    public static function buildQueryBody(string $cql, int $consistency = self::CONSISTENCY_ONE): string
    {
        return pack('N', strlen($cql)).$cql.pack('nC', $consistency, 0x00);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function parseResultRows(string $body): array
    {
        if (strlen($body) < 4) {
            return [];
        }

        $offset = 0;
        $kind = unpack('Nval', substr($body, $offset, 4))['val'];
        $offset += 4;

        if ($kind !== self::RESULT_ROWS) {
            return [];
        }

        $flags = unpack('Nval', substr($body, $offset, 4))['val'];
        $offset += 4;
        $colCount = unpack('Nval', substr($body, $offset, 4))['val'];
        $offset += 4;

        $globalTableSpec = ($flags & 0x0001) !== 0;
        if ($globalTableSpec) {
            $offset = self::skipShortString($body, $offset); // keyspace
            $offset = self::skipShortString($body, $offset); // table
        }

        $columns = [];
        for ($i = 0; $i < $colCount; $i++) {
            if (! $globalTableSpec) {
                $offset = self::skipShortString($body, $offset); // keyspace
                $offset = self::skipShortString($body, $offset); // table
            }

            [$colName, $offset] = self::readShortString($body, $offset);
            $typeId = unpack('nval', substr($body, $offset, 2))['val'];
            $columns[] = ['name' => $colName, 'type' => $typeId];
            $offset = self::skipOption($body, $offset);
        }

        $rowCount = unpack('Nval', substr($body, $offset, 4))['val'];
        $offset += 4;

        $rows = [];
        for ($r = 0; $r < $rowCount; $r++) {
            $row = [];
            foreach ($columns as $col) {
                $len = unpack('Nval', substr($body, $offset, 4))['val'];
                $offset += 4;

                // CQL int32 -1 (0xFFFFFFFF) biểu thị giá trị NULL.
                if ($len === 0xFFFFFFFF) {
                    $row[$col['name']] = null;
                } else {
                    $raw = substr($body, $offset, $len);
                    $offset += $len;
                    $row[$col['name']] = self::decodeCell($raw, $col['type']);
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private static function decodeCell(string $raw, int $typeId): mixed
    {
        return match ($typeId) {
            self::TYPE_BIGINT => strlen($raw) === 8 ? self::unpackSignedInt64($raw) : $raw,
            self::TYPE_INT => strlen($raw) === 4 ? self::unpackSignedInt32($raw) : $raw,
            self::TYPE_BOOLEAN => $raw !== "\x00",
            self::TYPE_FLOAT => strlen($raw) === 4 ? round((float) unpack('Gval', $raw)['val'], 4) : $raw,
            self::TYPE_DOUBLE => strlen($raw) === 8 ? (float) unpack('Eval', $raw)['val'] : $raw,
            self::TYPE_TIMESTAMP => strlen($raw) === 8
                ? Carbon::createFromTimestampMsUTC(self::unpackSignedInt64($raw))->toISOString()
                : $raw,
            self::TYPE_TEXT, self::TYPE_VARCHAR => $raw,
            default => $raw,
        };
    }

    private static function unpackSignedInt64(string $raw): int
    {
        $parts = unpack('Nhi/Nlo', $raw);
        $hi = $parts['hi'];
        if ($hi >= 0x80000000) {
            $hi -= 0x100000000;
        }

        return ($hi << 32) | $parts['lo'];
    }

    private static function unpackSignedInt32(string $raw): int
    {
        $val = unpack('Nval', $raw)['val'];

        return $val >= 0x80000000 ? $val - 0x100000000 : $val;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatEventRow(LearningEvent $event): array
    {
        $occurredAt = $event->occurred_at instanceof CarbonInterface
            ? $event->occurred_at->utc()
            : now('UTC');

        return [
            'id' => (int) ($event->id ?? $event->_id ?? 0),
            'user_id' => (int) ($event->user_id ?? 0),
            'event_month' => $occurredAt->format('Y-m'),
            'occurred_at' => $occurredAt->format('Y-m-d\TH:i:s.000\Z'),
            'learning_session_id' => $event->learning_session_id !== null ? (int) $event->learning_session_id : null,
            'event_type' => (string) ($event->event_type ?: 'unknown'),
            'is_correct' => $event->is_correct !== null ? (bool) $event->is_correct : null,
            'hint_level' => $event->hint_level !== null ? (int) $event->hint_level : null,
            'pronunciation_score' => $event->pronunciation_score !== null ? (float) $event->pronunciation_score : null,
            'duration_ms' => $event->duration_ms !== null ? (int) $event->duration_ms : null,
        ];
    }

    private function connect(): void
    {
        if (is_resource($this->socket)) {
            return;
        }

        $host = (string) config('services.cassandra.host', 'cassandra');
        $port = (int) config('services.cassandra.port', 9042);

        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3.0);
        if (! is_resource($socket)) {
            throw new RuntimeException("Cannot connect to Cassandra at {$host}:{$port} ({$errstr})");
        }

        stream_set_timeout($socket, 10);
        $this->socket = $socket;

        $startupBody = pack('n', 1)
            .$this->packShortString('CQL_VERSION')
            .$this->packShortString('3.0.0');

        $response = $this->sendAndReceive(self::OPCODE_STARTUP, $startupBody);

        if ($response['opcode'] === self::OPCODE_AUTHENTICATE) {
            $username = (string) config('services.cassandra.username', '');
            $password = (string) config('services.cassandra.password', '');
            $token = "\0{$username}\0{$password}";
            $authResponse = $this->sendAndReceive(self::OPCODE_AUTH_RESPONSE, pack('N', strlen($token)).$token);

            if ($authResponse['opcode'] !== self::OPCODE_AUTH_SUCCESS) {
                $this->disconnect();
                throw new RuntimeException('Cassandra authentication failed.');
            }

            return;
        }

        if ($response['opcode'] !== self::OPCODE_READY) {
            $this->disconnect();
            throw new RuntimeException('Cassandra startup failed with opcode: '.$response['opcode']);
        }
    }

    private function disconnect(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->schemaEnsured = false;
    }

    /**
     * @return array{opcode: int, body: string}
     */
    private function sendAndReceive(int $opcode, string $body): array
    {
        $this->stream = ($this->stream + 1) & 0x7FFF;
        $frame = self::buildFrame($opcode, $body, $this->stream);

        $written = @fwrite($this->socket, $frame);
        if ($written === false || $written < strlen($frame)) {
            $this->disconnect();
            throw new RuntimeException('Failed to write frame to Cassandra socket.');
        }

        $header = $this->readExact(9);
        $parsed = unpack('Cversion/Cflags/nstream/Copcode/Nlength', $header);
        $length = (int) $parsed['length'];
        $responseBody = $length > 0 ? $this->readExact($length) : '';

        if ((int) $parsed['opcode'] === self::OPCODE_ERROR) {
            $errorCode = unpack('Nval', substr($responseBody, 0, 4))['val'] ?? 0;
            [$message] = strlen($responseBody) >= 6 ? self::readShortString($responseBody, 4) : ['Unknown Cassandra error', 4];
            throw new RuntimeException("Cassandra error ({$errorCode}): {$message}");
        }

        return [
            'opcode' => (int) $parsed['opcode'],
            'body' => $responseBody,
        ];
    }

    private function readExact(int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($this->socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $this->disconnect();
                throw new RuntimeException('Unexpected EOF while reading from Cassandra socket.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private function packShortString(string $value): string
    {
        return pack('n', strlen($value)).$value;
    }

    private function cqlString(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function sanitizedKeyspace(): string
    {
        $ks = preg_replace('/[^a-zA-Z0-9_]/', '_', (string) config('services.cassandra.keyspace', 'english_learning'));

        return $ks !== '' ? strtolower($ks) : 'english_learning';
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function readShortString(string $data, int $offset): array
    {
        $len = unpack('nval', substr($data, $offset, 2))['val'];
        $offset += 2;

        return [substr($data, $offset, $len), $offset + $len];
    }

    private static function skipShortString(string $data, int $offset): int
    {
        $len = unpack('nval', substr($data, $offset, 2))['val'];

        return $offset + 2 + $len;
    }

    private static function skipOption(string $data, int $offset): int
    {
        $typeId = unpack('nval', substr($data, $offset, 2))['val'];
        $offset += 2;

        // 0x0000 = custom (string), 0x0020 = list (option), 0x0022 = set (option), 0x0021 = map (option, option)
        return match ($typeId) {
            0x0000 => self::skipShortString($data, $offset),
            0x0020, 0x0022 => self::skipOption($data, $offset),
            0x0021 => self::skipOption($data, self::skipOption($data, $offset)),
            default => $offset,
        };
    }
}
