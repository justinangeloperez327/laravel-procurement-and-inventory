<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ContractAmendment extends Model
{
    use Auditable, HasFactory;

    /** Approved amendments are final; the terms of a proposal cannot be changed once approved. */
    protected static function booted(): void
    {
        static::updating(function (self $amendment) {
            $terms = array_intersect(array_keys($amendment->getDirty()), ['contract_id', 'amendment_no', 'amendment_type', 'description', 'amount_change', 'days_extension', 'legal_basis']);
            if ($terms !== [] || ($amendment->getOriginal('status') === 'applied')) {
                throw new LogicException('Amendment terms cannot be changed.');
            }
        });
        static::deleting(fn () => throw new LogicException('Amendments cannot be deleted.'));
    }

    protected $table = 'contract_amendments';

    protected $fillable = [
        'contract_id',
        'amendment_no',
        'amendment_type',
        'description',
        'amount_change',
        'days_extension',
        'approved_by',
        'approved_at',
        'legal_basis',
        'status',
        'proposed_by',
        'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'applied_at' => 'datetime',
            'amendment_no' => 'integer',
            'amount_change' => 'decimal:2',
            'days_extension' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function proposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }
}
