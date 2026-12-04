<?php

namespace App\Modules\SaaS\Http\Controllers;

use App\Core\Api\ApiResponse;
use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class TenantAuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = strtolower((string) ($user?->role ?? 'cashier'));
        if (!in_array($role, ['owner', 'admin', 'supervisor', 'manager', 'super_admin'], true)) {
            return ApiResponse::error(
                title: 'Akses Audit Ditolak',
                message: 'Hanya Owner, Admin, atau Supervisor yang berwenang mengakses halaman Audit & Riwayat Aktivitas.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_AUDIT_FORBIDDEN'
            );
        }

        $tenantId = (int) ($user?->resolveActiveTenantId() ?? 0);
        if ($tenantId <= 0 || ($user && !$user->canAccessTenant($tenantId))) {
            return ApiResponse::error(
                title: 'Akses Tenant Ditolak',
                message: 'Tenant tidak teridentifikasi atau Anda tidak memiliki akses.',
                statusCode: Response::HTTP_FORBIDDEN,
                errorCode: 'ERR_FORBIDDEN_TENANT_ACCESS'
            );
        }

        $tenant = DB::table('tenants')->where('id', $tenantId)->first();
        if (!$tenant) {
            return ApiResponse::error(
                title: 'Toko Tidak Ditemukan',
                message: 'Data organisasi toko tidak ditemukan.',
                statusCode: Response::HTTP_NOT_FOUND,
                errorCode: 'ERR_TENANT_NOT_FOUND'
            );
        }

        $branches = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->orderByDesc('is_main_branch')
            ->orderBy('id')
            ->get(['id', 'name']);
        $branchMap = $branches->pluck('name', 'id');

        $actors = DB::table('tenant_users as tu')
            ->join('users as u', 'u.id', '=', 'tu.user_id')
            ->where('tu.tenant_id', $tenantId)
            ->where('tu.membership_status', 'active')
            ->where('u.role', '!=', 'super_admin')
            ->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.role']);

        // =====================================================================
        // 1. AKTIVITAS INTERNAL TOKO
        // =====================================================================
        $internal = [];

        $actLogs = DB::table('activity_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.tenant_id', $tenantId)
            ->whereNotIn('a.module', ['platform', 'saas'])
            ->orderByDesc('a.id')
            ->limit(100)
            ->get([
                'a.id',
                'a.branch_id',
                'a.user_id',
                'a.module',
                'a.action',
                'a.description',
                'a.subject_type',
                'a.subject_id',
                'a.properties',
                'a.ip_address',
                'a.created_at',
                'u.name as actor_name',
                'u.role as actor_role',
            ]);

        foreach ($actLogs as $row) {
            $props = $row->properties ? json_decode((string) $row->properties, true) : [];
            $props = is_array($props) ? $props : [];
            $actionUpper = strtoupper((string) $row->action);
            $severity = $props['severity'] ?? $this->inferSeverity($actionUpper);

            $internal[] = [
                'id' => 'act-' . $row->id,
                'domain' => 'internal',
                'module' => $row->module ?: 'system',
                'action' => $actionUpper,
                'description' => $row->description,
                'actor_id' => $row->user_id ? (int) $row->user_id : null,
                'actor_name' => $row->actor_name ?: 'Sistem Toko',
                'actor_role' => $row->actor_role ?: 'system',
                'branch_id' => $row->branch_id ? (int) $row->branch_id : null,
                'branch_name' => $row->branch_id ? ($branchMap[(int) $row->branch_id] ?? 'Cabang #' . $row->branch_id) : 'Semua Cabang / Pusat',
                'severity' => $severity,
                'subject_type' => $row->subject_type,
                'subject_id' => $row->subject_id ? (int) $row->subject_id : null,
                'old_values' => is_array($props['old_values'] ?? null) ? $props['old_values'] : null,
                'new_values' => is_array($props['new_values'] ?? null) ? $props['new_values'] : null,
                'impersonated_by' => $props['impersonated_by'] ?? ($row->actor_role === 'super_admin' ? ($row->actor_name ?: 'Tim Platform') : null),
                'ip_address' => $row->ip_address ?: '127.0.0.1',
                'created_at' => $row->created_at,
            ];
        }

        $auditRows = DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.user_id')
            ->leftJoin('users as imp', 'imp.id', '=', 'al.impersonator_id')
            ->where('al.tenant_id', $tenantId)
            ->orderByDesc('al.id')
            ->limit(60)
            ->get([
                'al.id',
                'al.user_id',
                'al.source',
                'al.event',
                'al.auditable_type',
                'al.auditable_id',
                'al.old_values',
                'al.new_values',
                'al.ip_address',
                'al.created_at',
                'u.name as actor_name',
                'u.role as actor_role',
                'imp.name as impersonator_name',
            ]);

        foreach ($auditRows as $row) {
            $oldVals = is_string($row->old_values) ? json_decode($row->old_values, true) : $row->old_values;
            $newVals = is_string($row->new_values) ? json_decode($row->new_values, true) : $row->new_values;
            $entityName = class_basename((string) $row->auditable_type);
            $eventUpper = strtoupper((string) $row->event);

            $internal[] = [
                'id' => 'aud-' . $row->id,
                'domain' => 'internal',
                'module' => strtolower($row->source ?: 'system'),
                'action' => "DATA_{$eventUpper}",
                'description' => "Mutasi data {$entityName} #{$row->auditable_id} ({$row->event}) melalui {$row->source}.",
                'actor_id' => $row->user_id ? (int) $row->user_id : null,
                'actor_name' => $row->actor_name ?: 'Sistem Toko',
                'actor_role' => $row->actor_role ?: 'system',
                'branch_id' => null,
                'branch_name' => 'Pusat / Lintas Cabang',
                'severity' => in_array(strtolower((string) $row->event), ['deleted', 'force_deleted'], true) ? 'critical' : 'important',
                'subject_type' => $entityName,
                'subject_id' => $row->auditable_id ? (int) $row->auditable_id : null,
                'old_values' => is_array($oldVals) && !empty($oldVals) ? $oldVals : null,
                'new_values' => is_array($newVals) && !empty($newVals) ? $newVals : null,
                'impersonated_by' => $row->impersonator_name ?: null,
                'ip_address' => $row->ip_address ?: '127.0.0.1',
                'created_at' => $row->created_at,
            ];
        }

        // Shift Kasir (Buka & Tutup Shift)
        $shifts = DB::table('cashier_shifts as cs')
            ->leftJoin('users as u', 'u.id', '=', 'cs.user_id')
            ->where('cs.tenant_id', $tenantId)
            ->orderByDesc('cs.id')
            ->limit(40)
            ->get([
                'cs.id',
                'cs.branch_id',
                'cs.user_id',
                'cs.shift_number',
                'cs.opened_at',
                'cs.closed_at',
                'cs.opening_cash',
                'cs.expected_cash',
                'cs.actual_cash',
                'cs.cash_difference',
                'cs.total_sales_amount',
                'cs.status',
                'u.name as actor_name',
                'u.role as actor_role',
            ]);

        foreach ($shifts as $s) {
            $bName = $s->branch_id ? ($branchMap[(int) $s->branch_id] ?? 'Cabang #' . $s->branch_id) : 'Cabang Utama';
            $internal[] = [
                'id' => 'shopen-' . $s->id,
                'domain' => 'internal',
                'module' => 'shift',
                'action' => 'SHIFT_OPENED',
                'description' => "Membuka shift kasir {$s->shift_number} dengan modal awal Rp " . number_format((float) $s->opening_cash, 0, ',', '.') . '.',
                'actor_id' => $s->user_id ? (int) $s->user_id : null,
                'actor_name' => $s->actor_name ?: 'Kasir',
                'actor_role' => $s->actor_role ?: 'cashier',
                'branch_id' => $s->branch_id ? (int) $s->branch_id : null,
                'branch_name' => $bName,
                'severity' => 'normal',
                'subject_type' => 'CashierShift',
                'subject_id' => (int) $s->id,
                'old_values' => null,
                'new_values' => [
                    'shift_number' => $s->shift_number,
                    'opening_cash' => (float) $s->opening_cash,
                ],
                'impersonated_by' => null,
                'ip_address' => '-',
                'created_at' => $s->opened_at ?: now()->toDateTimeString(),
            ];

            if ($s->closed_at) {
                $diff = (float) ($s->cash_difference ?? 0);
                $hasVariance = abs($diff) > 0.01;
                $internal[] = [
                    'id' => 'shclose-' . $s->id,
                    'domain' => 'internal',
                    'module' => 'shift',
                    'action' => 'SHIFT_CLOSED',
                    'description' => "Menutup shift {$s->shift_number} (Kas Aktual Rp " . number_format((float) $s->actual_cash, 0, ',', '.') . ', Selisih Rp ' . number_format($diff, 0, ',', '.') . ').',
                    'actor_id' => $s->user_id ? (int) $s->user_id : null,
                    'actor_name' => $s->actor_name ?: 'Kasir',
                    'actor_role' => $s->actor_role ?: 'cashier',
                    'branch_id' => $s->branch_id ? (int) $s->branch_id : null,
                    'branch_name' => $bName,
                    'severity' => $hasVariance ? 'critical' : 'normal',
                    'subject_type' => 'CashierShift',
                    'subject_id' => (int) $s->id,
                    'old_values' => ['expected_cash' => (float) $s->expected_cash],
                    'new_values' => [
                        'actual_cash' => (float) $s->actual_cash,
                        'cash_difference' => $diff,
                        'total_sales_amount' => (float) $s->total_sales_amount,
                    ],
                    'impersonated_by' => null,
                    'ip_address' => '-',
                    'created_at' => $s->closed_at,
                ];
            }
        }

        // Transaksi POS & Pembatalan/Retur
        $salesRows = DB::table('sales as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('s.tenant_id', $tenantId)
            ->orderByDesc('s.id')
            ->limit(50)
            ->get([
                's.id',
                's.branch_id',
                's.user_id',
                's.invoice_number',
                's.grand_total',
                's.discount_amount',
                's.status',
                's.payment_status',
                's.created_at',
                'u.name as actor_name',
                'u.role as actor_role',
            ]);

        foreach ($salesRows as $sale) {
            $bName = $sale->branch_id ? ($branchMap[(int) $sale->branch_id] ?? 'Cabang #' . $sale->branch_id) : 'Cabang Utama';
            $isVoid = in_array(strtolower((string) $sale->status), ['void', 'cancelled', 'refunded'], true);
            $hasDiscount = (float) ($sale->discount_amount ?? 0) > 0;
            $desc = $isVoid
                ? "Pembatalan / retur transaksi {$sale->invoice_number} senilai Rp " . number_format((float) $sale->grand_total, 0, ',', '.') . '.'
                : "Transaksi penjualan POS {$sale->invoice_number} sebesar Rp " . number_format((float) $sale->grand_total, 0, ',', '.')
                    . ($hasDiscount ? ' (Diskon Rp ' . number_format((float) $sale->discount_amount, 0, ',', '.') . ')' : '') . '.';

            $internal[] = [
                'id' => 'sale-' . $sale->id,
                'domain' => 'internal',
                'module' => 'sales',
                'action' => $isVoid ? 'SALE_CANCELLED' : 'POS_SALE',
                'description' => $desc,
                'actor_id' => $sale->user_id ? (int) $sale->user_id : null,
                'actor_name' => $sale->actor_name ?: 'Kasir',
                'actor_role' => $sale->actor_role ?: 'cashier',
                'branch_id' => $sale->branch_id ? (int) $sale->branch_id : null,
                'branch_name' => $bName,
                'severity' => $isVoid ? 'critical' : ($hasDiscount ? 'important' : 'normal'),
                'subject_type' => 'Sale',
                'subject_id' => (int) $sale->id,
                'old_values' => null,
                'new_values' => [
                    'invoice_number' => $sale->invoice_number,
                    'grand_total' => (float) $sale->grand_total,
                    'discount_amount' => (float) ($sale->discount_amount ?? 0),
                    'status' => $sale->status,
                ],
                'impersonated_by' => null,
                'ip_address' => '-',
                'created_at' => $sale->created_at,
            ];
        }

        // Mutasi Stok & Opname
        $invTxRows = DB::table('inventory_transactions as it')
            ->leftJoin('warehouses as w', 'w.id', '=', 'it.warehouse_id')
            ->leftJoin('users as u', 'u.id', '=', 'it.created_by_user_id')
            ->where('it.tenant_id', $tenantId)
            ->orderByDesc('it.id')
            ->limit(40)
            ->get([
                'it.id',
                'it.transaction_number',
                'it.transaction_type',
                'it.notes',
                'it.transaction_date',
                'it.created_at',
                'it.created_by_user_id',
                'w.branch_id',
                'w.name as warehouse_name',
                'u.name as actor_name',
                'u.role as actor_role',
            ]);

        foreach ($invTxRows as $it) {
            $bId = $it->branch_id ? (int) $it->branch_id : null;
            $bName = $bId ? ($branchMap[$bId] ?? 'Cabang #' . $bId) : ($it->warehouse_name ?: 'Gudang Pusat');
            $txTypeLower = strtolower((string) $it->transaction_type);
            $isSensitiveStock = in_array($txTypeLower, ['adjustment', 'opname', 'waste', 'damage', 'loss'], true);

            $internal[] = [
                'id' => 'invtx-' . $it->id,
                'domain' => 'internal',
                'module' => 'inventory',
                'action' => 'STOCK_' . strtoupper((string) $it->transaction_type),
                'description' => "Mutasi inventori {$it->transaction_number} ({$it->transaction_type}) di " . ($it->warehouse_name ?: 'Gudang')
                    . (!empty($it->notes) ? " — {$it->notes}" : '.'),
                'actor_id' => $it->created_by_user_id ? (int) $it->created_by_user_id : null,
                'actor_name' => $it->actor_name ?: 'Sistem Stok',
                'actor_role' => $it->actor_role ?: 'system',
                'branch_id' => $bId,
                'branch_name' => $bName,
                'severity' => $isSensitiveStock ? 'important' : 'normal',
                'subject_type' => 'InventoryTransaction',
                'subject_id' => (int) $it->id,
                'old_values' => null,
                'new_values' => [
                    'transaction_number' => $it->transaction_number,
                    'transaction_type' => $it->transaction_type,
                    'warehouse' => $it->warehouse_name,
                ],
                'impersonated_by' => null,
                'ip_address' => '-',
                'created_at' => $it->created_at ?: $it->transaction_date,
            ];
        }

        // =====================================================================
        // 2. AKTIVITAS DENGAN PLATFORM SALAMPOS
        // =====================================================================
        $platform = [];
        $loggedPaidInvoiceIds = [];
        $loggedIssuedInvoiceIds = [];

        $platLogs = DB::table('activity_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.tenant_id', $tenantId)
            ->whereIn('a.module', ['platform', 'saas'])
            ->orderByDesc('a.id')
            ->limit(100)
            ->get([
                'a.id',
                'a.user_id',
                'a.module',
                'a.action',
                'a.description',
                'a.subject_type',
                'a.subject_id',
                'a.properties',
                'a.ip_address',
                'a.created_at',
                'u.name as actor_name',
                'u.role as actor_role',
            ]);

        foreach ($platLogs as $row) {
            $props = $row->properties ? json_decode((string) $row->properties, true) : [];
            $props = is_array($props) ? $props : [];
            $actionUpper = strtoupper((string) $row->action);

            if ($row->subject_type === 'SaasInvoice' && $row->subject_id) {
                if ($actionUpper === 'INVOICE_PAID_VERIFIED') {
                    $loggedPaidInvoiceIds[] = (int) $row->subject_id;
                }
                if ($actionUpper === 'INVOICE_ISSUED') {
                    $loggedIssuedInvoiceIds[] = (int) $row->subject_id;
                }
            }

            $isPlatformActor = strtolower((string) $row->actor_role) === 'super_admin';
            $isSupportSession = $actionUpper === 'SUPPORT_IMPERSONATION_STARTED' || !empty($props['support_mode']);
            $actorDisplay = $row->actor_name
                ? ($isPlatformActor ? "{$row->actor_name} (Tim Platform SalamPOS)" : $row->actor_name)
                : 'Sistem Platform SalamPOS';

            $severity = $isSupportSession
                ? 'normal'
                : ($props['severity'] ?? match (true) {
                    str_contains($actionUpper, 'SUSPEND'), str_contains($actionUpper, 'REJECTED'), str_contains($actionUpper, 'RESET'), str_contains($actionUpper, 'MODULE'), str_contains($actionUpper, 'PLAN') => 'important',
                    default => 'normal',
                });

            $platform[] = [
                'id' => 'plat-' . $row->id,
                'domain' => 'platform',
                'module' => $isSupportSession ? 'support' : 'platform',
                'action' => $actionUpper,
                'description' => $row->description,
                'actor_id' => $row->user_id ? (int) $row->user_id : null,
                'actor_name' => $actorDisplay,
                'actor_role' => $row->actor_role ?: 'platform',
                'branch_id' => null,
                'branch_name' => 'Platform SalamPOS',
                'severity' => $severity,
                'subject_type' => $row->subject_type,
                'subject_id' => $row->subject_id ? (int) $row->subject_id : null,
                'old_values' => null,
                'new_values' => null,
                'impersonated_by' => null,
                'is_support_session' => $isSupportSession,
                'ip_address' => $row->ip_address ?: '127.0.0.1',
                'created_at' => $row->created_at,
            ];
        }

        // Invoice & Verifikasi Langganan SaaS (fallback untuk invoice lama yg belum masuk activity_logs)
        $invoices = DB::table('saas_invoices as inv')
            ->join('subscription_plans as sp', 'sp.id', '=', 'inv.subscription_plan_id')
            ->leftJoin('users as vf', 'vf.id', '=', 'inv.verified_by_user_id')
            ->where('inv.tenant_id', $tenantId)
            ->orderByDesc('inv.id')
            ->limit(40)
            ->get([
                'inv.id',
                'inv.invoice_number',
                'inv.duration_months',
                'inv.total_payable',
                'inv.payment_channel',
                'inv.status',
                'inv.paid_at',
                'inv.created_at',
                'sp.name as plan_name',
                'vf.name as verified_by_name',
            ]);

        foreach ($invoices as $inv) {
            if (!in_array((int) $inv->id, $loggedIssuedInvoiceIds, true)) {
                $platform[] = [
                    'id' => 'inv-issue-' . $inv->id,
                    'domain' => 'platform',
                    'module' => 'billing',
                    'action' => 'INVOICE_ISSUED',
                    'description' => "Invoice {$inv->invoice_number} untuk paket {$inv->plan_name} ({$inv->duration_months} bulan) senilai Rp " . number_format((float) $inv->total_payable, 0, ',', '.') . " via {$inv->payment_channel}.",
                    'actor_id' => null,
                    'actor_name' => 'Sistem Billing SalamPOS',
                    'actor_role' => 'platform',
                    'branch_id' => null,
                    'branch_name' => 'Platform SalamPOS',
                    'severity' => 'normal',
                    'subject_type' => 'SaasInvoice',
                    'subject_id' => (int) $inv->id,
                    'old_values' => null,
                    'new_values' => [
                        'invoice_number' => $inv->invoice_number,
                        'plan_name' => $inv->plan_name,
                        'total_payable' => (float) $inv->total_payable,
                        'status' => $inv->status,
                    ],
                    'impersonated_by' => null,
                    'is_support_session' => false,
                    'ip_address' => '-',
                    'created_at' => $inv->created_at,
                ];
            }

            if ($inv->status === 'paid' && !in_array((int) $inv->id, $loggedPaidInvoiceIds, true)) {
                $platform[] = [
                    'id' => 'inv-paid-' . $inv->id,
                    'domain' => 'platform',
                    'module' => 'billing',
                    'action' => 'INVOICE_PAID_VERIFIED',
                    'description' => "Pembayaran invoice {$inv->invoice_number} lunas & paket {$inv->plan_name} aktif" . ($inv->verified_by_name ? " (Verifikator: {$inv->verified_by_name})" : '') . '.',
                    'actor_id' => null,
                    'actor_name' => $inv->verified_by_name ? "{$inv->verified_by_name} (Tim Finance SalamPOS)" : 'Payment Gateway Otomatis',
                    'actor_role' => 'platform_finance',
                    'branch_id' => null,
                    'branch_name' => 'Platform SalamPOS',
                    'severity' => 'important',
                    'subject_type' => 'SaasInvoice',
                    'subject_id' => (int) $inv->id,
                    'old_values' => null,
                    'new_values' => [
                        'invoice_number' => $inv->invoice_number,
                        'total_payable' => (float) $inv->total_payable,
                    ],
                    'impersonated_by' => null,
                    'is_support_session' => false,
                    'ip_address' => '-',
                    'created_at' => $inv->paid_at ?: $inv->created_at,
                ];
            }
        }

        // Tiket Bantuan & Permintaan Layanan ke Platform
        $tickets = DB::table('system_notifications as n')
            ->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->leftJoin('users as pic', 'pic.id', '=', 'n.source_id')
            ->where('n.tenant_id', $tenantId)
            ->whereIn('n.source_type', ['support_ticket', 'subscription_request'])
            ->orderByDesc('n.id')
            ->limit(30)
            ->get([
                'n.id',
                'n.title',
                'n.body',
                'n.delivery_status',
                'n.error_message',
                'n.created_at',
                'u.name as creator_name',
                'pic.name as pic_name',
            ]);

        foreach ($tickets as $tkt) {
            $statusLabel = match ($tkt->delivery_status) {
                'delivered' => 'Selesai',
                'sent' => 'Diproses',
                default => 'Terbuka',
            };
            $platform[] = [
                'id' => 'tkt-' . $tkt->id,
                'domain' => 'platform',
                'module' => 'support',
                'action' => 'SUPPORT_TICKET',
                'description' => "Tiket TKT-" . str_pad((string) $tkt->id, 4, '0', STR_PAD_LEFT) . ": \"{$tkt->title}\" (Status: {$statusLabel}"
                    . ($tkt->pic_name ? ", PIC Platform: {$tkt->pic_name}" : '') . ').',
                'actor_id' => null,
                'actor_name' => $tkt->creator_name ?: 'Admin Toko',
                'actor_role' => 'tenant_admin',
                'branch_id' => null,
                'branch_name' => 'Platform SalamPOS',
                'severity' => 'normal',
                'subject_type' => 'SupportTicket',
                'subject_id' => (int) $tkt->id,
                'old_values' => null,
                'new_values' => !empty($tkt->error_message) ? ['follow_up_note' => $tkt->error_message] : null,
                'impersonated_by' => null,
                'is_support_session' => false,
                'ip_address' => '-',
                'created_at' => $tkt->created_at,
            ];
        }

        // Onboarding Toko
        $platform[] = [
            'id' => 'onboard-' . $tenant->id,
            'domain' => 'platform',
            'module' => 'platform',
            'action' => 'TENANT_ONBOARDED',
            'description' => "Organisasi toko \"{$tenant->name}\" ({$tenant->business_code}) resmi terdaftar di ekosistem SalamPOS.",
            'actor_id' => null,
            'actor_name' => 'Sistem Onboarding SalamPOS',
            'actor_role' => 'platform',
            'branch_id' => null,
            'branch_name' => 'Platform SalamPOS',
            'severity' => 'normal',
            'subject_type' => 'Tenant',
            'subject_id' => (int) $tenant->id,
            'old_values' => null,
            'new_values' => ['business_code' => $tenant->business_code],
            'impersonated_by' => null,
            'is_support_session' => false,
            'ip_address' => '-',
            'created_at' => $tenant->created_at,
        ];

        // Sort descending by created_at
        usort($internal, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
        usort($platform, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        $todayStr = now()->toDateString();
        $summary = [
            'internal_today_count' => collect($internal)->filter(fn ($i) => str_starts_with((string) $i['created_at'], $todayStr))->count(),
            'sensitive_count' => collect($internal)->filter(fn ($i) => in_array($i['severity'], ['important', 'critical'], true))->count(),
            'platform_events_count' => count($platform),
            'support_sessions_count' => collect($platform)->filter(fn ($i) => !empty($i['is_support_session']))->count(),
        ];

        // Apply filters
        $search = strtolower(trim((string) $request->query('search', '')));
        $branchFilter = $request->query('branch_id') ? (int) $request->query('branch_id') : null;
        $actorFilter = $request->query('actor_id') ? (int) $request->query('actor_id') : null;
        $moduleFilter = strtolower(trim((string) $request->query('module', 'all')));
        $severityFilter = strtolower(trim((string) $request->query('severity', 'all')));
        $dateFrom = $request->query('date_from') ? Carbon::parse((string) $request->query('date_from'))->startOfDay()->toDateTimeString() : null;
        $dateTo = $request->query('date_to') ? Carbon::parse((string) $request->query('date_to'))->endOfDay()->toDateTimeString() : null;

        $filterCommon = function (array $item, bool $isInternal) use ($search, $branchFilter, $actorFilter, $moduleFilter, $severityFilter, $dateFrom, $dateTo): bool {
            if ($search !== '') {
                $haystack = strtolower(($item['action'] ?? '') . ' ' . ($item['description'] ?? '') . ' ' . ($item['actor_name'] ?? ''));
                if (!str_contains($haystack, $search)) {
                    return false;
                }
            }
            if ($severityFilter === 'sensitive' && !in_array($item['severity'], ['important', 'critical'], true)) {
                return false;
            }
            if ($dateFrom && (string) $item['created_at'] < $dateFrom) {
                return false;
            }
            if ($dateTo && (string) $item['created_at'] > $dateTo) {
                return false;
            }
            if ($isInternal) {
                if ($branchFilter && (int) ($item['branch_id'] ?? 0) !== $branchFilter) {
                    return false;
                }
                if ($actorFilter && (int) ($item['actor_id'] ?? 0) !== $actorFilter) {
                    return false;
                }
                if ($moduleFilter !== '' && $moduleFilter !== 'all' && strtolower((string) $item['module']) !== $moduleFilter) {
                    return false;
                }
            }
            return true;
        };

        $filteredInternal = array_slice(array_values(array_filter($internal, fn ($i) => $filterCommon($i, true))), 0, 150);
        $filteredPlatform = array_slice(array_values(array_filter($platform, fn ($i) => $filterCommon($i, false))), 0, 150);

        return ApiResponse::success([
            'summary' => $summary,
            'branches' => $branches,
            'actors' => $actors,
            'internal_activities' => $filteredInternal,
            'platform_activities' => $filteredPlatform,
        ], 'Riwayat audit dan aktivitas tenant berhasil diambil.');
    }

    private function inferSeverity(string $action): string
    {
        if (
            str_contains($action, 'CRITICAL')
            || str_contains($action, 'DELETE')
            || str_contains($action, 'VOID')
            || str_contains($action, 'CANCEL')
            || str_contains($action, 'TAX')
            || str_contains($action, 'PRICE')
            || str_contains($action, 'RESET')
        ) {
            return 'critical';
        }
        if (str_contains($action, 'UPDATED') || str_contains($action, 'CREATED')) {
            return 'important';
        }
        return 'normal';
    }
}
