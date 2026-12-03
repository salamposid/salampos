<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\Pivot;

class SupplierInvoiceReceipt extends Pivot
{
    use BelongsToTenant;

    protected $table = 'supplier_invoice_receipts';

    protected $fillable = [
        'tenant_id',
        'supplier_invoice_id',
        'goods_receipt_id',
    ];
}
