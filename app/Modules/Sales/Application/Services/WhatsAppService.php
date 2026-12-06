<?php

namespace App\Modules\Sales\Application\Services;

use App\Core\Support\PhoneNumber;
use App\Modules\Finance\Domain\Models\Receivable;
use App\Modules\Sales\Domain\Models\Sale;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class WhatsAppService
{
    /**
     * Format Teks Struk Belanja WhatsApp Resmi SalamPOS
     */
    public function formatReceiptText(Sale $sale): string
    {
        $saleDate = Carbon::parse($sale->sale_date)->format('d/m/Y, H.i.s');
        $customerName = $sale->customer?->name ?? 'Pelanggan Umum';
        $cashierName = $sale->user?->name ?? 'Kasir Utama';

        $snapshot = is_array($sale->receipt_snapshot) ? $sale->receipt_snapshot : null;

        if ($snapshot !== null) {
            $storeTitle = strtoupper((string) ($snapshot['store_name'] ?? 'SalamPOS Store'));
            $branchTitle = (string) ($snapshot['branch_name'] ?? 'Cabang Utama');
            $slogan = (string) ($snapshot['slogan'] ?? '');
            $storeAddress = (string) ($snapshot['store_address'] ?? '');
            $storePhone = (string) ($snapshot['store_phone'] ?? '');
            $receiptFooter = (string) ($snapshot['receipt_footer'] ?? 'Terima kasih telah berbelanja!');

            $taxRow = DB::table('tenant_settings')
                ->where('tenant_id', $sale->tenant_id)
                ->where('setting_key', 'store_tax_settings')
                ->first();
            $taxMeta = $taxRow && !empty($taxRow->setting_value)
                ? json_decode((string) $taxRow->setting_value, true)
                : [];
        } else {
            $tenant = DB::table('tenants')->where('id', $sale->tenant_id)->first(['name', 'address', 'phone']);
            $branch = DB::table('branches')->where('id', $sale->branch_id)->first(['name', 'address', 'phone']);
            $opRow = DB::table('tenant_settings')
                ->where('tenant_id', $sale->tenant_id)
                ->where('setting_key', 'store_operational_settings')
                ->first();
            $opMeta = $opRow && !empty($opRow->setting_value)
                ? json_decode((string) $opRow->setting_value, true)
                : [];

            $taxRow = DB::table('tenant_settings')
                ->where('tenant_id', $sale->tenant_id)
                ->where('setting_key', 'store_tax_settings')
                ->first();
            $taxMeta = $taxRow && !empty($taxRow->setting_value)
                ? json_decode((string) $taxRow->setting_value, true)
                : [];

            $storeTitle = strtoupper((string) ($tenant->name ?? 'SalamPOS Store'));
            $branchTitle = (string) ($branch->name ?? 'Cabang Utama');
            $slogan = (string) ($opMeta['slogan'] ?? '');
            $storeAddress = (string) ($branch->address ?? $tenant->address ?? '');
            $storePhone = (string) ($branch->phone ?? $tenant->phone ?? '');
            $hasReceiptCustomization = app(\App\Modules\SaaS\Application\Services\TenantEntitlementService::class)
                ->hasFeature((int) $sale->tenant_id, 'pos.receipt_customization');
            $receiptFooter = $hasReceiptCustomization
                ? (string) ($opMeta['receipt_footer'] ?? 'Terima kasih telah berbelanja!')
                : 'Terima kasih telah berbelanja!';
        }
        $taxLabel = (string) ($taxMeta['tax_name'] ?? 'PPN');
        $roundingLabel = (string) ($taxMeta['rounding_label'] ?? 'Pembulatan');

        $methods = $sale->relationLoaded('paymentAllocations')
            ? $sale->paymentAllocations
                ->map(fn ($alloc) => $alloc->payment?->paymentMethod?->name)
                ->filter()
                ->unique()
                ->values()
                ->all()
            : [];
        if ($sale->payment_status !== 'paid' && empty($methods)) {
            $methods[] = 'TEMPO';
        }
        $paymentMethodLabel = count($methods) > 0 ? strtoupper(implode(' + ', $methods)) : 'CASH';

        $recipientName = trim((string) ($sale->recipient_name ?? ''));
        $recipientPhone = trim((string) ($sale->recipient?->phone ?? ''));
        $recipientNotes = trim((string) ($sale->recipient?->notes ?? ''));
        $recipientDisplay = $recipientName;
        if ($recipientDisplay !== '') {
            if ($recipientPhone !== '') {
                $recipientDisplay .= " ({$recipientPhone})";
            }
            if ($recipientNotes !== '') {
                $recipientDisplay .= " - {$recipientNotes}";
            }
        }

        // Bersihkan prefix sistem pada notes agar catatan pelanggan tampil rapi
        $cleanOrderNote = '';
        if (!empty($sale->notes)) {
            $parts = array_map('trim', explode('|', (string) $sale->notes));
            $filtered = [];
            foreach ($parts as $part) {
                if ($part === '' || str_starts_with($part, 'Transaksi POS -') || str_starts_with($part, 'Dine-In ') || str_starts_with($part, 'Penerima:')) {
                    continue;
                }
                if (str_starts_with($part, 'Catatan:')) {
                    $part = trim(substr($part, strlen('Catatan:')));
                }
                if ($part !== '') {
                    $filtered[] = $part;
                }
            }
            $cleanOrderNote = implode(' | ', $filtered);
        }

        $lines = [];
        $lines[] = "*{$storeTitle}*";
        $lines[] = $branchTitle;
        if ($slogan !== '') {
            $lines[] = "_{$slogan}_";
        }
        if ($storeAddress !== '') {
            $lines[] = $storeAddress;
        }
        if ($storePhone !== '') {
            $lines[] = "Telp/WA: {$storePhone}";
        }
        $lines[] = '--------------------------------';
        $lines[] = "No. Faktur : *{$sale->invoice_number}*";
        $lines[] = "Waktu      : {$saleDate}";
        $lines[] = "Kasir      : {$cashierName}";
        $lines[] = "Metode     : *{$paymentMethodLabel}*";
        if ($customerName !== '' && $customerName !== 'Pelanggan Umum') {
            $lines[] = "Pelanggan  : *{$customerName}*";
        }
        if ($recipientDisplay !== '') {
            $lines[] = "Penerima   : *{$recipientDisplay}*";
        }
        if ($cleanOrderNote !== '') {
            $lines[] = "Catatan    : {$cleanOrderNote}";
        }
        if ($sale->order_type === 'takeaway') {
            $lines[] = 'Tipe       : *Takeaway (Bawa Pulang)*';
        } elseif ($sale->order_type === 'dine_in') {
            $lines[] = 'Tipe/Meja  : *Dine-In*';
        }
        $lines[] = '--------------------------------';

        foreach ($sale->items as $item) {
            $productName = $item->variant?->product?->name ?? $item->variant?->variant_name ?? "Produk #{$item->product_variant_id}";
            $qty = (float) $item->quantity;
            $unitPrice = number_format((float) $item->unit_price, 0, ',', '.');
            $subtotal = number_format((float) $item->subtotal, 0, ',', '.');

            $lines[] = "*{$productName}*";
            $lines[] = "{$qty} Pcs x Rp {$unitPrice} = Rp {$subtotal}";
        }

        $lines[] = '--------------------------------';
        $lines[] = 'Subtotal   : Rp ' . number_format((float) $sale->subtotal, 0, ',', '.');
        if ((float) $sale->discount_amount > 0) {
            $lines[] = 'Diskon     : -Rp ' . number_format((float) $sale->discount_amount, 0, ',', '.');
        }
        $lines[] = "{$taxLabel} : Rp " . number_format((float) $sale->tax_amount, 0, ',', '.');
        if ((float) ($sale->rounding_amount ?? 0) != 0) {
            $rVal = (float) $sale->rounding_amount;
            $rSign = $rVal < 0 ? '-' : '';
            $lines[] = "{$roundingLabel} : {$rSign}Rp " . number_format(abs($rVal), 0, ',', '.');
        }
        $lines[] = '*GRAND TOTAL: Rp ' . number_format((float) $sale->grand_total, 0, ',', '.') . '*';
        $lines[] = 'Bayar      : Rp ' . number_format((float) $sale->paid_amount, 0, ',', '.');
        $lines[] = 'Kembali    : Rp ' . number_format((float) $sale->change_amount, 0, ',', '.');

        $receivable = Receivable::withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->first();

        if ($receivable || in_array($sale->payment_status, ['unpaid', 'partially_paid'], true)) {
            $remainingDebt = $receivable
                ? (float) $receivable->remaining_amount
                : max(0.0, (float) $sale->grand_total - (float) $sale->paid_amount);
            $dueDateStr = $receivable && $receivable->due_date
                ? Carbon::parse($receivable->due_date)->locale('id')->isoFormat('D MMM Y')
                : 'Sesuai Syarat Tempo';
            $issueDateStr = $receivable && $receivable->issue_date
                ? Carbon::parse($receivable->issue_date)->locale('id')->isoFormat('D MMM Y')
                : Carbon::parse($sale->sale_date)->locale('id')->isoFormat('D MMM Y');
            $arNumber = $receivable?->receivable_number ?? 'Menunggu Sinkronisasi';
            $statusLabel = (float) $sale->paid_amount > 0 ? 'BAYAR SEBAGIAN (DP)' : 'BELUM LUNAS';

            $lines[] = '--------------------------------';
            $lines[] = '*SURAT PENGAKUAN HUTANG (TEMPO)*';
            $lines[] = "STATUS     : *{$statusLabel}*";
            $lines[] = "No. Surat Hutang : *{$arNumber}*";
            $lines[] = "Reseller/Debitur : {$customerName}";
            $lines[] = "Tgl Terbit       : {$issueDateStr}";
            $lines[] = "Jatuh Tempo      : *{$dueDateStr}*";
            if ((float) $sale->paid_amount > 0) {
                $lines[] = 'Uang Muka (DP)   : Rp ' . number_format((float) $sale->paid_amount, 0, ',', '.');
            }
            $lines[] = '*SISA HUTANG: Rp ' . number_format($remainingDebt, 0, ',', '.') . '*';
            $lines[] = '_Barang diterima dalam kondisi baik. Penerima mengakui hutang dagang sebesar sisa tagihan di atas dan wajib melunasi paling lambat pada tanggal jatuh tempo._';
        }

        $lines[] = '--------------------------------';
        $lines[] = $receiptFooter;
        $lines[] = '_Powered by SalamPOS_';

        return implode("\n", $lines);
    }

    /**
     * Generate Link WhatsApp Direct URL (wa.me) lintas negara
     */
    public function generateWhatsAppLink(string $phoneNumber, string $message): string
    {
        $phone = PhoneNumber::toWhatsAppDigits($phoneNumber);

        $encodedText = rawurlencode($message);
        return "https://api.whatsapp.com/send?phone={$phone}&text={$encodedText}";
    }
}
