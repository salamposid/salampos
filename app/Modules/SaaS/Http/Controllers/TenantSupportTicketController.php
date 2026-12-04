<?php

namespace App\Modules\SaaS\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TenantSupportTicketController extends Controller
{
    /**
     * Daftar tiket bantuan milik tenant yang sedang login.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0 || !$user || !$user->canAccessTenant($tenantId)) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: 'Tenant tidak teridentifikasi atau Anda tidak memiliki akses.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_TENANT_ACCESS'
            );
        }

        $rows = DB::table('system_notifications as n')
            ->leftJoin('users as creator', 'creator.id', '=', 'n.user_id')
            ->leftJoin('users as pic', 'pic.id', '=', 'n.source_id')
            ->where('n.tenant_id', $tenantId)
            ->where('n.category', 'system')
            ->where('n.source_type', 'support_ticket')
            ->orderByDesc('n.id')
            ->limit(100)
            ->get([
                'n.id',
                'n.title',
                'n.body',
                'n.action_url',
                'n.delivery_status',
                'n.error_message as follow_up_note',
                'creator.name as creator_name',
                'pic.name as assigned_to_name',
                'n.created_at',
                'n.updated_at',
            ])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'ticket_code' => 'TKT-' . str_pad((string) $r->id, 4, '0', STR_PAD_LEFT),
                'subject' => $r->title,
                'description' => $r->body,
                'priority' => in_array($r->action_url, ['low', 'normal', 'high'], true) ? $r->action_url : 'normal',
                'status' => match ($r->delivery_status) {
                    'delivered' => 'resolved',
                    'sent' => 'in_progress',
                    default => 'open',
                },
                'assigned_to_name' => $r->assigned_to_name ?: 'Tim Support SalamPOS',
                'creator_name' => $r->creator_name ?: 'Admin Toko',
                'follow_up_note' => $r->follow_up_note ?: '',
                'created_at' => $r->created_at,
                'updated_at' => $r->updated_at,
            ])
            ->values();

        return ApiResponse::success($rows, 'Daftar tiket bantuan toko berhasil dimuat.');
    }

    /**
     * Buat tiket bantuan baru dari tenant (otomatis masuk ke Platform Console -> Tiket Bantuan).
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0 || !$user || !$user->canAccessTenant($tenantId)) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: 'Tenant tidak teridentifikasi atau Anda tidak memiliki akses.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_TENANT_ACCESS'
            );
        }

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'description' => ['required', 'string', 'max:1000'],
            'priority' => ['required', 'in:low,normal,high'],
        ]);

        $now = now();
        $id = DB::table('system_notifications')->insertGetId([
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'template_id' => null,
            'title' => trim($validated['subject']),
            'body' => trim($validated['description']),
            'category' => 'system',
            'channel' => 'in_app',
            'action_url' => $validated['priority'],
            'source_type' => 'support_ticket',
            'source_id' => null,
            'is_read' => false,
            'delivery_status' => 'pending',
            'sent_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ticketCode = 'TKT-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);

        try {
            DB::table('activity_logs')->insert([
                'tenant_id' => $tenantId,
                'branch_id' => $user->branch_id ?? null,
                'user_id' => $user->id,
                'module' => 'saas',
                'action' => 'TENANT_SUPPORT_TICKET_CREATED',
                'description' => "Membuat tiket bantuan {$ticketCode}: \"{$validated['subject']}\".",
                'subject_type' => 'SystemNotification',
                'subject_id' => $id,
                'ip_address' => $request->ip(),
                'created_at' => $now,
            ]);
        } catch (\Throwable) {
            // Jangan gagalkan pembuatan tiket bila logging bermasalah
        }

        return ApiResponse::success([
            'id' => $id,
            'ticket_code' => $ticketCode,
        ], "Tiket bantuan {$ticketCode} berhasil dikirim ke Tim Support SalamPOS.", Response::HTTP_CREATED);
    }
}
