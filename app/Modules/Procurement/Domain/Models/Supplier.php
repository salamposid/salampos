<?php

namespace App\Modules\Procurement\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'suppliers';

    protected $fillable = [
        'tenant_id',
        'code',
        'name',
        'company_name',
        'email',
        'phone',
        'tax_id',
        'address',
        'city',
        'postal_code',
        'payment_terms_days',
        'credit_limit',
        'is_taxable',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'payment_terms_days' => 'integer',
        'credit_limit' => 'decimal:4',
        'is_taxable' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'supplier_id');
    }
}
