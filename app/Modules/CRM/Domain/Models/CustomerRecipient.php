<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerRecipient extends Model
{
    use BelongsToTenant;

    protected $table = 'customer_recipients';

    protected $fillable = [
        'tenant_id',
        'customer_id',
        'name',
        'phone',
        'notes',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
}
