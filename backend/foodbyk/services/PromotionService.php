<?php

class PromotionService {

    public function listActive(): array {
        $promotions = array_values(array_filter(Promotion::findAll(), fn(Promotion $promotion) =>
            $promotion->isActiveAt()
            && $promotion->discount_type !== Promotion::TYPE_FREE_DELIVERY
            && ($promotion->discount_type !== Promotion::TYPE_BUY_ONE_GET_ONE || count($promotion->getTargetProductIds()) === 1)
        ));
        Promotion::attachTargets($promotions);
        $promotions = array_values(array_filter($promotions, static fn(Promotion $promotion) =>
            $promotion->discount_type !== Promotion::TYPE_BUY_ONE_GET_ONE
            || count($promotion->target_product_ids) === 1
        ));
        // Older data may contain overlapping offers created before the admin
        // guard existed. Hide every conflicting offer rather than showing
        // multiple prices/labels for one item or arbitrarily choosing a winner.
        $conflicted = [];
        for ($i = 0; $i < count($promotions); $i++) {
            for ($j = $i + 1; $j < count($promotions); $j++) {
                if ($this->targetsOverlap($promotions[$i], $promotions[$j])) {
                    $conflicted[$promotions[$i]->id] = true;
                    $conflicted[$promotions[$j]->id] = true;
                }
            }
        }
        return $this->success(array_values(array_filter($promotions, static fn(Promotion $promotion) => !isset($conflicted[$promotion->id]))));
    }

    // Pass the calculated discount to the order so its submitted price is retained.
    public function validateAndCalculate(string $code, float $subtotal, array $lineItems = [], float $deliveryFee = 0.0): array {
        $promotion = Promotion::findByCode($code);

        if ($promotion === null) {
            return $this->failure('Invalid promotion code.');
        }
        if ($promotion->discount_type === Promotion::TYPE_FREE_DELIVERY) {
            return $this->failure('Free delivery promotions are no longer available.');
        }
        if (!$promotion->isActiveAt()) {
            return $this->failure('This promotion is not currently active.');
        }

        Promotion::attachTargets([$promotion]);
        if ($promotion->discount_type === Promotion::TYPE_BUY_ONE_GET_ONE
            && count($promotion->target_product_ids) !== 1) {
            return $this->failure('This buy-one-get-one offer is not set up for one menu item. Please contact the business before applying it.');
        }
        if ($this->hasActiveTargetConflict($promotion)) {
            return $this->failure('This promotion overlaps another active offer on a menu item. Please contact the business before applying it.');
        }

        $eligibleNames = $promotion->eligibleProductNames($lineItems);
        $targetIds = array_map('intval', $promotion->target_product_ids);
        $hasEligibleItem = $targetIds === [] || count(array_filter($lineItems, static fn(array $item) =>
            in_array((int) ($item['product_id'] ?? 0), $targetIds, true) && (int) ($item['quantity'] ?? 0) > 0
        )) > 0;
        if (!$hasEligibleItem) {
            return $this->failure('This promotion does not apply to any menu items in your cart.');
        }
        if ($promotion->discount_type === Promotion::TYPE_BUY_ONE_GET_ONE
            && $promotion->freeQuantitiesByCartItem($lineItems) === []) {
            return $this->failure('Add the eligible menu item to your cart to use this buy-one-get-one offer.');
        }

        $discountBasis = array_map(static function (array $item): array {
            $item['paid_quantity'] = (int) ($item['quantity'] ?? 0);
            return $item;
        }, $lineItems);
        $freeQuantitiesByCartItem = $promotion->freeQuantitiesByCartItem($lineItems);
        $discountSubtotal = $subtotal;
        $discount = $promotion->calculateDiscount(max(0.0, $discountSubtotal), $discountBasis, $deliveryFee);
        if ($promotion->discount_type !== Promotion::TYPE_BUY_ONE_GET_ONE && $discount <= 0.0) {
            return $this->failure('This promotion cannot discount the items in your cart.');
        }

        return $this->success([
            'promotion_id' => $promotion->id,
            'discount'     => $discount,
            'promotion_code' => $promotion->code,
            'discount_type' => $promotion->discount_type,
            'discount_value' => $promotion->discount_value,
            'target_product_ids' => $promotion->target_product_ids,
            'target_product_names' => $promotion->target_product_names,
            'eligible_product_names' => $eligibleNames,
            'applied_product_names' => $promotion->appliedProductNames($lineItems),
            'free_quantities_by_cart_item' => $freeQuantitiesByCartItem,
        ]);
    }

    public function validateForCart(int $customerId, string $code): array {
        $items = CartItem::findBy('customer_id', $customerId);
        if ($items === []) return $this->failure('Add menu items to your cart before applying this offer.');
        $products = Product::findByIds(array_map(static fn(CartItem $item): int => $item->product_id, $items));
        $commissionService = new CommissionService();
        $commissionConfiguration = $commissionService->currentConfiguration();
        $lineItems = [];
        $subtotal = 0.0;
        foreach ($items as $item) {
            $product = $products[$item->product_id] ?? null;
            if (!$product || $product->status !== Product::STATUS_ACTIVE || !$product->is_available) {
                return $this->failure('Your cart has an unavailable item. Refresh your cart before applying an offer.');
            }
            $basePriceCents = CommissionService::moneyToCents($product->price);
            if ($basePriceCents === null) return $this->failure('A menu item has an invalid base price.');
            $unitPrice = $commissionService->sellingPriceCents($basePriceCents, $commissionConfiguration) / 100
                + $item->getCustomizationTotal();
            $subtotal += $unitPrice * $item->quantity;
            $lineItems[] = [
                'cart_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $product->name,
                'quantity' => $item->quantity,
                'unit_price' => $unitPrice,
            ];
        }
        $result = $this->validateAndCalculate($code, round($subtotal, 2), $lineItems, 0.0);
        if (!$result['success']) return $result;
        return $this->success([
            'code' => $result['data']['promotion_code'],
            'discount' => $result['data']['discount'],
            'discount_type' => $result['data']['discount_type'],
            'applied_product_names' => $result['data']['applied_product_names'],
            'free_quantities_by_cart_item' => $result['data']['free_quantities_by_cart_item'],
        ]);
    }

    // Recalculate against the order's current items when staff adjust it.
    public function revalidateForOrder(Order $order): array {
        if ($order->promotion_id === null) {
            return $this->success(['discount' => 0.0]);
        }

        $promotion = Promotion::findById($order->promotion_id);
        if ($promotion === null || !$promotion->isActiveAt()) {
            // An expired promotion does not prevent staff from confirming the order.
            return $this->success(['discount' => 0.0, 'note' => 'Promotion expired before confirmation.']);
        }
        Promotion::attachTargets([$promotion]);
        if ($promotion->discount_type === Promotion::TYPE_BUY_ONE_GET_ONE
            && count($promotion->target_product_ids) !== 1) {
            return $this->failure('This buy-one-get-one offer must target exactly one menu item before the order can be adjusted.');
        }
        if ($promotion->discount_type === Promotion::TYPE_FREE_DELIVERY) {
            return $this->success(['discount' => 0.0, 'note' => 'Delivery promotions are disabled while orders are collection only.']);
        }

        $lineItems = array_map(fn(OrderItem $item) => [
            'product_id' => $item->product_id,
            'quantity'   => $item->quantity,
            'paid_quantity' => max(0, $item->quantity - $item->free_quantity),
            'free_quantity' => $item->free_quantity,
            'unit_price' => $item->unit_price,
        ], $order->getItems());

        // Use the explicit free-unit snapshot. This keeps legacy BOGO orders
        // stable and avoids guessing from the total fulfilled quantity.
        if ($promotion->discount_type === Promotion::TYPE_BUY_ONE_GET_ONE) {
            $targetId = (int) $promotion->target_product_ids[0];
            $lineItems = array_map(static function (array $item) use ($targetId): array {
                if ($item['product_id'] === $targetId) {
                    $item['quantity'] = $item['free_quantity'];
                    $item['paid_quantity'] = 0;
                }
                unset($item['free_quantity']);
                return $item;
            }, $lineItems);
        }
        $paidSubtotal = $order->subtotal;
        if ($promotion->discount_type === Promotion::TYPE_BUY_ONE_GET_ONE) {
            $paidSubtotal += array_sum(array_map(static fn(array $item): float => (int) $item['free_quantity'] * (float) $item['unit_price'], $lineItems));
        }
        $discount = $promotion->calculateDiscount($paidSubtotal, $lineItems, $order->delivery_fee);

        return $this->success([
            'discount' => $discount,
        ]);
    }

    private function hasActiveTargetConflict(Promotion $promotion): bool {
        $others = array_values(array_filter(Promotion::findAll(), static fn(Promotion $other) =>
            $other->id !== $promotion->id && $other->isActiveAt()
        ));
        if ($others === []) return false;
        Promotion::attachTargets($others);
        foreach ($others as $other) {
            if ($this->targetsOverlap($promotion, $other)) return true;
        }
        return false;
    }

    private function targetsOverlap(Promotion $left, Promotion $right): bool {
        if ($left->target_product_ids === [] || $right->target_product_ids === []) return true;
        return array_intersect($left->target_product_ids, $right->target_product_ids) !== [];
    }

    private function success(mixed $data): array {
        return ['success' => true, 'data' => $data, 'error' => null];
    }

    private function failure(string $error): array {
        return ['success' => false, 'data' => null, 'error' => $error];
    }
}
