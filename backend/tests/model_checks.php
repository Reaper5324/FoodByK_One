<?php

require_once __DIR__ . '/../foodbyk/models/model.php';
require_once __DIR__ . '/../foodbyk/models/Promotion.php';
require_once __DIR__ . '/../foodbyk/services/BasketPricingService.php';
require_once __DIR__ . '/../foodbyk/models/Address.php';
require_once __DIR__ . '/../foodbyk/models/Order.php';
require_once __DIR__ . '/../foodbyk/models/OrderItem.php';
require_once __DIR__ . '/../foodbyk/models/CommissionConfiguration.php';
require_once __DIR__ . '/../foodbyk/models/Product.php';
require_once __DIR__ . '/../foodbyk/services/AuthService.php';
require_once __DIR__ . '/../foodbyk/services/ProductService.php';
require_once __DIR__ . '/../foodbyk/services/ProductOptionService.php';
require_once __DIR__ . '/../foodbyk/services/InputValidator.php';
require_once __DIR__ . '/../foodbyk/services/CartService.php';
require_once __DIR__ . '/../foodbyk/services/CheckoutQuote.php';
require_once __DIR__ . '/../foodbyk/services/CommissionService.php';

function expect(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

foreach ([1 => 1, 6 => 6, '1' => 1, '6' => 6] as $input => $expected) {
    expect(InputValidator::positiveInteger($input) === $expected, 'Positive integer validator rejected a valid whole-number quantity.');
}
expect(InputValidator::normaliseEmail('  Customer.Name@Example.Test  ') === 'customer.name@example.test',
    'Email normalization must trim surrounding whitespace and compare addresses case-insensitively.');
foreach ([0, -1, 1.5, 1.0, '1.5', '1e3', 'abc', '', ' ', '+1', '0006', '999999999999999999999999999999'] as $input) {
    expect(InputValidator::positiveInteger($input) === null, 'Positive integer validator accepted malformed or out-of-range input.');
}
$cartService = new CartService();
foreach ([0, -1, 1.5, 1.0, '1.5', 'abc', '', '1e3', '999999999999999999999999999999'] as $invalidQuantity) {
    expect(!$cartService->addItem(1, 1, $invalidQuantity)['success'], 'Cart additions must reject malformed quantities before touching persistence.');
    expect(!$cartService->updateQuantity(1, 1, $invalidQuantity)['success'], 'Cart updates must reject malformed quantities before touching persistence.');
}
expect(InputValidator::nonNegativeMoney('49.99') === 49.99, 'Currency values with two decimal places must be accepted.');
expect(InputValidator::nonNegativeMoney(0) === 0.0, 'Zero currency values must be accepted.');
foreach (['-0.01', '1.001', '1e3', '100000.01', 'free'] as $invalidAmount) {
    expect(InputValidator::nonNegativeMoney($invalidAmount) === null, 'Invalid or over-precision currency values must be rejected.');
}
expect(InputValidator::nonNegativeMoney(1.005) === null, 'Floating currency values with more than two decimal places must be rejected.');
expect(CommissionService::moneyToCents('97.00') === 9700, 'Commission inputs must convert decimal currency to integer cents.');
expect(CommissionService::moneyToCents('1.001') === null, 'Commission inputs must reject fractional cents.');
foreach ([9700 => 10333, 15000 => 15808, 25000 => 26139] as $baseCents => $totalCents) {
    expect(CommissionService::costRecoveryIllustrationCents($baseCents, 320, 200, 102) === $totalCents,
        'Basket-level cost-recovery illustrations must remain distinct from the flat item markup.');
}
expect(BasketPricingService::customerTotalCents(8000, 320, 200, 102) === 8577,
    'Basket recovery must round the required customer total upward to avoid under-recovery.');
expect(BasketPricingService::customerTotalCents(10000, 320, 200, 102) === 10643,
    'R100 basket cost recovery must follow (P + R3.02) / 0.968; this rounds up to R106.43.');
expect(BasketPricingService::customerTotalCents(53000, 320, 200, 102) === 55065,
    'The R530 two-item example must round up to R550.65 before item allocation.');
$twoItemBasket = (new BasketPricingService())->calculate(
    [
        [
            'cart_item_id' => 21, 'product_id' => 21, 'product_name' => 'Loaded Fries',
            'quantity' => 1, 'base_unit_price_cents' => 8000, 'unit_price_cents' => 8000, 'customizations' => [],
        ],
        [
            'cart_item_id' => 22, 'product_id' => 22, 'product_name' => 'Mpintji Box',
            'quantity' => 1, 'base_unit_price_cents' => 45000, 'unit_price_cents' => 45000, 'customizations' => [],
        ],
    ],
    0,
    '',
    [],
    [],
    0,
    320,
    200,
    102
);
expect($twoItemBasket['customer_total_cents'] === 55065
    && array_sum(array_column($twoItemBasket['slices'], 'line_total_cents')) === 55065,
    'R80 and R450 items must reconcile to the R550.65 basket total after proportional allocation.');
expect($twoItemBasket['slices'][0]['line_total_cents'] + $twoItemBasket['slices'][1]['line_total_cents'] === 55065,
    'Two-item adjusted subtotals must sum exactly to the final basket payment.');
$multipleQuantityBasket = (new BasketPricingService())->calculate(
    [[
        'cart_item_id' => 31, 'product_id' => 31, 'product_name' => 'R50 item',
        'quantity' => 3, 'base_unit_price_cents' => 5000, 'unit_price_cents' => 5000, 'customizations' => [],
    ]],
    0,
    '',
    [],
    [],
    0,
    320,
    200,
    102
);
expect($multipleQuantityBasket['customer_total_cents'] === 15808
    && array_sum(array_column($multipleQuantityBasket['slices'], 'line_total_cents')) === 15808
    && $multipleQuantityBasket['recovery_cents'] === 808,
    'Multiple quantities must apply one basket fixed cost and reconcile all unit slices.');
expect(BasketPricingService::customerTotalCents(0, 320, 200, 102) === 0,
    'An empty basket must not create a recovery charge.');
expect(BasketPricingService::customerTotalCents(1000000, 320, 200, 102) === 1033370,
    'Large basket recovery must retain cent precision without floating-point arithmetic.');
expect(BasketPricingService::customerTotalCents(15000, 320, 200, 102) === 15808,
    'A R150 basket must round the full-payment recovery target up to the nearest cent.');
expect(BasketPricingService::customerTotalCents(1000, 320, 200, 102) === 1346,
    'A R10 basket must receive deterministic recovery rounding.');
$basketItems = [
    [
        'cart_item_id' => 11, 'product_id' => 1, 'product_name' => 'Chicken burger',
        'quantity' => 1, 'base_unit_price_cents' => 5000, 'unit_price_cents' => 5000, 'customizations' => [],
    ],
    [
        'cart_item_id' => 12, 'product_id' => 2, 'product_name' => 'Fries',
        'quantity' => 1, 'base_unit_price_cents' => 3000, 'unit_price_cents' => 3000, 'customizations' => [],
    ],
];
$basketPricing = (new BasketPricingService())->calculate(
    $basketItems,
    500,
    Promotion::TYPE_FIXED_AMOUNT,
    [1],
    [],
    200,
    320,
    200,
    102
);
expect($basketPricing['customer_total_cents'] === 7877,
    'Basket recovery must be calculated from the original paid subtotal, then promotions and loyalty must be deducted.');
expect(array_sum(array_column($basketPricing['slices'], 'line_total_cents')) === 7877,
    'Basket pricing slices must reconcile exactly to the PayFast customer total.');
expect($basketPricing['recovery_cents'] === 577,
    'Basket recovery must record T minus the original paid menu subtotal before item discounts.');
$bogoPricing = (new BasketPricingService())->calculate(
    [$basketItems[0]],
    5000,
    Promotion::TYPE_BUY_ONE_GET_ONE,
    [1],
    [11 => 1],
    0,
    320,
    200,
    102
);
expect($bogoPricing['customer_total_cents'] === 5478,
    'Basket recovery must calculate from the paid subtotal after BOGO free units are applied.');
expect(array_sum(array_column($bogoPricing['slices'], 'line_total_cents')) === 5478,
    'Free units must remain free while the paid basket absorbs allocated recovery.');
$fullyDiscountedBasket = (new BasketPricingService())->calculate(
    $basketItems,
    8000,
    Promotion::TYPE_FIXED_AMOUNT,
    [1, 2],
    [],
    0,
    320,
    200,
    102
);
expect($fullyDiscountedBasket['customer_total_cents'] === 577
    && $fullyDiscountedBasket['recovery_cents'] === 577
    && array_sum(array_column($fullyDiscountedBasket['slices'], 'line_total_cents')) === 577,
    'A fully discounted basket must deduct the promotion from the gross original-subtotal recovery total.');
$hybridPricing = (new BasketPricingService())->calculate(
    [[
        'cart_item_id' => 41, 'product_id' => 41, 'product_name' => 'R100 menu item',
        'quantity' => 1, 'base_unit_price_cents' => 10000, 'cost_basis_unit_price_cents' => 10000,
        'unit_price_cents' => 10330, 'customizations' => [],
    ]],
    0,
    '',
    [],
    [],
    0,
    320,
    200,
    102,
    true
);
expect($hybridPricing['algorithm_version'] === BasketPricingService::HYBRID_ALGORITHM_VERSION
    && $hybridPricing['discounted_subtotal_cents'] === 10330
    && $hybridPricing['service_fee_cents'] === 313
    && $hybridPricing['customer_total_cents'] === 10643
    && $hybridPricing['embedded_commission_cents'] === 330,
    'Hybrid pricing must preserve the R103.30 menu price and show only the remaining R3.13 as a service fee.');
$hybridDiscount = (new BasketPricingService())->calculate(
    [[
        'cart_item_id' => 42, 'product_id' => 42, 'product_name' => 'Discounted R100 item',
        'quantity' => 1, 'base_unit_price_cents' => 10000, 'cost_basis_unit_price_cents' => 10000,
        'unit_price_cents' => 10330, 'customizations' => [],
    ]],
    1033,
    Promotion::TYPE_PERCENTAGE,
    [42],
    [],
    0,
    320,
    200,
    102,
    true
);
expect($hybridDiscount['discounted_subtotal_cents'] === 9297
    && $hybridDiscount['service_fee_cents'] === 313
    && $hybridDiscount['customer_total_cents'] === 9610,
    'Discounts must reduce the published item price without changing the separately disclosed residual service fee.');
$hybridBogo = (new BasketPricingService())->calculate(
    [[
        'cart_item_id' => 43, 'product_id' => 43, 'product_name' => 'BOGO R100 item',
        'quantity' => 1, 'base_unit_price_cents' => 10000, 'cost_basis_unit_price_cents' => 10000,
        'unit_price_cents' => 10330, 'customizations' => [],
    ]],
    10330,
    Promotion::TYPE_BUY_ONE_GET_ONE,
    [43],
    [43 => 1],
    0,
    320,
    200,
    102,
    true
);
expect($hybridBogo['base_subtotal_cents'] === 10000
    && $hybridBogo['discounted_subtotal_cents'] === 10330
    && $hybridBogo['service_fee_cents'] === 313
    && $hybridBogo['customer_total_cents'] === 10643,
    'Hybrid recovery must exclude BOGO free units from the base and keep them zero-priced.');
$draftCommission = new CommissionConfiguration(status: 'draft', commission_rate_bps: 0);
$activeCommission = new CommissionConfiguration(status: 'active', commission_rate_bps: 0);
$activeHybridCommission = new CommissionConfiguration(status: 'active', commission_rate_bps: 330);
$pricing = new CommissionService();
expect($pricing->sellingPriceCents(9700, $draftCommission) === 9700,
    'Draft commission settings must not change customer prices.');
expect($pricing->sellingPriceCents(9700, $activeCommission) === 9700,
    'Basket-level recovery must leave catalog base prices unchanged until a basket is calculated.');
expect($pricing->sellingPriceCents(5000, $activeCommission) === 5000,
    'A zero embedded rate must leave the published menu price unchanged.');
expect($pricing->sellingPriceCents(10000, $activeHybridCommission) === 10330,
    'The published menu unit price must embed the configured commission using cent-safe rounding.');

$quoteItems = [[
    'cart_item_id' => 7, 'product_id' => 3, 'product_name' => 'Burger', 'quantity' => 2,
    'unit_price' => 25.50, 'customizations' => [['id' => 9, 'name' => 'Cheese', 'price_delta' => 2.00]],
]];
$quoteFingerprint = CheckoutQuote::fingerprint(4, Order::TYPE_COLLECTION, null, $quoteItems, [], 55.00, 0.0, null, 0.0, 0.0, 0.0, 55.00);
expect($quoteFingerprint === CheckoutQuote::fingerprint(4, Order::TYPE_COLLECTION, null, $quoteItems, [], 55.00, 0.0, null, 0.0, 0.0, 0.0, 55.00),
    'Identical server-calculated checkout quotes must have the same fingerprint.');
$changedQuoteItems = $quoteItems;
$changedQuoteItems[0]['unit_price'] = 26.50;
expect($quoteFingerprint !== CheckoutQuote::fingerprint(4, Order::TYPE_COLLECTION, null, $changedQuoteItems, [], 57.00, 0.0, null, 0.0, 0.0, 0.0, 57.00),
    'A product price change must invalidate the previously reviewed checkout quote.');
expect($quoteFingerprint !== CheckoutQuote::fingerprint(4, Order::TYPE_COLLECTION, null, $quoteItems, [], 55.00, 0.0, null, 0.0, 0.0, 0.0, 55.00, 1),
    'A commission configuration revision change must invalidate a reviewed checkout quote.');

$order = new Order(subtotal: 100.0, locked_discount: 15.0, delivery_fee: 10.0);
$order->setCommissionSnapshot(1, 'draft', 653, 9700, 0, 102, 320, 200, 'launch_assumption');
expect(!str_contains(json_encode($order, JSON_THROW_ON_ERROR), 'commission_config_revision'),
    'Commission snapshots must not be exposed in customer or staff order JSON.');
expect($order->total() === 95.0, 'Order total must apply the locked discount.');
expect($order->canTransitionTo(Order::STATUS_ACCEPTED), 'Submitted order must be accepted.');
expect(!$order->canTransitionTo(Order::STATUS_PAID), 'Submitted order cannot be paid directly.');
$completedOrder = new Order(status: Order::STATUS_COMPLETED);
expect(!$completedOrder->canTransitionTo(Order::STATUS_PREPARING), 'Completed orders must be terminal.');
$paidOrder = new Order(status: Order::STATUS_PAID);
expect(!$paidOrder->canTransitionTo(Order::STATUS_CANCELLED), 'The general state machine must not allow paid-order cancellation without the guarded refund workflow.');
$preparingOrder = new Order(status: Order::STATUS_PREPARING);
expect(!$preparingOrder->canTransitionTo(Order::STATUS_CANCELLED), 'Preparing-order cancellation must also go through the guarded refund workflow.');
$orderItem = new OrderItem(product_name: 'Burger', unit_price: 103.33);
$orderItem->setCommissionSnapshot(9700, 633, 653);
expect(!str_contains(json_encode($orderItem, JSON_THROW_ON_ERROR), 'base_unit_price'),
    'Base-price and commission line snapshots must not be exposed in customer or staff order JSON.');

$address = new Address(latitude: -26.2041, longitude: 28.0473);
expect($address->hasCoordinates(), 'Valid coordinates must be accepted.');
$address->latitude = 91.0;
expect(!$address->hasCoordinates(), 'Out-of-range coordinates must be rejected.');
$address->latitude = -26.2;
$address->longitude = null;
expect(!$address->hasCoordinates(), 'Incomplete coordinate pairs must be rejected.');

$items = [
    ['product_id' => 1, 'quantity' => 3, 'unit_price' => 20.0],
    ['product_id' => 2, 'quantity' => 2, 'unit_price' => 15.0],
];

$percentage = new Promotion(discount_type: Promotion::TYPE_PERCENTAGE, discount_value: 10.0);
expect($percentage->calculateDiscount(100.0) === 10.0, 'Percentage promotion calculation failed.');
$cappedPercentage = new Promotion(discount_type: Promotion::TYPE_PERCENTAGE, discount_value: 150.0);
expect($cappedPercentage->calculateDiscount(100.0) === 100.0, 'Percentage discounts must not exceed the item subtotal.');

$fixed = new Promotion(discount_type: Promotion::TYPE_FIXED_AMOUNT, discount_value: 25.0);
expect($fixed->calculateDiscount(100.0) === 25.0, 'Fixed promotion calculation failed.');

$bogo = new Promotion(discount_type: Promotion::TYPE_BUY_ONE_GET_ONE);
expect($bogo->calculateDiscount(90.0, $items) === 0.0, 'BOGO without exactly one target item must fail closed.');

$delivery = new Promotion(discount_type: Promotion::TYPE_FREE_DELIVERY);
expect($delivery->calculateDiscount(100.0, [], 15.0) === 15.0, 'Free-delivery promotion calculation failed.');

$targetedItems = [
    ['product_id' => 1, 'product_name' => 'Kota', 'quantity' => 2, 'unit_price' => 30.0],
    ['product_id' => 2, 'product_name' => 'Burger', 'quantity' => 1, 'unit_price' => 20.0],
];
$targetedPercentage = new Promotion(discount_type: Promotion::TYPE_PERCENTAGE, discount_value: 50.0);
$targetedPercentage->target_product_ids = [1];
expect($targetedPercentage->calculateDiscount(80.0, $targetedItems) === 30.0, 'Targeted percentage must discount only selected products.');
$paidBasisPercentage = new Promotion(discount_type: Promotion::TYPE_PERCENTAGE, discount_value: 50.0);
$paidBasisPercentage->target_product_ids = [1];
$bogoPriceItems = [['product_id' => 1, 'quantity' => 4, 'paid_quantity' => 2, 'unit_price' => 30.0]];
expect($paidBasisPercentage->calculateDiscount(120.0, $bogoPriceItems) === 30.0, 'Percentage discounts must use only paid item quantities when a BOGO offer adds free units.');
expect($targetedPercentage->eligibleProductNames($targetedItems) === ['Kota'], 'Promotion checkout targets must reflect eligible basket items.');
$targetedFixed = new Promotion(discount_type: Promotion::TYPE_FIXED_AMOUNT, discount_value: 50.0);
$targetedFixed->target_product_ids = [2];
expect($targetedFixed->calculateDiscount(80.0, $targetedItems) === 20.0, 'Targeted fixed discount must cap at selected product subtotal.');
$targetedBogo = new Promotion(discount_type: Promotion::TYPE_BUY_ONE_GET_ONE);
$targetedBogo->target_product_ids = [1];
expect($targetedBogo->calculateDiscount(80.0, $targetedItems) === 60.0, 'Targeted BOGO must discount one free unit for every paid target unit.');
expect($targetedBogo->appliedProductNames($targetedItems) === ['Kota'], 'BOGO checkout details must name the qualifying target product.');
$bogoCartLines = [
    ['cart_item_id' => 20, 'product_id' => 1, 'product_name' => 'Kota', 'quantity' => 1, 'unit_price' => 30.0],
    ['cart_item_id' => 22, 'product_id' => 1, 'product_name' => 'Kota', 'quantity' => 3, 'unit_price' => 25.0],
    ['cart_item_id' => 21, 'product_id' => 2, 'product_name' => 'Burger', 'quantity' => 4, 'unit_price' => 20.0],
];
expect($targetedBogo->freeQuantitiesByCartItem($bogoCartLines) === [20 => 1, 22 => 3], 'BOGO must add one matching free unit per paid target unit and never a non-target item.');
$noTargetQuantity = $targetedBogo->freeQuantitiesByCartItem([[
    'cart_item_id' => 22, 'product_id' => 2, 'product_name' => 'Burger', 'quantity' => 1, 'unit_price' => 20.0,
]]);
expect($noTargetQuantity === [], 'BOGO must not add a free item when the targeted item is absent.');
$targetedDelivery = new Promotion(discount_type: Promotion::TYPE_FREE_DELIVERY);
$targetedDelivery->target_product_ids = [1];
expect($targetedDelivery->calculateDiscount(80.0, $targetedItems, 18.0) === 18.0, 'Targeted free delivery must apply when an eligible product is present.');
expect($targetedDelivery->calculateDiscount(80.0, [$targetedItems[1]], 18.0) === 0.0, 'Targeted free delivery must not apply without an eligible product.');

$expired = new Promotion(
    discount_type: Promotion::TYPE_PERCENTAGE,
    discount_value: 10.0,
    end_date: '2020-01-01 00:00:00'
);
expect($expired->calculateDiscount(100.0) === 0.0, 'Expired promotion must not apply.');

$auth = new AuthService();
expect($auth->validatePassword('Str0ng!Passw0rd') === null, 'Strong password must be accepted.');
expect($auth->validatePassword('weak') !== null, 'Weak password must be rejected.');
expect(
    $auth->validatePassword('Customer!1234', 'customer@example.com') !== null,
    'Password containing the email local-part must be rejected.'
);

$productService = new ProductService();
$optionService = new ProductOptionService();
$validOptions = $optionService->validateList([
    ['name' => ' Extra cheese ', 'price_delta' => '8.00'],
    ['name' => 'Extra egg', 'price_delta' => 0],
]);
expect($validOptions['success'], 'Valid free and paid product options must be accepted.');
expect($validOptions['data'][0] === ['name' => 'Extra cheese', 'price_delta' => 8.0], 'Option names must be trimmed and valid prices preserved to cents.');
expect($validOptions['data'][1]['price_delta'] === 0.0, 'Free options must be accepted at zero cost.');
expect(!$optionService->validateList('not an array')['success'], 'Non-array option collections must be rejected.');
expect(!$optionService->validateList([['name' => ['invalid'], 'price_delta' => 1]])['success'], 'Non-text option names must be rejected.');
expect(!$optionService->validateList([['name' => '', 'price_delta' => 1]])['success'], 'Empty option names must be rejected.');
expect(!$optionService->validateList([['name' => 'Cheese', 'price_delta' => -0.01]])['success'], 'Negative option prices must be rejected.');
expect(!$optionService->validateList([['name' => 'Cheese', 'price_delta' => 'free']])['success'], 'Non-numeric option prices must be rejected.');
expect(!$optionService->validateList([['name' => 'Cheese', 'price_delta' => '8.005']])['success'], 'Option prices with more than two decimal places must be rejected, not rounded.');
expect(!$optionService->validateList([['name' => 'Cheese', 'price_delta' => 100000.01]])['success'], 'Option prices over the supported limit must be rejected.');
expect(!$optionService->validateList([['name' => str_repeat('x', 81), 'price_delta' => 1]])['success'], 'Option names over 80 characters must be rejected.');
$duplicateOptions = $optionService->validateList([
    ['name' => 'Cheese', 'price_delta' => 1],
    ['name' => ' cheese ', 'price_delta' => 2],
]);
expect(!$duplicateOptions['success'], 'Duplicate option names must be rejected case-insensitively.');
$tooManyOptions = $optionService->validateList(array_fill(0, 31, ['name' => 'Extra', 'price_delta' => 1]));
expect(!$tooManyOptions['success'], 'More than 30 options must be rejected.');

$validProduct = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => 'A burger',
    'price' => '49.99',
    'is_available' => '1',
]);
expect($validProduct['success'], 'Valid product input must be accepted.');
expect($validProduct['data']['price'] === 49.99, 'Validated prices must be normalized to currency precision.');
$productWithoutDescription = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'price' => '49.99',
]);
expect($productWithoutDescription['success'], 'Product descriptions may be omitted when creating a product.');
expect($productWithoutDescription['data']['description'] === '', 'Omitted product descriptions must default to an empty string.');
$existingProduct = new Product(category_id: 1, name: 'Classic Burger', description: 'Original description', price: 49.99);
$productWithoutDescriptionUpdate = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'price' => '49.99',
], $existingProduct);
expect($productWithoutDescriptionUpdate['success'], 'Product updates may omit the description.');
expect($productWithoutDescriptionUpdate['data']['description'] === 'Original description', 'Omitting a description during update must preserve its current value.');
$updatedProductDescription = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => '  Updated description  ',
    'price' => '49.99',
], $existingProduct);
expect($updatedProductDescription['success'], 'Product descriptions must be editable.');
expect($updatedProductDescription['data']['description'] === 'Updated description', 'Updated product descriptions must be trimmed and preserved.');
$clearedProductDescription = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => null,
    'price' => '49.99',
], $existingProduct);
expect($clearedProductDescription['success'], 'Product descriptions must be clearable with null.');
expect($clearedProductDescription['data']['description'] === '', 'A null product description must clear the current value.');
$invalidProductDescription = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => ['not', 'text'],
    'price' => '49.99',
]);
expect(!$invalidProductDescription['success'], 'Non-text product descriptions must be rejected.');
$invalidProduct = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => '',
    'price' => '-1',
]);
expect(!$invalidProduct['success'], 'Negative product prices must be rejected.');
expect(!$productService->validateProductInput([
    'category_id' => 1,
    'name' => str_repeat('x', 151),
    'price' => '1.00',
])['success'], 'Product names over the supported limit must be rejected.');
expect(!$productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Large description',
    'description' => str_repeat('x', 2001),
    'price' => '1.00',
])['success'], 'Product descriptions over the supported limit must be rejected.');
$invalidImageProduct = $productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Classic Burger',
    'description' => 'A burger',
    'price' => '49.99',
    'image_url' => 'javascript:alert(1)',
]);
expect(!$invalidImageProduct['success'], 'Unsafe product image URL schemes must be rejected.');
$invalidCategoryProduct = $productService->validateProductInput([
    'category_id' => 0,
    'name' => 'Classic Burger',
    'description' => 'A burger',
    'price' => '49.99',
]);
expect(!$invalidCategoryProduct['success'], 'Invalid product category identifiers must be rejected.');
expect(!$productService->validateProductInput([
    'category_id' => 1,
    'name' => 'Fractional cent product',
    'price' => '10.005',
])['success'], 'Product prices with more than two decimal places must be rejected.');

expect($auth->validateRegistrationInput('Customer', 'bad-email', 'Str0ng!Passw0rd', null) !== null, 'Malformed registration email must be rejected.');
expect($auth->validateRegistrationInput('Customer', 'customer@example.com', 'Str0ng!Passw0rd', '12345') !== null, 'Malformed international phone numbers must be rejected.');
expect($auth->validateRegistrationInput('Customer', 'customer@example.com', 'Str0ng!Passw0rd', '+27820000000') === null, 'Valid international registration data must pass validation.');

echo "Model checks passed.\n";
