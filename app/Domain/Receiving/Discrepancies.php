<?php

namespace App\Domain\Receiving;

use App\Domain\Shared\WorkflowViolation;
use App\Models\AuditLog;
use App\Models\Delivery;
use App\Models\DeliveryDiscrepancy;
use App\Models\User;

/** Delivery discrepancies: raised automatically or by receiving/inspection staff, resolved with a record. */
class Discrepancies
{
    public const TYPES = [
        'shortage' => 'Shortage', 'damage' => 'Damaged goods', 'wrong_item' => 'Wrong item', 'overdelivery' => 'Over-delivery',
        'late' => 'Late delivery', 'rejected' => 'Rejected at inspection', 'other' => 'Other',
    ];

    public function raise(User $actor, Delivery $delivery, string $type, string $description, ?string $quantity = null): DeliveryDiscrepancy
    {
        $this->authorize($actor, $delivery);
        if (! array_key_exists($type, self::TYPES) || blank($description)) {
            throw new WorkflowViolation('Choose the discrepancy type and describe it.');
        }

        return DeliveryDiscrepancy::create([
            'delivery_id' => $delivery->id, 'discrepancy_type' => $type, 'quantity' => $quantity,
            'description' => $description, 'status' => 'open', 'raised_by' => $actor->id,
        ]);
    }

    public function resolve(User $actor, DeliveryDiscrepancy $discrepancy, string $resolution): DeliveryDiscrepancy
    {
        $this->authorize($actor, $discrepancy->delivery, 'contract.manage');
        if ($discrepancy->status !== 'open' || blank($resolution)) {
            throw new WorkflowViolation('Only an open discrepancy can be resolved, with a resolution.');
        }
        $discrepancy->forceFill(['status' => 'resolved', 'resolution' => $resolution, 'resolved_at' => now(), 'resolved_by' => $actor->id])->save();
        AuditLog::record('delivery.discrepancy_resolved', $discrepancy, null, null, ['resolution' => $resolution]);

        return $discrepancy;
    }

    private function authorize(User $actor, Delivery $delivery, ?string $alsoAllowed = null): void
    {
        $permitted = $actor->hasPermission('delivery.receive') || $actor->hasPermission('inspection.accept')
            || ($alsoAllowed && $actor->hasPermission($alsoAllowed));
        if (! $permitted || $actor->agency_id !== $delivery->agency_id) {
            throw new WorkflowViolation('You cannot manage discrepancies for this delivery.');
        }
    }
}
