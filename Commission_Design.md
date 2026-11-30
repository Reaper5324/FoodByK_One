# Menu Commission Pricing

## Pricing behavior

- `products.price` is the restaurant's original base price and is never rewritten by commission updates.
- The server calculates the customer-facing price from that base price and the current configuration using integer cents and half-up rounding.
- Public product responses expose the calculated selling price as `price`. Admin product responses include both `base_price` and `selling_price`.
- Menu reads, search results, cart totals, checkout quotes, order snapshots, and PayFast charges use the calculated selling price. Product option prices remain separate and unchanged.
- Commission is included in item prices; it is not a separate order fee.
- Disabling commission returns the base price. Re-enabling or changing the percentage recalculates from the stored base, so changes never compound.

## Admin controls and financial records

Administrators use the existing Settings page and `/admin/commission/config` endpoints to set a percentage, enable/disable commission, and provide an audit reason. Updates are revision-checked, persisted, and recorded in `commission_configuration_history`. Commission controls and financial reporting require the admin role.

Each new order snapshots its configuration revision, enabled state, percentage, base subtotal, gross item commission, and configured per-order operating-cost estimates. Each order item snapshots the base unit price, commission amount, and applied rate. Existing orders are not rewritten when settings change.

The admin financial report includes commission-bearing orders, paid-order commission by item, customer order totals, restaurant base-price value, and reported or estimated PayFast and API costs. Gross item commission is shown separately from expenses and is not represented as profit. Where promotions reduce a basket total, the recorded gross commission is the pre-discount item-price uplift; no claim is made that this equals settled platform revenue.

PayFast charge amounts continue to come from the trusted persisted order total. Successful PayFast ITNs may record actual fee/net amounts; configured fee assumptions are labeled as estimates.

## Database rollout

### Fresh database

Run `backend/foodbyk/database/migration.sql` against a newly created database using the established deployment process. Commission/order/item/payment snapshot columns are included in this schema.

### Existing database

1. Take and verify a restorable database backup.
2. Confirm the target database and deployment window.
3. If commission tables and snapshots have not yet been installed, apply `backend/foodbyk/database/commission_system_upgrade.sql` once. Its `ALTER TABLE` statements are not rerunnable.
4. Apply `backend/foodbyk/database/commission_cost_snapshot_upgrade.sql` once after the commission upgrade. It adds the per-order email-cost snapshot column.
5. Verify the schema and run the database/API checks against an isolated database named exactly `foodbyk_test` before production rollout.

No product-price backfill is required: existing `products.price` values remain base prices and are transformed dynamically on every menu read. Historical order and order-item prices remain unchanged; their new commission snapshot columns remain null.

## Tests

Run backend domain/security checks with:

```sh
php backend/tests/model_checks.php
php backend/tests/security_checks.php
```

Database-backed migration and API checks are in `backend/tests/database_checks.php` and `backend/tests/api_integration_checks.php`; use only the isolated `foodbyk_test` database as described in `backend/tests/README.md`. The admin settings and menu-price browser checks are in `frontend/tests/ui/commission-admin.spec.js`.

PayFast settlement behavior and live merchant-account values still require sandbox/staging validation. No production migration or payment-provider request is run by the automated checks.
