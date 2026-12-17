<?php

namespace App\Console\Commands;

use App\Models\InterventionNote;
use App\Services\RoleStores;
use App\Services\TeacherGraph;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncRoles extends Command
{
    protected $signature = 'nosql:sync-roles {--import-legacy : Copy existing Mongo notes once}';

    protected $description = 'Prepare role stores, purge deleted accounts and refresh derived teacher data';

    public function handle(TeacherGraph $teacher): int
    {
        if (! RoleStores::enabled()) {
            $this->error('NOSQL_ROLE_STORES disabled.');

            return self::FAILURE;
        }
        $teacher->prepare();
        if ($this->option('import-legacy')) {
            $max = (int) InterventionNote::max('id');
            DB::connection('mongodb')->getCollection('counters')->updateOne(
                ['_id' => 'intervention_notes'], ['$max' => ['seq' => $max]], ['upsert' => true],
            );
            foreach (InterventionNote::cursor() as $note) {
                $teacher->storeNote($note->toArray(), true);
            }
        }
        RoleStores::erasePending();
        foreach ($teacher->sync() as $edge => $count) {
            $this->line("$edge $count");
        }

        return self::SUCCESS;
    }
}
