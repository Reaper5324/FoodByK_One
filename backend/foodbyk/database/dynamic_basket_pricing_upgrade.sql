-- Apply once after commission_system_upgrade.sql and commission_cost_snapshot_upgrade.sql.
-- Adds a published menu commission and a separately displayed residual service fee.
--
-- The existing pricing snapshot columns are already present. This adds only the
-- nullable service-fee snapshot; old orders remain unchanged.
ALTER TABLE orders
    ADD COLUMN service_fee_amount DECIMAL(10,2) DEFAULT NULL AFTER subtotal;

UPDATE commission_configurations
SET pricing_mode = 'basket_cost_recovery', commission_rate_bps = 330
WHERE id = 1;
