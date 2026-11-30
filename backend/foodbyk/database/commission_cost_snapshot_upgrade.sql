-- Apply once after commission_system_upgrade.sql on existing installations.
-- Captures the configured per-order email cost alongside existing API-cost snapshots.
ALTER TABLE orders
    ADD COLUMN commission_email_cost_estimate DECIMAL(10,2) DEFAULT NULL;
