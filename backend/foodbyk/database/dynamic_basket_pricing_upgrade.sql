-- Apply once after commission_system_upgrade.sql and commission_cost_snapshot_upgrade.sql.
-- Option B becomes the sole current pricing mode. Existing order/item snapshots remain unchanged.

ALTER TABLE commission_configurations
    ADD COLUMN pricing_mode ENUM('flat_commission','basket_cost_recovery')
        NOT NULL DEFAULT 'flat_commission' AFTER status;

ALTER TABLE orders
    ADD COLUMN pricing_mode ENUM('flat_commission','basket_cost_recovery') DEFAULT NULL,
    ADD COLUMN pricing_algorithm_version VARCHAR(40) DEFAULT NULL,
    ADD COLUMN discounted_base_subtotal DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_promotion_discount DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_loyalty_discount DECIMAL(10,2) DEFAULT NULL;

ALTER TABLE order_items
    ADD COLUMN pricing_base_line_total DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_discount_amount DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_discounted_line_total DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_recovery_unit_amount DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_recovery_line_amount DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN pricing_final_line_total DECIMAL(10,2) DEFAULT NULL;

-- Preserve draft/active state, payment assumptions, and old order snapshots;
-- only change future pricing to the approved basket-level strategy.
UPDATE commission_configurations
SET pricing_mode = 'basket_cost_recovery', commission_rate_bps = 0
WHERE id = 1;
