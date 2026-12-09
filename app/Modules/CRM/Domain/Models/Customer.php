<?php

namespace App\Modules\CRM\Domain\Models;

use App\Core\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Customer extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $table = 'customers';

    protected $fillable = [
        'tenant_id',
        'customer_code',
        'customer_type',
        'name',
        'display_name',
        'business_name',
        'phone',
        'phone_last4',
        'email',
        'tax_number',
        'identity_number',
        'gender',
        'birth_date',
        'contact_person',
        'notes',
        'id_card_photo_path',
        'selfie_photo_path',
        'store_photo_path',
        'is_general_guest',
        'is_active',
        'verification_status',
        'verified_by',
        'verified_at',
        'rejection_reason',
        'merged_to_id',
        'merged_at',
        'merged_by',
        'store_credit_balance',
    ];

    protected $casts = [
        'is_general_guest' => 'boolean',
        'is_active' => 'boolean',
        'birth_date' => 'date',
        'verified_at' => 'datetime',
        'merged_at' => 'datetime',
        'store_credit_balance' => 'decimal:4',
    ];

    protected static function booted()
    {
        static::saving(function ($customer) {
            if ($customer->phone) {
                $clean = preg_replace('/\D/', '', $customer->phone);
                $customer->phone_last4 = strlen($clean) >= 4 ? substr($clean, -4) : str_pad($clean, 4, '0', STR_PAD_LEFT);
            }
        });
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(
            CustomerGroup::class,
            'customer_group_assignments',
            'customer_id',
            'customer_group_id'
        );
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class, 'customer_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class, 'customer_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(CustomerRecipient::class, 'customer_id');
    }

    public function creditProfile(): HasOne
    {
        return $this->hasOne(CustomerCreditProfile::class, 'customer_id');
    }

    public function loyaltyAccount(): HasOne
    {
        return $this->hasOne(LoyaltyAccount::class, 'customer_id');
    }
}
