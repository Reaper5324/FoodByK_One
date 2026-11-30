# Menu Pricing and Basket Cost Recovery

## Pricing modes

The existing Admin Settings commission controls now select one of two persisted
pricing modes. `flat_commission` preserves the earlier percentage uplift from a
menu item's saved base price. `basket_cost_recovery` replaces that uplift while
active; it does not stack a flat percentage on top.

In basket mode, menu pages label the listed amount as a starting price because
the final item allocation depends on the customer's basket. Cart and checkout
use server-calculated integer-cent prices. For a discounted food subtotal `P`,
the target total is rounded up to the nearest cent:

```
(P + fixed PayFast fee + WhatsApp cost) / (1 - PayFast percentage)
```

Promotion and loyalty discounts are allocated before recovery. The recovery is
allocated proportionally across eligible paid units using deterministic
largest-remainder allocation. Free units remain free. The allocated item totals
reconcile exactly to the basket total, and the customer is never shown a
separate recovery line. Menu starting prices are never rewritten.

Checkout submission rebuilds and validates the server quote fingerprint, stores
the exact customer total in the order and payment rows, and persists the item
price, base, discount, and recovery snapshots. Payment initiation derives its
amount from that saved order total. Configuration changes affect future
quotes/orders, not historical order values. Staff order adjustments on
basket-priced orders use the saved order's pricing assumptions and recalculate
the basket allocation before charging.

## Admin and financial records

Administrators use the existing Settings page and `/admin/commission/config`
endpoints to choose pricing mode, set/enable a flat commission percentage, and
configure the payment-cost assumptions used by basket recovery. Updates are
revision-checked, persisted, and audit-logged in
`commission_configuration_history`; endpoints remain admin-only.

The financial report separates customer order value, restaurant base-price
value, gross item commission or basket recovery, actual/reported PayFast fees,
and estimated payment/WhatsApp/email costs. Basket recovery is not represented
as profit. Per-order and per-item snapshots preserve the pricing method and
calculated amounts for later review.

## Database rollout

### Fresh database

Run `backend/foodbyk/database/migration.sql` against a newly created database
using the established deployment process. It includes the pricing-mode and
order/item snapshot columns.

### Existing database

1. Take and verify a restorable database backup.
2. Confirm the target database and deployment window.
3. If commission tables and snapshots are absent, apply
   `backend/foodbyk/database/commission_system_upgrade.sql` once, followed by
   `backend/foodbyk/database/commission_cost_snapshot_upgrade.sql` once.
4. Apply `backend/foodbyk/database/dynamic_basket_pricing_upgrade.sql` once.
   Existing configurations default to `flat_commission`; existing orders are
   untouched.
5. Verify the schema and run database/API checks against an isolated
   `foodbyk_test` database before production rollout.

No product-price backfill is required. Existing `products.price` values remain
the restaurant's base prices and are transformed dynamically on menu reads.
Historical order and order-item prices remain unchanged; new basket snapshots
are null for historical rows.

## Tests and operational checks

Run backend domain/security checks with:

```sh
php backend/tests/model_checks.php
php backend/tests/security_checks.php
```

The model suite includes integer-cent recovery, discount allocation, BOGO,
loyalty, and reconciliation cases. Database/API integration checks exercise
Admin mode selection, cart/checkout quotes, saved order-item allocations, and
the PayFast amount against an isolated `foodbyk_test` database.
`frontend/tests/ui/commission-admin.spec.js` covers the Admin settings mode
selector and reporting UI.

PayFast settlement behavior and merchant-account values still require
sandbox/staging validation. Automated tests must not use a production database
or live payment-provider credentials.
