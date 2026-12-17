<?php

final class BasketPricingService {

    public const MODE_FLAT_COMMISSION = 'flat_commission';
    public const MODE_BASKET_COST_RECOVERY = 'basket_cost_recovery';
    public const ALGORITHM_VERSION = 'basket-cost-recovery-v1';
    public const HYBRID_ALGORITHM_VERSION = 'menu-commission-service-fee-v1';

    public static function customerTotalCents(
        int $originalPaidSubtotalCents,
        int $payfastPercentBps,
        int $payfastFixedFeeCents,
        int $whatsappCostCents
    ): int {
        if ($originalPaidSubtotalCents < 0 || $payfastPercentBps < 0 || $payfastPercentBps >= 10000
            || $payfastFixedFeeCents < 0 || $whatsappCostCents < 0) {
            throw new InvalidArgumentException('Basket recovery assumptions are outside their supported range.');
        }
        if ($originalPaidSubtotalCents === 0) return 0;
        $denominator = 10000 - $payfastPercentBps;
        $numerator = ($originalPaidSubtotalCents + $payfastFixedFeeCents + $whatsappCostCents) * 10000;
        return intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1);
    }

    /**
     * Price each fulfilled unit after promotions and loyalty have been
     * allocated, then allocate one order-level recovery amount proportionally.
     *
     * @param array<int, array{
     *   cart_item_id:int, product_id:int, product_name:string, quantity:int,
     *   base_unit_price_cents:int, unit_price_cents:int, customizations:array
     * }> $items
     * @param array<int, int> $freeQuantitiesByCartItem
     * @param array<int, int> $eligibleProductIds
     * @return array<string, mixed>
     */
    public function calculate(
        array $items,
        int $promotionDiscountCents,
        string $promotionType,
        array $eligibleProductIds,
        array $freeQuantitiesByCartItem,
        int $loyaltyDiscountCents,
        int $payfastPercentBps,
        int $payfastFixedFeeCents,
        int $whatsappCostCents,
        bool $separateServiceFee = false
    ): array {
        if ($promotionDiscountCents < 0 || $loyaltyDiscountCents < 0
            || $payfastPercentBps < 0 || $payfastPercentBps >= 10000
            || $payfastFixedFeeCents < 0 || $whatsappCostCents < 0) {
            throw new InvalidArgumentException('Basket pricing inputs are outside their supported range.');
        }

        $units = [];
        $originalSubtotalCents = 0;
        $originalMenuBaseCents = 0;
        $costBasisSubtotalCents = 0;
        foreach ($items as $item) {
            $cartItemId = (int) ($item['cart_item_id'] ?? 0);
            $productId = (int) ($item['product_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);
            $unitPriceCents = (int) ($item['unit_price_cents'] ?? -1);
            $basePriceCents = (int) ($item['base_unit_price_cents'] ?? -1);
            $costBasisUnitCents = (int) ($item['cost_basis_unit_price_cents'] ?? $basePriceCents);
            if ($cartItemId <= 0 || $productId <= 0 || $quantity <= 0
                || $unitPriceCents < 0 || $basePriceCents < 0 || $costBasisUnitCents < 0
                || $costBasisUnitCents > $unitPriceCents) {
                throw new InvalidArgumentException('Basket contains an invalid menu item.');
            }

            $freeQuantity = (int) ($freeQuantitiesByCartItem[$cartItemId] ?? 0);
            if ($freeQuantity < 0 || $freeQuantity > $quantity) {
                throw new InvalidArgumentException('Basket contains an invalid promotional quantity.');
            }
            $fulfilledQuantity = $quantity + $freeQuantity;
            $originalSubtotalCents += $unitPriceCents * $quantity;
            $originalMenuBaseCents += $basePriceCents * $quantity;
            $costBasisSubtotalCents += $costBasisUnitCents * $quantity;
            for ($unit = 0; $unit < $fulfilledQuantity; $unit++) {
                $isFree = $unit >= $quantity;
                $units[] = [
                    'cart_item_id' => $cartItemId,
                    'product_id' => $productId,
                    'product_name' => (string) ($item['product_name'] ?? ''),
                    'base_unit_price_cents' => $basePriceCents,
                    'cost_basis_unit_price_cents' => $costBasisUnitCents,
                    'original_unit_price_cents' => $unitPriceCents,
                    'discounted_unit_price_cents' => $isFree ? 0 : $unitPriceCents,
                    'promotion_discount_cents' => $isFree ? $unitPriceCents : 0,
                    'loyalty_discount_cents' => 0,
                    'recovery_unit_cents' => 0,
                    'customizations' => $item['customizations'] ?? [],
                    'is_free' => $isFree,
                ];
            }
        }

        if ($units === []) {
            throw new InvalidArgumentException('Basket is empty.');
        }

        if ($promotionType !== Promotion::TYPE_BUY_ONE_GET_ONE && $promotionDiscountCents > 0) {
            $eligible = [];
            $weights = [];
            foreach ($units as $index => $unit) {
                if ($unit['is_free']) continue;
                if ($eligibleProductIds !== [] && !in_array($unit['product_id'], $eligibleProductIds, true)) continue;
                $eligible[] = $index;
                $weights[] = $unit['original_unit_price_cents'];
            }
            $discount = min($promotionDiscountCents, array_sum($weights));
            foreach ($this->allocate($discount, $weights) as $position => $amount) {
                $index = $eligible[$position];
                $units[$index]['discounted_unit_price_cents'] -= $amount;
                $units[$index]['promotion_discount_cents'] += $amount;
            }
            if ($discount !== $promotionDiscountCents) {
                throw new RuntimeException('Promotion discount exceeds its eligible item value.');
            }
        }

        $loyaltyWeights = [];
        $loyaltyIndices = [];
        foreach ($units as $index => $unit) {
            if (!$unit['is_free'] && $unit['discounted_unit_price_cents'] > 0) {
                $loyaltyIndices[] = $index;
                $loyaltyWeights[] = $unit['discounted_unit_price_cents'];
            }
        }
        $loyaltyDiscountCents = min($loyaltyDiscountCents, array_sum($loyaltyWeights));
        foreach ($this->allocate($loyaltyDiscountCents, $loyaltyWeights) as $position => $amount) {
            $index = $loyaltyIndices[$position];
            $units[$index]['discounted_unit_price_cents'] -= $amount;
            $units[$index]['loyalty_discount_cents'] = $amount;
        }

        $discountedSubtotalCents = array_sum(array_column($units, 'discounted_unit_price_cents'));
        $originalPaidSubtotalCents = $separateServiceFee ? $costBasisSubtotalCents : $originalSubtotalCents;
        $grossCustomerTotalCents = self::customerTotalCents(
            $originalPaidSubtotalCents,
            $payfastPercentBps,
            $payfastFixedFeeCents,
            $whatsappCostCents
        );
        $recoveryCents = $grossCustomerTotalCents - $originalPaidSubtotalCents;
        $effectivePromotionDiscountCents = $promotionType === Promotion::TYPE_BUY_ONE_GET_ONE
            ? 0
            : $promotionDiscountCents;
        $targetAfterDiscountsCents = max(
            0,
            $grossCustomerTotalCents - $effectivePromotionDiscountCents - $loyaltyDiscountCents
        );
        $serviceFeeCents = 0;
        if ($separateServiceFee) {
            $serviceFeeCents = max(0, $targetAfterDiscountsCents - $discountedSubtotalCents);
        }

        if (!$separateServiceFee) {
            // Legacy basket orders keep their historical item-level allocation.
            $recoveryWeights = array_map(
                static fn(array $unit): int => $unit['is_free'] ? 0 : $unit['original_unit_price_cents'],
                $units
            );
            foreach ($this->allocate($recoveryCents, $recoveryWeights) as $index => $amount) {
                $units[$index]['recovery_unit_cents'] = $amount;
            }
        }

        $slicesByCartItem = [];
        foreach ($units as $unit) {
            $finalUnitCents = $unit['is_free']
                ? 0
                : $unit['discounted_unit_price_cents'] + $unit['recovery_unit_cents'];
            $groupKey = implode(':', [
                $unit['cart_item_id'],
                (int) $unit['is_free'],
                $finalUnitCents,
                $unit['discounted_unit_price_cents'],
                $unit['recovery_unit_cents'],
                $unit['promotion_discount_cents'],
                $unit['loyalty_discount_cents'],
            ]);
            if (!isset($slicesByCartItem[$unit['cart_item_id']][$groupKey])) {
                $slicesByCartItem[$unit['cart_item_id']][$groupKey] = [
                    'cart_item_id' => $unit['cart_item_id'],
                    'product_id' => $unit['product_id'],
                    'product_name' => $unit['product_name'],
                    'quantity' => 0,
                    'free_quantity' => 0,
                    'unit_price_cents' => $finalUnitCents,
                    'base_unit_price_cents' => $unit['base_unit_price_cents'],
                    'cost_basis_unit_price_cents' => $unit['cost_basis_unit_price_cents'],
                    'original_unit_price_cents' => $unit['original_unit_price_cents'],
                    'discounted_unit_price_cents' => $unit['discounted_unit_price_cents'],
                    'promotion_discount_unit_cents' => $unit['promotion_discount_cents'],
                    'loyalty_discount_unit_cents' => $unit['loyalty_discount_cents'],
                    'recovery_unit_cents' => $unit['recovery_unit_cents'],
                    'customizations' => $unit['customizations'],
                ];
            }
            $slice = &$slicesByCartItem[$unit['cart_item_id']][$groupKey];
            $slice['quantity']++;
            if ($unit['is_free']) $slice['free_quantity']++;
            unset($slice);
        }

        $slices = [];
        $lineTotals = [];
        $allocatedRecoveryCents = 0;
        foreach ($slicesByCartItem as $cartItemSlices) {
            foreach ($cartItemSlices as $slice) {
                $quantity = $slice['quantity'];
                $finalLineCents = $slice['unit_price_cents'] * $quantity;
                $recoveryLineCents = $slice['recovery_unit_cents'] * $quantity;
                $allocatedRecoveryCents += $recoveryLineCents;
                $lineTotals[$slice['cart_item_id']] = ($lineTotals[$slice['cart_item_id']] ?? 0) + $finalLineCents;
                $slices[] = $slice + [
                    'line_total_cents' => $finalLineCents,
                    'base_line_total_cents' => $slice['base_unit_price_cents'] * $quantity,
                    'original_line_total_cents' => $slice['original_unit_price_cents'] * $quantity,
                    'discounted_line_total_cents' => $slice['discounted_unit_price_cents'] * $quantity,
                    'discount_line_total_cents' => ($slice['promotion_discount_unit_cents'] + $slice['loyalty_discount_unit_cents']) * $quantity,
                    'recovery_line_cents' => $recoveryLineCents,
                ];
            }
        }

        $customerTotalCents = array_sum(array_column($slices, 'line_total_cents'));
        if ($separateServiceFee) {
            $customerTotalCents += $serviceFeeCents;
        }
        $expectedCustomerTotalCents = $separateServiceFee
            ? $discountedSubtotalCents + $serviceFeeCents
            : $grossCustomerTotalCents - $effectivePromotionDiscountCents - $loyaltyDiscountCents;
        if ($customerTotalCents !== $expectedCustomerTotalCents
            || (!$separateServiceFee && $allocatedRecoveryCents !== $recoveryCents)) {
            throw new LogicException('Basket allocation did not reconcile to the calculated customer total.');
        }

        return [
            'algorithm_version' => $separateServiceFee ? self::HYBRID_ALGORITHM_VERSION : self::ALGORITHM_VERSION,
            'slices' => $slices,
            'line_totals_cents' => $lineTotals,
            'original_subtotal_cents' => $originalSubtotalCents,
            'base_subtotal_cents' => $separateServiceFee ? $costBasisSubtotalCents : $originalMenuBaseCents,
            'discounted_subtotal_cents' => $discountedSubtotalCents,
            'discounted_base_subtotal_cents' => $separateServiceFee
                ? max(0, $costBasisSubtotalCents - $effectivePromotionDiscountCents - $loyaltyDiscountCents)
                : $discountedSubtotalCents,
            'promotion_discount_cents' => $promotionDiscountCents,
            'loyalty_discount_cents' => $loyaltyDiscountCents,
            'recovery_cents' => $recoveryCents,
            'service_fee_cents' => $serviceFeeCents,
            'embedded_commission_cents' => array_sum(array_map(
                static fn(array $unit): int => $unit['is_free']
                    ? 0
                    : $unit['original_unit_price_cents'] - $unit['cost_basis_unit_price_cents'],
                $units
            )),
            'customer_total_cents' => $customerTotalCents,
        ];
    }

    /**
     * @param int[] $weights
     * @return int[]
     */
    private function allocate(int $amount, array $weights): array {
        if ($amount < 0) throw new InvalidArgumentException('Allocation amount cannot be negative.');
        $totalWeight = array_sum($weights);
        if ($weights === []) {
            if ($amount !== 0) throw new RuntimeException('Cannot allocate a positive amount over an empty basket.');
            return [];
        }
        if ($totalWeight <= 0) {
            if ($amount !== 0) throw new RuntimeException('Cannot allocate a positive amount over zero-value items.');
            return array_fill(0, count($weights), 0);
        }

        $allocations = [];
        $remainders = [];
        $allocated = 0;
        foreach ($weights as $index => $weight) {
            if ($weight < 0) throw new InvalidArgumentException('Allocation weights cannot be negative.');
            [$share, $remainder] = $this->multiplyDivideRemainder($amount, $weight, $totalWeight);
            $allocations[$index] = $share;
            $remainders[$index] = $remainder;
            $allocated += $share;
        }
        $remaining = $amount - $allocated;
        $order = array_keys($weights);
        usort($order, static fn(int $left, int $right): int =>
            ($remainders[$right] <=> $remainders[$left]) ?: ($left <=> $right)
        );
        for ($index = 0; $index < $remaining; $index++) {
            $allocations[$order[$index]]++;
        }
        ksort($allocations);
        return array_values($allocations);
    }

    /** Returns floor(a*b/divisor) and its remainder without multiplying a*b. */
    private function multiplyDivideRemainder(int $a, int $b, int $divisor): array {
        if ($a < 0 || $b < 0 || $divisor <= 0 || $b > $divisor) {
            throw new InvalidArgumentException('Invalid proportional allocation inputs.');
        }
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($a)) as $bit) {
            $quotient *= 2;
            $intermediate = ($remainder * 2) + ($bit === '1' ? $b : 0);
            $quotient += intdiv($intermediate, $divisor);
            $remainder = $intermediate % $divisor;
        }
        return [$quotient, $remainder];
    }

}
