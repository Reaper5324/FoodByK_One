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
    enabled: false,
    reference_base_subtotal: '97.00',
    embedded_menu_rate_bps: 330,
    embedded_menu_rate_percent: '3.30',
    payfast_percent_bps: 320,
    payfast_percent: '3.20',
    payfast_fixed_fee: '2.00',
    whatsapp_per_order: '1.02',
    email_cost: '0.00',
    source_label: 'launch_assumption',
    source_notes: 'Owner-provided assumptions; actual merchant terms not verified.',
    basket_recovery_examples: [
      { base_subtotal: '97.00', customer_total: '103.33' },
      { base_subtotal: '150.00', customer_total: '158.08' },
      { base_subtotal: '250.00', customer_total: '261.39' },
    ],
    hybrid_pricing_examples: [
      { base_subtotal: '97.00', menu_subtotal: '100.20', service_fee: '3.13', customer_total: '103.33' },
      { base_subtotal: '150.00', menu_subtotal: '154.95', service_fee: '3.13', customer_total: '158.08' },
      { base_subtotal: '250.00', menu_subtotal: '258.25', service_fee: '3.14', customer_total: '261.39' },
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
        embedded_menu_rate_bps: submittedConfiguration.embedded_menu_rate_bps,
        embedded_menu_rate_percent: (submittedConfiguration.embedded_menu_rate_bps / 100).toFixed(2),
        payfast_percent_bps: submittedConfiguration.payfast_percent_bps,
        payfast_percent: (submittedConfiguration.payfast_percent_bps / 100).toFixed(2),
        payfast_fixed_fee: submittedConfiguration.payfast_fixed_fee,
        whatsapp_per_order: submittedConfiguration.whatsapp_per_order,
        email_cost: submittedConfiguration.email_cost,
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
  await expect(page.locator('#settings-commission')).toContainText('Hybrid menu pricing is disabled');
  await expect(page.locator('#settings-commission')).toContainText('not verified against settlement');
  await expect(page.locator('#settings-commission')).toContainText('Base R97.00 → menu items R100.20 + service fee R3.13 = R103.33');
  await expect(page.locator('#settings-commission')).toContainText('Base R150.00 → menu items R154.95 + service fee R3.13 = R158.08');
  await expect(page.locator('#settings-commission')).toContainText('Base R250.00 → menu items R258.25 + service fee R3.14 = R261.39');
  await expect(page.locator('#settings-commission')).not.toContainText('Flat item commission');
  await expect(page.locator('#commission-commission_rate_percent')).toHaveCount(0);
  await expect(page.locator('#commission-pricing-mode')).toHaveCount(0);

  await page.locator('#commission-embedded_menu_rate_percent').fill('3.30');
  await page.locator('#commission-payfast_percent').fill('3.2');
  await page.locator('#commission-payfast_fixed_fee').fill('2.00');
  await page.locator('#commission-whatsapp_per_order').fill('1.02');
  await page.locator('#commission-enabled').check();
  await page.locator('#commission-reason').fill('Confirm hybrid pricing launch assumptions');
  await page.locator('#commissionConfigForm button[type="submit"]').click();
  await expect.poll(() => submittedConfiguration?.expected_revision).toBe(1);
  expect(submittedConfiguration.enabled).toBe(true);
  expect(submittedConfiguration.embedded_menu_rate_bps).toBe(330);
  expect(submittedConfiguration.payfast_percent_bps).toBe(320);
  expect(submittedConfiguration.email_cost).toBe('0.00');
  expect(submittedConfiguration.payfast_fixed_fee).toBe('2.00');
  expect(submittedConfiguration.whatsapp_per_order).toBe('1.02');
  expect(submittedConfiguration.reason).toBe('Confirm hybrid pricing launch assumptions');
  expect(submittedConfiguration).not.toHaveProperty('pricing_mode');
  expect(submittedConfiguration).not.toHaveProperty('commission_rate_bps');
  await expect(page.locator('#settings-commission')).toContainText('Hybrid menu pricing is enabled');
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
    selling_price: 100.2,
    proposed_selling_price: 100.2,
    commission_status: 'active',
    pricing_mode: 'basket_cost_recovery',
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
        selling_price: Math.round(submittedProduct.base_price * 1.033 * 100) / 100,
        price: submittedProduct.base_price,
        proposed_selling_price: Math.round(submittedProduct.base_price * 1.033 * 100) / 100,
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
  await expect(productCard).toContainText('Base R97.00 · Menu R100.20 (embedded commission; service fee may apply)');
  await page.getByRole('button', { name: 'Edit' }).click();
  await expect(page.locator('#itemPrice')).toHaveValue('97');
  await page.locator('#itemPrice').fill('100');
  await page.locator('#menuForm button[type="submit"]').click();
  await expect.poll(() => submittedProduct?.base_price).toBe(100);
  expect(submittedProduct.price).toBeUndefined();
  expect(submittedProduct.selling_price).toBeUndefined();
});
