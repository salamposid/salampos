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
use Symfony\Component\HttpFoundation\Response;

class AuditNotificationController extends Controller
{
    public function __construct(
        protected AuditTrailService $auditService,
        protected SystemNotificationService $notifService,
        protected OutboundWebhookService $webhookService
    ) {}

    protected function resolveAuthorizedTenantId(Request $request, bool $requireAdminRole = false): int|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return ApiResponse::error(
                title: 'Tidak Terautentikasi',
                message: 'Silakan login terlebih dahulu.',
                statusCode: Response::HTTP_UNAUTHORIZED,
                errorCode: 'ERR_UNAUTHENTICATED'
            );
        }

        $role = strtolower((string) ($user->role ?? 'cashier'));
        if ($requireAdminRole && !in_array($role, ['super_admin', 'owner', 'admin', 'supervisor'], true)) {
            return ApiResponse::error(
                title: 'Akses Ditolak',
                message: 'Hanya Owner, Admin, atau Super Admin yang berwenang mengakses endpoint ini.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN'
            );
        }

        $tenantId = (int) ($user->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0 || !$user->canAccessTenant($tenantId)) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: 'Tenant tidak teridentifikasi atau Anda tidak memiliki akses.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_TENANT_ACCESS'
            );
        }

        return $tenantId;
    }

    /**
     * Riwayat Audit Trail Mutasi Kritis Data (Append-Only)
     */
    public function getAuditLogs(Request $request): JsonResponse
    {
        $tenantId = $this->resolveAuthorizedTenantId($request, true);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $query = AuditLog::withoutGlobalScopes()
            ->with(['user'])
            ->where('tenant_id', $tenantId)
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
        $tenantId = $this->resolveAuthorizedTenantId($request, true);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $query = ActivityLog::withoutGlobalScopes()
            ->with(['user'])
            ->where('tenant_id', $tenantId)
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
        $tenantId = $this->resolveAuthorizedTenantId($request, false);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $user = $request->user();
        $query = SystemNotification::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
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
        $tenantId = $this->resolveAuthorizedTenantId($request, false);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $user = $request->user();
        $notif = $this->notifService->markAsRead($tenantId, $id, $user->id);

        return ApiResponse::success($notif, 'Notifikasi telah ditandai dibaca.');
    }

    /**
     * Daftarkan Outbound Webhook
     */
    public function registerWebhook(Request $request): JsonResponse
    {
        $tenantId = $this->resolveAuthorizedTenantId($request, true);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'target_url' => 'required|url|max:500',
            'subscribed_events' => 'required|array|min:1',
            'headers' => 'sometimes|nullable|array',
        ]);

        try {
            $webhook = $this->webhookService->registerWebhook(
                tenantId: $tenantId,
                name: $validated['name'],
                targetUrl: $validated['target_url'],
                subscribedEvents: $validated['subscribed_events'],
                headers: $validated['headers'] ?? null
            );
        } catch (\InvalidArgumentException $e) {
            return ApiResponse::error(
                title: 'Validasi Webhook Ditolak',
                detail: $e->getMessage(),
                status: 422,
                type: 'https://salampos.id/errors/validation-error',
                instance: $request->path()
            );
        }

        return ApiResponse::success($webhook, 'Webhook eksternal berhasil didaftarkan.', 201);
    }

    /**
     * Daftar Outbound Webhook Terdaftar
     */
    public function getWebhooks(Request $request): JsonResponse
    {
        $tenantId = $this->resolveAuthorizedTenantId($request, true);
        if ($tenantId instanceof JsonResponse) {
            return $tenantId;
        }

        $webhooks = OutboundWebhook::withoutGlobalScopes()
            ->withCount('deliveries')
            ->where('tenant_id', $tenantId)
            ->get();

        return ApiResponse::success($webhooks, 'Daftar webhook terdaftar.');
    }
}
