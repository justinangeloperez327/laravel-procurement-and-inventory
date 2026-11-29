<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use App\Domain\Shared\FreezesWhenFinal;
use App\Enums\ContractStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Contract extends Model
{
    use Auditable, FreezesWhenFinal, HasFactory;

    protected $table = 'contracts';

    protected $fillable = [
        'agency_id',
        'contract_award_id',
        'supplier_id',
        'reference_no',
        'title',
        'contract_amount',
        'signed_on',
        'effective_on',
        'end_on',
        'notice_to_proceed_at',
        'status',
        'drafted_by',
        'signed_by',
    ];

    protected function casts(): array
    {
        return [
            'contract_amount' => 'decimal:2',
            'signed_on' => 'date',
            'effective_on' => 'date',
            'end_on' => 'date',
            'notice_to_proceed_at' => 'datetime',
            'status' => ContractStatus::class,
        ];
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class, 'agency_id');
    }

    public function contractAward(): BelongsTo
    {
        return $this->belongsTo(ContractAward::class, 'contract_award_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ContractItem::class, 'contract_id');
    }

    public function amendments(): HasMany
    {
        return $this->hasMany(ContractAmendment::class, 'contract_id');
    }

    public function securities(): HasMany
    {
        return $this->hasMany(ContractSecurity::class, 'contract_id');
    }

    public function draftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drafted_by');
    }

    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    /** Terms are set while drafting; afterwards they change only through approved amendments. */
    public static function editableStatuses(): array
    {
        return [ContractStatus::Draft];
    }

    protected static function workflowColumns(): array
    {
        return ['status', 'signed_on', 'signed_by', 'effective_on', 'notice_to_proceed_at', 'contract_amount', 'end_on', 'updated_at'];
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'contract_id');
    }

    public function obligations(): HasMany
    {
        return $this->hasMany(BudgetObligation::class, 'contract_id');
    }
}
