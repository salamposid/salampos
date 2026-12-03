<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use App\Modules\Platform\Application\Services\AuditTrailService;
use App\Modules\Platform\Application\Services\OutboundWebhookService;
use App\Modules\Platform\Application\Services\SystemNotificationService;
use App\Modules\Platform\Domain\Models\ActivityLog;
use App\Modules\Platform\Domain\Models\AuditLog;
use App\Modules\Platform\Domain\Models\OutboundWebhook;
use App\Modules\Platform\Domain\Models\SystemNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditNotificationController extends Controller
{
    public function __construct(
        protected AuditTrailService $auditService,
        protected SystemNotificationService $notifService,
        protected OutboundWebhookService $webhookService
    ) {}

    /**
     * Riwayat Audit Trail Mutasi Kritis Data (Append-Only)
     */
    public function getAuditLogs(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = AuditLog::withoutGlobalScopes()
            ->with(['user'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('created_at');

        if ($request->has('auditable_type')) {
            $query->where('auditable_type', $request->query('auditable_type'));
        }

        if ($request->has('event')) {
            $query->where('event', $request->query('event'));
        }

        return ApiResponse::success($query->paginate(25), 'Riwayat audit trail.');
    }

    /**
     * Riwayat Aktivitas Pengguna (Human-Readable Activity Logs)
     */
    public function getActivityLogs(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = ActivityLog::withoutGlobalScopes()
            ->with(['user'])
            ->where('tenant_id', $user->tenant_id)
            ->latest('created_at');

        if ($request->has('module')) {
            $query->where('module', $request->query('module'));
        }

        return ApiResponse::success($query->paginate(25), 'Riwayat aktivitas operasional.');
    }

    /**
     * Daftar Notifikasi Pengguna
     */
    public function getNotifications(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = SystemNotification::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->latest('created_at');

        if ($request->has('is_read')) {
            $query->where('is_read', filter_var($request->query('is_read'), FILTER_VALIDATE_BOOLEAN));
        }

        return ApiResponse::success($query->paginate(20), 'Daftar notifikasi pengguna.');
    }

    /**
     * Tandai Notifikasi Dibaca
     */
    public function markNotificationRead(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $notif = $this->notifService->markAsRead($user->tenant_id, $id, $user->id);

        return ApiResponse::success($notif, 'Notifikasi telah ditandai dibaca.');
    }

    /**
     * Daftarkan Outbound Webhook
     */
    public function registerWebhook(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'target_url' => 'required|url|max:500',
            'subscribed_events' => 'required|array|min:1',
            'headers' => 'sometimes|nullable|array',
        ]);

        $webhook = $this->webhookService->registerWebhook(
            tenantId: $user->tenant_id,
            name: $validated['name'],
            targetUrl: $validated['target_url'],
            subscribedEvents: $validated['subscribed_events'],
            headers: $validated['headers'] ?? null
        );

        return ApiResponse::success($webhook, 'Webhook eksternal berhasil didaftarkan.', 201);
    }

    /**
     * Daftar Outbound Webhook Terdaftar
     */
    public function getWebhooks(Request $request): JsonResponse
    {
        $user = $request->user();
        $webhooks = OutboundWebhook::withoutGlobalScopes()
            ->withCount('deliveries')
            ->where('tenant_id', $user->tenant_id)
            ->get();

        return ApiResponse::success($webhooks, 'Daftar webhook terdaftar.');
    }
}
