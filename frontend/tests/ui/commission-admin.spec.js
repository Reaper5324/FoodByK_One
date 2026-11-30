const { test, expect } = require('@playwright/test');

test('admin configures an enabled menu commission using backend-derived price examples', async ({ page }) => {
  const corsHeaders = {
    'Access-Control-Allow-Origin': 'http://127.0.0.1:4173',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, X-CSRF-Token, X-Session-Token',
    'Access-Control-Allow-Methods': 'GET, POST, PUT, OPTIONS',
  };
  const settings = {
    business_phone: '081 447 8365',
    business_address: 'Test address',
    minimum_order_amount: 0,
    slot_duration_minutes: 30,
    max_orders_per_slot: 10,
    max_advance_booking_days: 30,
    max_item_quantity: 6,
    max_cart_items: 10,
    ordering_enabled: true,
    enforce_minimum_order: false,
    admin_email_2fa_enabled: false,
    trading_hours: Array.from({ length: 7 }, (_, index) => ({
      weekday: index + 1,
      is_open: index < 6,
      open_time: '09:00',
      close_time: '18:00',
    })),
  };
  let configuration = {
    revision: 1,
    status: 'draft',
    pricing_mode: 'flat_commission',
    enabled: false,
    commission_rate_bps: 653,
    commission_rate_percent: '6.53',
    reference_base_subtotal: '97.00',
    payfast_percent_bps: 320,
    payfast_percent: '3.20',
    payfast_fixed_fee: '2.00',
    whatsapp_per_order: '1.02',
    email_cost: '0.00',
    source_label: 'launch_assumption',
    source_notes: 'Owner-provided assumptions; actual merchant terms not verified.',
    proposed_price_examples: [
      { base_price: '97.00', proposed_selling_price: '103.33' },
      { base_price: '150.00', proposed_selling_price: '159.80' },
      { base_price: '250.00', proposed_selling_price: '266.33' },
    ],
    basket_recovery_examples: [
      { base_subtotal: '80.00', customer_total: '85.77' },
      { base_subtotal: '97.00', customer_total: '103.33' },
      { base_subtotal: '530.00', customer_total: '550.64' },
    ],
  };
  let submittedConfiguration;

  await page.route(/^https?:\/\/(?!127\.0\.0\.1|localhost)/, (route) => route.abort());
  await page.route(/pwa\.js$/, (route) => route.abort());
  await page.route('**/js/dashboard.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../js/dashboard.js'),
  }));
  await page.route('**/js/admin-live.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../js/admin-live.js'),
  }));
  await page.route('**/public%20assets/js/config.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../public assets/js/config.js'),
  }));
  await page.route('**/public%20assets/js/api/api.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../public assets/js/api/api.js'),
  }));
  await page.route(/\/auth\/me$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({
      headers: { ...corsHeaders, 'X-CSRF-Token': 'test-csrf-token' },
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: { id: 7, role: 'admin', full_name: 'Test Admin' } }),
    }));
  await page.route(/\/admin\/settings$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({
      headers: corsHeaders,
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: settings }),
    }));
  await page.route(/\/admin\/commission\/config$/, async (route) => {
    if (route.request().method() === 'OPTIONS') {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }
    if (route.request().method() === 'PUT') {
      submittedConfiguration = route.request().postDataJSON();
      configuration = {
        ...configuration,
        revision: configuration.revision + 1,
        enabled: submittedConfiguration.enabled,
        status: submittedConfiguration.enabled ? 'active' : 'draft',
        pricing_mode: submittedConfiguration.pricing_mode,
        commission_rate_bps: submittedConfiguration.commission_rate_bps,
        commission_rate_percent: (submittedConfiguration.commission_rate_bps / 100).toFixed(2),
      };
    }
    await route.fulfill({
      headers: corsHeaders,
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: configuration }),
    });
  });
  await page.route(/\/admin\/commission\/history$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({
      headers: corsHeaders,
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data: [] }),
    }));
  await page.route(/\/admin\/commission\/financials$/, (route) => route.request().method() === 'OPTIONS'
    ? route.fulfill({ status: 204, headers: corsHeaders })
    : route.fulfill({
     headers: corsHeaders,
     contentType: 'application/json',
     body: JSON.stringify({ success: true, data: {
       paid_orders: 0,
       restaurant_base_value: '0.00',
       commission_gross: '0.00',
       customer_order_value: '0.00',
       payfast_fees_reported: '0.00',
       payfast_fees_estimated: '0.00',
       whatsapp_cost_estimate: '0.00',
       email_cost_estimate: '0.00',
       commission_by_item: [],
       recent_orders: [],
       profit_note: 'Gross commission is not profit.',
     } }),
    }));

  await page.goto('/admin/settings.html', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#settings-commission')).toBeVisible();
  await expect(page.locator('#settings-commission')).toContainText('Flat item commission is disabled');
  await expect(page.locator('#settings-commission')).toContainText('actual fees vary');
  await expect(page.locator('#settings-commission')).toContainText('Base R150.00 → proposed R159.80');
  await expect(page.locator('#settings-commission')).toContainText('Pricing method');
  await expect(page.locator('#commission-commission_rate_percent')).toHaveValue('6.53');

  await page.locator('#commission-commission_rate_percent').fill('10');
  await page.locator('#commission-enabled').check();
  await page.locator('#commission-reason').fill('Reconfirm launch estimates');
  await page.locator('#commissionConfigForm button[type="submit"]').click();
  await expect.poll(() => submittedConfiguration?.commission_rate_bps).toBe(1000);
  expect(submittedConfiguration.enabled).toBe(true);
  expect(submittedConfiguration.payfast_percent_bps).toBe(320);
  expect(submittedConfiguration.email_cost).toBe('0.00');
  expect(submittedConfiguration.pricing_mode).toBe('flat_commission');
  expect(submittedConfiguration.expected_revision).toBe(1);
  expect(submittedConfiguration.reason).toBe('Reconfirm launch estimates');

  await page.locator('#commission-pricing-mode').selectOption('basket_cost_recovery');
  await page.locator('#commission-reason').fill('Enable basket-level cost recovery');
  await page.locator('#commissionConfigForm button[type="submit"]').click();
  await expect.poll(() => submittedConfiguration?.pricing_mode).toBe('basket_cost_recovery');
  await expect(page.locator('#settings-commission')).toContainText('Basket cost recovery is enabled');
  await expect(page.locator('#settings-commission')).toContainText('Discounted basket R97.00 → customer total R103.33');
});

test('admin menu editor writes the base price and displays backend selling-price fields', async ({ page }) => {
  const corsHeaders = {
    'Access-Control-Allow-Origin': 'http://127.0.0.1:4173',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, X-CSRF-Token, X-Session-Token',
    'Access-Control-Allow-Methods': 'GET, POST, PUT, OPTIONS',
  };
  let product = {
    id: 17,
    category_id: 1,
    name: 'Test kota',
    description: 'Test menu item',
    base_price: 97,
    selling_price: 106.7,
    proposed_selling_price: 106.7,
    commission_status: 'active',
    price: 97,
    is_available: true,
    status: 'active',
    image_url: null,
    image_key: null,
    options: [],
  };
  let submittedProduct;

  await page.route(/^https?:\/\/(?!127\.0\.0\.1|localhost)/, (route) => route.abort());
  await page.route(/pwa\.js$/, (route) => route.abort());
  await page.route('**/js/dashboard.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../js/dashboard.js'),
  }));
  await page.route('**/js/admin-live.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../js/admin-live.js'),
  }));
  await page.route('**/public%20assets/js/config.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../public assets/js/config.js'),
  }));
  await page.route('**/public%20assets/js/api/api.js', (route) => route.fulfill({
    path: require('path').resolve(__dirname, '../../public assets/js/api/api.js'),
  }));
  await page.route(/https:\/\/api\.foodbyk\.co\.za\//, async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (route.request().method() === 'OPTIONS') {
      await route.fulfill({ status: 204, headers: corsHeaders });
      return;
    }
    if (path === '/admin/products/17' && route.request().method() === 'PUT') {
      submittedProduct = route.request().postDataJSON();
      product = {
        ...product,
        base_price: submittedProduct.base_price,
        selling_price: submittedProduct.base_price * 1.1,
        price: submittedProduct.base_price,
        proposed_selling_price: submittedProduct.base_price * 1.1,
      };
    }
    const data = path === '/auth/me'
      ? { id: 7, role: 'admin', full_name: 'Test Admin' }
      : path === '/admin/categories'
        ? [{ id: 1, name: 'Kota' }]
        : path === '/admin/products' || path === '/admin/products/17'
          ? path === '/admin/products' ? [product] : product
          : [];
    await route.fulfill({
      headers: { ...corsHeaders, 'X-CSRF-Token': 'test-csrf-token' },
      contentType: 'application/json',
      body: JSON.stringify({ success: true, data }),
    });
  });

  await page.goto('/admin/menu-items.html', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#adminLoadingState')).toHaveCount(0);
  const productCard = page.locator('#menuGrid .menu-card');
  await expect(productCard).toContainText('Base R97.00 · Current R106.70');
  await page.getByRole('button', { name: 'Edit' }).click();
  await expect(page.locator('#itemPrice')).toHaveValue('97');
  await page.locator('#itemPrice').fill('100');
  await page.locator('#menuForm button[type="submit"]').click();
  await expect.poll(() => submittedProduct?.base_price).toBe(100);
  expect(submittedProduct.price).toBeUndefined();
  expect(submittedProduct.selling_price).toBeUndefined();
});
