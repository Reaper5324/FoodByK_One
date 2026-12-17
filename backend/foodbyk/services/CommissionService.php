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

    // Shared cent-safe rounding for embedded menu commission and historical orders.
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
        return intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1);
    }

    public function currentConfiguration(bool $lockForUpdate = false): CommissionConfiguration {
        $configuration = CommissionConfiguration::current($lockForUpdate);
        if (!$configuration) {
            throw new RuntimeException('Commission configuration is missing. Apply the commission database migration.');
        }
        return $configuration;
    }

    public function sellingPriceCents(int $basePriceCents, CommissionConfiguration $configuration): int {
        if ($configuration->status === 'active'
            && $configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY) {
            return self::calculateSellingPriceCents($basePriceCents, $configuration->commission_rate_bps);
        }
        return $basePriceCents;
    }

    public function adminConfiguration(): array {
        $configuration = $this->currentConfiguration();
        $data = $this->configurationData($configuration);
        $data['enabled'] = $configuration->status === 'active';
        $data['pricing_mode'] = $configuration->pricing_mode;
        $data['payfast_percent'] = number_format($configuration->payfast_percent_bps / 100, 2, '.', '');
        $data['embedded_menu_rate_bps'] = $configuration->commission_rate_bps;
        $data['embedded_menu_rate_percent'] = number_format($configuration->commission_rate_bps / 100, 2, '.', '');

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
            [9700, 15000, 25000, 53000]
        );
        $data['hybrid_pricing_examples'] = array_map(
            static function (int $baseCents) use ($configuration): array {
                $menuSubtotalCents = self::calculateSellingPriceCents(
                    $baseCents,
                    $configuration->commission_rate_bps
                );
                $targetTotalCents = BasketPricingService::customerTotalCents(
                    $baseCents,
                    $configuration->payfast_percent_bps,
                    $configuration->payfast_fixed_fee_cents,
                    $configuration->whatsapp_per_order_cents
                );
                $serviceFeeCents = max(0, $targetTotalCents - $menuSubtotalCents);
                return [
                    'base_subtotal' => self::formatCents($baseCents),
                    'menu_subtotal' => self::formatCents($menuSubtotalCents),
                    'service_fee' => self::formatCents($serviceFeeCents),
                    'customer_total' => self::formatCents($menuSubtotalCents + $serviceFeeCents),
                ];
            },
            [9700, 15000, 25000, 53000]
        );

        return $this->success($data);
    }

    public function adminFinancials(): array {
        $db = Database::getConnection();
        $summary = $db->query(
            "SELECT COUNT(*) AS paid_orders,
                    COALESCE(SUM(o.base_subtotal), 0) AS restaurant_base_value,
                    COALESCE(SUM(o.commission_gross_amount), 0) AS commission_gross,
                    COALESCE(SUM(o.service_fee_amount), 0) AS service_fees_collected,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN GREATEST(0, o.subtotal + COALESCE(o.service_fee_amount, 0) + o.delivery_fee)
                        ELSE GREATEST(0, o.subtotal + o.delivery_fee - o.locked_discount
                            - (o.loyalty_points_redeemed - o.loyalty_points_refunded))
                    END), 0) AS customer_order_value,
                    COALESCE(SUM(p.payfast_fee_reported), 0) AS payfast_fees_reported,
                    COALESCE(SUM(p.payfast_fee_estimate), 0) AS payfast_fees_estimated,
                    COALESCE(SUM(o.commission_whatsapp_cost_estimate), 0) AS whatsapp_cost_estimate,
                    COALESCE(SUM(o.commission_email_cost_estimate), 0) AS email_cost_estimate,
                    COALESCE(SUM(COALESCE(r.completed_refund_cents, 0)), 0) / 100 AS refunds_completed,
                    COALESCE(SUM(COALESCE(r.pending_refund_cents, 0)), 0) / 100 AS refunds_pending,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN GREATEST(0, o.subtotal + COALESCE(o.service_fee_amount, 0) + o.delivery_fee)
                        ELSE GREATEST(0, o.subtotal + o.delivery_fee - o.locked_discount
                            - (o.loyalty_points_redeemed - o.loyalty_points_refunded))
                    END), 0) AS customer_order_value_gross,
                    COALESCE(SUM(GREATEST(0,
                        CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                            THEN o.subtotal + COALESCE(o.service_fee_amount, 0) + o.delivery_fee
                            ELSE o.subtotal + o.delivery_fee - o.locked_discount
                                - (o.loyalty_points_redeemed - o.loyalty_points_refunded)
                        END - COALESCE(r.completed_refund_cents, 0) / 100
                    )), 0) AS customer_value_after_completed_refunds
             FROM orders o
             JOIN payments p ON p.order_id = o.id
             LEFT JOIN (
                SELECT payment_id,
                       SUM(CASE WHEN status = 'completed' THEN amount_cents ELSE 0 END) AS completed_refund_cents,
                       SUM(CASE WHEN status IN ('pending', 'submitted') THEN amount_cents ELSE 0 END) AS pending_refund_cents
                FROM payment_refunds GROUP BY payment_id
             ) r ON r.payment_id = p.id
             WHERE p.status = 'success' AND o.commission_status = 'active'"
        )->fetch();

        // WhatsApp/email snapshots are per submitted order, whether payment
        // later succeeds or fails. They remain estimates, not measured costs.
        $submittedCostEstimates = $db->query(
            "SELECT COUNT(*) AS submitted_orders,
                    COALESCE(SUM(commission_whatsapp_cost_estimate), 0) AS whatsapp_cost_estimate,
                    COALESCE(SUM(commission_email_cost_estimate), 0) AS email_cost_estimate
             FROM orders WHERE commission_status = 'active'"
        )->fetch();

        $monthly = $db->query(
            "SELECT COUNT(*) AS paid_orders_this_month
             FROM orders o
             JOIN payments p ON p.order_id = o.id
             WHERE p.status = 'success'
               AND o.commission_status = 'active'
               AND o.created_at >= DATE_FORMAT(CURRENT_TIMESTAMP, '%Y-%m-01')
               AND o.created_at < DATE_ADD(DATE_FORMAT(CURRENT_TIMESTAMP, '%Y-%m-01'), INTERVAL 1 MONTH)"
        )->fetch();
        $monthlyOverheadCents = 36200;
        $paidOrdersThisMonth = (int) $monthly['paid_orders_this_month'];
        $overheadPerOrderCents = $paidOrdersThisMonth > 0
            ? intdiv($monthlyOverheadCents + $paidOrdersThisMonth - 1, $paidOrdersThisMonth)
            : $monthlyOverheadCents;

        $items = $db->query(
            "SELECT oi.product_id, oi.product_name, oi.commission_rate_bps, o.pricing_mode,
                    o.pricing_algorithm_version,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN oi.pricing_base_line_total
                        ELSE (oi.quantity - oi.free_quantity) * oi.base_unit_price
                    END), 0) AS restaurant_base_value,
                    COALESCE(SUM(CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN CASE WHEN o.pricing_algorithm_version = 'menu-commission-service-fee-v1'
                            THEN oi.commission_unit_amount * oi.quantity
                            ELSE oi.pricing_recovery_line_amount
                        END
                        ELSE (oi.quantity - oi.free_quantity) * oi.commission_unit_amount
                    END), 0) AS commission_gross
             FROM order_items oi
             JOIN orders o ON o.id = oi.order_id
             JOIN payments p ON p.order_id = o.id
             WHERE p.status = 'success' AND o.commission_status = 'active'
               AND oi.base_unit_price IS NOT NULL AND oi.commission_unit_amount IS NOT NULL
             GROUP BY oi.product_id, oi.product_name, oi.commission_rate_bps, o.pricing_mode, o.pricing_algorithm_version
             ORDER BY commission_gross DESC, oi.product_name ASC
             LIMIT 100"
        )->fetchAll();

        $orders = $db->query(
            "SELECT o.id, o.status, o.created_at, o.pricing_mode, o.pricing_algorithm_version,
                    o.commission_rate_bps, o.base_subtotal, o.commission_gross_amount, o.service_fee_amount,
                    CASE WHEN o.pricing_mode = 'basket_cost_recovery'
                        THEN GREATEST(0, o.subtotal + COALESCE(o.service_fee_amount, 0) + o.delivery_fee)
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
            'submitted_orders' => (int) $submittedCostEstimates['submitted_orders'],
            'restaurant_base_value' => (string) $summary['restaurant_base_value'],
            'commission_gross' => (string) $summary['commission_gross'],
            'commission_gross_before_refunds' => (string) $summary['commission_gross'],
            'customer_order_value' => (string) $summary['customer_order_value_gross'],
            'customer_order_value_gross' => (string) $summary['customer_order_value_gross'],
            'customer_value_after_completed_refunds' => (string) $summary['customer_value_after_completed_refunds'],
            'refunds_completed' => (string) $summary['refunds_completed'],
            'refunds_pending' => (string) $summary['refunds_pending'],
            'payfast_fees_reported' => (string) $summary['payfast_fees_reported'],
            'payfast_fees_estimated' => (string) $summary['payfast_fees_estimated'],
            'whatsapp_cost_estimate' => (string) $submittedCostEstimates['whatsapp_cost_estimate'],
            'email_cost_estimate' => (string) $submittedCostEstimates['email_cost_estimate'],
            'monthly_overhead_assumption' => self::formatCents($monthlyOverheadCents),
            'paid_orders_this_month' => $paidOrdersThisMonth,
            'monthly_overhead_recovery_per_order' => self::formatCents($overheadPerOrderCents),
            'estimated_net_transaction_contribution' => self::formatCents(max(0,
                (self::moneyToCents((string) $summary['commission_gross']) ?? 0)
                - (self::moneyToCents((string) $summary['payfast_fees_reported']) ?? 0)
                - (self::moneyToCents((string) $summary['payfast_fees_estimated']) ?? 0)
                - (self::moneyToCents((string) $submittedCostEstimates['whatsapp_cost_estimate']) ?? 0)
                - (self::moneyToCents((string) $submittedCostEstimates['email_cost_estimate']) ?? 0)
            )),
            'commission_by_item' => $items,
            'recent_orders' => $orders,
            'profit_note' => 'Gross base value and commission are pre-refund snapshots, not restaurant settlement or platform profit. Completed and pending refunds are listed separately. PayFast costs are reported or estimated; WhatsApp/email values are launch-assumption estimates per submitted order, not verified sends or billed expenses. Monthly overhead is excluded.',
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

        $enabled = filter_var($input['enabled'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            return $this->failure('Choose whether basket cost recovery is enabled.');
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
        $embeddedMenuRateBps = array_key_exists('embedded_menu_rate_bps', $input)
            ? filter_var($input['embedded_menu_rate_bps'], FILTER_VALIDATE_INT)
            : null;
        if (($referenceCents !== null && $referenceCents <= 0)
            || (array_key_exists('reference_base_subtotal', $input) && $referenceCents === null)
            || (array_key_exists('payfast_fixed_fee', $input) && $fixedFeeCents === null)
            || (array_key_exists('whatsapp_per_order', $input) && $whatsappCents === null)
            || (array_key_exists('email_cost', $input) && $emailCents === null)
            || ($payfastPercentBps !== null
                && ($payfastPercentBps === false || $payfastPercentBps < 0 || $payfastPercentBps >= 10000))
            || ($embeddedMenuRateBps !== null
                && ($embeddedMenuRateBps === false || $embeddedMenuRateBps < 0 || $embeddedMenuRateBps >= 10000))) {
            return $this->failure('Enter valid non-negative payment-cost assumptions and a positive reference subtotal.');
        }
        $pricingModeInput = $input['pricing_mode'] ?? null;
        if ($pricingModeInput !== null && $pricingModeInput !== BasketPricingService::MODE_BASKET_COST_RECOVERY) {
            return $this->failure('Hybrid menu pricing with basket-level service-fee recovery is the supported pricing mode.');
        }
        if (array_key_exists('commission_rate_bps', $input)) {
            return $this->failure('Use embedded_menu_rate_bps to configure the commission included in menu prices.');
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
            $nextPayfastPercentBps = $payfastPercentBps ?? $current->payfast_percent_bps;
            $nextEmbeddedMenuRateBps = $embeddedMenuRateBps ?? $current->commission_rate_bps;
            $maximumEmbeddedRateBps = intdiv($nextPayfastPercentBps * 10000, 10000 - $nextPayfastPercentBps);
            if ($nextEmbeddedMenuRateBps > $maximumEmbeddedRateBps) {
                $db->rollBack();
                return $this->failure('The embedded menu rate must not exceed the grossed-up PayFast percentage assumption.');
            }

            $before = $this->configurationData($current);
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
                BasketPricingService::MODE_BASKET_COST_RECOVERY,
                $nextEmbeddedMenuRateBps,
                self::formatCents($referenceCents ?? $current->reference_base_subtotal_cents),
                $payfastPercentBps ?? $current->payfast_percent_bps,
                self::formatCents($fixedFeeCents ?? $current->payfast_fixed_fee_cents),
                self::formatCents($whatsappCents ?? $current->whatsapp_per_order_cents),
                self::formatCents($emailCents ?? $current->email_cost_cents),
                'admin_configured',
                'Menu commission is embedded at the item level and residual order costs appear as a service fee; provider charges remain estimates until verified against settlement.',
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
            'embedded_menu_rate_bps' => $configuration->commission_rate_bps,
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
