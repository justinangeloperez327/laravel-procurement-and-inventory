# Phase 8 — Award, contracts and purchase orders

Status: **done**. Covers L-09 (award and contracts) and L-13 (price and security controls), plus three docs/16 cases: pending award-blocking protest, missing required security, and unauthorized amendment. Supplier performance ratings (deferred from phase 5) are included.

## Award (`Awards`)
| Step | Who | Rules |
| --- | --- | --- |
| Prepare | `contract.manage` | Only for a *recommended* project. Taken from the passed post-qualification and the *recommend award* resolution. The amount may not exceed the ABC. One active award per project. |
| Approve | HoPE (`award.approve`) | Refused while a **protest** or **request for reconsideration** is pending, if the supplier is no longer eligible, by the preparer, or by a HoPE who has not declared or has a conflict (with the project or the supplier). The project becomes *awarded*. |
| Disapprove | HoPE | Requires grounds. The award is cancelled and the project *fails*, so it can be procured again. |
| Notice of award | `contract.manage` | Numbered `NOA-YYYY-NNNN`, issued once. The supplier's acceptance is then recorded. |

## Contract (`Contracts`)
1. **Draft** from an accepted award, numbered `CON-YYYY-NNNN`, with the awarded amount.
   - Lines are pre-filled with quoted unit prices (RFQ) or ABC unit costs scaled to the bid (bidding).
   - Unit prices can be adjusted while drafting; line totals are computed by PostgreSQL.
2. **Securities:** performance and warranty, with the form, issuer, validity and an optional scan (confidential document).
   - Accepted by **a different officer** from the one who recorded it.
   - Terms are immutable; replace a security rather than editing it.
3. **Sign** (HoPE): the lines must equal the contract amount to the centavo. An accepted **performance security** is required that:
   - remains valid until the contract end date, and
   - meets the minimum percentage for its form in the approved `PERFORMANCE-SECURITY` rule (e.g. `min_percent_cash`, `min_percent_surety_bond`).

   Without an approved rule, signing is refused; no percentage is hardcoded. The project becomes *contracted*, and the contract terms are frozen.
4. **Obligate funds** (`budget.obligate`, new permission for the Budget Officer), with an ORS/BURS reference and an idempotency key (`ContractObligations`):
   - The contract amount is split across the purchase requests in proportion to their share of the ABC, with exact SQL arithmetic; the last request takes the rounding remainder.
   - Each request's active reservation is marked *converted* and replaced by an obligation on the same allotment.
   - Request lines not yet in any active procurement get a **new reservation**, so they stay funded.
   - Savings (contract below the estimate) return to the allotment's available balance.
5. **Notice to proceed** (HoPE): only after the funds are obligated. The contract becomes *ongoing* and the project *implementation*.
6. **Supplier performance** rating from 1 to 5.

## Purchase orders (`PurchaseOrders`)
- Issued under an ongoing contract, at contract prices, numbered `PO-YYYY-NNNN`.
- Quantities can be spread over several POs but never beyond the contracted quantity per line. The total is computed by PostgreSQL.
- Supplier acknowledgement and cancellation (with a reason) are state-machine transitions.

## Amendments (`ContractAmendments`)
- Proposed by contract staff; **approved or rejected only by the HoPE**, who may not be the proposer.
- **Time extensions** apply on approval.
- **Additive variation orders** must stay within the cumulative ceiling of the approved `CONTRACT-VARIATION` rule (`max_cumulative_percent`). They apply only after the budget officer obligates the additional amount on an allotment with available funds.
- Applied amendment terms are immutable.
- Deductive variations are **not supported yet**: they need a de-obligation procedure agreed with accounting.

## State machines
- `ContractStatus`: draft → signed → ongoing → completed, with terminated and cancelled paths.
- `PurchaseOrderStatus`: draft → issued → acknowledged → partially delivered / delivered → closed, with a cancelled path.

## Screens
- **Procurement project page:** Prepare award, Approve / Disapprove (HoPE), Issue notice of award, Record acceptance, Draft contract; an Award panel.
- **Procurement → Contracts:** terms with obligated and ordered totals; Sign, Obligate funds, Issue notice to proceed and Rate supplier actions; tabs for lines (editable while drafting), securities, purchase orders, amendments and obligations.
- **Procurement → Purchase Orders:** a list linking to each contract.

## Schema changes
These were edited in place:
- columns recording who acted: on awards, contracts, securities, amendments and POs
- `contract_awards.noa_accepted_at` and `decision_remarks`
- amendment `status` and `applied_at`
- `budget_obligations.contract_amendment_id`
- `contract_items.total` and `purchase_order_items.total`: now stored generated columns

## Tests
- `tests/Feature/Contracts/*` (13 tests), including exact apportionment over two purchase requests with re-reservation of an unprocured line.
- `tests/Feature/Filament/ContractUiTest.php`.

## Open items
- **Agency and legal input:** the `PERFORMANCE-SECURITY` percentages per form, and the `CONTRACT-VARIATION` ceiling. The test values (5% cash, 30% surety bond, 10%) are fixtures only.
- Deductive variations and contract termination need procedures agreed with accounting and legal.
- Warranty security release, and completion against deliveries, come with phases 9 and 12.
- Contract and PO numbers use the calendar year of issue; purchase requests and plans use the fiscal year.
