<?php

namespace App\Console\Commands;

use App\Services\CassandraService;
use Illuminate\Console\Command;

class SyncCassandra extends Command
{
    protected $signature = 'nosql:sync-cassandra {--fresh : Xóa sạch bảng Cassandra trước khi đồng bộ lại}';

    protected $description = 'Đồng bộ learning_events từ MongoDB sang Cassandra (Column-based Store)';

    public function handle(CassandraService $cassandra): int
    {
        $fresh = (bool) $this->option('fresh');
        $count = $cassandra->syncFromMongo($fresh);

        $this->info("Đã đồng bộ {$count} learning_events sang Cassandra.");

        return self::SUCCESS;
    }
}
