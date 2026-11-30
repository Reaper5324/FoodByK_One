<?php

class CommissionService {

    private const DEFAULT_EXAMPLE_BASE_PRICES_CENTS = [9700, 15000, 25000];

    public static function moneyToCents(mixed $value): ?int {
        if (is_int($value)) {
            if ($value < 0 || $value > intdiv(PHP_INT_MAX, 100)) return null;
            return $value * 100;
        }

        if (is_float($value)) {
            if (!is_finite($value) || $value < 0) return null;
            $rounded = round($value, 2);
            if (abs($value - $rounded) > 0.000000001 || $rounded > intdiv(PHP_INT_MAX, 100)) return null;
            return (int) round($rounded * 100);
        }

        if (!is_string($value) || preg_match('/^(?:0|[1-9][0-9]*)(?:\\.([0-9]{1,2}))?$/D', $value, $matches) !== 1) {
            return null;
        }

        $parts = explode('.', $value, 2);
        if (strlen($parts[0]) > 15) return null;
        $whole = (int) $parts[0];
        $fraction = isset($parts[1]) ? (int) str_pad($parts[1], 2, '0') : 0;
        if ($whole > intdiv(PHP_INT_MAX - 99, 100)) return null;
        return ($whole * 100) + $fraction;
    }

    public static function formatCents(int $cents): string {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);
        return $sign . intdiv($absolute, 100) . '.' . str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function calculateSellingPriceCents(int $basePriceCents, int $commissionRateBps): int {
        if ($basePriceCents < 0 || $commissionRateBps < 0 || $commissionRateBps >= 10000) {
            throw new InvalidArgumentException('Base price or commission rate is outside its supported range.');
        }
        return intdiv(($basePriceCents * (10000 + $commissionRateBps)) + 5000, 10000);
    }

    public static function costRecoveryIllustrationCents(
        int $baseSubtotalCents,
        int $payfastPercentBps,
        int $payfastFixedFeeCents,
        int $whatsappPerOrderCents
    ): int {
        if ($baseSubtotalCents < 0 || $payfastPercentBps < 0 || $payfastPercentBps >= 10000
            || $payfastFixedFeeCents < 0 || $whatsappPerOrderCents < 0) {
            throw new InvalidArgumentException('Cost-recovery assumptions are outside their supported range.');
        }

        $denominator = 10000 - $payfastPercentBps;
        $numerator = ($baseSubtotalCents + $payfastFixedFeeCents + $whatsappPerOrderCents) * 10000;
        return intdiv($numerator + intdiv($denominator, 2), $denominator);
    }

    public function currentConfiguration(bool $lockForUpdate = false): CommissionConfiguration {
        $configuration = CommissionConfiguration::current($lockForUpdate);
        if (!$configuration) {
            throw new RuntimeException('Commission configuration is missing. Apply the commission database migration.');
        }
        return $configuration;
    }

    public function sellingPriceCents(int $basePriceCents, CommissionConfiguration $configuration): int {
        if ($configuration->status !== 'active') return $basePriceCents;
        if ($configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY) return $basePriceCents;
        return self::calculateSellingPriceCents($basePriceCents, $configuration->commission_rate_bps);
    }

    public function adminConfiguration(): array {
        $configuration = $this->currentConfiguration();
        $data = $this->configurationData($configuration);
        $data['commission_rate_percent'] = number_format($configuration->commission_rate_bps / 100, 2, '.', '');
        $data['enabled'] = $configuration->status === 'active';
        $data['pricing_mode'] = $configuration->pricing_mode;
        $data['payfast_percent'] = number_format($configuration->payfast_percent_bps / 100, 2, '.', '');
        $data['proposed_price_examples'] = array_map(
            static fn(int $baseCents): array => [
                'base_price' => self::formatCents($baseCents),
                'proposed_selling_price' => self::formatCents(
                    self::calculateSellingPriceCents($baseCents, $configuration->commission_rate_bps)
                ),
            ],
            self::DEFAULT_EXAMPLE_BASE_PRICES_CENTS
        );

        $fixedCostsCents = $configuration->payfast_fixed_fee_cents + $configuration->whatsapp_per_order_cents;
        $feeFactor = 10000 - $configuration->payfast_percent_bps;
        $data['cost_recovery_illustration'] = [
            'formula' => '(P + R' . self::formatCents($fixedCostsCents) . ') / ' . self::decimalFactor($feeFactor),
            'examples' => array_map(
                static fn(int $baseCents): array => [
                    'reference_subtotal' => self::formatCents($baseCents),
                    'illustrative_total' => self::formatCents(self::costRecoveryIllustrationCents(
                        $baseCents,
                        $configuration->payfast_percent_bps,
                        $configuration->payfast_fixed_fee_cents,
                        $configuration->whatsapp_per_order_cents
                    )),
                ],
                self::DEFAULT_EXAMPLE_BASE_PRICES_CENTS
            ),
        ];
        $data['basket_recovery_examples'] = array_map(
            static fn(int $baseCents): array => [
                'base_subtotal' => self::formatCents($baseCents),
                'customer_total' => self::formatCents(BasketPricingService::customerTotalCents(
                    $baseCents,
                    $configuration->payfast_percent_bps,
                    $configuration->payfast_fixed_fee_cents,
                    $configuration->whatsapp_per_order_cents
                )),
            ],
            [8000, 9700, 53000]
        );

        return $this->success($data);
    }

    public function adminFinancials(): array {
        $db = Database::getConnection();
        $summary = $db->query(
            "SELECT COUNT(*) AS paid_orders,
                    COALESCE(SUM(o.base_subtotal), 0) AS restaurant_base_value,
                    COALESCE(SUM(o.commission_gross_amount), 0) AS commission_gross,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN GREATEST(0, o.subtotal + o.delivery_fee)
                        ELSE GREATEST(0, o.subtotal + o.delivery_fee - o.locked_discount
                            - (o.loyalty_points_redeemed - o.loyalty_points_refunded))
                    END), 0) AS customer_order_value,
                    COALESCE(SUM(p.payfast_fee_reported), 0) AS payfast_fees_reported,
                    COALESCE(SUM(p.payfast_fee_estimate), 0) AS payfast_fees_estimated,
                    COALESCE(SUM(o.commission_whatsapp_cost_estimate), 0) AS whatsapp_cost_estimate,
                    COALESCE(SUM(o.commission_email_cost_estimate), 0) AS email_cost_estimate
             FROM orders o
             JOIN payments p ON p.order_id = o.id
             WHERE p.status = 'success' AND o.commission_status = 'active'"
        )->fetch();

        $items = $db->query(
            "SELECT oi.product_id, oi.product_name, oi.commission_rate_bps, o.pricing_mode,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN oi.pricing_base_line_total
                        ELSE (oi.quantity - oi.free_quantity) * oi.base_unit_price
                    END), 0) AS restaurant_base_value,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN oi.pricing_recovery_line_amount
                        ELSE (oi.quantity - oi.free_quantity) * oi.commission_unit_amount
                    END), 0) AS commission_gross
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN payments p ON p.order_id = o.id
             WHERE p.status = 'success' AND o.commission_status = 'active'
               AND oi.base_unit_price IS NOT NULL AND oi.commission_unit_amount IS NOT NULL
             GROUP BY oi.product_id, oi.product_name, oi.commission_rate_bps, o.pricing_mode
             ORDER BY commission_gross DESC, oi.product_name ASC
             LIMIT 100"
        )->fetchAll();

        $orders = $db->query(
            "SELECT o.id, o.status, o.created_at, o.commission_rate_bps,
                    o.base_subtotal, o.commission_gross_amount,
                    CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN GREATEST(0, o.subtotal + o.delivery_fee)
                        ELSE GREATEST(0, o.subtotal + o.delivery_fee - o.locked_discount
                            - (o.loyalty_points_redeemed - o.loyalty_points_refunded))
                    END AS customer_order_value,
                    p.status AS payment_status, p.payfast_fee_reported,
                    p.payfast_fee_estimate, o.commission_whatsapp_cost_estimate,
                    o.commission_email_cost_estimate
             FROM orders o
             LEFT JOIN payments p ON p.order_id = o.id
             WHERE o.commission_status = 'active'
             ORDER BY o.id DESC
             LIMIT 100"
        )->fetchAll();

        return $this->success([
            'paid_orders' => (int) $summary['paid_orders'],
            'restaurant_base_value' => (string) $summary['restaurant_base_value'],
            'commission_gross' => (string) $summary['commission_gross'],
            'customer_order_value' => (string) $summary['customer_order_value'],
            'payfast_fees_reported' => (string) $summary['payfast_fees_reported'],
            'payfast_fees_estimated' => (string) $summary['payfast_fees_estimated'],
            'whatsapp_cost_estimate' => (string) $summary['whatsapp_cost_estimate'],
            'email_cost_estimate' => (string) $summary['email_cost_estimate'],
            'commission_by_item' => $items,
            'recent_orders' => $orders,
            'profit_note' => 'Commission is gross item-price uplift, not profit. Payment fees and recorded API-cost estimates are reported separately.',
        ]);
    }

    public function adminHistory(): array {
        $statement = Database::getConnection()->query(
            'SELECT h.revision, h.reason, h.created_at, u.name AS admin_name
             FROM commission_configuration_history h
             LEFT JOIN users u ON u.id = h.admin_user_id
             ORDER BY h.revision DESC
             LIMIT 50'
        );
        return $this->success($statement->fetchAll());
    }

    public function updateConfiguration(array $input, int $adminUserId): array {
        $expectedRevision = filter_var($input['expected_revision'] ?? null, FILTER_VALIDATE_INT);
        if ($expectedRevision === false || $expectedRevision < 1) {
            return $this->failure('A valid expected commission revision is required.');
        }

        $rateBps = filter_var($input['commission_rate_bps'] ?? null, FILTER_VALIDATE_INT);
        $enabled = filter_var($input['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($rateBps === false || $rateBps < 0 || $rateBps >= 10000 || $enabled === null) {
            return $this->failure('Enter a commission percentage below 100% and choose whether commission is enabled.');
        }

        $referenceCents = array_key_exists('reference_base_subtotal', $input)
            ? self::moneyToCents($input['reference_base_subtotal'])
            : null;
        $fixedFeeCents = array_key_exists('payfast_fixed_fee', $input)
            ? self::moneyToCents($input['payfast_fixed_fee'])
            : null;
        $whatsappCents = array_key_exists('whatsapp_per_order', $input)
            ? self::moneyToCents($input['whatsapp_per_order'])
            : null;
        $emailCents = array_key_exists('email_cost', $input)
            ? self::moneyToCents($input['email_cost'])
            : null;
        $payfastPercentBps = array_key_exists('payfast_percent_bps', $input)
            ? filter_var($input['payfast_percent_bps'], FILTER_VALIDATE_INT)
            : null;
        if (($referenceCents !== null && $referenceCents <= 0)
            || (array_key_exists('reference_base_subtotal', $input) && $referenceCents === null)
            || (array_key_exists('payfast_fixed_fee', $input) && $fixedFeeCents === null)
            || (array_key_exists('whatsapp_per_order', $input) && $whatsappCents === null)
            || (array_key_exists('email_cost', $input) && $emailCents === null)
            || ($payfastPercentBps !== null
                && ($payfastPercentBps === false || $payfastPercentBps < 0 || $payfastPercentBps >= 10000))) {
            return $this->failure('Enter valid non-negative payment-cost assumptions and a positive reference subtotal.');
        }
        $pricingModeInput = $input['pricing_mode'] ?? null;
        if ($pricingModeInput !== null && !in_array($pricingModeInput, [
            BasketPricingService::MODE_FLAT_COMMISSION,
            BasketPricingService::MODE_BASKET_COST_RECOVERY,
        ], true)) {
            return $this->failure('Choose either flat commission or basket-level cost recovery.');
        }

        $reason = $input['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '' || strlen(trim($reason)) > 500) {
            return $this->failure('A reason of 1 to 500 characters is required for the configuration history.');
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $current = $this->currentConfiguration(true);
            if ($current->revision !== $expectedRevision) {
                $db->rollBack();
                return $this->failure('Commission configuration changed. Reload the current revision before saving.');
            }
            if ($current->revision >= 4294967295) {
                $db->rollBack();
                return $this->failure('Commission configuration revision limit has been reached.');
            }

            $before = $this->configurationData($current);
            $pricingMode = $pricingModeInput ?? $current->pricing_mode;
            $nextRevision = $current->revision + 1;
            $update = $db->prepare(
                'UPDATE commission_configurations
                 SET revision = ?, status = ?, pricing_mode = ?, commission_rate_bps = ?, reference_base_subtotal = ?,
                     payfast_percent_bps = ?, payfast_fixed_fee = ?, whatsapp_per_order = ?, email_cost = ?,
                     source_label = ?, source_notes = ?, updated_by = ?
                 WHERE id = 1'
            );
            $update->execute([
                $nextRevision,
                $enabled ? 'active' : 'draft',
                $pricingMode,
                $rateBps,
                self::formatCents($referenceCents ?? $current->reference_base_subtotal_cents),
                $payfastPercentBps ?? $current->payfast_percent_bps,
                self::formatCents($fixedFeeCents ?? $current->payfast_fixed_fee_cents),
                self::formatCents($whatsappCents ?? $current->whatsapp_per_order_cents),
                self::formatCents($emailCents ?? $current->email_cost_cents),
                'admin_configured',
                'Commission percentage set directly by an administrator; operational costs are tracked separately.',
                $adminUserId > 0 ? $adminUserId : null,
            ]);

            $updated = $this->currentConfiguration();
            $after = $this->configurationData($updated);
            $history = $db->prepare(
                'INSERT INTO commission_configuration_history
                    (revision, admin_user_id, reason, before_json, after_json)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $history->execute([
                $nextRevision,
                $adminUserId > 0 ? $adminUserId : null,
                trim($reason),
                json_encode($before, JSON_THROW_ON_ERROR),
                json_encode($after, JSON_THROW_ON_ERROR),
            ]);

            $db->commit();
            return $this->adminConfiguration();
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }

    private function configurationData(CommissionConfiguration $configuration): array {
        return [
            'revision' => $configuration->revision,
            'status' => $configuration->status,
            'pricing_mode' => $configuration->pricing_mode,
            'commission_rate_bps' => $configuration->commission_rate_bps,
            'reference_base_subtotal' => self::formatCents($configuration->reference_base_subtotal_cents),
            'payfast_percent_bps' => $configuration->payfast_percent_bps,
            'payfast_fixed_fee' => self::formatCents($configuration->payfast_fixed_fee_cents),
            'whatsapp_per_order' => self::formatCents($configuration->whatsapp_per_order_cents),
            'email_cost' => self::formatCents($configuration->email_cost_cents),
            'source_label' => $configuration->source_label,
            'source_notes' => $configuration->source_notes,
            'updated_by' => $configuration->updated_by,
        ];
    }

    private static function decimalFactor(int $basisPoints): string {
        $value = number_format($basisPoints / 10000, 4, '.', '');
        return rtrim(rtrim($value, '0'), '.');
    }

    private function success(mixed $data): array {
        return ['success' => true, 'data' => $data, 'error' => null];
    }

    private function failure(string $error): array {
        return ['success' => false, 'data' => null, 'error' => $error];
    }
}