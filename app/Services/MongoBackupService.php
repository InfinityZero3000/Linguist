<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use MongoDB\BSON\Document;
use RuntimeException;

/**
 * Creates and restores compressed Extended-JSON backups of MongoDB collections
 * directly via ext-mongodb so Admin UI operations work without external CLI binaries.
 */
class MongoBackupService
{
    public function basePath(): string
    {
        return storage_path('app/backups');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listBackups(): array
    {
        $root = $this->basePath();
        if (! File::isDirectory($root)) {
            return [];
        }

        $items = [];
        foreach (File::directories($root) as $dir) {
            $manifestPath = $dir.'/manifest.json';
            if (! File::isFile($manifestPath)) {
                continue;
            }
            $manifest = json_decode((string) File::get($manifestPath), true);
            if (! is_array($manifest)) {
                continue;
            }
            $items[] = [
                'id' => basename($dir),
                'database' => $manifest['database'] ?? '',
                'created_at' => $manifest['created_at'] ?? '',
                'total_documents' => (int) ($manifest['total_documents'] ?? 0),
                'total_bytes' => (int) ($manifest['total_bytes'] ?? 0),
                'collections' => count($manifest['collections'] ?? []),
            ];
        }

        usort($items, fn (array $a, array $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function createBackup(): array
    {
        $id = now('UTC')->format('Ymd-His');
        $dir = $this->basePath().'/'.$id;
        if (File::isDirectory($dir)) {
            $id .= '-'.substr(md5((string) microtime(true)), 0, 4);
            $dir = $this->basePath().'/'.$id;
        }
        File::ensureDirectoryExists($dir);

        $connection = DB::connection('mongodb');
        $databaseName = $connection->getDatabaseName();
        $database = $connection->getClient()->selectDatabase($databaseName);

        $collections = [];
        $totalDocs = 0;
        $totalBytes = 0;

        foreach ($database->listCollections() as $collectionInfo) {
            $name = $collectionInfo->getName();
            if (str_starts_with($name, 'system.')) {
                continue;
            }

            $fileName = "{$name}.ndjson.gz";
            $filePath = "{$dir}/{$fileName}";
            $gz = gzopen($filePath, 'wb6');
            if ($gz === false) {
                throw new RuntimeException("Unable to open backup file {$filePath}");
            }

            $count = 0;
            try {
                $cursor = $database->selectCollection($name)->find([], ['typeMap' => ['root' => 'array', 'document' => 'array']]);
                foreach ($cursor as $doc) {
                    $json = Document::fromPHP($doc)->toCanonicalExtendedJSON();
                    gzwrite($gz, $json."\n");
                    $count++;
                }
            } finally {
                gzclose($gz);
            }

            $size = File::size($filePath);
            $sha256 = hash_file('sha256', $filePath) ?: '';
            $collections[$name] = [
                'file' => $fileName,
                'documents' => $count,
                'bytes' => $size,
                'sha256' => $sha256,
            ];
            $totalDocs += $count;
            $totalBytes += $size;
        }

        $manifest = [
            'id' => $id,
            'database' => $databaseName,
            'created_at' => now('UTC')->toISOString(),
            'total_documents' => $totalDocs,
            'total_bytes' => $totalBytes,
            'collections' => $collections,
        ];
        File::put("{$dir}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return [
            'id' => $id,
            'database' => $databaseName,
            'created_at' => $manifest['created_at'],
            'total_documents' => $totalDocs,
            'total_bytes' => $totalBytes,
            'collections' => count($collections),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function restoreBackup(string $backupId): array
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+$/', $backupId)) {
            throw new RuntimeException('Invalid backup identifier.');
        }

        $dir = $this->basePath().'/'.$backupId;
        $manifestPath = "{$dir}/manifest.json";
        if (! File::isFile($manifestPath)) {
            throw new RuntimeException('Backup manifest not found.');
        }

        $manifest = json_decode((string) File::get($manifestPath), true);
        if (! is_array($manifest) || ! is_array($manifest['collections'] ?? null)) {
            throw new RuntimeException('Invalid backup manifest.');
        }

        // Verify all checksums before mutating any collection.
        foreach ($manifest['collections'] as $name => $meta) {
            $filePath = "{$dir}/".basename((string) ($meta['file'] ?? "{$name}.ndjson.gz"));
            if (! File::isFile($filePath)) {
                throw new RuntimeException("Missing backup archive for {$name}.");
            }
            $expected = (string) ($meta['sha256'] ?? '');
            $actual = hash_file('sha256', $filePath) ?: '';
            if ($expected !== '' && ! hash_equals($expected, $actual)) {
                throw new RuntimeException("Checksum mismatch for {$name}.");
            }
        }

        $connection = DB::connection('mongodb');
        $database = $connection->getClient()->selectDatabase($connection->getDatabaseName());

        $summary = [];
        foreach ($manifest['collections'] as $name => $meta) {
            $collection = $database->selectCollection((string) $name);
            $before = $collection->countDocuments();
            $filePath = "{$dir}/".basename((string) ($meta['file'] ?? "{$name}.ndjson.gz"));

            $collection->deleteMany([]);

            $gz = gzopen($filePath, 'rb');
            if ($gz === false) {
                throw new RuntimeException("Unable to read backup archive for {$name}.");
            }

            $batch = [];
            try {
                while (! gzeof($gz)) {
                    $line = gzgets($gz);
                    if ($line === false) {
                        break;
                    }
                    $trimmed = trim($line);
                    if ($trimmed === '') {
                        continue;
                    }
                    $batch[] = Document::fromJSON($trimmed)->toPHP();
                    if (count($batch) >= 500) {
                        $collection->insertMany($batch);
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    $collection->insertMany($batch);
                }
            } finally {
                gzclose($gz);
            }

            $after = $collection->countDocuments();
            $summary[] = [
                'collection' => (string) $name,
                'before' => $before,
                'after' => $after,
            ];
        }

        return [
            'id' => $backupId,
            'restored_at' => now('UTC')->toISOString(),
            'collections' => $summary,
        ];
    }
}
