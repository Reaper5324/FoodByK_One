# Dynamic Basket-Level Cost Recovery (Option B)

## Agreed pricing rule

The customer pays a single backend-calculated basket amount. The platform does
not add a separate transaction/service fee at checkout and does not apply a
fixed percentage to every menu item. Original product prices remain stored as
the restaurant's menu-price basis; each order snapshots both that basis and its
proportionally allocated recovery. Existing orders keep their saved prices.

For original menu subtotal `P`, PayFast percentage assumption `r`, fixed
successful-payment fee `b`, and staff WhatsApp cost assumption `w`, the launch
estimate is:

```text
customer total = ceil_to_cent((P + b + w) / (1 - r))
recovery       = customer total - P
```

The current owner-provided launch assumptions are `r = 3.20%`, `b = R2.00`, and
`w = R1.02`; customer email is R0.00. Thus the launch illustration is
`(P + R3.02) / 0.968`. The fixed PayFast fee is incurred only after successful
payment, while the WhatsApp assumption is per submitted order. The percentage
is applied to the full customer payment in the estimate. Verify this basis and
actual fee against merchant settlement records. The actual merchant fee
structure, payment method mix, percentage basis, and fee timing are not yet
verified against FoodByK settlement. These are configurable launch assumptions,
not verified settlement amounts.

The customer total is apportioned over original item subtotals by integer
cents. Deterministic largest-remainder reconciliation ensures item allocations
sum exactly to the basket amount; quantities are included in each item's
weight. Do not calculate fixed costs independently for each item. The
restaurant's original menu-price entitlement remains separately recorded and
is not changed by a customer-price uplift. This record does not itself make a
restaurant payout or settlement happen. The pricing basis is the original menu
subtotal `P` from the report. Promotion discounts and loyalty redemptions are
deducted from the gross recovery basket amount after it is calculated; BOGO
free units remain R0.00 and are not allocated recovery. Staff adjustments
recalculate the basket using the order's saved assumptions. Gross allocated
recovery must not be presented as collected recovery after discounts or
retained recovery after refunds.

The report's examples are illustrative cost-recovery results:

| Original basket | Illustrative customer total |
|---:|---:|
| R97.00 | R103.33 |
| R150.00 | R158.08 |
| R250.00 | R261.38 |

Because the fixed costs are recovered over larger and smaller baskets by one
formula, the effective uplift varies with the basket. The R97 reference is a
synthetic launch assumption, not demand data or an average derived from dummy
orders. Monthly hosting/domain overhead (approximately R362) is excluded from
the transaction formula. No overhead recovery policy or monthly overhead
recovery metric is currently implemented.

## Order and payment integrity

Cart and checkout totals are calculated by the backend from trusted product
prices, quantities, eligible promotions/rewards, and the pricing assumptions
applicable to the quote. Client-supplied prices and totals are not authoritative.
Order submission revalidates the quote. The saved order/payment amount remains
the one PayFast charge, ITN gross amount, and refund cap. Snapshots preserve the
calculation version, original subtotal, recovery allocation, and payable total;
configuration changes must not reprice saved or historical orders.

PayFast-reported fee/net fields may be recorded only from a valid successful
ITN. When unavailable, a payment fee is an estimate and must stay labeled as
such. The WhatsApp amount is a per-submission estimate; the application does not
yet persist successful message-delivery billing as actual spend. Do not add an
estimated message expense to actual expenses or call gross recovery profit.
No payout split is implemented. The settlement recipient, fee bearer, actual
merchant terms/method mix, refund accounting, discount treatment, and tax
handling require reconciliation against the merchant account and business
policy.

## Admin controls and reporting

The admin Settings commission panel configures the basket recovery assumptions,
reference basket, enabled/draft state, and audit reason. Configuration is
revisioned and admin-only. It shows the cost-recovery examples and labels the
provider values as launch estimates pending settlement verification.

The admin financials view separates original restaurant base-price value,
customer order value, gross allocated recovery, PayFast-reported fees,
PayFast fee estimates, and WhatsApp/email estimates. Those amounts are not
automatically a settlement statement or net platform margin. Generic sales
charts still summarize successful customer charges; use the financials view for
the separately labeled base/recovery breakdown. No monthly-overhead recovery
or per-order overhead metric is currently implemented.

## Database rollout

For a fresh database, apply `backend/foodbyk/database/migration.sql` using the
normal deployment process.

For an existing database, the current rollout scripts are:

1. Back up the database and confirm the target and maintenance window.
2. Apply `commission_system_upgrade.sql` and
   `commission_cost_snapshot_upgrade.sql` once if their tables/columns are not
   present.
3. Apply `dynamic_basket_pricing_upgrade.sql` once for basket-pricing
   configuration and order/item snapshots.
4. Run schema, API and database tests against the disposable `foodbyk_test`
   database before considering production rollout.

Do not run migrations or rollback against production as part of local testing.
Existing product prices and historical order/item prices must not be rewritten
or backfilled with guessed recovery values. Confirm the target script versions
against the current code before applying them; deployment/rollback remains an
operator-controlled step.

## Validation status

The pricing engine has automated cent-rounding/reconciliation checks. API,
MySQL concurrency and PayFast lifecycle coverage must be run against the
isolated test database/provider sandbox. A successful local check does not
verify actual merchant settlement, WhatsApp billing, or restaurant payout.
