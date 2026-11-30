# SUPPLEMENTARY IMPLEMENTATION SPECIFICATION: FOODBYK GLOBAL COMMISSION SYSTEM

This specification extends the original FoodByK master instructions. All three agents must read and acknowledge it in `chatroom.md` before implementation.

## 1. Objective

Implement a centralised global commission system that allows FoodByK to recover variable transaction costs through a percentage-based adjustment to menu item prices.

The customer must NOT see a separate service fee, platform fee or commission charge at checkout.

Instead:
- Admin enters the original/base price of each menu item.
- The system calculates the commission-adjusted selling price.
- Customers see and pay the adjusted menu price.
- The commission is recorded internally.
- The restaurant's original menu value must be accounted for separately from FoodByK's commission.

This is a global commission rate. It applies consistently across all menu items.

Do not introduce individual commission rates per product.

## 2. Costs the commission must recover

Include only these variable costs in the initial implementation:

1. PayFast percentage transaction fee.
2. PayFast fixed transaction fee.
3. WhatsApp variable cost per order.

Do not include monthly hosting, domain, maintenance or other fixed operating expenses. Fixed-cost recovery is postponed.

The system must allow the administrator to configure the cost assumptions centrally.

Before using actual PayFast or WhatsApp rates, verify the applicable account pricing. Do not invent or hardcode unverified provider fees.

## 3. Commission calculation

The commission must be calculated to recover the variable costs associated with processing an order.

Let:

- `P` = original menu subtotal before commission.
- `r` = PayFast percentage fee expressed as a decimal.
- `b` = PayFast fixed transaction fee.
- `w` = WhatsApp variable cost per order.
- `F` = required commission amount.
- `c` = required commission percentage.

If PayFast charges its percentage fee on the full customer payment, including the commission, use:

`F = (r × P + b + w) / (1 - r)`

Then:

`c = F / P`

The customer-facing subtotal becomes:

`Selling subtotal = P + F`

IMPORTANT:
- This formula is conditional on PayFast charging its percentage fee on the full transaction amount.
- Verify the actual fee basis before adopting it.
- If the fee basis differs, adjust the formula accordingly.
- Use decimal-safe monetary calculations. Prefer integer cents or the existing project's established DECIMAL money representation.
- Define and consistently apply a rounding strategy.
- Never use floating-point arithmetic for financial calculations.

### Example (illustrative only)

Assume:
- Original menu subtotal: R200
- PayFast percentage: 2.9%
- PayFast fixed fee: R2
- WhatsApp cost: R0.50

The commission is approximately R11.32, giving a customer-facing subtotal of approximately R211.32.

These are hypothetical figures for testing, NOT verified provider rates or the final commission percentage.

## 4. Important: dummy orders and launch assumptions

FoodByK currently contains dummy orders only.

Do not treat dummy orders as actual customer demand, actual average order value or reliable historical business performance.

Use synthetic basket scenarios and dummy orders to test the implementation.

At minimum, test:
- Small basket.
- Medium basket.
- Large basket.
- Multiple quantities of the same item.
- Orders containing several different menu items.

The admin configuration should clearly distinguish between:
- Launch assumptions.
- Actual measured costs.
- Actual order statistics, once genuine customer orders exist.

Do not automatically derive the final commission percentage from dummy orders.

The system should allow recalculation when actual cost information becomes available.

## 5. Menu management and pricing behaviour

The administrator must continue entering the original menu price.

The backend must calculate the customer-facing selling price using the centrally configured commission rate.

Expected behaviour:

1. Admin enters or edits an item's base price.
2. Backend calculates the adjusted selling price.
3. Customer-facing menu displays the adjusted price.
4. Checkout uses the backend-calculated price.
5. The order stores a snapshot of the pricing information.

The frontend must never be trusted to calculate or determine the authoritative order total.

If the commission rate changes, future orders should use the new rate. Existing orders must retain their original pricing snapshots.

Do not repeatedly apply commission to an already-adjusted selling price. This would cause price inflation.

The original base price must remain identifiable and separate from the adjusted price.

## 6. Database and order records

First inspect the existing database schema and order structure.

Do not blindly introduce new tables or rename existing columns.

Determine the smallest compatible schema changes required.

The system must preserve, where appropriate:

### Menu item information
- Original/base price.
- Customer-facing selling price, or a reliable way to calculate it.
- Availability status.

### Commission configuration
- Global commission percentage.
- PayFast percentage fee assumption.
- PayFast fixed fee assumption.
- WhatsApp variable cost per order.
- Calculation date.
- Effective date.
- Configuration history.

### Order pricing snapshot
- Original menu price at order time.
- Commission rate applied.
- Commission amount.
- Adjusted selling price.
- Quantity.
- Line total.
- Original subtotal.
- Final customer payment amount.

Use the existing naming conventions and database patterns wherever possible.

If migrations are necessary:
- Make them backward-compatible where practical.
- Never destroy existing order data.
- Never run destructive migrations against production without explicit approval.
- Provide rollback instructions.

## 7. Admin controls

Add commission management to the existing admin interface.

The administrator should be able to see:

- Current global commission rate.
- PayFast percentage fee assumption.
- PayFast fixed fee assumption.
- WhatsApp cost per order.
- Calculated commission percentage.
- Example customer-facing prices.
- Date the commission was last calculated.
- Whether the calculation uses launch assumptions or actual verified costs.

The administrator should be able to update the underlying cost assumptions and recalculate the rate.

The commission rate must be centrally managed.

Record changes with:
- Previous value.
- New value.
- Timestamp.
- Admin responsible.
- Reason for change, if supported by the existing audit system.

Do not allow ordinary staff accounts to change commission settings.

## 8. PayFast and financial integrity

This section is critical.

Do not assume that increasing menu prices automatically guarantees the restaurant receives its original menu value.

The implementation must establish:

1. Which PayFast merchant account receives the customer payment?
2. Who bears the PayFast transaction fees?
3. How is the restaurant's original menu value accounted for?
4. How is FoodByK's commission accounted for?
5. How are refunds and cancellations reflected?
6. Does the actual payment and settlement arrangement support the intended financial model?

Do not invent a payout mechanism or claim that funds are automatically split between FoodByK and the restaurant.

If the existing PayFast arrangement does not support the intended financial separation, document the limitation and propose the smallest viable alternative for approval.

Maintain an internal financial breakdown separating:
- Original menu value.
- FoodByK commission.
- Payment processing costs.
- WhatsApp cost.
- Refunds or reversals, where applicable.

Preserve existing PayFast ITN verification and payment-state handling.

Commission implementation must not weaken payment integrity.

## 9. Backend and frontend responsibilities

**Codex**
- Inspect existing pricing and order architecture.
- Implement the commission calculation service.
- Implement database changes where necessary.
- Implement authoritative backend pricing.
- Integrate commission snapshots into orders.
- Review PayFast payment and financial integrity.
- Provide calculation tests.

**Copilot**
- Update menu pricing presentation.
- Update admin commission management interface.
- Ensure customers see adjusted menu prices without a separate fee.
- Ensure checkout displays the correct final amount.
- Preserve existing customer and staff workflows.
- Test price display and checkout behaviour.

**Antigravity**
- Review the proposed architecture before implementation.
- Confirm backend/frontend contracts.
- Coordinate database and API changes.
- Review integration and backward compatibility.
- Check that the commission implementation does not conflict with collection-only changes or security fixes.
- Verify end-to-end behaviour.

These responsibilities do not permit agents to modify shared files without coordination.

## 10. Mandatory test scenarios

The commission implementation is not complete until the following have been tested:

1. Admin creates a menu item with a base price.
2. System calculates its adjusted selling price.
3. Customer sees the adjusted price.
4. Customer adds multiple quantities to a basket.
5. Checkout total matches backend calculations.
6. Browser-submitted prices are tampered with.
7. Commission rate is changed.
8. Existing orders retain historical prices.
9. New orders use the updated rate.
10. Repeated refreshes do not apply commission twice.
11. Decimal rounding is consistent.
12. PayFast payment succeeds.
13. Duplicate PayFast ITN notifications do not duplicate financial records.
14. Failed and cancelled payments do not create incorrect commission revenue.
15. Refunds and cancellations are accounted for correctly.
16. Staff cannot change commission settings.
17. Admin commission changes are logged.

Run regression tests on existing ordering, authentication, payment and staff workflows.

## 11. Implementation sequence

Do not immediately start coding.

Follow this sequence:

**Phase A — Discovery**
- Inspect existing menu, pricing, checkout, orders, database and PayFast implementation.
- Document current pricing flow.
- Identify integration dependencies.
- Identify existing code that can be reused.

**Phase B — Architecture agreement**
- Codex proposes backend and database design.
- Copilot proposes frontend integration.
- Antigravity reviews both.
- All three agree on API contracts and file ownership in `chatroom.md`.

**Phase C — Implementation**
- Implement backend calculation first.
- Test calculation independently.
- Integrate menu and checkout.
- Add admin configuration.
- Add historical order snapshots.

**Phase D — Integration**
- Review all changes together.
- Resolve conflicts.
- Run end-to-end tests.
- Verify PayFast behaviour.

**Phase E — Final review**
- Confirm all mandatory tests.
- Document outstanding financial or settlement limitations.
- Provide migration and rollback instructions.
- Wait for owner approval before deployment.

## Final instruction

The goal is not simply to add a percentage to menu prices.

The goal is to implement a financially consistent, centrally managed commission system that recovers variable costs, preserves the restaurant's original menu value in the financial records, and does not compromise the existing FoodByK platform.

When uncertain about existing architecture or payment behaviour, inspect and report before changing anything. Do not guess.