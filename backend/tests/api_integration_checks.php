<?php

$baseUrl = rtrim(getenv('API_BASE_URL') ?: 'http://127.0.0.1:8080', '/');
$dbName = getenv('TEST_DB_NAME') ?: '';
if ($dbName !== 'foodbyk_test') {
    fwrite(STDERR, "Refusing API integration checks: TEST_DB_NAME must be exactly foodbyk_test.\n");
    exit(2);
}

function apiExpect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function apiEmbeddedMenuPriceCents(int $basePriceCents, int $rateBps = 330): int {
    return intdiv(($basePriceCents * (10000 + $rateBps)) + 5000, 10000);
}

function apiRecoveryTargetCents(int $baseSubtotalCents, int $percentBps = 320, int $fixedCents = 302): int {
    $numerator = ($baseSubtotalCents + $fixedCents) * 10000;
    $denominator = 10000 - $percentBps;
    return intdiv($numerator, $denominator) + ($numerator % $denominator === 0 ? 0 : 1);
}

function apiRequest(string $method, string $path, ?array $body = null, array $headers = [], ?string $cookieFile = null): array {
    global $baseUrl;
    $handle = curl_init($baseUrl . $path);
    $requestHeaders = array_merge(['Accept: application/json'], $headers);
    if ($body !== null) $requestHeaders[] = 'Content-Type: application/json';
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_TIMEOUT => 10,
    ]);
    if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    if ($cookieFile !== null) {
        curl_setopt($handle, CURLOPT_COOKIEFILE, $cookieFile);
        curl_setopt($handle, CURLOPT_COOKIEJAR, $cookieFile);
    }
    $raw = curl_exec($handle);
    if ($raw === false) {
        $message = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('API request failed: ' . $message);
    }
    $headerSize = curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    $rawHeaders = substr($raw, 0, $headerSize);
    $responseHeaders = [];

    foreach (preg_split('/\r?\n/', trim($rawHeaders)) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            $value = trim($value);
            if ($name === 'set-cookie') {
                // A response can carry several Set-Cookie headers; keep them all.
                $responseHeaders['set-cookie'][] = $value;
            } else {
                $responseHeaders[$name] = $value;
            }
        }
    }
    $responseBody = substr($raw, $headerSize);
    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody, 'json' => json_decode($responseBody, true)];
}

/** Dispatches requests together so final slot reservations contend in the API. */
function apiConcurrentRequests(array $requests): array {
    global $baseUrl;
    $multi = curl_multi_init();
    $handles = [];
    foreach ($requests as $index => $request) {
        $handle = curl_init($baseUrl . $request['path']);
        $headers = array_merge(['Accept: application/json', 'Content-Type: application/json'], $request['headers']);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => json_encode($request['body'], JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 15, CURLOPT_COOKIEFILE => $request['cookie'], CURLOPT_COOKIEJAR => $request['cookie'],
        ]);
        curl_multi_add_handle($multi, $handle);
        $handles[$index] = $handle;
    }
    do { $status = curl_multi_exec($multi, $running); if ($running) curl_multi_select($multi, 1.0); } while ($running && $status === CURLM_OK);
    $results = [];
    foreach ($handles as $index => $handle) {
        $results[$index] = ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'json' => json_decode((string) curl_multi_getcontent($handle), true)];
        curl_multi_remove_handle($multi, $handle);
        curl_close($handle);
    }
    curl_multi_close($multi);
    return $results;
}

/**
 * Returns the cookie name from a raw Set-Cookie header value.
 */
function cookieName(string $setCookie): string {
    return trim(explode('=', $setCookie, 2)[0]);
}

$pdo = new PDO(
    'mysql:host=' . (getenv('TEST_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('TEST_DB_PORT') ?: '3306') . ';dbname=' . $dbName . ';charset=utf8mb4',
    getenv('TEST_DB_USER') ?: 'root',
    getenv('TEST_DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$originalCommissionConfig = $pdo->query('SELECT * FROM commission_configurations WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$email = 'api-check-' . bin2hex(random_bytes(8)) . '@example.test';
$secondEmail = 'api-check-owner-' . bin2hex(random_bytes(8)) . '@example.test';
$adminEmail = 'api-check-admin-' . bin2hex(random_bytes(8)) . '@example.test';
$cookieFile = tempnam(sys_get_temp_dir(), 'foodbyk-cookie-');
$secondCookieFile = tempnam(sys_get_temp_dir(), 'foodbyk-cookie-');
$adminCookieFile = tempnam(sys_get_temp_dir(), 'foodbyk-cookie-');
$password = 'BlueRiver!9072';
$productId = null;
$secondProductId = null;
$createdCategoryId = null;
$adminUserId = null;
$originalAdminEmail2fa = null;
$originalDeliveryEnabled = null;
$legacyFreeDeliveryPromotionId = null;
$originalCapacity = null;
$originalAdvance = null;
$registrationRateLimitIdentifiers = [];
$addressRaceMulti = null;
$addressRaceHandle = null;

try {
    $health = apiRequest('GET', '/health');
    apiExpect($health['status'] === 200 && ($health['json']['success'] ?? false), 'Health endpoint must return a successful JSON envelope.');

    $products = apiRequest('GET', '/products');
    apiExpect($products['status'] === 200 && ($products['json']['success'] ?? false), 'Public products endpoint must be reachable.');
    apiExpect(is_array($products['json']['data'] ?? null), 'Public products must return a JSON list.');
    foreach ($products['json']['data'] as $product) {
        apiExpect(isset($product['id'], $product['name'], $product['price']), 'Public product records must include stable identifiers, names, and prices.');
        apiExpect(is_numeric($product['price']) && (float) $product['price'] >= 0, 'Public catalogue prices must be non-negative numeric values.');
        apiExpect(is_array($product['options'] ?? null), 'Public products must return product options as a list.');
        apiExpect(!array_key_exists('base_price', $product) && !array_key_exists('commission_status', $product),
            'Public product responses must not expose admin base-price or commission configuration fields.');
    }

    $categories = apiRequest('GET', '/categories');
    apiExpect($categories['status'] === 200 && ($categories['json']['success'] ?? false)
        && is_array($categories['json']['data'] ?? null), 'Public categories must return a successful JSON list.');
    $promotions = apiRequest('GET', '/promotions/active');
    apiExpect($promotions['status'] === 200 && ($promotions['json']['success'] ?? false)
        && is_array($promotions['json']['data'] ?? null), 'Active promotions must return a successful JSON list.');
    $missingProduct = apiRequest('GET', '/products/999999999');
    apiExpect($missingProduct['status'] === 404, 'Unknown product identifiers must return not found.');

    $unauthenticatedCart = apiRequest('GET', '/cart');
    apiExpect($unauthenticatedCart['status'] === 401, 'Cart data must require authentication.');
    $unauthenticatedAdmin = apiRequest('GET', '/admin/staff');
    apiExpect($unauthenticatedAdmin['status'] === 401, 'Admin data must require authentication.');
    $unauthenticatedCommission = apiRequest('GET', '/admin/commission/config');
    apiExpect($unauthenticatedCommission['status'] === 401, 'Commission configuration must require authentication.');

    $invalidRegistration = apiRequest('POST', '/auth/register', ['name' => 'Bad Input', 'email' => 'not-an-email', 'password' => 'weak']);
    apiExpect($invalidRegistration['status'] >= 400 && $invalidRegistration['status'] < 500, 'Invalid registration data must be rejected by the API.');

    $registration = apiRequest('POST', '/auth/register', [
        'name' => 'Integration Customer',
        'email' => $email,
        'password' => $password,
        'phone' => '+27820000000',
        'terms_accepted' => true,
        'privacy_notice_acknowledged' => true,
    ], ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($registration['status'] === 201 && ($registration['json']['success'] ?? false), 'Valid customer registration must create an account.');
    apiExpect(($registration['json']['data']['verification_required'] ?? false) === true, 'Registration must require email verification.');
    apiExpect(!isset($registration['headers']['set-cookie']), 'Registration must not start a session before the email is verified.');
    $duplicateRegistration = apiRequest('POST', '/auth/register', [
        'name' => 'Integration Customer',
        'email' => '  ' . strtoupper($email) . '  ',
        'password' => $password,
        'phone' => '+27820000000',
        'terms_accepted' => true,
        'privacy_notice_acknowledged' => true,
    ], ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($duplicateRegistration['status'] === $registration['status']
        && $duplicateRegistration['json'] === $registration['json'],
        'Duplicate and new valid registrations must have indistinguishable responses.');
    apiExpect(!isset($registration['json']['data']['email_sent']) && !isset($registration['json']['data']['email']),
        'Registration acknowledgements must not expose email delivery or echo account identity.');
    $normalizedRegistrationCount = $pdo->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
    $normalizedRegistrationCount->execute([$email]);
    apiExpect((int) $normalizedRegistrationCount->fetchColumn() === 1,
        'A duplicate registration using a whitespace-padded, case-variant email must not create another account.');

    // Exercise the per-email registration throttle from a unique synthetic IP
    // and remove only this test's rate-limit records during teardown.
    $registrationLimitEmail = 'api-rate-limit-' . bin2hex(random_bytes(8)) . '@example.test';
    $registrationLimitIp = '203.0.113.' . random_int(1, 254);
    $registrationRateLimitIdentifiers = [
        'register:ip:' . $registrationLimitIp,
        'register:email:' . hash('sha256', strtolower(trim($registrationLimitEmail))),
    ];
    $registrationLimitRequest = [
        'name' => 'Rate Limit Fixture',
        'email' => $registrationLimitEmail,
        'password' => $password,
        'terms_accepted' => false,
        'privacy_notice_acknowledged' => false,
    ];
    $registrationEmailVariants = [
        $registrationLimitEmail,
        '  ' . strtoupper($registrationLimitEmail) . '  ',
        strtoupper($registrationLimitEmail),
    ];
    foreach ($registrationEmailVariants as $emailVariant) {
        $request = $registrationLimitRequest;
        $request['email'] = $emailVariant;
        $allowedRegistrationAttempt = apiRequest('POST', '/auth/register', $request, [
            'X-Real-IP: ' . $registrationLimitIp,
        ]);
        apiExpect($allowedRegistrationAttempt['status'] === 400,
            'The first three registration requests must reach validation; received HTTP '
            . $allowedRegistrationAttempt['status'] . ' with body ' . $allowedRegistrationAttempt['body']);
    }
    $throttledRegistrationRequest = $registrationLimitRequest;
    $throttledRegistrationRequest['email'] = '  ' . strtoupper($registrationLimitEmail) . '  ';
    $throttledRegistrationAttempt = apiRequest('POST', '/auth/register', $throttledRegistrationRequest, [
        'X-Real-IP: ' . $registrationLimitIp,
    ]);
    apiExpect($throttledRegistrationAttempt['status'] === 429,
        'The fourth request for the same normalized registration email must be rate limited; received HTTP '
        . $throttledRegistrationAttempt['status'] . ' with body ' . $throttledRegistrationAttempt['body']);

    $rateLimitPlaceholders = implode(',', array_fill(0, count($registrationRateLimitIdentifiers), '?'));
    $expireRegistrationLimitRecords = $pdo->prepare(
        "UPDATE login_attempts
         SET attempted_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 901 SECOND)
         WHERE identifier IN ({$rateLimitPlaceholders})"
    );
    $expireRegistrationLimitRecords->execute($registrationRateLimitIdentifiers);
    $expiredRegistrationLimitAttempt = apiRequest('POST', '/auth/register', $throttledRegistrationRequest, [
        'X-Real-IP: ' . $registrationLimitIp,
    ]);
    apiExpect($expiredRegistrationLimitAttempt['status'] === 400,
        'Expired registration attempts must leave the request available for validation; received HTTP '
        . $expiredRegistrationLimitAttempt['status'] . ' with body ' . $expiredRegistrationLimitAttempt['body']);

    // Unverified customers must not be able to sign in.
    $unverifiedLogin = apiRequest('POST', '/auth/login', ['email' => $email, 'password' => $password], ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect(($unverifiedLogin['json']['success'] ?? true) === false, 'Unverified customers must not be able to sign in.');
    apiExpect(($unverifiedLogin['json']['data']['email_verification_required'] ?? false) === true, 'Unverified login must report that email verification is required.');
    apiExpect(!isset($unverifiedLogin['headers']['set-cookie']), 'Unverified login must not set a session cookie.');

    // The real verification token is only emailed, so mark the email verified directly in the test DB.
    $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE email = ?')->execute([$email]);

    $login = apiRequest('POST', '/auth/login', ['email' => $email, 'password' => $password], ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($login['status'] === 200 && ($login['json']['success'] ?? false), 'Verified customer login must succeed.');

    $originalAdminEmail2fa = (int) $pdo->query('SELECT admin_email_2fa_enabled FROM business_settings WHERE id = 1')->fetchColumn();
    $originalDeliveryEnabled = (int) $pdo->query('SELECT delivery_enabled FROM business_settings WHERE id = 1')->fetchColumn();
    $adminRoleId = (int) $pdo->query("SELECT id FROM roles WHERE role_name = 'admin'")->fetchColumn();
    $insertAdmin = $pdo->prepare('INSERT INTO users (name, email, password_hash, role_id) VALUES (?, ?, ?, ?)');
    $insertAdmin->execute(['Integration Admin', $adminEmail, password_hash($password, PASSWORD_DEFAULT), $adminRoleId]);
    $adminUserId = (int) $pdo->lastInsertId();
    $challengeToken = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO admin_login_challenges (token_hash, user_id, code_hash, expires_at, resend_after) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), DATE_ADD(NOW(), INTERVAL 60 SECOND))')
        ->execute([hash('sha256', $challengeToken), $adminUserId, password_hash('482913', PASSWORD_DEFAULT)]);
    $earlyAdminResend = apiRequest('POST', '/auth/admin-login/resend', ['challenge_token' => $challengeToken]);
    apiExpect(($earlyAdminResend['json']['success'] ?? true) === false, 'Admin verification codes must not be resendable during the cooldown.');
    $badAdminCode = apiRequest('POST', '/auth/admin-login/verify', ['challenge_token' => $challengeToken, 'code' => '111111'], [], $adminCookieFile);
    apiExpect($badAdminCode['status'] === 401 && !isset($badAdminCode['headers']['set-cookie']), 'An incorrect admin code must not create an authenticated session.');
    $verifiedAdmin = apiRequest('POST', '/auth/admin-login/verify', ['challenge_token' => $challengeToken, 'code' => '482913'], [], $adminCookieFile);
    apiExpect($verifiedAdmin['status'] === 200 && ($verifiedAdmin['json']['success'] ?? false)
        && ($verifiedAdmin['json']['data']['role'] ?? null) === 'admin', 'A valid admin email code must create the administrator session.');
    $replayedAdminCode = apiRequest('POST', '/auth/admin-login/verify', ['challenge_token' => $challengeToken, 'code' => '482913'], [], $adminCookieFile);
    apiExpect($replayedAdminCode['status'] === 401, 'A successful admin login code must be single-use.');
    $adminMe = apiRequest('GET', '/auth/me', null, [], $adminCookieFile);
    apiExpect(($adminMe['json']['data']['role'] ?? null) === 'admin' && isset($adminMe['headers']['x-csrf-token']), 'Verified admin login must establish the normal authenticated, CSRF-protected session.');
    $commissionConfig = apiRequest('GET', '/admin/commission/config', null, [], $adminCookieFile);
    apiExpect(($commissionConfig['json']['success'] ?? false)
        && ($commissionConfig['json']['data']['status'] ?? '') === 'draft'
        && ($commissionConfig['json']['data']['enabled'] ?? true) === false
        && ($commissionConfig['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery',
        'Admins must see the persisted hybrid pricing mode and its disabled state.');
    apiExpect((int) ($commissionConfig['json']['data']['embedded_menu_rate_bps'] ?? 0) === 330,
        'The approved embedded menu commission must be shown in the admin configuration.');
    apiExpect(($commissionConfig['json']['data']['basket_recovery_examples'][0]['customer_total'] ?? '') === '103.33',
        'Admin basket examples must use the configured full-payment cost-recovery formula.');
    $commissionRevision = (int) ($commissionConfig['json']['data']['revision'] ?? 0);
    $commissionUpdate = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => $commissionRevision,
        'enabled' => true,
        'pricing_mode' => 'basket_cost_recovery',
        'embedded_menu_rate_bps' => 330,
        'reference_base_subtotal' => '97.00',
        'payfast_percent_bps' => 320,
        'payfast_fixed_fee' => '2.00',
        'whatsapp_per_order' => '1.02',
        'email_cost' => '0.00',
        'reason' => 'Enable hybrid menu and service-fee pricing',
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect(($commissionUpdate['json']['success'] ?? false)
        && ($commissionUpdate['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery'
        && ($commissionUpdate['json']['data']['status'] ?? '') === 'active'
        && ($commissionUpdate['json']['data']['enabled'] ?? false) === true,
        'An administrator must be able to enable the centrally configured hybrid pricing assumptions.');
    $flatModeRejected = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => $commissionRevision + 1,
        'pricing_mode' => 'flat_commission',
        'enabled' => true,
        'reason' => 'Fixed per-item pricing is not supported for hybrid pricing',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($flatModeRejected['json']['success'] ?? true) === false,
        'The admin API must reject fixed per-item commission mode.');
    $staleCommissionUpdate = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => $commissionRevision,
        'enabled' => true,
        'reason' => 'Stale update must be rejected',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($staleCommissionUpdate['json']['success'] ?? true) === false,
        'Commission updates must reject a stale expected revision.');
    $disabledCommission = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => $commissionRevision + 1,
        'enabled' => false,
        'reason' => 'Verify commission can be disabled',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($disabledCommission['json']['success'] ?? false)
        && ($disabledCommission['json']['data']['status'] ?? '') === 'draft'
        && ($disabledCommission['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery',
        'Disabling hybrid pricing must preserve its configuration without changing stored menu prices.');
    $reenabledCommission = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => $commissionRevision + 2,
        'enabled' => true,
        'reason' => 'Enable hybrid pricing for basket integration checks',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($reenabledCommission['json']['success'] ?? false)
        && ($reenabledCommission['json']['data']['status'] ?? '') === 'active'
        && ($reenabledCommission['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery',
        'Re-enabling recovery must retain the sole supported basket-level pricing mode.');
    $commissionHistory = apiRequest('GET', '/admin/commission/history', null, [], $adminCookieFile);
    apiExpect(($commissionHistory['json']['success'] ?? false)
        && (int) ($commissionHistory['json']['data'][0]['revision'] ?? 0) === $commissionRevision + 3,
        'Admins must be able to read an audit history entry for each saved commission revision.');
    $adminCommissionFinancials = apiRequest('GET', '/admin/commission/financials', null, [], $adminCookieFile);
    apiExpect(($adminCommissionFinancials['json']['success'] ?? false)
        && array_key_exists('commission_gross', $adminCommissionFinancials['json']['data'] ?? [])
        && array_key_exists('payfast_fees_reported', $adminCommissionFinancials['json']['data'] ?? []),
        'Administrators must be able to review commission revenue separately from payment operating costs.');
    $enableAdminEmail2fa = apiRequest('PUT', '/admin/settings', ['admin_email_2fa_enabled' => true, 'delivery_enabled' => true], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect(($enableAdminEmail2fa['json']['success'] ?? false)
        && (bool) ($enableAdminEmail2fa['json']['data']['admin_email_2fa_enabled'] ?? false), 'An administrator must be able to enable the email-code login setting.');
    apiExpect(!((bool) ($enableAdminEmail2fa['json']['data']['delivery_enabled'] ?? true))
        && (int) $pdo->query('SELECT delivery_enabled FROM business_settings WHERE id = 1')->fetchColumn() === 0,
        'Admin settings must not re-enable delivery through a direct API field.');
    $disableAdminEmail2fa = apiRequest('PUT', '/admin/settings', ['admin_email_2fa_enabled' => false], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect(($disableAdminEmail2fa['json']['success'] ?? false)
        && !((bool) ($disableAdminEmail2fa['json']['data']['admin_email_2fa_enabled'] ?? true)), 'An administrator must be able to disable the email-code login setting.');

    $freeDeliveryCode = 'LEGACY-' . strtoupper(bin2hex(random_bytes(4)));
    $blockedFreeDeliveryCreate = apiRequest('POST', '/admin/promotions', [
        'code' => $freeDeliveryCode,
        'discount_type' => 'free_delivery',
        'discount_value' => 0,
        'is_active' => true,
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    $createdFreeDeliveryCheck = $pdo->prepare('SELECT COUNT(*) FROM promotions WHERE code = ?');
    $createdFreeDeliveryCheck->execute([$freeDeliveryCode]);
    apiExpect(($blockedFreeDeliveryCreate['json']['success'] ?? true) === false
        && (int) $createdFreeDeliveryCheck->fetchColumn() === 0,
        'Collection-only mode must reject new free-delivery promotions.');

    $insertLegacyFreeDelivery = $pdo->prepare('INSERT INTO promotions (code, discount_type, discount_value, is_active) VALUES (?, ?, ?, 1)');
    $insertLegacyFreeDelivery->execute([$freeDeliveryCode, 'free_delivery', 0.00]);
    $legacyFreeDeliveryPromotionId = (int) $pdo->lastInsertId();
    $blockedFreeDeliveryUpdate = apiRequest('PUT', '/admin/promotions/' . $legacyFreeDeliveryPromotionId, [
        'is_active' => true,
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect(($blockedFreeDeliveryUpdate['json']['success'] ?? true) === false,
        'A legacy free-delivery promotion must not be managed or reactivated through admin updates.');
    $adminPromotionList = apiRequest('GET', '/admin/promotions', null, ['Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(!in_array($freeDeliveryCode, array_column($adminPromotionList['json']['data'] ?? [], 'code'), true),
        'Legacy free-delivery promotions must stay out of the collection-only admin promotion list.');
    $publicPromotionList = apiRequest('GET', '/promotions/active');
    apiExpect(!in_array($freeDeliveryCode, array_column($publicPromotionList['json']['data'] ?? [], 'code'), true),
        'Legacy free-delivery promotions must stay out of the active customer promotion list.');

    // Every cookie the API sets, except a JS-readable CSRF cookie (if any), is
    // treated as an authentication cookie and must be HttpOnly with SameSite.
    $cookies = $login['headers']['set-cookie'] ?? [];
    apiExpect($cookies !== [], 'Login must set at least one cookie.');

    $authCookies = array_values(array_filter(
        $cookies,
        static fn (string $cookie): bool => stripos(cookieName($cookie), 'csrf') === false
    ));
    apiExpect($authCookies !== [], 'Login must set an authentication session cookie.');

    foreach ($authCookies as $authCookie) {
        $name = cookieName($authCookie);
        apiExpect(stripos($authCookie, 'httponly') !== false, "Authentication cookie '{$name}' must be HttpOnly.");
        apiExpect(stripos($authCookie, 'samesite=') !== false, "Authentication cookie '{$name}' must define SameSite behavior.");
    }

    $me = apiRequest('GET', '/auth/me', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($me['status'] === 200 && ($me['json']['success'] ?? false), 'Registration must establish a usable session.');
    apiExpect(isset($me['headers']['x-csrf-token']), 'Authenticated safe requests must expose a CSRF token.');
    apiExpect(!str_contains(json_encode($me['json'], JSON_THROW_ON_ERROR), 'password_hash'), 'Public account responses must not expose password hashes.');

    $missingCsrf = apiRequest('PUT', '/account/profile', ['full_name' => 'Integration Customer', 'email' => $email], [], $cookieFile);
    apiExpect($missingCsrf['status'] === 419, 'Authenticated writes must reject missing CSRF tokens.');
    $invalidCsrf = apiRequest('PUT', '/account/profile', ['full_name' => 'Forged Update', 'email' => $email], [
        'X-CSRF-Token: invalid-token',
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($invalidCsrf['status'] === 419, 'Authenticated writes must reject invalid CSRF tokens.');

    $updated = apiRequest('PUT', '/account/profile', ['full_name' => 'Integration Customer Updated', 'email' => $email], [
        'X-CSRF-Token: ' . $me['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($updated['status'] === 200 && ($updated['json']['success'] ?? false), 'Valid authenticated profile writes must succeed with CSRF protection.');

    $customerAdminAttempt = apiRequest('GET', '/admin/staff', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($customerAdminAttempt['status'] === 403, 'Customer sessions must not access admin resources.');
    $customerProductAdminAttempt = apiRequest('GET', '/admin/products', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($customerProductAdminAttempt['status'] === 403, 'Customer sessions must not access administrative product data.');
    $customerProductCreateAttempt = apiRequest('POST', '/admin/products', [
        'category_id' => 1,
        'name' => 'Unauthorized commission item',
        'base_price' => '50.00',
        'is_available' => true,
        'status' => 'active',
    ], ['X-CSRF-Token: ' . $me['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($customerProductCreateAttempt['status'] === 403,
        'Non-admin users must not create menu items or bypass server-side commission pricing.');
    $customerCommissionAttempt = apiRequest('GET', '/admin/commission/config', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($customerCommissionAttempt['status'] === 403, 'Customer sessions must not access commission assumptions or history.');
    $customerCommissionFinancialsAttempt = apiRequest('GET', '/admin/commission/financials', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect($customerCommissionFinancialsAttempt['status'] === 403, 'Customer sessions must not access commission financial records.');
    $profileAfterRejectedWrites = apiRequest('GET', '/auth/me', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect(($profileAfterRejectedWrites['json']['data']['full_name'] ?? '') === 'Integration Customer Updated',
        'Rejected CSRF attempts must not mutate customer profile data.');

    // Exercise cart writes through the real router, middleware, controller,
    // service, and test database using an isolated catalogue fixture.
    $categoryId = (int) $pdo->query('SELECT id FROM categories ORDER BY id LIMIT 1')->fetchColumn();
    if ($categoryId <= 0) {
        $pdo->prepare('INSERT INTO categories (name) VALUES (?)')->execute(['Cart API fixture ' . bin2hex(random_bytes(4))]);
        $categoryId = (int) $pdo->lastInsertId();
        $createdCategoryId = $categoryId;
    }
    $minimumOrder = (float) $pdo->query('SELECT minimum_order_amount FROM business_settings WHERE id = 1')->fetchColumn();
    $testProductPrice = max(10.00, $minimumOrder + 1.00);
    $testSellingPrice = apiEmbeddedMenuPriceCents((int) round($testProductPrice * 100)) / 100;
    $createdProduct = apiRequest('POST', '/admin/products', [
        'category_id' => $categoryId,
        'name' => 'Cart API check ' . bin2hex(random_bytes(4)),
        'description' => 'Temporary cart integration fixture.',
        'base_price' => $testProductPrice,
        'is_available' => true,
        'status' => 'active',
        'options' => [],
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect($createdProduct['status'] === 201 && ($createdProduct['json']['success'] ?? false)
        && (float) ($createdProduct['json']['data']['base_price'] ?? -1) === $testProductPrice
        && (float) ($createdProduct['json']['data']['selling_price'] ?? -1) === $testSellingPrice,
        'Creating a new menu item must persist its base price and return the calculated customer price.');
    $productId = (int) ($createdProduct['json']['data']['id'] ?? 0);
    $secondCreatedProduct = apiRequest('POST', '/admin/products', [
        'category_id' => $categoryId,
        'name' => 'Second cart API check ' . bin2hex(random_bytes(4)),
        'description' => 'Second temporary integration fixture.',
        'base_price' => '20.00',
        'is_available' => true,
        'status' => 'active',
        'options' => [],
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect($secondCreatedProduct['status'] === 201 && ($secondCreatedProduct['json']['success'] ?? false)
        && (float) ($secondCreatedProduct['json']['data']['selling_price'] ?? -1) === 20.66,
        'A second new menu item must expose its stable embedded-commission menu price.');
    $secondProductId = (int) ($secondCreatedProduct['json']['data']['id'] ?? 0);
    $adminProducts = apiRequest('GET', '/admin/products', null, ['Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    $adminProduct = null;
    foreach ($adminProducts['json']['data'] ?? [] as $candidate) {
        if ((int) ($candidate['id'] ?? 0) === $productId) $adminProduct = $candidate;
    }
    apiExpect(is_array($adminProduct)
        && (float) ($adminProduct['base_price'] ?? -1) === $testProductPrice
        && (float) ($adminProduct['selling_price'] ?? -1) === $testSellingPrice
        && isset($adminProduct['proposed_selling_price']),
        'Admin products must distinguish the unchanged base price from the published customer menu price.');
    $basePriceUpdate = apiRequest('PUT', '/admin/products/' . $productId, [
        'category_id' => $categoryId,
        'name' => $adminProduct['name'],
        'description' => $adminProduct['description'],
        'base_price' => $testProductPrice,
        'is_available' => true,
        'status' => 'active',
        'options' => [],
    ], [
        'X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $adminCookieFile);
    apiExpect(($basePriceUpdate['json']['success'] ?? false)
        && (float) ($basePriceUpdate['json']['data']['base_price'] ?? -1) === $testProductPrice
        && (float) ($basePriceUpdate['json']['data']['selling_price'] ?? -1) === $testSellingPrice,
        'Admin product updates must preserve the base price and recalculate the current selling price.');
    $sellingPriceWrite = apiRequest('PUT', '/admin/products/' . $productId, [
        'category_id' => $categoryId,
        'name' => $adminProduct['name'],
        'description' => $adminProduct['description'],
        'base_price' => $testProductPrice,
        'selling_price' => 1,
        'is_available' => true,
        'status' => 'active',
        'options' => [],
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($sellingPriceWrite['json']['success'] ?? true) === false,
        'Admin writes must reject client-supplied calculated selling prices.');
    $publicFixtureProduct = apiRequest('GET', '/products/' . $productId);
    apiExpect((float) ($publicFixtureProduct['json']['data']['price'] ?? -1) === $testSellingPrice
        && !array_key_exists('base_price', $publicFixtureProduct['json']['data'] ?? []),
        'Public product price must equal the published menu price without exposing the underlying base price.');

    $liveCommission = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $reenabledCommission['json']['data']['revision'],
        'enabled' => true,
        'payfast_percent_bps' => 320,
        'reason' => 'Verify existing menu items reprice from base',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    $repricedExistingProduct = apiRequest('GET', '/products/' . $productId);
    apiExpect(($liveCommission['json']['success'] ?? false)
        && (float) ($repricedExistingProduct['json']['data']['price'] ?? -1) === $testSellingPrice
        && (float) $pdo->query('SELECT price FROM products WHERE id = ' . $productId)->fetchColumn() === $testProductPrice,
        'Hybrid mode must publish the embedded item price without overwriting the stored base price.');
    $restoreCommission = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $liveCommission['json']['data']['revision'],
        'enabled' => true,
        'reason' => 'Keep basket recovery enabled for checkout checks',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($restoreCommission['json']['success'] ?? false), 'Commission integration fixture must restore the launch basket assumptions.');

    $cartAdd = apiRequest('POST', '/cart/items', [
        'product_id' => $productId,
        'quantity' => 1,
        'unit_price' => 0.01,
        'customer_id' => 999999999,
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($cartAdd['status'] === 201 && ($cartAdd['json']['success'] ?? false), 'A valid positive whole-number cart quantity must succeed.');
    $cartItemId = (int) ($cartAdd['json']['data']['id'] ?? 0);
    apiExpect($cartItemId > 0, 'A successful cart add must return its cart item identifier.');
    $cartViewAfterAdd = apiRequest('GET', '/cart', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect((float) ($cartViewAfterAdd['json']['data']['items'][0]['unit_price'] ?? -1) === $testSellingPrice,
        'Client-supplied cart prices and ownership fields must not affect the server result.');
    $testBaseCents = (int) round($testProductPrice * 100);
    $testTargetTotalCents = apiRecoveryTargetCents($testBaseCents);
    apiExpect((float) ($cartViewAfterAdd['json']['data']['subtotal'] ?? -1) === $testSellingPrice
        && (float) ($cartViewAfterAdd['json']['data']['service_fee'] ?? -1) === ($testTargetTotalCents - (int) round($testSellingPrice * 100)) / 100
        && (float) ($cartViewAfterAdd['json']['data']['total'] ?? -1) === $testTargetTotalCents / 100,
        'Cart item prices must match the menu and show the remaining recovery separately as a service fee.');
    $legacyFreeDeliveryValidation = apiRequest('POST', '/promotions/validate-cart', ['code' => $freeDeliveryCode], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($legacyFreeDeliveryValidation['json']['success'] ?? true) === false
        && str_contains((string) ($legacyFreeDeliveryValidation['json']['error'] ?? ''), 'Free delivery promotions are no longer available'),
        'A legacy active free-delivery promotion must not be applied to a collection order.');

    $maxItemQuantity = (int) $pdo->query('SELECT max_item_quantity FROM business_settings WHERE id = 1')->fetchColumn();
    apiExpect($maxItemQuantity > 0, 'Business settings must contain a positive per-item cart limit.');
    $overLimitUpdate = apiRequest('PUT', '/cart/items/' . $cartItemId, ['quantity' => $maxItemQuantity + 1], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($overLimitUpdate['json']['success'] ?? true) === false, 'The configured per-item cart limit must be enforced server-side.');

    foreach ([0, -1, 1.5, 'abc', '', '1e3', '999999999999999999999999999999'] as $invalidQuantity) {
        $invalidUpdate = apiRequest('PUT', '/cart/items/' . $cartItemId, ['quantity' => $invalidQuantity], [
            'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
            'Origin: https://foodbyks.netlify.app',
        ], $cookieFile);
        apiExpect($invalidUpdate['status'] === 422, 'Malformed cart quantities must be rejected before service integer conversion.');
        $cartAfterFailure = apiRequest('GET', '/cart', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
        apiExpect(($cartAfterFailure['json']['data']['items'][0]['quantity'] ?? null) === 1,
            'A rejected cart quantity update must leave the existing row unchanged.');
    }

    $secondRegistration = apiRequest('POST', '/auth/register', [
        'name' => 'Other Cart Customer',
        'email' => $secondEmail,
        'password' => $password,
        'phone' => '+27820000001',
        'terms_accepted' => true,
        'privacy_notice_acknowledged' => true,
    ], ['Origin: https://foodbyks.netlify.app'], $secondCookieFile);
    apiExpect($secondRegistration['status'] === 201, 'A second customer fixture must register for cart ownership checks.');
    $pdo->prepare('UPDATE users SET email_verified_at = NOW() WHERE email = ?')->execute([$secondEmail]);
    $secondLogin = apiRequest('POST', '/auth/login', ['email' => $secondEmail, 'password' => $password], [
        'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect($secondLogin['status'] === 200 && ($secondLogin['json']['success'] ?? false), 'The second customer fixture must sign in.');
    $secondMe = apiRequest('GET', '/auth/me', null, ['Origin: https://foodbyks.netlify.app'], $secondCookieFile);
    $secondUserIdQuery = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $secondUserIdQuery->execute([$secondEmail]);
    $secondUserIdForAddress = (int) $secondUserIdQuery->fetchColumn();
    $pdo->prepare('INSERT INTO addresses (customer_id, raw_address, street, city, postal_code) VALUES (?, ?, ?, ?, ?)')
        ->execute([$secondUserIdForAddress, 'Private address ownership fixture', '1 Test Street', 'Lenasia', '1827']);
    $foreignAddressId = (int) $pdo->lastInsertId();

    $primaryUserIdQuery = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $primaryUserIdQuery->execute([$email]);
    $primaryUserId = (int) $primaryUserIdQuery->fetchColumn();
    $pdo->exec('UPDATE business_settings SET delivery_enabled = 0 WHERE id = 1');
    $pdo->prepare('INSERT INTO addresses (customer_id, raw_address, street, city, province, postal_code, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$primaryUserId, '3 Collection Guard Street, Lenasia, Gauteng, 1827', '3 Collection Guard Street', 'Lenasia', 'Gauteng', '1827', -26.36, 27.90]);
    $collectionGuardAddressId = (int) $pdo->lastInsertId();
    $collectionAddressError = 'Delivery addresses are unavailable while the business is collection only.';
    $collectionAddressList = apiRequest('GET', '/addresses', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect(($collectionAddressList['json']['success'] ?? false)
        && ($collectionAddressList['json']['data'] ?? null) === [],
        'Saved delivery addresses must not be listed while the business is collection-only.');
    $collectionAddressCreate = apiRequest('POST', '/addresses', [
        'street' => '4 New Collection Guard Street', 'city' => 'Lenasia', 'province' => 'Gauteng', 'postal_code' => '1827',
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($collectionAddressCreate['json']['success'] ?? true) === false
        && ($collectionAddressCreate['json']['error'] ?? '') === $collectionAddressError,
        'Customers must not create delivery addresses while the business is collection-only.');
    $collectionAddressUpdate = apiRequest('PUT', '/addresses/' . $collectionGuardAddressId, [
        'street' => '5 Changed Collection Guard Street', 'city' => 'Lenasia', 'province' => 'Gauteng', 'postal_code' => '1827',
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($collectionAddressUpdate['json']['success'] ?? true) === false
        && ($collectionAddressUpdate['json']['error'] ?? '') === $collectionAddressError,
        'Customers must not update saved delivery addresses while the business is collection-only.');
    $collectionAddressDelete = apiRequest('DELETE', '/addresses/' . $collectionGuardAddressId, null, [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($collectionAddressDelete['json']['success'] ?? true) === false
        && ($collectionAddressDelete['json']['error'] ?? '') === $collectionAddressError,
        'Customers must not delete saved delivery addresses while the business is collection-only.');
    $collectionAddressDefault = apiRequest('POST', '/addresses/' . $collectionGuardAddressId . '/default', [], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($collectionAddressDefault['json']['success'] ?? true) === false
        && ($collectionAddressDefault['json']['error'] ?? '') === $collectionAddressError,
        'Customers must not change the default delivery address while the business is collection-only.');
    $collectionGuardAddressCheck = $pdo->prepare('SELECT raw_address, is_default FROM addresses WHERE id = ?');
    $collectionGuardAddressCheck->execute([$collectionGuardAddressId]);
    $collectionGuardAddress = $collectionGuardAddressCheck->fetch(PDO::FETCH_ASSOC);
    apiExpect(($collectionGuardAddress['raw_address'] ?? null) === '3 Collection Guard Street, Lenasia, Gauteng, 1827'
        && !(bool) ($collectionGuardAddress['is_default'] ?? true),
        'Rejected collection-only address writes must leave saved address data unchanged.');

    // Temporarily exercise legacy delivery address protections in the isolated
    // test database; restore collection-only mode immediately afterward.
    $pdo->exec('UPDATE business_settings SET delivery_enabled = 1 WHERE id = 1');
    try {
    $pdo->prepare('INSERT INTO addresses (customer_id, raw_address, street, city, province, postal_code) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$primaryUserId, '1 Historical Test Street, Lenasia, Gauteng, 1827', '1 Historical Test Street', 'Lenasia', 'Gauteng', '1827']);
    $historicalAddressId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO orders (customer_id, fulfilment_type, status, requested_window_start, requested_window_end, subtotal, address_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$primaryUserId, 'delivery', 'completed', '2099-01-01 12:00:00', '2099-01-01 12:30:00', 10.00, $historicalAddressId]);
    $historicalAddressUpdate = apiRequest('PUT', '/addresses/' . $historicalAddressId, [
        'street' => '2 Changed Test Street', 'city' => 'Lenasia', 'province' => 'Gauteng', 'postal_code' => '1827',
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($historicalAddressUpdate['json']['success'] ?? true) === false
        && str_contains((string) ($historicalAddressUpdate['json']['error'] ?? ''), 'linked to an existing order'),
        'An address referenced by a historical order must not be changed.');
    $historicalAddressQuery = $pdo->prepare('SELECT raw_address FROM addresses WHERE id = ?');
    $historicalAddressQuery->execute([$historicalAddressId]);
    apiExpect($historicalAddressQuery->fetchColumn() === '1 Historical Test Street, Lenasia, Gauteng, 1827',
        'A rejected historical-address edit must leave the saved order address unchanged.');

    // Deterministically expose the stale-read window: hold the customer row
    // lock until the API update has read the old address and is waiting for
    // that lock, then commit a new address plus an order referencing it.
    $staleAddress = [
        'raw_address' => '1 Original Race Street, Lenasia, Gauteng, 1827',
        'street' => '1 Original Race Street',
        'city' => 'Lenasia',
        'province' => 'Gauteng',
        'postal_code' => '1827',
    ];
    $addressRaceMulti = null;
    $addressRaceHandle = null;
    $pdo->prepare(
        'INSERT INTO addresses (customer_id, raw_address, street, city, province, postal_code, latitude, longitude)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$primaryUserId, $staleAddress['raw_address'], $staleAddress['street'], $staleAddress['city'], $staleAddress['province'], $staleAddress['postal_code'], -26.36, 27.90]);
    $staleAddressId = (int) $pdo->lastInsertId();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$primaryUserId]);

        $addressRaceMulti = curl_multi_init();
        $addressRaceHandle = curl_init($baseUrl . '/addresses/' . $staleAddressId);
        curl_setopt_array($addressRaceHandle, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
                'Origin: https://foodbyks.netlify.app',
            ],
            CURLOPT_POSTFIELDS => json_encode($staleAddress + ['is_default' => false], JSON_THROW_ON_ERROR),
            CURLOPT_TIMEOUT => 20,
            CURLOPT_COOKIEFILE => $cookieFile,
            CURLOPT_COOKIEJAR => $cookieFile,
        ]);
        curl_multi_add_handle($addressRaceMulti, $addressRaceHandle);

        $running = 0;
        $lockWaitObserved = false;
        $lockWaitDeadline = microtime(true) + 10;
        $customerLockWait = $pdo->prepare(
            "SELECT COUNT(*)
             FROM performance_schema.data_lock_waits AS waits
             INNER JOIN performance_schema.data_locks AS requested_lock
               ON requested_lock.ENGINE = waits.ENGINE
              AND requested_lock.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID
             WHERE requested_lock.OBJECT_SCHEMA = DATABASE()
               AND requested_lock.OBJECT_NAME = 'users'
               AND requested_lock.INDEX_NAME = 'PRIMARY'
               AND requested_lock.LOCK_DATA = ?
               AND requested_lock.LOCK_STATUS = 'WAITING'"
        );
        do {
            $multiStatus = curl_multi_exec($addressRaceMulti, $running);
            apiExpect($multiStatus === CURLM_OK, 'The stale-address API request must start successfully.');
            $customerLockWait->execute([(string) $primaryUserId]);
            $lockWaitObserved = (int) $customerLockWait->fetchColumn() > 0;
            if ($lockWaitObserved || $running === 0) break;
            curl_multi_select($addressRaceMulti, 0.05);
        } while (microtime(true) < $lockWaitDeadline);

        $addressRaceResponseBody = (string) curl_multi_getcontent($addressRaceHandle);
        $addressRaceStatus = (int) curl_getinfo($addressRaceHandle, CURLINFO_RESPONSE_CODE);
        $addressRaceCurlError = curl_error($addressRaceHandle);
        apiExpect($lockWaitObserved,
            'The API request must reach the customer-row lock after reading the original address before the race fixture proceeds. '
            . 'Observed HTTP ' . $addressRaceStatus
            . ', cURL error: ' . ($addressRaceCurlError !== '' ? $addressRaceCurlError : 'none')
            . ', response: ' . substr($addressRaceResponseBody, 0, 500));

        $updatedRaceAddress = [
            'raw_address' => '2 Concurrent Race Street, Lenasia, Gauteng, 1827',
            'street' => '2 Concurrent Race Street',
            'city' => 'Lenasia',
            'province' => 'Gauteng',
            'postal_code' => '1827',
        ];
        $pdo->prepare(
            'UPDATE addresses SET raw_address = ?, street = ?, city = ?, province = ?, postal_code = ? WHERE id = ?'
        )->execute([$updatedRaceAddress['raw_address'], $updatedRaceAddress['street'], $updatedRaceAddress['city'], $updatedRaceAddress['province'], $updatedRaceAddress['postal_code'], $staleAddressId]);
        $pdo->prepare(
            'INSERT INTO orders (customer_id, fulfilment_type, status, requested_window_start, requested_window_end, subtotal, address_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$primaryUserId, 'delivery', 'completed', '2099-01-02 12:00:00', '2099-01-02 12:30:00', 10.00, $staleAddressId]);
        $pdo->commit();

        $completionDeadline = microtime(true) + 20;
        do {
            $multiStatus = curl_multi_exec($addressRaceMulti, $running);
            apiExpect($multiStatus === CURLM_OK, 'The stale-address API request must complete successfully.');
            if ($running > 0) curl_multi_select($addressRaceMulti, 0.05);
        } while ($running > 0 && microtime(true) < $completionDeadline);
        apiExpect($running === 0, 'The stale-address API update must finish after the competing transaction commits.');

        $staleAddressResponse = json_decode((string) curl_multi_getcontent($addressRaceHandle), true);
        apiExpect((int) curl_getinfo($addressRaceHandle, CURLINFO_RESPONSE_CODE) === 400
            && ($staleAddressResponse['success'] ?? true) === false
            && str_contains((string) ($staleAddressResponse['error'] ?? ''), 'changed while you were editing it'),
            'A stale address update must be rejected after another transaction changes and orders against that address.');
        $persistedRaceAddress = $pdo->prepare('SELECT raw_address FROM addresses WHERE id = ?');
        $persistedRaceAddress->execute([$staleAddressId]);
        apiExpect($persistedRaceAddress->fetchColumn() === $updatedRaceAddress['raw_address'],
            'A stale update must not overwrite the address already referenced by the concurrent historical order.');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($addressRaceMulti !== null && $addressRaceHandle !== null) {
            $running = 1;
            $cleanupDeadline = microtime(true) + 20;
            while ($running > 0 && microtime(true) < $cleanupDeadline) {
                curl_multi_exec($addressRaceMulti, $running);
                if ($running > 0) curl_multi_select($addressRaceMulti, 0.05);
            }
            curl_multi_remove_handle($addressRaceMulti, $addressRaceHandle);
            curl_close($addressRaceHandle);
            curl_multi_close($addressRaceMulti);
            $addressRaceHandle = null;
            $addressRaceMulti = null;
        }
    }
    } finally {
        $pdo->exec('UPDATE business_settings SET delivery_enabled = 0 WHERE id = 1');
    }

    $foreignAddressPreview = apiRequest('POST', '/checkout/preview', [
        'fulfilment_type' => 'delivery', 'address_id' => $foreignAddressId,
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($foreignAddressPreview['json']['success'] ?? true) === false
        && str_contains((string) ($foreignAddressPreview['json']['error'] ?? ''), 'Collection is the only available fulfilment option.'),
        'Delivery checkout must be rejected while checkout is collection-only.');
    $crossCustomerUpdate = apiRequest('PUT', '/cart/items/' . $cartItemId, ['quantity' => 2], [
        'X-CSRF-Token: ' . ($secondMe['headers']['x-csrf-token'] ?? ''),
        'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect(($crossCustomerUpdate['json']['success'] ?? true) === false,
        'A customer must not modify a cart item owned by another customer.');

    $baseCartRemoved = apiRequest('DELETE', '/cart/items/' . $cartItemId, null, [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($baseCartRemoved['json']['success'] ?? false), 'The base cart fixture must be removable before the customization check.');

    $optionInsert = $pdo->prepare('INSERT INTO product_options (product_id, name, price_delta, is_available) VALUES (?, ?, ?, 1)');
    $optionInsert->execute([$productId, 'Temporary cheese', 2.00]);
    $optionId = (int) $pdo->lastInsertId();
    $customizedAdd = apiRequest('POST', '/cart/items', ['product_id' => $productId, 'quantity' => 1, 'option_ids' => [$optionId]], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($customizedAdd['status'] === 201 && ($customizedAdd['json']['success'] ?? false), 'A valid product customization must be added to the cart.');
    $customizedCartItemId = (int) ($customizedAdd['json']['data']['id'] ?? 0);
    $pdo->prepare('UPDATE product_options SET price_delta = 2.50 WHERE id = ?')->execute([$optionId]);
    $staleCustomizationPreview = apiRequest('POST', '/checkout/preview', ['fulfilment_type' => 'collection'], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($staleCustomizationPreview['json']['success'] ?? true) === false
        && str_contains((string) ($staleCustomizationPreview['json']['error'] ?? ''), 'customization changed'),
        'Checkout must reject stale customization prices and ask the customer to review the cart.');

    foreach ([$customizedCartItemId] as $itemToRemove) {
        $removed = apiRequest('DELETE', '/cart/items/' . $itemToRemove, null, [
            'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
            'Origin: https://foodbyks.netlify.app',
        ], $cookieFile);
        apiExpect(($removed['json']['success'] ?? false), 'Test cart fixtures must be explicitly removable.');
    }

    $quoteCartAdd = apiRequest('POST', '/cart/items', ['product_id' => $productId, 'quantity' => 1], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($quoteCartAdd['json']['success'] ?? false), 'A cart line must be available for quote change verification.');
    $quoteCartItemId = (int) ($quoteCartAdd['json']['data']['id'] ?? 0);
    $quoteSecondCartAdd = apiRequest('POST', '/cart/items', ['product_id' => $secondProductId, 'quantity' => 1], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($quoteSecondCartAdd['json']['success'] ?? false), 'A second menu item must be accepted in the same cart.');
    $quotePreview = apiRequest('POST', '/checkout/preview', ['fulfilment_type' => 'collection'], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    $currentQuoteBasePrice = (float) $pdo->query('SELECT price FROM products WHERE id = ' . $productId)->fetchColumn();
    $currentQuoteSubtotalCents = (int) round(($currentQuoteBasePrice + 20.00) * 100);
    $currentQuoteNumerator = ($currentQuoteSubtotalCents + 302) * 10000;
    $currentQuoteTotalCents = intdiv($currentQuoteNumerator, 9680)
        + ($currentQuoteNumerator % 9680 === 0 ? 0 : 1);
    $quoteItemsByProduct = [];
    foreach (($quotePreview['json']['data']['items'] ?? []) as $quoteItem) {
        $quoteItemsByProduct[(int) ($quoteItem['product_id'] ?? 0)] = $quoteItem;
    }
    $quoteFingerprint = $quotePreview['json']['data']['quote_fingerprint'] ?? null;
    apiExpect(($quotePreview['json']['success'] ?? false) && is_string($quoteFingerprint)
        && preg_match('/^[a-f0-9]{64}$/D', $quoteFingerprint) === 1,
        'Checkout preview must return a current quote fingerprint.');
    apiExpect(($quotePreview['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery'
        && (float) ($quoteItemsByProduct[$productId]['unit_price'] ?? -1) >= $currentQuoteBasePrice
        && (float) ($quoteItemsByProduct[$secondProductId]['unit_price'] ?? -1) >= 20.00
        && (int) round((float) ($quotePreview['json']['data']['total'] ?? -1) * 100) === $currentQuoteTotalCents,
        'Checkout preview must allocate one server-calculated basket recovery across original item prices.');
    $pdo->prepare('UPDATE products SET price = price + 1.00 WHERE id = ?')->execute([$productId]);
    $staleQuoteSubmit = apiRequest('POST', '/checkout/submit', [
        'fulfilment_type' => 'collection',
        'address_id' => null,
        'requested_window_start' => '2099-01-01T12:00:00',
        'requested_window_end' => '2099-01-01T12:30:00',
        'quote_fingerprint' => $quoteFingerprint,
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($staleQuoteSubmit['json']['success'] ?? true) === false
        && str_contains((string) ($staleQuoteSubmit['json']['error'] ?? ''), 'changed after your review'),
        'A product price change after preview must require another customer review before order creation.');

    // Two authenticated customers race for the final capacity of one real slot.
    $secondCartAdd = apiRequest('POST', '/cart/items', ['product_id' => $productId, 'quantity' => 1], [
        'X-CSRF-Token: ' . ($secondMe['headers']['x-csrf-token'] ?? ''), 'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect(($secondCartAdd['json']['success'] ?? false), 'Second customer must have a cart for the capacity race.');
    $secondCustomerSecondProductAdd = apiRequest('POST', '/cart/items', ['product_id' => $secondProductId, 'quantity' => 1], [
        'X-CSRF-Token: ' . ($secondMe['headers']['x-csrf-token'] ?? ''), 'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect(($secondCustomerSecondProductAdd['json']['success'] ?? false),
        'Second customer must be able to submit a two-item cart.');
    $originalCapacity = (int) $pdo->query('SELECT max_orders_per_slot FROM business_settings WHERE id = 1')->fetchColumn();
    $originalAdvance = (int) $pdo->query('SELECT max_advance_booking_days FROM business_settings WHERE id = 1')->fetchColumn();
    $pdo->exec('UPDATE business_settings SET max_orders_per_slot = 1, max_advance_booking_days = 30 WHERE id = 1');
    $beyondBookingWindow = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+31 days')->format('Y-m-d');
    $rejectedDate = apiRequest('GET', '/checkout/slots?date=' . $beyondBookingWindow, null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect(($rejectedDate['json']['success'] ?? true) === false,
        'Customers must not retrieve slots beyond the configured advance-booking window.');
    $selectedSlot = null;
    for ($offset = 0; $offset <= 30 && $selectedSlot === null; $offset++) {
        $date = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+' . $offset . ' days')->format('Y-m-d');
        $available = apiRequest('GET', '/checkout/slots?date=' . $date, null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
        foreach (($available['json']['data'] ?? []) as $slot) {
            if (($slot['available'] ?? false) && (int) ($slot['remaining'] ?? 0) > 0) { $selectedSlot = $slot; break; }
        }
    }
    apiExpect(is_array($selectedSlot), 'The configured schedule must expose a future slot for capacity checks.');
    $firstRacePreview = apiRequest('POST', '/checkout/preview', ['fulfilment_type' => 'collection', 'address_id' => 999999999], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    $secondRacePreview = apiRequest('POST', '/checkout/preview', ['fulfilment_type' => 'collection'], [
        'X-CSRF-Token: ' . $secondMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect(($firstRacePreview['json']['success'] ?? false) && ($secondRacePreview['json']['success'] ?? false),
        'Collection preview must ignore a supplied address ID and both customers must review valid quotes.');
    $raceSubmits = apiConcurrentRequests([
        ['path' => '/checkout/submit', 'cookie' => $cookieFile, 'headers' => ['X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], 'body' => ['fulfilment_type' => 'collection', 'address_id' => 999999999, 'requested_window_start' => $selectedSlot['start'], 'requested_window_end' => $selectedSlot['end'], 'quote_fingerprint' => $firstRacePreview['json']['data']['quote_fingerprint']]],
        ['path' => '/checkout/submit', 'cookie' => $secondCookieFile, 'headers' => ['X-CSRF-Token: ' . $secondMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], 'body' => ['fulfilment_type' => 'collection', 'requested_window_start' => $selectedSlot['start'], 'requested_window_end' => $selectedSlot['end'], 'quote_fingerprint' => $secondRacePreview['json']['data']['quote_fingerprint']]],
    ]);
    $raceSuccesses = count(array_filter($raceSubmits, static fn(array $result): bool => ($result['json']['success'] ?? false) === true));
    apiExpect($raceSuccesses === 1, 'With one slot remaining, exactly one of two simultaneous real checkout submissions must succeed. Responses: '
        . json_encode(array_map(static fn(array $result): array => [
            'status' => $result['status'],
            'success' => $result['json']['success'] ?? null,
            'error' => $result['json']['error'] ?? null,
        ], $raceSubmits), JSON_UNESCAPED_SLASHES));
    $raceCustomers = $pdo->prepare('SELECT id FROM users WHERE email IN (?, ?)');
    $raceCustomers->execute([$email, $secondEmail]);
    $raceCustomerIds = array_map('intval', $raceCustomers->fetchAll(PDO::FETCH_COLUMN));
    $raceOrderCheck = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE requested_window_start = ? AND customer_id IN (?, ?) AND fulfilment_type = 'collection' AND address_id IS NULL");
    $raceOrderCheck->execute([str_replace('T', ' ', $selectedSlot['start']), ...$raceCustomerIds]);
    apiExpect((int) $raceOrderCheck->fetchColumn() === 1,
        'Exactly one collection order must persist without an address, including when an address ID is supplied.');
    $snapshotQuery = $pdo->prepare(
        "SELECT o.id, o.customer_id, o.subtotal, o.service_fee_amount, o.base_subtotal, o.commission_gross_amount,
                o.commission_rate_bps, o.commission_email_cost_estimate, p.amount AS payment_amount, oi.unit_price,
                oi.product_id, oi.quantity, oi.base_unit_price, oi.commission_unit_amount,
                oi.commission_rate_bps AS item_rate_bps
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         JOIN payments p ON p.order_id = o.id
         WHERE o.requested_window_start = ? AND o.customer_id IN (?, ?)
           AND oi.product_id IN (?, ?)
         ORDER BY o.id DESC, oi.product_id"
    );
    $snapshotQuery->execute([str_replace('T', ' ', $selectedSlot['start']), ...$raceCustomerIds, $productId, $secondProductId]);
    $orderSnapshots = $snapshotQuery->fetchAll();
    $currentBasePrice = (float) $pdo->query('SELECT price FROM products WHERE id = ' . $productId)->fetchColumn();
    $orderSnapshotsByProduct = [];
    foreach ($orderSnapshots as $snapshot) {
        $orderSnapshotsByProduct[(int) $snapshot['product_id']] = $snapshot;
    }
    $secondSnapshot = $orderSnapshotsByProduct[$secondProductId] ?? null;
    $orderSnapshot = $orderSnapshotsByProduct[$productId] ?? null;
    $currentBasePriceCents = (int) round($currentBasePrice * 100);
    $expectedOrderBaseTotalCents = $currentBasePriceCents + 2000;
    $expectedOrderBaseTotal = (float) ($expectedOrderBaseTotalCents / 100);
    $expectedMenuSubtotalCents = apiEmbeddedMenuPriceCents($currentBasePriceCents)
        + apiEmbeddedMenuPriceCents(2000);
    $expectedOrderTotalCents = apiRecoveryTargetCents($expectedOrderBaseTotalCents);
    $expectedOrderTotal = $expectedOrderTotalCents / 100;
    $snapshotItemFinalCents = array_sum(array_map(
        static fn(array $row): int => (int) round((float) $row['unit_price'] * 100) * (int) $row['quantity'],
        $orderSnapshots
    ));
    $snapshotRecoveryCents = array_sum(array_map(
        static fn(array $row): int => (int) round((float) $row['commission_unit_amount'] * 100) * (int) $row['quantity'],
        $orderSnapshots
    ));
    apiExpect(count($orderSnapshots) === 2
        && $orderSnapshot !== null
        && $secondSnapshot !== null
        && (int) $orderSnapshot['commission_rate_bps'] === 330
        && (float) $orderSnapshot['base_unit_price'] === $currentBasePrice
        && (float) $orderSnapshot['unit_price'] >= $currentBasePrice
        && (int) $orderSnapshot['item_rate_bps'] === 330
        && (float) $secondSnapshot['base_unit_price'] === 20.00
        && (float) $secondSnapshot['unit_price'] >= 20.00
        && (int) $secondSnapshot['item_rate_bps'] === 330
        && (float) $orderSnapshot['base_subtotal'] === $expectedOrderBaseTotal
        && (float) $orderSnapshot['commission_gross_amount'] === round($expectedOrderTotal - $expectedOrderBaseTotal, 2)
        && (float) $orderSnapshot['commission_email_cost_estimate'] === 0.00
        && (float) $orderSnapshot['payment_amount'] === $expectedOrderTotal
        && (float) $orderSnapshot['subtotal'] === $expectedMenuSubtotalCents / 100
        && (float) $orderSnapshot['service_fee_amount'] === ($expectedOrderTotalCents - $expectedMenuSubtotalCents) / 100
        && $snapshotItemFinalCents === $expectedMenuSubtotalCents
        && $snapshotRecoveryCents === $expectedMenuSubtotalCents - $expectedOrderBaseTotalCents,
        'Multi-item checkout must keep published item prices stable, snapshot embedded commission and service fee, and charge the matching PayFast total.');
    $historicalOrderId = (int) $orderSnapshot['id'];
    $historicalSubtotal = (float) $orderSnapshot['subtotal'];
    $historicalServiceFee = (float) $orderSnapshot['service_fee_amount'];
    $historicalItemPrice = (float) $orderSnapshot['unit_price'];
    $historicalRateChange = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $restoreCommission['json']['data']['revision'],
        'enabled' => true,
        'payfast_percent_bps' => 350,
        'reason' => 'Verify historical basket order pricing remains fixed',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    $historicalOrderQuery = $pdo->prepare(
        'SELECT o.subtotal, o.service_fee_amount, p.amount, oi.unit_price
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         JOIN payments p ON p.order_id = o.id
         WHERE o.id = ? AND oi.product_id = ?'
    );
    $historicalOrderQuery->execute([$historicalOrderId, $productId]);
    $historicalOrderAfterRateChange = $historicalOrderQuery->fetch();
    apiExpect(($historicalRateChange['json']['success'] ?? false)
        && $historicalOrderAfterRateChange !== false
        && (float) $historicalOrderAfterRateChange['subtotal'] === $historicalSubtotal
        && (float) $historicalOrderAfterRateChange['service_fee_amount'] === $historicalServiceFee
        && (float) $historicalOrderAfterRateChange['amount'] === $expectedOrderTotal
        && (float) $historicalOrderAfterRateChange['unit_price'] === $historicalItemPrice,
        'Changing current commission settings must not recalculate historical order or item prices.');
    $restoreCommission = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $historicalRateChange['json']['data']['revision'],
        'enabled' => true,
        'payfast_percent_bps' => 320,
        'reason' => 'Restore launch assumptions after historical-order test',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($restoreCommission['json']['success'] ?? false), 'Commission integration fixture must restore the launch basket assumptions.');
    $pdo->prepare('UPDATE business_settings SET max_orders_per_slot = ?, max_advance_booking_days = ? WHERE id = 1')->execute([$originalCapacity, $originalAdvance]);

    $clearFirstCart = apiRequest('DELETE', '/cart', null, [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    $clearSecondCart = apiRequest('DELETE', '/cart', null, [
        'X-CSRF-Token: ' . $secondMe['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $secondCookieFile);
    apiExpect(($clearFirstCart['json']['success'] ?? false) && ($clearSecondCart['json']['success'] ?? false),
        'Cart fixtures must be cleared after the concurrent checkout test.');

    $basketModeConfig = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $restoreCommission['json']['data']['revision'],
        'pricing_mode' => 'basket_cost_recovery',
        'embedded_menu_rate_bps' => 330,
        'enabled' => true,
        'reason' => 'Exercise basket-level cost recovery checkout',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    apiExpect(($basketModeConfig['json']['success'] ?? false)
        && ($basketModeConfig['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery',
        'An administrator must be able to enable hybrid menu and service-fee pricing.');
    foreach ([$productId, $secondProductId] as $basketProductId) {
        $added = apiRequest('POST', '/cart/items', ['product_id' => $basketProductId, 'quantity' => 1], [
            'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
            'Origin: https://foodbyks.netlify.app',
        ], $cookieFile);
        apiExpect(($added['json']['success'] ?? false), 'Basket recovery integration items must be addable to the cart.');
    }
    $basketCart = apiRequest('GET', '/cart', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    $basketFirstBaseCents = (int) round((float) $pdo->query('SELECT price FROM products WHERE id = ' . $productId)->fetchColumn() * 100);
    $basketSecondBaseCents = (int) round((float) $pdo->query('SELECT price FROM products WHERE id = ' . $secondProductId)->fetchColumn() * 100);
    $basketBaseSubtotalCents = $basketFirstBaseCents + $basketSecondBaseCents;
    $basketMenuSubtotalCents = apiEmbeddedMenuPriceCents($basketFirstBaseCents)
        + apiEmbeddedMenuPriceCents($basketSecondBaseCents);
    $expectedBasketTotalCents = apiRecoveryTargetCents($basketBaseSubtotalCents);
    $expectedBasketServiceFeeCents = $expectedBasketTotalCents - $basketMenuSubtotalCents;
    apiExpect(($basketCart['json']['data']['pricing_mode'] ?? '') === 'basket_cost_recovery'
        && (int) round((float) ($basketCart['json']['data']['subtotal'] ?? -1) * 100) === $basketMenuSubtotalCents
        && (int) round((float) ($basketCart['json']['data']['service_fee'] ?? -1) * 100) === $expectedBasketServiceFeeCents
        && abs((float) ($basketCart['json']['data']['total'] ?? -1) - $expectedBasketTotalCents / 100) < 0.001,
        'The cart must keep menu prices stable and disclose the residual service fee separately.');
    $basketPreview = apiRequest('POST', '/checkout/preview', ['fulfilment_type' => 'collection'], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($basketPreview['json']['success'] ?? false)
        && ($basketPreview['json']['data']['discounts_embedded_in_item_prices'] ?? false) === true
        && abs((float) ($basketPreview['json']['data']['total'] ?? -1) - $expectedBasketTotalCents / 100) < 0.001
        && (int) round((float) ($basketPreview['json']['data']['service_fee'] ?? -1) * 100) === $expectedBasketServiceFeeCents
        && array_sum(array_map(
            static fn(array $item): int => (int) round((float) ($item['line_total'] ?? 0) * 100),
            $basketPreview['json']['data']['items'] ?? []
        )) === $basketMenuSubtotalCents,
        'Checkout must show the exact published item subtotal separately from the service fee.');
    $basketSlot = null;
    for ($offset = 0; $offset <= 30 && $basketSlot === null; $offset++) {
        $date = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->modify('+' . $offset . ' days')->format('Y-m-d');
        $available = apiRequest('GET', '/checkout/slots?date=' . $date, null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
        foreach (($available['json']['data'] ?? []) as $slot) {
            if (($slot['available'] ?? false) && (int) ($slot['remaining'] ?? 0) > 0) {
                $basketSlot = $slot;
                break;
            }
        }
    }
    apiExpect(is_array($basketSlot), 'Hybrid pricing checkout must have a valid collection slot.');
    $basketSubmit = apiRequest('POST', '/checkout/submit', [
        'fulfilment_type' => 'collection',
        'requested_window_start' => $basketSlot['start'],
        'requested_window_end' => $basketSlot['end'],
        'quote_fingerprint' => $basketPreview['json']['data']['quote_fingerprint'],
    ], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect(($basketSubmit['json']['success'] ?? false)
        && ($basketSubmit['json']['data']['order']['pricing_mode'] ?? '') === 'basket_cost_recovery',
        'Hybrid pricing checkout submission must preserve its pricing mode and create PayFast setup.');
    $basketOrderId = (int) ($basketSubmit['json']['data']['order']['id'] ?? 0);
    $basketSnapshotQuery = $pdo->prepare(
        'SELECT o.pricing_mode, o.subtotal, o.service_fee_amount, o.base_subtotal, o.commission_gross_amount,
                o.discounted_base_subtotal, p.amount AS payment_amount,
                SUM(oi.pricing_final_line_total) AS item_final_total,
                SUM(oi.pricing_recovery_line_amount) AS item_recovery_total
         FROM orders o
         JOIN order_items oi ON oi.order_id = o.id
         JOIN payments p ON p.order_id = o.id
         WHERE o.id = ?
         GROUP BY o.id'
    );
    $basketSnapshotQuery->execute([$basketOrderId]);
    $basketSnapshot = $basketSnapshotQuery->fetch(PDO::FETCH_ASSOC);
    apiExpect($basketSnapshot !== false
        && $basketSnapshot['pricing_mode'] === 'basket_cost_recovery'
        && (float) $basketSnapshot['subtotal'] === $basketMenuSubtotalCents / 100
        && (float) $basketSnapshot['service_fee_amount'] === $expectedBasketServiceFeeCents / 100
        && (int) round((float) $basketSnapshot['base_subtotal'] * 100) === $basketBaseSubtotalCents
        && (int) round((float) $basketSnapshot['discounted_base_subtotal'] * 100) === $basketBaseSubtotalCents
        && (float) $basketSnapshot['commission_gross_amount'] === ($expectedBasketTotalCents - $basketBaseSubtotalCents) / 100
        && (float) $basketSnapshot['item_final_total'] === $basketMenuSubtotalCents / 100
        && (float) $basketSnapshot['item_recovery_total'] === 0.0
        && (float) $basketSnapshot['payment_amount'] === $expectedBasketTotalCents / 100,
        'Order snapshots must persist menu lines and service fee separately while matching the PayFast amount.');
    $basketHistoricalTotalCents = (int) round((float) $basketSnapshot['subtotal'] * 100)
        + (int) round((float) $basketSnapshot['service_fee_amount'] * 100);
    $basketRateChange = apiRequest('PUT', '/admin/commission/config', [
        'expected_revision' => (int) $basketModeConfig['json']['data']['revision'],
        'pricing_mode' => 'basket_cost_recovery',
        'enabled' => true,
        'payfast_percent_bps' => 350,
        'reason' => 'Verify basket recovery assumptions do not change historical orders',
    ], ['X-CSRF-Token: ' . $adminMe['headers']['x-csrf-token'], 'Origin: https://foodbyks.netlify.app'], $adminCookieFile);
    $basketHistoricalCheck = $pdo->prepare(
        'SELECT o.subtotal, o.service_fee_amount, p.amount FROM orders o JOIN payments p ON p.order_id = o.id WHERE o.id = ?'
    );
    $basketHistoricalCheck->execute([$basketOrderId]);
    $basketHistoricalAfterChange = $basketHistoricalCheck->fetch(PDO::FETCH_ASSOC);
    apiExpect(($basketRateChange['json']['success'] ?? false)
        && $basketHistoricalAfterChange !== false
        && (int) round((float) $basketHistoricalAfterChange['subtotal'] * 100)
            + (int) round((float) $basketHistoricalAfterChange['service_fee_amount'] * 100) === $basketHistoricalTotalCents
        && (int) round((float) $basketHistoricalAfterChange['amount'] * 100) === $basketHistoricalTotalCents,
        'Changing pricing assumptions must not change a historical hybrid-priced order.');

    // Recreate the deletion fixture instead of reusing a stale cart item ID.
    $deleteCartAdd = apiRequest('POST', '/cart/items', ['product_id' => $productId, 'quantity' => 1], [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($deleteCartAdd['status'] === 201 && ($deleteCartAdd['json']['success'] ?? false)
        && (int) ($deleteCartAdd['json']['data']['id'] ?? 0) > 0,
        'A cart item must be available for explicit deletion after the checkout race.');
    $quoteCartItemId = (int) $deleteCartAdd['json']['data']['id'];

    $cartDelete = apiRequest('DELETE', '/cart/items/' . $quoteCartItemId, null, [
        'X-CSRF-Token: ' . $profileAfterRejectedWrites['headers']['x-csrf-token'],
        'Origin: https://foodbyks.netlify.app',
    ], $cookieFile);
    apiExpect($cartDelete['status'] === 200 && ($cartDelete['json']['success'] ?? false), 'Explicit cart deletion must succeed.');
    $emptyCart = apiRequest('GET', '/cart', null, ['Origin: https://foodbyks.netlify.app'], $cookieFile);
    apiExpect(($emptyCart['json']['data']['items'] ?? null) === [], 'Explicit cart deletion must remove the cart item.');

    $allowedCors = apiRequest('OPTIONS', '/products', null, [
        'Origin: https://foodbyks.netlify.app',
        'Access-Control-Request-Method: GET',
    ]);
    apiExpect(($allowedCors['headers']['access-control-allow-origin'] ?? '') === 'https://foodbyks.netlify.app', 'Configured frontend origin must pass CORS.');

    $blockedCors = apiRequest('OPTIONS', '/products', null, [
        'Origin: https://attacker.example',
        'Access-Control-Request-Method: GET',
    ]);
    apiExpect(!isset($blockedCors['headers']['access-control-allow-origin']), 'Untrusted origins must not receive CORS permission.');

    $opaqueOriginCors = apiRequest('OPTIONS', '/products', null, [
        'Origin: null',
        'Access-Control-Request-Method: GET',
    ]);
    apiExpect(!isset($opaqueOriginCors['headers']['access-control-allow-origin']), 'Opaque null origins must not receive CORS permission.');

    echo "API integration and security checks passed.\n";
} finally {
    if ($originalCommissionConfig !== false && is_array($originalCommissionConfig)) {
        $currentRevision = (int) $pdo->query('SELECT revision FROM commission_configurations WHERE id = 1')->fetchColumn();
        $restoreConfig = $pdo->prepare(
            'UPDATE commission_configurations
             SET revision = ?, status = ?, pricing_mode = ?, commission_rate_bps = ?, reference_base_subtotal = ?,
                 payfast_percent_bps = ?, payfast_fixed_fee = ?, whatsapp_per_order = ?, email_cost = ?,
                 source_label = ?, source_notes = ?, updated_by = NULL
             WHERE id = 1'
        );
        $restoreConfig->execute([
            $currentRevision + 1,
            $originalCommissionConfig['status'],
            $originalCommissionConfig['pricing_mode'],
            $originalCommissionConfig['commission_rate_bps'],
            $originalCommissionConfig['reference_base_subtotal'],
            $originalCommissionConfig['payfast_percent_bps'],
            $originalCommissionConfig['payfast_fixed_fee'],
            $originalCommissionConfig['whatsapp_per_order'],
            $originalCommissionConfig['email_cost'],
            $originalCommissionConfig['source_label'],
            $originalCommissionConfig['source_notes'],
        ]);
    }
    if ($originalDeliveryEnabled !== null) {
        $pdo->prepare('UPDATE business_settings SET delivery_enabled = ? WHERE id = 1')->execute([$originalDeliveryEnabled]);
    }
    if ($originalAdminEmail2fa !== null) {
        $pdo->prepare('UPDATE business_settings SET admin_email_2fa_enabled = ? WHERE id = 1')->execute([$originalAdminEmail2fa]);
    }
    if ($legacyFreeDeliveryPromotionId !== null) {
        $pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$legacyFreeDeliveryPromotionId]);
    }
    if ($adminUserId !== null) {
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$adminUserId]);
    }
    if ($originalCapacity !== null && $originalAdvance !== null) {
        $pdo->prepare('UPDATE business_settings SET max_orders_per_slot = ?, max_advance_booking_days = ? WHERE id = 1')->execute([$originalCapacity, $originalAdvance]);
    }
    $userId = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $userId->execute([$email]);
    $existingUserId = $userId->fetchColumn();

    $secondUserId = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $secondUserId->execute([$secondEmail]);
    $existingSecondUserId = $secondUserId->fetchColumn();
    $fixtureUserIds = array_values(array_filter([$existingUserId, $existingSecondUserId], static fn($id): bool => $id !== false));
    if ($fixtureUserIds !== []) {
        $placeholders = implode(',', array_fill(0, count($fixtureUserIds), '?'));
        $fixtureOrders = $pdo->prepare("SELECT id FROM orders WHERE customer_id IN ({$placeholders})");
        $fixtureOrders->execute($fixtureUserIds);
        $orderIds = array_map('intval', $fixtureOrders->fetchAll(PDO::FETCH_COLUMN));
        if ($orderIds !== []) {
            $orderPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
            $pdo->prepare("DELETE FROM payments WHERE order_id IN ({$orderPlaceholders})")->execute($orderIds);
            $pdo->prepare("DELETE FROM orders WHERE id IN ({$orderPlaceholders})")->execute($orderIds);
        }
    }

    if ($existingUserId !== false) {
        $pdo->prepare('DELETE FROM customer_email_verifications WHERE user_id = ?')->execute([$existingUserId]);
        $pdo->prepare('DELETE FROM policy_acceptances WHERE user_id = ?')->execute([$existingUserId]);
        $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ?')->execute([$existingUserId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$existingUserId]);
    }

    if ($existingSecondUserId !== false) {
        $pdo->prepare('DELETE FROM customer_email_verifications WHERE user_id = ?')->execute([$existingSecondUserId]);
        $pdo->prepare('DELETE FROM policy_acceptances WHERE user_id = ?')->execute([$existingSecondUserId]);
        $pdo->prepare('DELETE FROM cart_items WHERE customer_id = ?')->execute([$existingSecondUserId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$existingSecondUserId]);
    }
    if ($productId !== null) $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$productId]);
    if ($secondProductId !== null) $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$secondProductId]);
    if ($createdCategoryId !== null) $pdo->prepare('DELETE FROM categories WHERE id = ?')->execute([$createdCategoryId]);

    if ($registrationRateLimitIdentifiers !== []) {
        $identifierPlaceholders = implode(',', array_fill(0, count($registrationRateLimitIdentifiers), '?'));
        $pdo->prepare("DELETE FROM login_attempts WHERE identifier IN ({$identifierPlaceholders})")
            ->execute($registrationRateLimitIdentifiers);
    }

    if (is_file($cookieFile)) unlink($cookieFile);
    if (is_file($secondCookieFile)) unlink($secondCookieFile);
    if (is_file($adminCookieFile)) unlink($adminCookieFile);
}
