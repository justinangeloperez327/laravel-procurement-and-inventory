# Phase 9 — Delivery, receiving and inspection

Status: **done**. Covers docs/07 step 7, docs/10 (delivery → receipt → inspection → acceptance) and docs/14 segregation of duties, plus two docs/16 cases: "Partial failed inspection → only accepted quantity may post" and over-delivery.

## Receiving (`Deliveries`)
- `delivery.receive` (Receiving Officer) records a delivery against an **acknowledged** purchase order: the supplier's delivery receipt number (unique per supplier), the receiving warehouse, the delivery time and the quantities per PO line.
- **Item tracking:**
  - lot-tracked items need a lot number;
  - expiry-tracked items need an unexpired expiry date;
  - serialized items need one serial number per (whole) unit, never received before for that item.
- **Over-delivery:** quantities beyond what the PO still allows are recorded and raised as an *over-delivery* discrepancy.
- **Late delivery:** after the PO due date raises a *late delivery* discrepancy for liquidated-damages review.
- The delivery moves to *inspection pending*. Delivered lines are a receipt record and are never edited.

## Inspection (`Inspections::inspect`)
- `inspection.accept` (Inspection Officer), **independent of receiving**:
  - the inspector cannot be the receiver of the delivery;
  - receiving and inspection roles are incompatible, so they can't be granted or delegated to the same person (phase 1);
  - the inspector must not have declared a conflict with the supplier.
- Every delivered unit is accepted or rejected, and the two must add up exactly. Rejections need a reason and raise a *rejected at inspection* discrepancy.
- **Acceptance never exceeds what the PO still allows**, so over-deliveries must be rejected.
- Result:
  - *accepted*
  - *partially accepted*
  - *rejected*, which moves the delivery to *discrepancy follow-up*
- Completed inspections and their lines are immutable.

## Acceptance and IAR (`Inspections::accept`)
- `stock.accept` (new permission for the Supply and Property Officers), by a person **other than the inspector**, accepts the inspected goods into custody and issues the **Inspection and Acceptance Report** (`IAR-YYYY-NNNN`, one per inspection, immutable).
- The purchase order moves to *partially delivered* or *delivered*, based on accepted quantities.
- `DeliveryQuantities::postable()` returns the only inspection lines that phase 10 may post to stock: lines with an accepted quantity, covered by an IAR, and not yet posted. The phase 0 ledger already allows only one posting per inspection line.

## Discrepancies
Over-delivery, late delivery and rejection are raised automatically. Receiving or inspection staff can record shortage, damage, wrong item or other. Discrepancies are resolved with a recorded resolution (also by contract staff, for example liquidated damages to deduct). Replacement goods arrive as a new delivery.

## Screens
**Receiving → Deliveries:**
- *Receive delivery*: choose a purchase order, warehouse and DR number; enter quantities per line with remaining amounts shown, plus lot, expiry and serial fields where the item needs them.
- Delivery page: inspection and IAR panels; *Record inspection* (accepted, rejected and reason per line) and *Accept into custody (IAR)*, each shown only to the right, independent person.
- Tabs for delivered lines (with accepted and rejected quantities) and discrepancies (record and resolve).

## Schema changes
These were edited in place: `delivery_discrepancies.raised_by` and `resolved_by`.

## Tests
- `tests/Feature/Receiving/ReceivingInspectionTest.php` (12 tests).
- `tests/Feature/Filament/ReceivingUiTest.php`.

## Open items
- The official IAR form layout (COA) will be generated in phase 13.
- Inspection by a committee (several inspectors signing) and technical inspection of infrastructure and services are not modelled yet. Confirm the agency's practice.
- Liquidated damages are recorded as discrepancy resolutions. They are deducted from payment in phase 12.
