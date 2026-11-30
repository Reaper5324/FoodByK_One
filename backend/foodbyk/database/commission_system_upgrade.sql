-- Apply once to an existing Food by K database after backing it up.
-- Historical order and item rows are intentionally left NULL; no old prices are rewritten.

CREATE TABLE IF NOT EXISTS commission_configurations (
    id                         TINYINT UNSIGNED PRIMARY KEY,
    revision                   INT UNSIGNED NOT NULL DEFAULT 1,
    status                     ENUM('draft','active') NOT NULL DEFAULT 'draft',
    commission_rate_bps        INT UNSIGNED NOT NULL,
    reference_base_subtotal    DECIMAL(10,2) NOT NULL,
    payfast_percent_bps        INT UNSIGNED NOT NULL,
    payfast_fixed_fee          DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    whatsapp_per_order         DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    email_cost                 DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    source_label               VARCHAR(40) NOT NULL DEFAULT 'launch_assumption',
    source_notes               VARCHAR(1000) NOT NULL DEFAULT '',
    updated_by                 INT UNSIGNED DEFAULT NULL,
    updated_at                 TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_commission_singleton CHECK (id = 1),
    CONSTRAINT chk_commission_rate CHECK (commission_rate_bps < 10000),
    CONSTRAINT chk_commission_reference CHECK (reference_base_subtotal > 0),
    CONSTRAINT chk_commission_costs CHECK (
        payfast_percent_bps < 10000 AND payfast_fixed_fee >= 0
        AND whatsapp_per_order >= 0 AND email_cost >= 0
    ),
    CONSTRAINT fk_commission_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

INSERT IGNORE INTO commission_configurations (
    id, revision, status, commission_rate_bps, reference_base_subtotal,
    payfast_percent_bps, payfast_fixed_fee, whatsapp_per_order, email_cost,
    source_label, source_notes
) VALUES (
    1, 1, 'draft', 653, 97.00, 320, 2.00, 1.02, 0.00,
    'launch_assumption',
    'Owner-provided launch assumptions; not verified merchant settlement costs. Draft until settlement, discount/refund allocation, and tax decisions are confirmed.'
);

CREATE TABLE IF NOT EXISTS commission_configuration_history (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revision       INT UNSIGNED NOT NULL UNIQUE,
    admin_user_id  INT UNSIGNED DEFAULT NULL,
    reason         VARCHAR(500) NOT NULL,
    before_json    JSON NOT NULL,
    after_json     JSON NOT NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_commission_history_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

ALTER TABLE products
    MODIFY price DECIMAL(8,2) NOT NULL COMMENT 'Original base menu price; public selling price may include an active commission.';

ALTER TABLE orders
    ADD COLUMN commission_config_revision INT UNSIGNED DEFAULT NULL,
    ADD COLUMN commission_status ENUM('draft','active') DEFAULT NULL,
    ADD COLUMN commission_rate_bps INT UNSIGNED DEFAULT NULL,
    ADD COLUMN base_subtotal DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN commission_gross_amount DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN commission_whatsapp_cost_estimate DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN commission_payfast_percent_bps INT UNSIGNED DEFAULT NULL,
    ADD COLUMN commission_payfast_fixed_fee_cents INT UNSIGNED DEFAULT NULL,
    ADD COLUMN commission_source VARCHAR(40) DEFAULT NULL;

ALTER TABLE order_items
    ADD COLUMN base_unit_price DECIMAL(8,2) DEFAULT NULL,
    ADD COLUMN commission_unit_amount DECIMAL(8,2) DEFAULT NULL,
    ADD COLUMN commission_rate_bps INT UNSIGNED DEFAULT NULL;

ALTER TABLE payments
    ADD COLUMN payfast_fee_reported DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN payfast_net_reported DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN payfast_fee_estimate DECIMAL(10,2) DEFAULT NULL,
    ADD COLUMN payfast_fee_source ENUM('payfast_reported','launch_assumption_estimate') DEFAULT NULL;
