# Commission System — Phase E Review

This document supersedes the earlier Phase B draft. The implemented contract is intentionally narrower than a settlement or payout system.

## Current contract

- `products.price` remains the original base price. Public product `price` is the current selling price; admin product responses distinguish `base_price`, `selling_price`, and `proposed_selling_price`.
- The draft proposal is a flat 653 bps on product base price, calculated with integer cents and half-up rounding. Product option deltas remain unchanged.
- Draft configuration does not change customer prices. There is no activation API; settlement, discount/refund allocation, and tax decisions remain launch blockers.
- The R97 / 3.20% / R2.00 / R1.02 assumptions derive a 653 bps illustrative flat rate. `(P + R3.02) / 0.968` is a separate basket-level illustration, not the live price formula.
- New orders may store nullable commission snapshots. Historical rows are not backfilled. Validated successful PayFast ITNs are the only source for reported PayFast fees/net amounts; estimates are labeled and no payout/net-settlement claim is made.

## API

All commission endpoints require an authenticated administrator:

- `GET /admin/commission/config` returns the draft configuration and backend-generated examples.
- `PUT /admin/commission/config` requires `expected_revision`, `reference_base_subtotal`, `payfast_percent_bps`, `payfast_fixed_fee`, `whatsapp_per_order`, and an audit `reason`. It recalculates the flat rate, increments the revision, and writes history transactionally. Stale revisions and activation attempts are rejected.
- `GET /admin/commission/history` returns recent revision, administrator, reason, and timestamp records.

Commission assumptions and ledger fields are not exposed through customer or staff order serializers.

## Migration

### Fresh database

Run `backend/foodbyk/database/migration.sql` against a newly created database using the established deployment process. It creates and seeds the draft configuration and audit-history tables and includes nullable order, item, and payment snapshot fields.

### Existing database

1. Take and verify a restorable database backup.
2. Schedule a maintenance window and confirm the target schema is the intended FoodByK database.
3. Apply `backend/foodbyk/database/commission_system_upgrade.sql` exactly once. It uses guarded table creation but its `ALTER TABLE` statements are not rerunnable.
4. Deploy the application code only after schema verification.
5. Run `backend/tests/database_checks.php` and `backend/tests/api_integration_checks.php` against an isolated database named exactly `foodbyk_test` before production rollout.

The upgrade inserts the initial draft row if absent and leaves all historical order/item rows unchanged and nullable.

## Rollback

Do not roll back production without owner approval and a verified backup. No rollback has been executed.

### Recommended application-only rollback

Disable commission routes and deploy the pre-commission application while preserving the commission tables and nullable snapshot data for audit. The configuration remains draft, so existing product base prices are still the public prices.

### Full schema rollback

Only after the feature is disabled, all relevant data is exported, and the owner approves permanent loss of commission configuration/history/order snapshots/payment-cost records:

```sql
ALTER TABLE payments
    DROP COLUMN payfast_fee_reported,
    DROP COLUMN payfast_net_reported,
    DROP COLUMN payfast_fee_estimate,
    DROP COLUMN payfast_fee_source;

ALTER TABLE order_items
    DROP COLUMN base_unit_price,
    DROP COLUMN commission_unit_amount,
    DROP COLUMN commission_rate_bps;

ALTER TABLE orders
    DROP COLUMN commission_config_revision,
    DROP COLUMN commission_status,
    DROP COLUMN commission_rate_bps,
    DROP COLUMN base_subtotal,
    DROP COLUMN commission_gross_amount,
    DROP COLUMN commission_whatsapp_cost_estimate,
    DROP COLUMN commission_payfast_percent_bps,
    DROP COLUMN commission_payfast_fixed_fee_cents,
    DROP COLUMN commission_source;

ALTER TABLE products
    MODIFY price DECIMAL(8,2) NOT NULL;

DROP TABLE commission_configuration_history;
DROP TABLE commission_configurations;
```

MySQL DDL may auto-commit; this is a destructive manual procedure, not a transactional migration. Verify the backup and export before running it. Remove the corresponding controller, service, routes, admin UI, serializers, and tests from the application release as a separate reviewed code rollback.

## Phase E verification status

- PHP lint, backend model checks, and backend security checks passed.
- Focused commission browser tests passed (2/2). The latest full frontend suite had 19/20 pass; the remaining existing customer-pages test fails because `loyalty.html` has no `home-footer`. This is unrelated to commission and was not changed.
- Formula checks returned 653 bps and R158.08 for the R150 basket illustration.
- MySQL-backed database/API integration has not run: `TEST_DB_NAME` is not configured as the required isolated `foodbyk_test`.
- PayFast ITN/refund integration scenarios have not been exercised. ITN validation calls PayFast's online validator; no provider requests or merchant-account behavior were tested.
- Production migration/rollback has not been executed or verified.

**Release gate:** do not deploy until the unrelated UI failure is resolved or accepted, the isolated database/API suite and required payment/refund scenarios pass, merchant settlement and unresolved allocation/tax decisions are confirmed, and the owner approves deployment.
