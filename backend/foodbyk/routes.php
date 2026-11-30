<?php

function registerRoutes(Router $router): void {
    $router->post('/auth/register', [AuthController::class, 'register'], [new RateLimitMiddleware('register', 10, 900)]);
    $router->post('/auth/login', [AuthController::class, 'login'], [new RateLimitMiddleware('login')]);
    $router->post('/auth/admin-login/verify', [AuthController::class, 'verifyAdminLoginCode'], [new RateLimitMiddleware('admin_verification', 5, 900)]);
    $router->post('/auth/admin-login/resend', [AuthController::class, 'resendAdminLoginCode'], [new RateLimitMiddleware('admin_verification', 3, 900)]);
    $router->post('/auth/verify-email', [AuthController::class, 'verifyEmail']);
    $router->post('/auth/resend-verification', [AuthController::class, 'resendVerificationEmail'], [new RateLimitMiddleware('verification', 3, 900)]);
    $router->post('/auth/forgot-password', [AuthController::class, 'requestPasswordReset'], [new RateLimitMiddleware('request')]);
    $router->post('/auth/reset-password', [AuthController::class, 'resetPassword'], [new RateLimitMiddleware('reset')]);
    

    $router->get('/health', [HealthController::class, 'check']);
    $router->get('/business/settings', [BusinessSettingsController::class, 'publicSettings']);
    $router->get('/products', [ProductController::class, 'index']);
    $router->get('/products/search', [ProductController::class, 'search']);
    $router->get('/products/{id}', [ProductController::class, 'show']);
    $router->get('/categories', [CategoryController::class, 'index']);
    $router->get('/categories/{id}', [CategoryController::class, 'show']);
    $router->get('/categories/{id}/products', [CategoryController::class, 'products']);
    $router->get('/products/category/{id}', [ProductController::class, 'byCategory']);
    $router->get('/promotions/active', [PromotionController::class, 'active']);
    // Keep expensive retrieval calls to one question per client every four minutes.
    $router->post('/assistant/ask', [AssistantController::class, 'ask'], [new RateLimitMiddleware('assistant', 1, 240)]);

    $customer = [new AuthMiddleware(), RoleMiddleware::customer(), new CsrfMiddleware()];
    $customerProtected = [new AuthMiddleware(), RoleMiddleware::customer(), new CsrfMiddleware(), new CustomerPolicyMiddleware()];
    $customerReadProtected = [new AuthMiddleware(), RoleMiddleware::customer(), new CustomerPolicyMiddleware()];
    $router->post('/promotions/validate-cart', [PromotionController::class, 'validateCart'], [new AuthMiddleware(), RoleMiddleware::customer(), new CustomerPolicyMiddleware()]);
    $staff = [new AuthMiddleware(), RoleMiddleware::staffOrAdmin(), new CsrfMiddleware()];
    $admin = [new AuthMiddleware(), RoleMiddleware::admin(), new CsrfMiddleware()];

    $router->get('/support/tickets', [SupportTicketController::class, 'customerIndex'], $customerReadProtected);
    $router->post('/support/tickets', [SupportTicketController::class, 'create'], $customerProtected);
    $router->get('/admin/support/tickets', [SupportTicketController::class, 'adminIndex'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/support/tickets/{id}', [SupportTicketController::class, 'adminShow'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->post('/admin/support/tickets/{id}/replies', [SupportTicketController::class, 'reply'], $admin);
    $router->put('/admin/support/tickets/{id}/status', [SupportTicketController::class, 'updateStatus'], $admin);

    $authenticated = [new AuthMiddleware(), new CsrfMiddleware()];
    $router->post('/auth/logout', [AuthController::class, 'logout'], $authenticated);
    $router->get('/auth/me', [AuthController::class, 'me'], [new AuthMiddleware(), new CsrfMiddleware()]);
    $router->put('/account/profile', [AuthController::class, 'updateCustomerProfile'], $customer);
    $router->post('/account/policies', [AuthController::class, 'acceptPolicies'], $customer);
    $router->delete('/account', [AuthController::class, 'deleteAccount'], $customer);
    $router->post('/auth/change-password', [AuthController::class, 'changePassword'], $authenticated);

    $router->post('/cart/items', [CartController::class, 'add'], $customerProtected);
    $router->get('/cart', [CartController::class, 'view'], $customerReadProtected);
    $router->put('/cart/items/{id}', [CartController::class, 'updateQuantity'], $customerProtected);
    $router->delete('/cart/items/{id}', [CartController::class, 'removeItem'], $customerProtected);
    $router->delete('/cart', [CartController::class, 'clear'], $customerProtected);

    $router->post('/checkout/preview', [CheckoutController::class, 'preview'], $customerProtected);
    $router->get('/checkout/slots', [CheckoutController::class, 'slots'], $customerReadProtected);
    $router->post('/checkout/submit', [CheckoutController::class, 'submit'], $customerProtected);

    $router->get('/addresses', [AddressController::class, 'index'], $customerReadProtected);
    $router->post('/addresses', [AddressController::class, 'create'], $customerProtected);
    $router->put('/addresses/{id}', [AddressController::class, 'update'], $customerProtected);
    $router->delete('/addresses/{id}', [AddressController::class, 'remove'], $customerProtected);
    $router->post('/addresses/{id}/default', [AddressController::class, 'setDefault'], $customerProtected);

    $router->post('/payments/token-webhook', [PaymentController::class, 'tokenWebhook']);
    $router->post('/payments/charge-webhook', [PaymentController::class, 'chargeWebhook']);
    $router->get('/payments/return', [PaymentController::class, 'returnFromPayFast']);
    $router->get('/payments/cancel', [PaymentController::class, 'cancelFromPayFast']);

    $router->get('/push/public-key', [PushController::class, 'publicKey']);
    $router->post('/push/subscribe', [PushController::class, 'subscribe'], [new AuthMiddleware(), new CsrfMiddleware()]);
    $router->post('/push/unsubscribe', [PushController::class, 'unsubscribe'], [new AuthMiddleware(), new CsrfMiddleware()]);
    $router->get('/staff/orders/unacknowledged', [PushController::class, 'unacknowledgedOrders'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->post('/staff/orders/{id}/acknowledge', [PushController::class, 'acknowledgeOrder'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin(), new CsrfMiddleware()]);

    $router->get('/staff/orders/incoming', [OrderController::class, 'incoming'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->get('/staff/orders', [OrderController::class, 'staffIndex'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->get('/staff/orders/slots', [OrderController::class, 'availableSlots'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->get('/staff/products', [ProductController::class, 'staffIndex'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->put('/staff/products/{id}/availability', [ProductController::class, 'setStaffAvailability'], $staff);
    $router->get('/staff/analytics', [AnalyticsController::class, 'staffSummary'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->post('/staff/orders/{id}/adjust', [OrderController::class, 'adjust'], $staff);
    $router->post('/staff/orders/{id}/confirm', [OrderController::class, 'confirm'], $staff);
    $router->post('/staff/orders/{id}/decline', [OrderController::class, 'decline'], $staff);
    $router->post('/staff/orders/{id}/refund-eligibility', [OrderController::class, 'refundEligibility'], $staff);
    $router->post('/staff/orders/{id}/refund', [OrderController::class, 'refund'], $staff);
    $router->get('/staff/orders/{id}/refund-status', [OrderController::class, 'refundStatus'], [new AuthMiddleware(), RoleMiddleware::staffOrAdmin()]);
    $router->post('/staff/orders/{id}/advance', [OrderController::class, 'advance'], $staff);
$router->get('/staff/orders/{id}', [OrderController::class, 'staffShow'], $staff);
    $router->get('/orders', [OrderController::class, 'index'], $customerReadProtected);
    $router->get('/orders/{id}', [OrderController::class, 'show'], $customerReadProtected);
    $router->post('/orders/{id}/cancel', [OrderController::class, 'cancel'], $customerProtected);
    $router->get('/loyalty/balance', [LoyaltyController::class, 'balance'], $customerReadProtected);
    $router->get('/loyalty/history', [LoyaltyController::class, 'history'], $customerReadProtected);

    $router->get('/admin/analytics', [AnalyticsController::class, 'adminSummary'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/staff', [AdminController::class, 'staff'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/products', [AdminController::class, 'products'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/promotions', [AdminController::class, 'promotions'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/settings', [AdminController::class, 'settings'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/commission/config', [CommissionController::class, 'configuration'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/commission/history', [CommissionController::class, 'history'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/commission/financials', [CommissionController::class, 'financials'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->get('/admin/customers', [AdminController::class, 'customers'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->put('/admin/customers/{id}', [AdminController::class, 'updateCustomer'], [new AuthMiddleware(), RoleMiddleware::admin(), new CsrfMiddleware()]);
    $router->post('/admin/staff', [AdminController::class, 'addStaff'], $admin);
    $router->put('/admin/staff/{id}', [AdminController::class, 'updateStaff'], $admin);
    $router->delete('/admin/staff/{id}', [AdminController::class, 'removeStaff'], $admin);
    $router->post('/admin/products/image', [AdminController::class, 'uploadProductImage'], $admin);
    $router->post('/admin/products', [AdminController::class, 'addProduct'], $admin);
    $router->put('/admin/products/{id}', [AdminController::class, 'updateProduct'], $admin);
    $router->delete('/admin/products/{id}', [AdminController::class, 'removeProduct'], $admin);
    $router->post('/admin/promotions', [AdminController::class, 'addPromotion'], $admin);
    $router->put('/admin/promotions/{id}', [AdminController::class, 'updatePromotion'], $admin);
    $router->delete('/admin/promotions/{id}', [AdminController::class, 'removePromotion'], $admin);
    $router->put('/admin/settings', [AdminController::class, 'updateSettings'], $admin);
    $router->put('/admin/commission/config', [CommissionController::class, 'updateConfiguration'], $admin);
    $router->get('/admin/categories', [AdminController::class, 'categories'], [new AuthMiddleware(), RoleMiddleware::admin()]);
    $router->post('/admin/categories', [AdminController::class, 'addCategory'], $admin);
    $router->put('/admin/categories/{id}', [AdminController::class, 'updateCategory'], $admin);
    $router->delete('/admin/categories/{id}', [AdminController::class, 'removeCategory'], $admin);
        
}
