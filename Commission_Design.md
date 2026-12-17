# Hybrid Menu Pricing and Service-Fee Recovery

## Approved pricing rule

Each menu item has one stable customer-facing price in the menu and cart. The
published item price is the original product price plus a 3.30% embedded
commission, rounded to cents per unit. Paid add-ons remain at their listed
prices. Product base prices are not overwritten. Existing orders retain their
saved prices.

Any remaining recovery is a separate, clearly displayed service fee in the
cart and checkout. For paid original-price subtotal `P`, PayFast percentage
assumption `r`, fixed successful-payment fee `b`, and staff WhatsApp cost
assumption `w`, the target total before discounts is:

```text
target total = ceil_to_cent((P + b + w) / (1 - r))
target after discounts = max(0, target total - eligible discounts - loyalty)
service fee = max(0, target after discounts - discounted published-item subtotal)
customer total = discounted published-item subtotal + service fee
```

For buy-one-get-one promotions, `P` includes only paid units; the free unit is
excluded from the recovery base and remains zero-priced.

The 3.30% embedded rate is derived conservatively from the current 3.20%
PayFast assumption: the percentage gross-up is about 3.306%, so the embedded
rate is rounded down to 3.30%. This leaves a non-negative residual service fee
for the current assumptions and lets it recover fixed costs and the small
percentage gap. The admin API rejects an embedded rate above the grossed-up
PayFast percentage. If the PayFast assumption changes, review the embedded rate.

Current launch assumptions are `r = 3.20%`, `b = R2.00`, and `w = R1.02`;
customer email is R0.00. The target illustration is
`(P + R3.02) / 0.968`. PayFast's fixed fee is incurred only after successful
payment; WhatsApp is an estimate per submitted order. The percentage is applied
to the full customer payment in this estimate. Merchant fee structure, payment
method mix, percentage basis, and fee timing remain unverified against FoodByK
settlement records.

All prices and allocations use integer cents. Promotions and loyalty discounts
apply to published item prices; free BOGO units remain R0.00. The discount
reduces both the target total and published-item subtotal, while the separately
calculated service fee covers only the remaining recovery. Fixed costs are
calculated once per order, never once per item. Staff adjustments reprice using
the order's saved rate and provider assumptions.

At R100.00 base value with no discount, the menu item is R103.30. The current
target total is R106.43, so checkout shows a R3.13 service fee and R106.43
total. This is illustrative; actual PayFast settlement must be checked against
merchant records.

The report's examples are illustrative target totals:

| Original basket | Target customer total |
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

Menu prices, cart and checkout totals are calculated by the backend from trusted
product prices, quantities, eligible promotions/rewards, and the pricing
assumptions applicable to the quote. Client-supplied prices and totals are not
authoritative. Order submission revalidates the quote. The saved order/payment
amount remains the one PayFast charge, ITN gross amount, and refund cap.
Snapshots preserve the calculation version, embedded rate, base subtotal,
service fee, discounts, and payable total; configuration changes must not
reprice saved or historical orders.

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

The admin Settings commission panel configures the embedded menu rate, basket
recovery assumptions, reference basket, enabled/draft state, and audit reason.
Configuration is revisioned and admin-only. It previews menu prices and
residual service fees and labels provider values as launch estimates pending
settlement verification.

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
3. Apply `dynamic_basket_pricing_upgrade.sql` once for hybrid menu pricing. The
   Railway schema already contains the other pricing snapshot columns; this
   script adds only the nullable order service-fee snapshot and sets the embedded
   rate to 3.30%.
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
