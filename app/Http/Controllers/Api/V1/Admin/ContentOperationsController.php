<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminPreference;
use App\Models\SupervisionAlert;
use App\Services\AdminStore;
use App\Services\RoleStores;
use App\Support\ApiResponse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ContentOperationsController extends Controller
{
    public function __construct(private AdminStore $store) {}

    public function notifications(Request $request): JsonResponse
    {
        $this->content($request);
        $user = $request->user()->id;
        $alerts = SupervisionAlert::query()->latest('detected_at')->limit(100)->get();
        $readIds = RoleStores::enabled()
            ? RoleStores::required('Elasticsearch', fn () => $this->store->readIds($user, $alerts->modelKeys()))
            : DB::table('admin_notification_reads')->where('user_id', $user)->pluck('supervision_alert_id')->all();
        $alerts = $alerts->map(
            fn (SupervisionAlert $alert): array => [
                'id' => $alert->id,
                'type' => $alert->rule_key,
                'severity' => $alert->severity,
                'state' => $alert->state,
                'summary' => 'Learning supervision alert requires review.',
                'created_at' => $alert->detected_at?->toISOString(),
                'resolved_at' => $alert->resolved_at?->toISOString(),
                'read' => in_array($alert->id, $readIds, true),
            ],
        );

        return ApiResponse::success($alerts);
    }

    public function readNotification(Request $request, SupervisionAlert $supervisionAlert): JsonResponse
    {
        $this->content($request);
        if (RoleStores::enabled()) {
            RoleStores::required('Elasticsearch', fn () => $this->store->markRead($request->user()->id, $supervisionAlert->id));

            return ApiResponse::success(['id' => $supervisionAlert->id, 'read' => true]);
        }
        // upsert() does not assign integer ids on Mongo: update first, insert only when nothing matched.
        $key = ['user_id' => $request->user()->id, 'supervision_alert_id' => $supervisionAlert->id];
        $reads = DB::table('admin_notification_reads');
        if (! $reads->where($key)->update(['read_at' => now('UTC')])) {
            try {
                DB::table('admin_notification_reads')->insert($key + ['read_at' => now('UTC')]);
            } catch (UniqueConstraintViolationException) {
                // concurrent mark-as-read already inserted it
            }
        }

        return ApiResponse::success(['id' => $supervisionAlert->id, 'read' => true]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $this->content($request);
        if (RoleStores::enabled()) {
            return ApiResponse::success(RoleStores::required('Elasticsearch', fn () => $this->store->preferences($request->user()->id)));
        }
        $preference = AdminPreference::query()->firstOrCreate(
            ['user_id' => $request->user()->id],
            ['notifications' => ['operational' => true], 'ui' => []],
        );

        return ApiResponse::success($preference->only(['notifications', 'ui']));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $this->content($request);
        $data = $request->validate([
            'notifications' => ['required', 'array'],
            'notifications.operational' => ['required', 'boolean'],
            'ui' => ['required', 'array'],
            'ui.compact_sidebar' => ['sometimes', 'boolean'],
        ]);
        if (RoleStores::enabled()) {
            RoleStores::required('Elasticsearch', fn () => $this->store->savePreferences($request->user()->id, $data));

            return ApiResponse::success($data);
        }
        $preference = AdminPreference::query()->updateOrCreate(
            ['user_id' => $request->user()->id],
            $data,
        );

        return ApiResponse::success($preference->only(['notifications', 'ui']));
    }

    private function content(Request $request): void
    {
        abort_unless($request->user()->can('manage-content'), 403);
    }
}
