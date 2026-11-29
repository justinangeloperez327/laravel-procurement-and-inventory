<?php

namespace App\Models;

use App\Domain\Audit\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ContractSecurity extends Model
{
    use Auditable, HasFactory;

    /** Terms of a security are fixed once recorded; only its status (accepted, released, forfeited) changes. */
    protected static function booted(): void
    {
        static::updating(function (self $security) {
            if (array_diff(array_keys($security->getDirty()), ['status', 'accepted_by', 'accepted_at', 'updated_at']) !== []) {
                throw new LogicException('Security terms cannot be edited; record a replacement security.');
            }
        });
        static::deleting(fn () => throw new LogicException('Securities cannot be deleted.'));
    }

    protected $table = 'contract_securities';

    protected $fillable = [
        'contract_id',
        'security_type',
        'form',
        'issuer',
        'reference_no',
        'amount',
        'valid_from',
        'valid_until',
        'status',
        'document_id',
        'recorded_by',
        'accepted_by',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
            'amount' => 'decimal:2',
            'valid_from' => 'date',
            'valid_until' => 'date',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class, 'contract_id');
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function acceptedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }
}
