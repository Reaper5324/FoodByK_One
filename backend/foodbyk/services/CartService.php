<?php

class CartService {

    public function addItem(int $customerId, int $productId, mixed $quantity = 1, array $optionIds = []): array {
        if ($customerId <= 0 || $productId <= 0) return $this->failure('Invalid request.');
        $quantity = InputValidator::positiveInteger($quantity);
        if ($quantity === null) return $this->failure('Quantity must be a whole number of at least 1.');
        $settings = BusinessSettings::current();
        if ($quantity > $settings->max_item_quantity) return $this->failure('You can add up to ' . $settings->max_item_quantity . ' of the same menu item.');

        return $this->withCustomerLock($customerId, function (PDO $db) use ($customerId, $productId, $quantity, $optionIds): array {
            $settings = BusinessSettings::current();
            $productLock = $db->prepare(
                'SELECT id FROM products WHERE id = ? AND status = ? AND is_available = 1 FOR UPDATE'
            );
            $productLock->execute([$productId, Product::STATUS_ACTIVE]);
            if (!$productLock->fetchColumn()) return $this->failure('This item is not available.');

            $selectedOptions = (new ProductOptionService())->resolveSelection($productId, $optionIds);
            if (!$selectedOptions['success']) return $selectedOptions;
            $customizations = $selectedOptions['data'];
            $customizationJson = json_encode($customizations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $customizationHash = hash('sha256', json_encode(array_column($customizations, 'id')));

            $productQuantityQuery = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE customer_id = ? AND product_id = ?');
            $productQuantityQuery->execute([$customerId, $productId]);
            $productQuantity = (int) $productQuantityQuery->fetchColumn();
            if ($productQuantity + $quantity > $settings->max_item_quantity) {
                return $this->failure('You can add up to ' . $settings->max_item_quantity . ' of the same menu item across all customizations.');
            }
            $cartQuantityQuery = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE customer_id = ?');
            $cartQuantityQuery->execute([$customerId]);
            if ((int) $cartQuantityQuery->fetchColumn() + $quantity > $settings->max_cart_items) {
                return $this->failure('Your cart can contain up to ' . $settings->max_cart_items . ' items, including quantities.');
            }

            $existingQuery = $db->prepare('SELECT id FROM cart_items WHERE customer_id = ? AND product_id = ? AND customization_hash = ? FOR UPDATE');
            $existingQuery->execute([$customerId, $productId, $customizationHash]);
            $existingId = $existingQuery->fetchColumn();

            if ($existingId) {
                $stmt = $db->prepare('UPDATE cart_items SET quantity = quantity + ?, customization_json = ? WHERE id = ?');
                if (!$stmt->execute([$quantity, $customizationJson, (int) $existingId])) return $this->failure('Unable to add item to cart.');
                $item = CartItem::findById((int) $existingId);
            } else {
                $stmt = $db->prepare(
                    'INSERT INTO cart_items (customer_id, product_id, quantity, customization_json, customization_hash) VALUES (?, ?, ?, ?, ?)'
                );
                if (!$stmt->execute([$customerId, $productId, $quantity, $customizationJson, $customizationHash])) return $this->failure('Unable to add item to cart.');
                $item = CartItem::findById((int) $db->lastInsertId());
            }
            return $item ? $this->success($this->cartItemData($item)) : $this->failure('Unable to load cart item.');
        });
    }

    public function updateQuantity(int $customerId, int $cartItemId, mixed $quantity): array {
        if ($customerId <= 0) return $this->failure('Invalid customer account.');
        if ($cartItemId <= 0) return $this->failure('Cart item not found.');
        $quantity = InputValidator::positiveInteger($quantity);
        if ($quantity === null) return $this->failure('Quantity must be a whole number of at least 1.');
        return $this->withCustomerLock($customerId, function (PDO $db) use ($customerId, $cartItemId, $quantity): array {
            $settings = BusinessSettings::current();
            $lock = $db->prepare('SELECT id, product_id FROM cart_items WHERE id = ? AND customer_id = ? FOR UPDATE');
            $lock->execute([$cartItemId, $customerId]);
            $lockedRow = $lock->fetch();
            if (!$lockedRow) return $this->failure('Cart item not found.');
            $item = CartItem::findById($cartItemId);
            if ($quantity > $item->quantity && $quantity > $settings->max_item_quantity) {
                return $this->failure('You can add up to ' . $settings->max_item_quantity . ' of the same menu item.');
            }
            // Allow reductions even when an administrator has since lowered a
            // limit below the customer's current cart quantity.
            if ($quantity <= $item->quantity) {
                $item->quantity = $quantity;
                return $item->save() ? $this->success($this->cartItemData($item)) : $this->failure('Unable to update cart.');
            }
            $otherItems = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE customer_id = ? AND product_id = ? AND id <> ?');
            $otherItems->execute([$customerId, (int) $lockedRow['product_id'], $cartItemId]);
            if ((int) $otherItems->fetchColumn() + $quantity > $settings->max_item_quantity) {
                return $this->failure('You can add up to ' . $settings->max_item_quantity . ' of the same menu item across all customizations.');
            }
            $otherCartItems = $db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM cart_items WHERE customer_id = ? AND id <> ?');
            $otherCartItems->execute([$customerId, $cartItemId]);
            if ((int) $otherCartItems->fetchColumn() + $quantity > $settings->max_cart_items) {
                return $this->failure('Your cart can contain up to ' . $settings->max_cart_items . ' items, including quantities.');
            }
            $item->quantity = $quantity;
            return $item->save() ? $this->success($this->cartItemData($item)) : $this->failure('Unable to update cart.');
        });
    }

    public function removeItem(int $customerId, int $cartItemId): array {
        if ($cartItemId <= 0) return $this->failure('Cart item not found.');
        return $this->withCustomerLock($customerId, function (PDO $db) use ($customerId, $cartItemId): array {
            $lock = $db->prepare('SELECT id FROM cart_items WHERE id = ? AND customer_id = ? FOR UPDATE');
            $lock->execute([$cartItemId, $customerId]);
            if (!$lock->fetchColumn()) return $this->failure('Cart item not found.');
            $item = CartItem::findById($cartItemId);
            return $item->delete() ? $this->success(null) : $this->failure('Unable to remove item.');
        });
    }

    public function view(int $customerId, ?string $promotionCode = null): array {
        $items = CartItem::findBy('customer_id', $customerId);
        $products = Product::findByIds(array_map(static fn(CartItem $item): int => $item->product_id, $items));
        $commissionService = new CommissionService();
        $configuration = $commissionService->currentConfiguration();
        if ($configuration->status === 'active'
            && $configuration->pricing_mode === BasketPricingService::MODE_BASKET_COST_RECOVERY) {
            return $this->viewBasketPriced($items, $products, $configuration, $promotionCode);
        }
        $serializedItems = array_map(static function (CartItem $item) use ($products, $commissionService, $configuration): array {
            $product = $products[$item->product_id] ?? null;
            $basePriceCents = $product ? CommissionService::moneyToCents($product->price) : null;
            $unitPrice = $product && $basePriceCents !== null
                ? $commissionService->sellingPriceCents($basePriceCents, $configuration) / 100 + $item->getCustomizationTotal()
                : $item->unit_price;
            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'name' => $product?->name ?? 'Unavailable menu item',
                'quantity' => $item->quantity,
                'unit_price' => $unitPrice,
                'line_total' => round($unitPrice * $item->quantity, 2),
                'customizations' => $item->customizations,
            ];
        }, $items);
        $total = round(array_sum(array_map(static fn(array $item): float => $item['line_total'], $serializedItems)), 2);
        return $this->success([
            'items' => $serializedItems,
            'total' => $total,
            'item_count' => array_sum(array_map(static fn(array $item): int => $item['quantity'], $serializedItems)),
            'pricing_mode' => $configuration->pricing_mode,
            'limits' => [
                'max_item_quantity' => BusinessSettings::current()->max_item_quantity,
                'max_cart_items' => BusinessSettings::current()->max_cart_items,
            ],
        ]);
    }

    private function viewBasketPriced(
        array $items,
        array $products,
        CommissionConfiguration $configuration,
        ?string $promotionCode
    ): array {
        if ($items === []) {
            return $this->success([
                'items' => [],
                'subtotal' => 0.0,
                'service_fee' => 0.0,
                'total' => 0.0,
                'item_count' => 0,
                'pricing_mode' => BasketPricingService::MODE_BASKET_COST_RECOVERY,
                'pricing_disclosure' => 'Menu prices include a ' . number_format($configuration->commission_rate_bps / 100, 2)
                    . '% order-cost component. Any remaining service fee is calculated for the basket and shown before checkout.',
                'limits' => [
                    'max_item_quantity' => BusinessSettings::current()->max_item_quantity,
                    'max_cart_items' => BusinessSettings::current()->max_cart_items,
                ],
            ]);
        }

        $lineItems = [];
        $subtotalCents = 0;
        $commissionService = new CommissionService();
        foreach ($items as $item) {
            $product = $products[$item->product_id] ?? null;
            if (!$product || $product->status !== Product::STATUS_ACTIVE || !$product->is_available) {
                return $this->failure('One or more items in your cart are no longer available. Please review your cart.');
            }
            $basePriceCents = CommissionService::moneyToCents($product->price);
            $customizationCents = $this->customizationTotalCents($item);
            if ($basePriceCents === null || $customizationCents === null) {
                return $this->failure('A menu item has an invalid price.');
            }
            $sellingPriceCents = $commissionService->sellingPriceCents($basePriceCents, $configuration);
            $unitPriceCents = $sellingPriceCents + $customizationCents;
            $subtotalCents += $unitPriceCents * $item->quantity;
            $lineItems[] = [
                'cart_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $product->name,
                'quantity' => $item->quantity,
                'unit_price' => $unitPriceCents / 100,
                'unit_price_cents' => $unitPriceCents,
                'base_unit_price_cents' => $basePriceCents,
                'cost_basis_unit_price_cents' => $basePriceCents + $customizationCents,
                'customizations' => $item->customizations,
            ];
        }

        $promotion = null;
        $promotionError = null;
        if ($promotionCode !== null && trim($promotionCode) !== '') {
            $result = (new PromotionService())->validateAndCalculate(
                trim($promotionCode),
                $subtotalCents / 100,
                $lineItems,
                0.0
            );
            if ($result['success']) {
                $promotion = $result['data'];
            } else {
                $promotionError = $result['error'];
            }
        }

        $pricing = (new BasketPricingService())->calculate(
            $lineItems,
            CommissionService::moneyToCents($promotion['discount'] ?? 0) ?? 0,
            (string) ($promotion['discount_type'] ?? ''),
            array_map('intval', $promotion['target_product_ids'] ?? []),
            $promotion['free_quantities_by_cart_item'] ?? [],
            0,
            $configuration->payfast_percent_bps,
            $configuration->payfast_fixed_fee_cents,
            $configuration->whatsapp_per_order_cents,
            true
        );
        $slicesByCartItem = [];
        foreach ($pricing['slices'] as $slice) {
            $slicesByCartItem[$slice['cart_item_id']][] = [
                'quantity' => $slice['quantity'],
                'free_quantity' => $slice['free_quantity'],
                'unit_price' => $slice['unit_price_cents'] / 100,
                'line_total' => $slice['line_total_cents'] / 100,
            ];
        }

        $serializedItems = [];
        foreach ($items as $item) {
            $slices = $slicesByCartItem[$item->id] ?? [];
            $lineTotalCents = array_sum(array_map(
                static fn(array $slice): int => CommissionService::moneyToCents($slice['line_total']) ?? 0,
                $slices
            ));
            $serializedItems[] = [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'name' => $products[$item->product_id]->name,
                'quantity' => $item->quantity,
                'unit_price' => count($slices) === 1 ? $slices[0]['unit_price'] : null,
                'line_total' => $lineTotalCents / 100,
                'pricing_slices' => $slices,
                'customizations' => $item->customizations,
            ];
        }

        $data = [
            'items' => $serializedItems,
            'subtotal' => $pricing['discounted_subtotal_cents'] / 100,
            'service_fee' => $pricing['service_fee_cents'] / 100,
            'total' => $pricing['customer_total_cents'] / 100,
            'item_count' => array_sum(array_map(static fn(CartItem $item): int => $item->quantity, $items)),
            'pricing_mode' => BasketPricingService::MODE_BASKET_COST_RECOVERY,
            'pricing_disclosure' => 'Menu prices include a ' . number_format($configuration->commission_rate_bps / 100, 2)
                . '% order-cost component. Any remaining service fee is calculated for the basket and shown before checkout.',
            'promotion_applied' => $promotion !== null,
            'limits' => [
                'max_item_quantity' => BusinessSettings::current()->max_item_quantity,
                'max_cart_items' => BusinessSettings::current()->max_cart_items,
            ],
        ];
        if ($promotionError !== null) $data['promotion_error'] = $promotionError;
        return $this->success($data);
    }

    private function customizationTotalCents(CartItem $item): ?int {
        $total = 0;
        foreach ($item->customizations as $customization) {
            $price = CommissionService::moneyToCents($customization['price_delta'] ?? null);
            if ($price === null) return null;
            $total += $price;
        }
        return $total;
    }

    public function getCartTotal(int $customerId): float {
        $result = $this->view($customerId);
        if (!$result['success']) throw new RuntimeException($result['error'] ?? 'Unable to calculate the cart total.');
        return round((float) ($result['data']['total'] ?? 0), 2);
    }

    private function cartItemData(CartItem $item): array {
        $product = Product::findById($item->product_id);
        $unitPrice = $item->unit_price;
        if ($product !== null) {
            $basePriceCents = CommissionService::moneyToCents($product->price);
            if ($basePriceCents === null) throw new RuntimeException('Stored product price is invalid.');
            $configuration = (new CommissionService())->currentConfiguration();
            $unitPrice = (new CommissionService())->sellingPriceCents($basePriceCents, $configuration) / 100
                + $item->getCustomizationTotal();
        }
        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => $item->quantity,
            'unit_price' => $unitPrice,
            'line_total' => round($unitPrice * $item->quantity, 2),
            'customizations' => $item->customizations,
        ];
    }

    public function clear(int $customerId): array {
        return $this->withCustomerLock($customerId, function (PDO $db) use ($customerId): array {
            $stmt = $db->prepare('DELETE FROM cart_items WHERE customer_id = ?');
            return $stmt->execute([$customerId]) ? $this->success(null) : $this->failure('Unable to clear cart.');
        });
    }

    /** Serialize cart writes against checkout, which locks this same user row. */
    private function withCustomerLock(int $customerId, callable $work): array {
        if ($customerId <= 0) return $this->failure('Invalid customer account.');
        $db = Database::getConnection();
        $ownsTransaction = !$db->inTransaction();
        try {
            if ($ownsTransaction) $db->beginTransaction();
            $customer = $db->prepare('SELECT is_active FROM users WHERE id = ? FOR UPDATE');
            $customer->execute([$customerId]);
            if ((int) $customer->fetchColumn() !== 1) {
                if ($ownsTransaction) $db->rollBack();
                return $this->failure('Customer account is not active.');
            }
            $result = $work($db);
            if (!$result['success']) {
                if ($ownsTransaction) $db->rollBack();
                return $result;
            }
            if ($ownsTransaction) $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
            error_log('Cart update failed: ' . $error->getMessage());
            return $this->failure('Unable to update the cart right now. Please try again.');
        }
    }

    private function success(mixed $data): array {
        return ['success' => true, 'data' => $data, 'error' => null];
    }

    private function failure(string $error): array {
        return ['success' => false, 'data' => null, 'error' => $error];
    }
}
