-- Food by K Database Migration. Run once against database.

CREATE TABLE roles (
    id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(20) NOT NULL UNIQUE
) ENGINE=InnoDB;

INSERT INTO roles (role_name) VALUES ('customer'), ('staff'), ('admin');

CREATE TABLE users (
    id               INT           UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name             VARCHAR(150)  NOT NULL,
    email            VARCHAR(150)  NOT NULL UNIQUE,
    email_verified_at DATETIME     DEFAULT NULL,
    password_hash    VARCHAR(255)  NOT NULL,
    role_id          INT           UNSIGNED NOT NULL,
    profile_picture  VARCHAR(255)  DEFAULT NULL,
    phone            VARCHAR(20)   DEFAULT NULL,
    address          VARCHAR(255)  DEFAULT NULL,
    city             VARCHAR(100)  DEFAULT NULL,
    province         VARCHAR(100)  DEFAULT NULL,
    loyalty_points   DECIMAL(12,2) UNSIGNED NOT NULL DEFAULT 0.00,
    is_active        TINYINT(1)    NOT NULL DEFAULT 1,
    deleted_at       DATETIME      DEFAULT NULL,
    created_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id),
    INDEX idx_users_role (role_id)
) ENGINE=InnoDB;

CREATE TABLE business_settings (
    id                     TINYINT       UNSIGNED PRIMARY KEY DEFAULT 1,
    business_lat           DECIMAL(9,6)  NOT NULL DEFAULT 0,
    business_long          DECIMAL(9,6)  NOT NULL DEFAULT 0,
    delivery_radius_km     DECIMAL(6,2)  NOT NULL DEFAULT 5.00,
    collection_radius_km   DECIMAL(6,2)  NOT NULL DEFAULT 15.00,
    delivery_fee           DECIMAL(8,2)  NOT NULL DEFAULT 0.00,
    free_delivery_threshold DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    trading_hours_start    TIME          NOT NULL DEFAULT '09:00:00',
    trading_hours_end      TIME          NOT NULL DEFAULT '20:00:00',
    delivery_enabled       TINYINT(1)    NOT NULL DEFAULT 1,
    collection_enabled     TINYINT(1)    NOT NULL DEFAULT 1,
    slot_duration_minutes  INT UNSIGNED  NOT NULL DEFAULT 30,
    max_orders_per_slot    INT UNSIGNED  NOT NULL DEFAULT 10,
    max_advance_booking_days INT UNSIGNED NOT NULL DEFAULT 30,
    max_item_quantity      INT UNSIGNED  NOT NULL DEFAULT 6,
    max_cart_items         INT UNSIGNED  NOT NULL DEFAULT 10,
    minimum_order_amount   DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    enforce_minimum_order  TINYINT(1)    NOT NULL DEFAULT 0,
    ordering_enabled       TINYINT(1)    NOT NULL DEFAULT 1,
    admin_email_2fa_enabled TINYINT(1)   NOT NULL DEFAULT 0,
    business_phone        VARCHAR(30)   NOT NULL DEFAULT '081 447 8365',
    business_address      VARCHAR(255)  NOT NULL DEFAULT '8513 Goshawk Street, Lenasia South, Gauteng',
    updated_at             TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_settings_singleton CHECK (id = 1)
) ENGINE=InnoDB;

INSERT INTO business_settings (id) VALUES (1);

CREATE TABLE commission_configurations (
    id                         TINYINT UNSIGNED PRIMARY KEY,
    revision                   INT UNSIGNED NOT NULL DEFAULT 1,
    status                     ENUM('draft','active') NOT NULL DEFAULT 'draft',
    pricing_mode               ENUM('flat_commission','basket_cost_recovery') NOT NULL DEFAULT 'basket_cost_recovery',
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

INSERT INTO commission_configurations (
    id, revision, status, commission_rate_bps, reference_base_subtotal,
    payfast_percent_bps, payfast_fixed_fee, whatsapp_per_order, email_cost,
    source_label, source_notes
) VALUES (
    1, 1, 'draft', 330, 97.00, 320, 2.00, 1.02, 0.00,
    'launch_assumption',
    'Hybrid menu commission and residual service-fee assumptions. Disabled by default; an administrator must review and enable this pricing configuration.'
);

CREATE TABLE commission_configuration_history (
    id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revision       INT UNSIGNED NOT NULL UNIQUE,
    admin_user_id  INT UNSIGNED DEFAULT NULL,
    reason         VARCHAR(500) NOT NULL,
    before_json    JSON NOT NULL,
    after_json     JSON NOT NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_commission_history_admin FOREIGN KEY (admin_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE admin_login_challenges (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_hash    CHAR(64) NOT NULL UNIQUE,
    user_id       INT UNSIGNED NOT NULL,
    code_hash     VARCHAR(255) NOT NULL,
    expires_at    DATETIME NOT NULL,
    resend_after  DATETIME NOT NULL,
    attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_admin_login_challenges_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_admin_login_challenges_expiry (expires_at)
) ENGINE=InnoDB;

CREATE TABLE business_trading_hours (
    weekday    TINYINT UNSIGNED PRIMARY KEY,
    is_open    TINYINT(1) NOT NULL DEFAULT 1,
    open_time  TIME NOT NULL DEFAULT '11:00:00',
    close_time TIME NOT NULL DEFAULT '18:00:00',
    CONSTRAINT chk_trading_hours_weekday CHECK (weekday BETWEEN 1 AND 7),
    CONSTRAINT chk_trading_hours_order CHECK (close_time > open_time)
) ENGINE=InnoDB;

INSERT INTO business_trading_hours (weekday, is_open, open_time, close_time)
SELECT days.weekday, days.weekday < 7, settings.trading_hours_start, settings.trading_hours_end
FROM business_settings settings
CROSS JOIN (
    SELECT 1 AS weekday UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL
    SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7
) days;

CREATE TABLE categories (
    id             INT          UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(80)  NOT NULL UNIQUE,
    description    TEXT         DEFAULT NULL,
    display_order  INT          UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE products (
    id            INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id   INT            UNSIGNED NOT NULL,
    name          VARCHAR(150)   NOT NULL,
    description   TEXT           NOT NULL,
    price         DECIMAL(8,2)   NOT NULL COMMENT 'Original base menu price; public selling price may include an active commission.',
    is_available  TINYINT(1)     NOT NULL DEFAULT 1,
    status        ENUM('active','inactive','removed') NOT NULL DEFAULT 'active',
    image_url     VARCHAR(255)   DEFAULT NULL,
    created_at    TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id),
    CONSTRAINT chk_products_price_nonnegative CHECK (price >= 0),
    INDEX idx_products_category (category_id),
    INDEX idx_products_status (status),
    FULLTEXT INDEX ft_products_search (name, description)
) ENGINE=InnoDB;

CREATE TABLE product_options (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id    INT UNSIGNED NOT NULL,
    name          VARCHAR(80) NOT NULL,
    price_delta   DECIMAL(8,2) NOT NULL DEFAULT 0.00,
    is_available  TINYINT(1) NOT NULL DEFAULT 1,
    display_order INT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT fk_product_options_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    CONSTRAINT chk_product_options_price CHECK (price_delta >= 0),
    INDEX idx_product_options_product (product_id, is_available, display_order)
) ENGINE=InnoDB;

CREATE TABLE addresses (
    id            INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id   INT            UNSIGNED NOT NULL,
    raw_address   VARCHAR(500)   NOT NULL,
    street        VARCHAR(255)   DEFAULT NULL,
    postal_code   VARCHAR(20)    DEFAULT NULL,
    city          VARCHAR(100)   DEFAULT NULL,
    province      VARCHAR(100)   DEFAULT NULL,
    latitude      DECIMAL(9,6)   DEFAULT NULL,
    longitude     DECIMAL(9,6)   DEFAULT NULL,
    is_default    TINYINT(1)     NOT NULL DEFAULT 0,
    created_at    TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_addresses_customer FOREIGN KEY (customer_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT chk_addresses_coordinate_pair CHECK ((latitude IS NULL AND longitude IS NULL) OR (latitude IS NOT NULL AND longitude IS NOT NULL)),
    CONSTRAINT chk_addresses_latitude CHECK (latitude IS NULL OR latitude BETWEEN -90 AND 90),
    CONSTRAINT chk_addresses_longitude CHECK (longitude IS NULL OR longitude BETWEEN -180 AND 180),
    INDEX idx_addresses_customer (customer_id)
) ENGINE=InnoDB;

CREATE TABLE cart_items (
    id            INT       UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id   INT       UNSIGNED NOT NULL,
    product_id    INT       UNSIGNED NOT NULL,
    quantity      INT       UNSIGNED NOT NULL DEFAULT 1,
    unit_price    DECIMAL(8,2) DEFAULT NULL,
    customization_json LONGTEXT DEFAULT NULL,
    customization_hash CHAR(64) DEFAULT NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_cart_quantity_positive CHECK (quantity > 0),
    CONSTRAINT chk_cart_unit_price_nonnegative CHECK (unit_price IS NULL OR unit_price >= 0),
    CONSTRAINT fk_cart_customer FOREIGN KEY (customer_id) REFERENCES users(id)    ON DELETE CASCADE,
    CONSTRAINT fk_cart_product  FOREIGN KEY (product_id)  REFERENCES products(id) ON DELETE CASCADE,
    UNIQUE KEY uq_cart_item (customer_id, product_id, customization_hash)
) ENGINE=InnoDB;

CREATE TABLE customer_email_verifications (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id    INT UNSIGNED NOT NULL UNIQUE,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_customer_email_verification_user
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_customer_email_verification_expiry (expires_at)
) ENGINE=InnoDB;

CREATE TABLE password_resets (
    id          INT          UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT          UNSIGNED NOT NULL,
    token_hash  VARCHAR(255) NOT NULL UNIQUE,
    expires_at  TIMESTAMP    NOT NULL,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_reset_user (user_id)
) ENGINE=InnoDB;

CREATE TABLE promotions (
    id              INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code            VARCHAR(40)    NOT NULL UNIQUE,
    discount_type   ENUM('percentage','fixed_amount','buy_one_get_one','free_delivery') NOT NULL DEFAULT 'percentage',
    discount_value  DECIMAL(8,2)   NOT NULL,
    start_date      DATE           DEFAULT NULL,
    end_date        DATE           DEFAULT NULL,
    is_active       TINYINT(1)     NOT NULL DEFAULT 1,
    created_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT chk_promotions_discount_nonnegative CHECK (discount_value >= 0),
    CONSTRAINT chk_promotions_date_range CHECK (start_date IS NULL OR end_date IS NULL OR end_date >= start_date),
    INDEX idx_promotions_active (is_active, start_date, end_date)
) ENGINE=InnoDB;

CREATE TABLE promotion_products (
    promotion_id INT UNSIGNED NOT NULL,
    product_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (promotion_id, product_id),
    CONSTRAINT fk_promotion_products_promotion FOREIGN KEY (promotion_id) REFERENCES promotions(id) ON DELETE CASCADE,
    CONSTRAINT fk_promotion_products_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
    INDEX idx_promotion_products_product (product_id)
) ENGINE=InnoDB;

CREATE TABLE orders (
    id                       INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id              INT            UNSIGNED NOT NULL,
    staff_id                 INT            UNSIGNED DEFAULT NULL,
    fulfilment_type          ENUM('collection','delivery') NOT NULL,
    status                   ENUM(
                                 'submitted','accepted','adjusted','declined',
                                 'charge_pending','paid','payment_failed',
                                 'cancelled','preparing','ready','completed'
                             ) NOT NULL DEFAULT 'submitted',
    requested_window_start   DATETIME       NOT NULL,
    requested_window_end     DATETIME       NOT NULL,
    confirmed_window_start   DATETIME       DEFAULT NULL,
    confirmed_window_end     DATETIME       DEFAULT NULL,
    decline_reason           VARCHAR(255)   DEFAULT NULL,
    cancel_reason            VARCHAR(255)   DEFAULT NULL,
    promotion_id             INT            UNSIGNED DEFAULT NULL,
    locked_discount          DECIMAL(8,2)   NOT NULL DEFAULT 0.00,
    loyalty_points_redeemed  DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
    loyalty_points_refunded  DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
    loyalty_points_earned    DECIMAL(12,2)  NOT NULL DEFAULT 0.00,
    subtotal                 DECIMAL(10,2)  NOT NULL,
    service_fee_amount       DECIMAL(10,2)  DEFAULT NULL,
    address_id               INT            UNSIGNED DEFAULT NULL,
    distance_km              DECIMAL(6,2)   NOT NULL DEFAULT 0.00,
    delivery_fee             DECIMAL(8,2)   NOT NULL DEFAULT 0.00,
    commission_config_revision INT UNSIGNED DEFAULT NULL,
    commission_status       ENUM('draft','active') DEFAULT NULL,
    pricing_mode            ENUM('flat_commission','basket_cost_recovery') DEFAULT NULL,
    pricing_algorithm_version VARCHAR(40) DEFAULT NULL,
    commission_rate_bps     INT UNSIGNED DEFAULT NULL,
    base_subtotal           DECIMAL(10,2) DEFAULT NULL,
    discounted_base_subtotal DECIMAL(10,2) DEFAULT NULL,
    commission_gross_amount DECIMAL(10,2) DEFAULT NULL,
    pricing_promotion_discount DECIMAL(10,2) DEFAULT NULL,
    pricing_loyalty_discount DECIMAL(10,2) DEFAULT NULL,
    commission_whatsapp_cost_estimate DECIMAL(10,2) DEFAULT NULL,
    commission_email_cost_estimate DECIMAL(10,2) DEFAULT NULL,
    commission_payfast_percent_bps INT UNSIGNED DEFAULT NULL,
    commission_payfast_fixed_fee_cents INT UNSIGNED DEFAULT NULL,
    commission_source       VARCHAR(40) DEFAULT NULL,
    created_at                TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_orders_customer   FOREIGN KEY (customer_id)  REFERENCES users(id),
    CONSTRAINT fk_orders_staff      FOREIGN KEY (staff_id)     REFERENCES users(id),
    CONSTRAINT fk_orders_address    FOREIGN KEY (address_id)   REFERENCES addresses(id),
    CONSTRAINT fk_orders_promotion  FOREIGN KEY (promotion_id) REFERENCES promotions(id),
    CONSTRAINT chk_orders_requested_window CHECK (requested_window_end > requested_window_start),
    CONSTRAINT chk_orders_confirmed_window CHECK (confirmed_window_start IS NULL OR confirmed_window_end IS NULL OR confirmed_window_end > confirmed_window_start),
    CONSTRAINT chk_orders_amounts_nonnegative CHECK (
        subtotal >= 0 AND locked_discount >= 0 AND delivery_fee >= 0
        AND loyalty_points_redeemed >= 0 AND loyalty_points_refunded >= 0
        AND loyalty_points_refunded <= loyalty_points_redeemed AND loyalty_points_earned >= 0
    ),
    CONSTRAINT chk_orders_distance_nonnegative CHECK (distance_km >= 0),
    CONSTRAINT chk_orders_delivery_address CHECK (
        (fulfilment_type = 'delivery' AND address_id IS NOT NULL) OR
        (fulfilment_type = 'collection' AND address_id IS NULL)
    ),
    INDEX idx_orders_customer (customer_id),
    INDEX idx_orders_staff (staff_id),
    INDEX idx_orders_status (status),
    INDEX idx_orders_window_status (requested_window_start, status)
) ENGINE=InnoDB;

CREATE TABLE order_items (
    id            INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id      INT            UNSIGNED NOT NULL,
    product_id    INT            UNSIGNED NOT NULL,
    product_name  VARCHAR(150)   NOT NULL,
    quantity      INT            UNSIGNED NOT NULL,
    free_quantity INT            UNSIGNED NOT NULL DEFAULT 0,
    unit_price    DECIMAL(8,2)   NOT NULL,
    base_unit_price DECIMAL(8,2) DEFAULT NULL,
    commission_unit_amount DECIMAL(8,2) DEFAULT NULL,
    commission_rate_bps INT UNSIGNED DEFAULT NULL,
    pricing_base_line_total DECIMAL(10,2) DEFAULT NULL,
    pricing_discount_amount DECIMAL(10,2) DEFAULT NULL,
    pricing_discounted_line_total DECIMAL(10,2) DEFAULT NULL,
    pricing_recovery_unit_amount DECIMAL(10,2) DEFAULT NULL,
    pricing_recovery_line_amount DECIMAL(10,2) DEFAULT NULL,
    pricing_final_line_total DECIMAL(10,2) DEFAULT NULL,
    customization_json LONGTEXT DEFAULT NULL,
    CONSTRAINT fk_items_order   FOREIGN KEY (order_id)   REFERENCES orders(id)   ON DELETE CASCADE,
    CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES products(id),
    CONSTRAINT chk_order_items_quantity_positive CHECK (quantity > 0),
    CONSTRAINT chk_order_items_free_quantity CHECK (free_quantity <= quantity),
    CONSTRAINT chk_order_items_price_nonnegative CHECK (unit_price >= 0),
    INDEX idx_items_order (order_id)
) ENGINE=InnoDB;

CREATE TABLE payments (
    id                 INT            UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id           INT            UNSIGNED NOT NULL UNIQUE,
    gateway            VARCHAR(30)    NOT NULL DEFAULT 'payfast',
    gateway_token      VARCHAR(512)   DEFAULT NULL,
    gateway_reference  VARCHAR(255)   DEFAULT NULL,
    amount             DECIMAL(10,2)  NOT NULL,
    status             ENUM('tokenized','charge_pending','success','failed','voided') NOT NULL DEFAULT 'tokenized',
    created_at         TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    charged_at         TIMESTAMP      DEFAULT NULL,
    payfast_fee_reported DECIMAL(10,2) DEFAULT NULL,
    payfast_net_reported DECIMAL(10,2) DEFAULT NULL,
    payfast_fee_estimate DECIMAL(10,2) DEFAULT NULL,
    payfast_fee_source ENUM('payfast_reported','launch_assumption_estimate') DEFAULT NULL,
    CONSTRAINT fk_payments_order FOREIGN KEY (order_id) REFERENCES orders(id),
    CONSTRAINT chk_payments_amount_nonnegative CHECK (amount >= 0),
    INDEX idx_payments_status (status),
    INDEX idx_payments_gateway_ref (gateway_reference)
) ENGINE=InnoDB;

CREATE TABLE customer_payment_tokens (
    user_id       INT UNSIGNED NOT NULL PRIMARY KEY,
    gateway       VARCHAR(30) NOT NULL DEFAULT 'payfast',
    gateway_token VARCHAR(512) NOT NULL,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_customer_payment_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE customer_payment_token_setups (
    reference   VARCHAR(64) NOT NULL PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64) DEFAULT NULL,
    expires_at  DATETIME NOT NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_customer_payment_token_setups_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_customer_payment_token_setups_expiry (expires_at)
) ENGINE=InnoDB;

CREATE TABLE payment_refunds (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    payment_id   INT UNSIGNED NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    amount_cents INT UNSIGNED NOT NULL,
    reason       VARCHAR(255) NOT NULL,
    status       ENUM('pending', 'submitted', 'completed', 'failed') NOT NULL DEFAULT 'pending',
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_payment_refunds_payment FOREIGN KEY (payment_id) REFERENCES payments(id),
    CONSTRAINT fk_payment_refunds_user FOREIGN KEY (requested_by) REFERENCES users(id),
    CONSTRAINT chk_payment_refunds_amount_positive CHECK (amount_cents > 0),
    INDEX idx_payment_refunds_payment_status (payment_id, status)
) ENGINE=InnoDB;

CREATE TABLE order_status_history (
    id           INT          UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_id     INT          UNSIGNED NOT NULL,
    from_status  VARCHAR(30)  NOT NULL,
    to_status    VARCHAR(30)  NOT NULL,
    changed_by   INT          UNSIGNED DEFAULT NULL,
    notes        VARCHAR(255) DEFAULT NULL,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_osh_order FOREIGN KEY (order_id)   REFERENCES orders(id) ON DELETE CASCADE,
    CONSTRAINT fk_osh_user  FOREIGN KEY (changed_by) REFERENCES users(id),
    INDEX idx_osh_order (order_id)
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id           INT       UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    identifier   VARCHAR(100) NOT NULL,
    attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempts_identifier_time (identifier, attempted_at),
    INDEX idx_login_attempts_time (attempted_at)
) ENGINE=InnoDB;

CREATE TABLE policy_acceptances (
    id              BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    policy_type     ENUM('terms', 'privacy_notice') NOT NULL,
    policy_version  VARCHAR(30) NOT NULL,
    accepted_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_policy_acceptances_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    UNIQUE KEY uq_policy_acceptance (user_id, policy_type, policy_version),
    INDEX idx_policy_acceptance_user (user_id, accepted_at)
) ENGINE=InnoDB;

CREATE TABLE support_tickets (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    subject     VARCHAR(150) NOT NULL,
    category    ENUM('general', 'order', 'menu_item', 'cart', 'checkout', 'payment', 'delivery', 'account', 'other') NOT NULL,
    message     TEXT NOT NULL,
    related_order_id INT UNSIGNED NULL,
    related_product_id INT UNSIGNED NULL,
    status      ENUM('open', 'in_progress', 'resolved', 'closed') NOT NULL DEFAULT 'open',
    resolved_by INT UNSIGNED NULL,
    resolved_at DATETIME NULL,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_support_tickets_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_support_tickets_resolver FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_support_tickets_order FOREIGN KEY (related_order_id) REFERENCES orders(id) ON DELETE SET NULL,
    CONSTRAINT fk_support_tickets_product FOREIGN KEY (related_product_id) REFERENCES products(id) ON DELETE SET NULL,
    INDEX idx_support_tickets_user_updated (user_id, updated_at),
    INDEX idx_support_tickets_status_updated (status, updated_at)
) ENGINE=InnoDB;

CREATE TABLE support_replies (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id     INT UNSIGNED NOT NULL,
    admin_id      INT UNSIGNED NOT NULL,
    reply_message TEXT NOT NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_support_replies_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_support_replies_admin FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_support_replies_ticket_created (ticket_id, created_at)
) ENGINE=InnoDB;
