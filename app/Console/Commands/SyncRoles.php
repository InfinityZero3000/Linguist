<?php

namespace App\Console\Commands;

use App\Models\AdminPreference;
use App\Models\InterventionNote;
use App\Services\AdminStore;
use App\Services\RoleStores;
use App\Services\TeacherGraph;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;

class SyncRoles extends Command
{
    protected $signature = 'nosql:sync-roles {--import-legacy : Copy existing Mongo notes, settings and receipts once}';

    protected $description = 'Prepare role stores, purge deleted accounts and refresh derived teacher/admin data';

    public function handle(TeacherGraph $teacher, AdminStore $admin): int
    {
        if (! RoleStores::enabled()) {
            $this->error('NOSQL_ROLE_STORES disabled.');

            return self::FAILURE;
        }
        $teacher->prepare();
        $admin->prepare();
        if ($this->option('import-legacy')) {
            $max = (int) InterventionNote::max('id');
            DB::connection('mongodb')->getCollection('counters')->updateOne(
                ['_id' => 'intervention_notes'], ['$max' => ['seq' => $max]], ['upsert' => true],
            );
            foreach (InterventionNote::cursor() as $note) {
                $teacher->storeNote($note->toArray(), true);
            }
            foreach (AdminPreference::cursor() as $pref) {
                $admin->savePreferences($pref->user_id, $pref->only(['notifications', 'ui']), true);
            }
            foreach (DB::table('admin_notification_reads')->get() as $row) {
                $admin->markRead($row->user_id, $row->supervision_alert_id, true, Carbon::parse($row->read_at instanceof UTCDateTime
                    ? $row->read_at->toDateTime() : $row->read_at)->toISOString());
            }
        }
        RoleStores::erasePending();
        foreach ($teacher->sync() as $edge => $count) {
            $this->line("$edge $count");
        }
        $this->line('Admin audits '.$admin->syncAudits());

        return self::SUCCESS;
    }
}
