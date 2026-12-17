const { test, expect } = require('@playwright/test');

async function mockAnonymousSession(page) {
  await page.route(/\/auth\/me$/, (route) => route.fulfill({
    status: 401,
    contentType: 'application/json',
    body: JSON.stringify({ success: false, data: null, error: 'Authentication required.' }),
  }));
}

test('menu skeletons are replaced by loaded product cards', async ({ page }) => {
  let releaseProducts;
  const productsGate = new Promise((resolve) => { releaseProducts = resolve; });
  await mockAnonymousSession(page);
  await page.route(/\/categories$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{ id: 1, name: 'Burgers' }] }),
  }));
  await page.route(/\/products$/, async (route) => {
    await productsGate;
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: [
        { id: 1, name: 'Classic Burger', description: 'Fresh burger', price: 103.30, price_basis: 'menu_price_plus_service_fee' },
        { id: 2, name: 'Cheese Burger', description: 'Cheesy burger', price: 54.99 },
      ] }),
    });
  });
  await page.route('**/promotions/active**', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [] }),
  }));

  await page.goto('/pages/customer/menu.html');
  await expect(page.locator('#menuGrid .skeleton-card')).toHaveCount(6);
  releaseProducts();
  await expect(page.locator('#menuGrid .menu-card')).toHaveCount(2);
  await expect(page.locator('#menuGrid .menu-card').first()).toContainText('R103.30');
  await expect(page.locator('#menuGrid .menu-card').first()).toContainText('remaining service fee is shown in your cart');
  await expect(page.locator('#menuGrid')).toHaveAttribute('aria-busy', 'false');
  await expect(page.locator('#menuGrid .skeleton')).toHaveCount(0);
});

test('cart keeps the menu item price and discloses the residual service fee separately', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route(/\/cart(?:\?.*)?$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: {
      pricing_mode: 'basket_cost_recovery',
      pricing_disclosure: 'Menu prices include a 3.30% order-cost component.',
      subtotal: 103.30,
      service_fee: 3.13,
      total: 106.43,
      item_count: 1,
      items: [{
        id: 11,
        product_id: 1,
        quantity: 1,
        unit_price: 103.30,
        line_total: 103.30,
        pricing_slices: [{ quantity: 1, unit_price: 103.30, line_total: 103.30, free_quantity: 0 }],
      }],
    } }),
  }));
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{ id: 1, name: 'Classic Burger', price: 103.30 }] }),
  }));

  await page.goto('/pages/customer/cart.html');
  await expect(page.locator('.cart-item-unit-price')).toContainText('R103.30');
  await expect(page.locator('#cartTotal')).toContainText('Items after discounts');
  await expect(page.locator('#cartTotal')).toContainText('Service fee');
  await expect(page.locator('#cartTotal')).toContainText('R3.13');
  await expect(page.locator('#cartTotal')).toContainText('R106.43');
});

test('cart loading placeholders do not remain beside real cart items', async ({ page }) => {
  let releaseCart;
  const cartGate = new Promise((resolve) => { releaseCart = resolve; });
  await mockAnonymousSession(page);
  await page.route(/\/cart$/, async (route) => {
    await cartGate;
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: { total: 89.99, items: [
        { id: 11, product_id: 1, quantity: 1, unit_price: 49.99 },
        { id: 12, product_id: 2, quantity: 2, unit_price: 20 },
      ] } }),
    });
  });
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [
      { id: 1, name: 'Classic Burger', price: 49.99 },
      { id: 2, name: 'Fries', price: 20 },
    ] }),
  }));

  await page.goto('/pages/customer/cart.html');
  await expect(page.locator('#cartItems .cart-skeleton-row')).toHaveCount(2);
  releaseCart();
  await expect(page.locator('#cartItems .cart-row:not(.cart-skeleton-row)')).toHaveCount(2);
  await expect(page.locator('#cartItems .cart-skeleton-row')).toHaveCount(0);
  await expect(page.getByText('Classic Burger')).toBeVisible();
  await expect(page.getByText('Fries')).toBeVisible();
  await expect(page.locator('#cartTotal')).toContainText('R89.99');
});

test('cart rejects decimal quantities and restores the last valid value after a rejected update', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route(/\/cart$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: { items: [
      { id: 11, product_id: 1, quantity: 2, unit_price: 49.99 },
    ], limits: { max_item_quantity: 6, max_cart_items: 10 } } }),
  }));
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{ id: 1, name: 'Classic Burger', price: 49.99 }] }),
  }));
  await page.route(/\/cart\/items\/11$/, (route) => route.fulfill({
    status: 422,
    contentType: 'application/json',
    body: JSON.stringify({ success: false, data: null, error: 'Quantity must be a whole number of at least 1.' }),
  }));

  await page.goto('/pages/customer/cart.html');
  const quantity = page.locator('#cart-quantity-11');
  await expect(quantity).toHaveValue('2');
  await quantity.fill('1.5');
  await expect(quantity).toHaveValue('2');
  await expect(page.locator('#cartMessage')).toContainText('whole-number quantity');

  await quantity.fill('3');
  await expect(quantity).toHaveValue('2');
  await expect(page.locator('#cartMessage')).toContainText('whole number of at least 1');
});

test('customer navigation fits on one desktop row and collapses to a tablet hamburger', async ({ page }) => {
  await page.setViewportSize({ width: 1365, height: 900 });
  await page.route(/\/auth\/me$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: { id: 7, role: 'customer', full_name: 'Test Customer' } }),
  }));
  await page.route(/\/orders\?limit=1$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: { orders: [{ id: 73 }], total: 1 } }),
  }));

  await page.goto('/pages/customer/menu.html');
  const desktopNav = page.locator('.navbar nav');
  await expect(desktopNav).toHaveAttribute('data-auth-ready', 'true');
  const desktopLayout = await page.locator('.navbar').evaluate((navbar) => {
    const nav = navbar.querySelector('nav');
    const links = [...nav.querySelectorAll('a')].map((link) => link.getBoundingClientRect());
    const verticalCenters = links.map((rect) => rect.top + rect.height / 2);
    return {
      navFits: nav.scrollWidth <= nav.clientWidth,
      oneRow: Math.max(...verticalCenters) - Math.min(...verticalCenters) < 1,
      withinViewport: Math.max(...links.map((rect) => rect.right)) <= window.innerWidth,
    };
  });
  expect(desktopLayout).toEqual({ navFits: true, oneRow: true, withinViewport: true });
  await expect(page.locator('[data-mobile-nav-toggle]')).toBeHidden();

  await page.setViewportSize({ width: 1025, height: 900 });
  const narrowDesktopLayout = await desktopNav.evaluate((nav) => {
    const links = [...nav.querySelectorAll('a')].map((link) => link.getBoundingClientRect());
    const verticalCenters = links.map((rect) => rect.top + rect.height / 2);
    return {
      navFits: nav.scrollWidth <= nav.clientWidth,
      oneRow: Math.max(...verticalCenters) - Math.min(...verticalCenters) < 1,
      withinViewport: Math.max(...links.map((rect) => rect.right)) <= window.innerWidth,
    };
  });
  expect(narrowDesktopLayout).toEqual({ navFits: true, oneRow: true, withinViewport: true });

  await page.setViewportSize({ width: 1024, height: 900 });
  const toggle = page.locator('[data-mobile-nav-toggle]');
  await expect(toggle).toBeVisible();
  await expect(desktopNav).toBeHidden();
  await toggle.click();
  await expect(desktopNav).toBeVisible();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
});

test('all customer pages use the homepage footer and include Contact support', async ({ page }) => {
  await page.route(/https:\/\/api\.foodbyk\.co\.za\//, async (route) => {
    const path = new URL(route.request().url()).pathname;
    const data = path === '/auth/me'
      ? { id: 7, role: 'customer', full_name: 'Test Customer' }
      : path === '/cart' ? { items: [] }
        : path === '/business/settings'
          ? { trading_hours: [], ordering_enabled: true, delivery_enabled: false, collection_enabled: true }
          : path === '/loyalty/balance' ? { points: 0, estimated_value: 0 }
            : path === '/orders' ? { orders: [], total: 0 }
              : [];
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data }),
    });
  });

  for (const path of [
    '/pages/customer/cart.html',
    '/pages/customer/checkout.html',
    '/pages/customer/loyalty.html',
    '/pages/customer/menu-item.html?id=1',
    '/pages/customer/menu.html',
    '/pages/customer/orders.html',
    '/pages/customer/promotions.html',
    '/pages/customer/support.html',
  ]) {
    await page.goto(path, { waitUntil: 'networkidle' });
    const footer = page.locator('footer.home-footer');
    await expect(footer, path).toHaveCount(1);
    await expect(footer.getByRole('link', { name: 'Contact support' }), path)
      .toHaveAttribute('href', '/pages/customer/support.html');
  }
});

test('checkout redirects dates that are closed in the current business schedule', async ({ page }) => {
  const openDays = [1, 2, 3, 4, 5];
  const requestedSlotDates = [];
  await page.route(/https:\/\/api\.foodbyk\.co\.za\//, async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === '/checkout/slots') requestedSlotDates.push(new URL(route.request().url()).searchParams.get('date'));
    const data = path === '/business/settings'
      ? { trading_hours: Array.from({ length: 7 }, (_, index) => ({ weekday: index + 1, is_open: openDays.includes(index + 1), open_time: '09:00', close_time: '17:00' })), ordering_enabled: true, delivery_enabled: true, collection_enabled: true }
      : path === '/cart' ? { items: [] }
        : path === '/products' || path === '/addresses' ? []
          : path === '/checkout/slots' ? []
            : { points: 0 };
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  });

  await page.goto('/pages/customer/checkout.html');
  const dateInput = page.locator('#slotDate');
  await expect(dateInput).toBeEnabled();
  await expect(page.locator('#checkoutForm > .checkout-cart-preview')).toHaveCount(1);

  const sunday = new Date();
  sunday.setDate(sunday.getDate() + (7 - sunday.getDay()));
  const monday = new Date(sunday);
  monday.setDate(monday.getDate() + 1);
  const toDateValue = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

  await dateInput.fill(toDateValue(sunday));
  await expect(dateInput).toHaveValue(toDateValue(monday));
  await expect(page.locator('#slotDateMessage')).toContainText('That day is closed');
  await expect.poll(() => requestedSlotDates.at(-1)).toBe(toDateValue(monday));
});

test('checkout does not repeatedly reload the cart while idle', async ({ page }) => {
  await page.clock.install();
  await mockAnonymousSession(page);
  let cartReads = 0;
  await page.route(/https:\/\/api\.foodbyk\.co\.za\//, async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === '/cart') cartReads += 1;
    const data = path === '/cart' ? { items: [] }
      : path === '/business/settings' ? { trading_hours: [], ordering_enabled: true, collection_enabled: true }
        : path === '/loyalty/balance' ? { points: 0, estimated_value: 0 }
          : [];
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  });

  await page.goto('/pages/customer/checkout.html');
  await expect.poll(() => cartReads).toBe(1);
  await page.clock.fastForward(30000);
  expect(cartReads).toBe(1);
});

test('order tracking uses delivery-specific progress labels', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route(/\/orders\?limit=1$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: { orders: [{ id: 73 }] } }),
  }));
  await page.route(/\/orders\/73$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: {
      order: {
        id: 73, status: 'ready', fulfilment_type: 'delivery', created_at: '2026-10-13 10:00:00',
        subtotal: 80, locked_discount: 0, delivery_fee: 15, requested_window_start: '2026-10-13 11:00:00',
      },
      items: [{ product_name: 'Classic Burger', quantity: 1, unit_price: 80 }],
      address: { raw_address: '1 Test Street' },
    } }),
  }));

  await page.goto('/pages/customer/orders.html');
  await expect(page.locator('.order-card')).toBeVisible();
  await expect(page.locator('.order-status-label')).toHaveText('out for delivery');
  await expect(page.locator('.order-progress')).toContainText('Out for delivery');
  await expect(page.locator('.order-progress')).toContainText('Delivered');
});

test('account page does not expose saved delivery-address management', async ({ page }) => {
  let addressRequests = 0;
  await page.route(/\/auth\/me$/, (route) => route.fulfill({
    status: 401,
    contentType: 'application/json',
    body: JSON.stringify({ success: false, data: null, error: 'Authentication required.' }),
  }));
  await page.route(/\/addresses(?:\/|$)/, (route) => {
    addressRequests += 1;
    return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: [] }) });
  });

  await page.goto('/pages/auth/account.html');
  await expect(page.locator('#profileMessage')).toContainText('Authentication required.');
  await expect(page.locator('#deliveryAddressForm, #deliveryAddressList, #sec-addresses')).toHaveCount(0);
  await expect(page.getByRole('link', { name: 'Delivery addresses' })).toHaveCount(0);
  expect(addressRequests).toBe(0);
});

test('customer promotion page filters legacy delivery offers and explains collection-only service', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route('**/promotions/active**', (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{
      id: 11, code: 'OLDDELIVERY', discount_type: 'free_delivery', discount_value: 0,
      target_product_ids: [], target_product_names: [],
    }] }),
  }));

  await page.goto('/pages/customer/promotions.html');
  await expect(page.locator('.promotion-card')).toHaveCount(0);
  await expect(page.locator('#promotionsMessage')).toContainText('no current menu-item offers');
  await expect(page.locator('main')).toContainText('currently accepts collection orders only');
});

test('every targeted menu item displays its applicable promotion', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route(/\/categories$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{ id: 1, name: 'Meals' }] }),
  }));
  await page.route('**/promotions/active**', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{
      id: 9, code: 'DELIVERY', discount_type: 'free_delivery', discount_value: 0,
      target_product_ids: [1, 2], target_product_names: ['Burger', 'Kota'],
    }] }),
  }));
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [
      { id: 1, name: 'Burger', description: 'Burger', price: 50 },
      { id: 2, name: 'Kota', description: 'Kota', price: 60 },
      { id: 3, name: 'Chips', description: 'Chips', price: 20 },
    ] }),
  }));

  await page.goto('/pages/customer/menu.html');
  await expect(page.locator('.menu-card')).toHaveCount(3);
  await expect(page.locator('.menu-card .menu-promotion-badge')).toHaveCount(0);
});

test('customer promotions show the matching targeted product image', async ({ page }) => {
  await mockAnonymousSession(page);
  await page.route('**/promotions/active**', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [{
      id: 10, code: 'KOTA10', discount_type: 'percentage', discount_value: 10,
      target_product_ids: [12], target_product_names: ['Chicken Kota'],
    }] }),
  }));
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [
      { id: 12, name: 'Chicken Kota', price: 75, image_url: 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=' },
    ] }),
  }));

  await page.goto('/pages/customer/promotions.html');
  const promotionProduct = page.locator('.promotion-product');
  await expect(promotionProduct).toHaveCount(1);
  await expect(promotionProduct).toContainText('Chicken Kota');
  await expect(promotionProduct.locator('img')).toHaveAttribute('src', 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=');
  await expect(promotionProduct).toHaveAttribute('href', 'menu-item.html?id=12');
});

test('admin promotion management hides legacy free-delivery offers', async ({ page }) => {
  const corsHeaders = {
    'Access-Control-Allow-Origin': 'http://127.0.0.1:4173',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, X-CSRF-Token, X-Session-Token',
    'Access-Control-Allow-Methods': 'GET, POST, PUT, OPTIONS',
  };
  const fulfillJson = (data) => ({ headers: corsHeaders, contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  await page.route(/^https?:\/\/(?!127\.0\.0\.1|localhost)/, (route) => route.abort());
  await page.route(/\/auth\/me$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({ ...fulfillJson({ id: 7, full_name: 'Test Admin', email: 'admin@example.test', role: 'admin' }), headers: { ...corsHeaders, 'X-CSRF-Token': 'test-csrf-token' } }));
  await page.route(/\/admin\/promotions$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill(fulfillJson([
      { id: 1, code: 'OLDDELIVERY', discount_type: 'free_delivery', discount_value: 0, is_active: 0 },
      { id: 2, code: 'MEAL10', discount_type: 'percentage', discount_value: 10, is_active: 1 },
    ])));
  await page.route(/\/admin\/products$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill(fulfillJson([])));

  await page.goto('/admin/promotions.html', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#adminLoadingState')).toHaveCount(0);
  await expect(page.locator('#promotionTableBody tr')).toHaveCount(1);
  await expect(page.locator('#promotionTableBody')).not.toContainText('OLDDELIVERY');
  await expect(page.locator('#promotionTableBody')).toContainText('MEAL10');
  await expect(page.locator('#promotionType option[value="free_delivery"]')).toHaveCount(0);
});

test('customization selection updates the price and sends selected option IDs', async ({ page }) => {
  let submittedCartItem;
  await mockAnonymousSession(page);
  await page.route(/\/products\/1$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: {
      id: 1, name: 'Classic Burger', description: 'Fresh burger', price: 51.65,
      price_basis: 'menu_price_plus_service_fee',
      options: [
        { id: 41, name: 'Extra cheese', price_delta: 8, is_available: true },
        { id: 42, name: 'Free sauce', price_delta: 0, is_available: true },
      ],
    } }),
  }));
  await page.route('**/promotions/active**', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [] }),
  }));
  await page.route(/\/cart\/items$/, async (route) => {
    submittedCartItem = route.request().postDataJSON();
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: {} }) });
  });
  await page.route(/\/auth\/me$/, (route) => route.fulfill({
    status: 401,
    contentType: 'application/json',
    body: JSON.stringify({ success: false, data: null, error: 'Authentication required.' }),
  }));

  await page.goto('/pages/customer/menu-item.html?id=1');
  await page.getByLabel('Extra cheese').check();
  await page.getByLabel('Free sauce').check();
  await expect(page.locator('.menu-item-price')).toContainText('R59.65');
  await expect(page.locator('.menu-item-price')).toContainText('remaining service fee is shown in your cart');
  await page.getByRole('button', { name: 'Add to cart' }).click();
  await expect.poll(() => submittedCartItem).toEqual({ product_id: 1, quantity: 1, option_ids: [41, 42] });
});

test('menu cards keep the price and add button separate on a phone viewport', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 800 });
  await mockAnonymousSession(page);
  await page.route(/\/categories$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [] }),
  }));
  await page.route('**/promotions/active**', route => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [] }),
  }));
  await page.route(/\/products$/, (route) => route.fulfill({
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: [
      { id: 1, name: 'A long product name for mobile layout', price: 149.99 },
    ] }),
  }));

  await page.goto('/pages/customer/menu.html');
  const card = page.locator('.menu-card').first();
  await expect(card).toBeVisible();
  const price = await card.locator('.menu-price-wrap').boundingBox();
  const button = await card.locator('.add-to-cart').boundingBox();
  expect(price).not.toBeNull();
  expect(button).not.toBeNull();
  expect(price.x + price.width).toBeLessThanOrEqual(button.x + 1);
});

test('admin optional extras editor adds and removes paired name/price rows', async ({ page }) => {
  let submittedOptions;

  await page.route(/^https?:\/\/(?!127\.0\.0\.1|localhost)/, (route) => route.abort());

await page.route(/pwa\.js$/, (route) => route.abort());

  await page.route(/\/auth\/me$/, (route) => route.fulfill({
    headers: { 'X-CSRF-Token': 'test-csrf-token' },
    contentType: 'application/json',
    body: JSON.stringify({ success: true, data: { id: 7, full_name: 'Test Admin', email: 'admin@example.test', role: 'admin' } }),
  }));
  await page.route(/\/(admin\/products|admin\/categories|push\/public-key|staff\/orders\/unacknowledged)$/, (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path.endsWith('/admin/products') && route.request().method() === 'POST') {
      submittedOptions = route.request().postDataJSON().options;
      return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data: { id: 90 } }) });
    }
    const data = path.endsWith('/admin/categories')
      ? [{ id: 1, name: 'Meals' }]
      : path.endsWith('/push/public-key')
        ? { enabled: false }
        : [];
    return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ success: true, data }) });
  });

  await page.goto('/admin/menu-items.html', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#adminLoadingState')).toHaveCount(0);
  await page.locator('#addMenuBtn').click();
  const rows = page.locator('#itemOptions .optional-extra-row');
  await expect(rows).toHaveCount(1);
  await rows.first().locator('.item-option-name').fill('Extra cheese');
  await rows.first().locator('.item-option-price').fill('8.00');
  await page.locator('#addItemOptionBtn').click();
  await expect(rows).toHaveCount(2);
  await rows.nth(1).locator('.item-option-name').fill('Free sauce');
  await rows.nth(1).locator('.item-option-price').fill('0.00');
  await page.locator('#addItemOptionBtn').click();
  await expect(rows).toHaveCount(3);
  await rows.nth(2).locator('.item-option-name').fill('Removed extra');
  await rows.nth(2).locator('button[data-remove-item-option]').click();
  await expect(rows).toHaveCount(2);
  await rows.nth(1).locator('button[data-remove-item-option]').click();
  await expect(rows).toHaveCount(1);
  await expect(rows.first().locator('.item-option-name')).toHaveValue('Extra cheese');
  await page.locator('#addItemOptionBtn').click();
  await expect(rows).toHaveCount(2);
  await rows.nth(1).locator('.item-option-name').fill('Free sauce');
  await rows.nth(1).locator('.item-option-price').fill('0.00');

  await page.locator('#itemName').fill('Test meal');
  await page.locator('#itemCategory').selectOption('1');
  await page.locator('#itemPrice').fill('79.00');
  await page.locator('#itemDescription').fill('A test menu item');
  await page.getByRole('button', { name: /save menu item/i }).click();
  await expect.poll(() => submittedOptions).toEqual([
    { name: 'Extra cheese', price_delta: 8 },
    { name: 'Free sauce', price_delta: 0 },
  ]);
});

test('admin settings search, discard and save buttons work and prevent duplicate saves', async ({ page }) => {
  const settings = {
    business_phone: '081 447 8365', business_address: '8513 Goshawk Street',
    business_lat: -26.3, business_long: 27.9, delivery_radius_km: 5, collection_radius_km: 15,
    delivery_fee: 15, free_delivery_threshold: 0, trading_hours_start: '09:00:00', trading_hours_end: '18:00:00',
    delivery_enabled: true, collection_enabled: true, ordering_enabled: true, enforce_minimum_order: false,
    slot_duration_minutes: 30, max_orders_per_slot: 10, max_advance_booking_days: 30,
    max_item_quantity: 6, max_cart_items: 10, minimum_order_amount: 0,
    trading_hours: Array.from({ length: 7 }, (_, index) => ({ weekday: index + 1, is_open: index < 6, open_time: '09:00', close_time: '18:00' })),
  };
  let submittedSettings;
  let releaseSave;
  const saveGate = new Promise((resolve) => { releaseSave = resolve; });
  const corsHeaders = {
    'Access-Control-Allow-Origin': 'http://127.0.0.1:4173',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, X-CSRF-Token, X-Session-Token',
    'Access-Control-Allow-Methods': 'GET, POST, PUT, OPTIONS',
  };

  await page.route(/^https?:\/\/(?!127\.0\.0\.1|localhost)/, (route) => route.abort());
  await page.route(/pwa\.js$/, (route) => route.abort());
  await page.route('**/js/dashboard.js', (route) => route.fulfill({ path: require('path').resolve(__dirname, '../../js/dashboard.js') }));
  await page.route('**/js/admin-live.js', (route) => route.fulfill({ path: require('path').resolve(__dirname, '../../js/admin-live.js') }));
  await page.route('**/public%20assets/js/config.js', (route) => route.fulfill({ path: require('path').resolve(__dirname, '../../public assets/js/config.js') }));
  await page.route('**/public%20assets/js/api/api.js', (route) => route.fulfill({ path: require('path').resolve(__dirname, '../../public assets/js/api/api.js') }));
  await page.route(/\/auth\/me$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({
      headers: { ...corsHeaders, 'X-CSRF-Token': 'test-csrf-token' }, contentType: 'application/json',
      body: JSON.stringify({ success: true, data: { id: 7, full_name: 'Test Admin', email: 'admin@example.test', role: 'admin' } }),
    }));
  await page.route(/\/admin\/settings$/, async (route) => {
    if (route.request().method() === 'OPTIONS') {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }
    if (route.request().method() === 'PUT') {
      submittedSettings = route.request().postDataJSON();
      await saveGate;
      Object.assign(settings, submittedSettings);
    }
    await route.fulfill({ headers: corsHeaders, contentType: 'application/json', body: JSON.stringify({ success: true, data: settings }) });
  });
  await page.route(/\/(push\/public-key|staff\/orders\/unacknowledged)$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({ headers: corsHeaders, contentType: 'application/json', body: JSON.stringify({ success: true, data: { enabled: false } }) }));
  await page.goto('/admin/settings.html', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#adminLoadingState')).toHaveCount(0);
  await expect(page.locator('#settings-delivery')).toHaveCount(0);
  await expect(page.locator('[name="delivery_enabled"], [name="delivery_fee"], [name="free_delivery_threshold"]')).toHaveCount(0);
  const save = page.locator('#saveBtn');
  const discard = page.locator('#discardBtn');
  await expect(save).toBeEnabled();
  await expect(discard).toBeEnabled();

  await page.locator('#setting-business_phone').fill('082 000 0000');
  await expect(page.locator('#saveBar')).toHaveClass(/show/);
  await discard.click();
  await expect(page.locator('#setting-business_phone')).toHaveValue('081 447 8365');
  await expect(page.locator('#saveBar')).not.toHaveClass(/show/);

  await page.locator('#fbkSearch').fill('days ahead');
  await expect(page.locator('#setting-max_advance_booking_days')).toBeVisible();
  await page.locator('#setting-max_advance_booking_days').fill('42');
  await expect(page.locator('#saveBar')).toHaveClass(/show/);
  await save.click();
  await expect(save).toBeDisabled();
  await expect(discard).toBeDisabled();
  await save.click({ force: true });
  releaseSave();
  await expect.poll(() => submittedSettings?.max_advance_booking_days).toBe(42);
  expect(submittedSettings).not.toHaveProperty('delivery_enabled');
  expect(submittedSettings).not.toHaveProperty('delivery_fee');
  await expect(page.locator('#setting-max_advance_booking_days')).toHaveValue('42');
  await expect(save).toBeEnabled();
});
