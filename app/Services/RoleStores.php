<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RoleStores
{
    public static function enabled(): bool
    {
        return config('services.nosql.role_stores');
    }

    /** Never silently split primary writes between two databases during an outage. */
    public static function required(string $name, callable $action): mixed
    {
        try {
            return $action();
        } catch (Throwable $e) {
            Log::error("Role store unavailable: $name", ['exception_type' => $e::class]);
            abort(503, "$name unavailable. Please retry later.");
        }
    }

    /** Persist inside the account deletion transaction, retry after outages. */
    public static function queueErasure(int $user): void
    {
        if (self::enabled()) {
            DB::table('role_erasures')->insert(['user_id' => $user, 'created_at' => now()]);
        }
    }

    public static function erasePending(): void
    {
        foreach (DB::table('role_erasures')->get() as $job) {
            app(TeacherGraph::class)->forget($job->user_id);
            app(AdminStore::class)->forget($job->user_id);
            DB::table('role_erasures')->where('id', $job->id)->delete();
        }
    }
}
