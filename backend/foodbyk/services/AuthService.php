<?php

class AuthService {

    public function listStaffAccounts(): array {
        $db = Database::getConnection();
        $rows = $db->query(
            "SELECT u.id, u.name AS full_name, u.email, u.phone, u.is_active,
                    u.created_at, r.role_name AS role
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE r.role_name IN ('staff', 'admin')
             ORDER BY r.role_name, u.name"
        )->fetchAll();
        return ['success' => true, 'data' => $rows, 'error' => null];
    }

    public function listCustomers(): array {
        $db = Database::getConnection();
        $rows = $db->query(
            "SELECT u.id, u.name AS full_name, u.email, u.phone, u.is_active, u.created_at,
                    COUNT(DISTINCT o.id) AS order_count,
                    COALESCE(SUM(CASE WHEN p.status = 'success' THEN p.amount ELSE 0 END), 0) AS total_spent
             FROM users u JOIN roles r ON r.id = u.role_id
             LEFT JOIN orders o ON o.customer_id = u.id
             LEFT JOIN payments p ON p.order_id = o.id
             WHERE r.role_name = 'customer'
             GROUP BY u.id
             ORDER BY u.created_at DESC"
        )->fetchAll();
        return ['success' => true, 'data' => $rows, 'error' => null];
    }

    public function setCustomerActive(int $customerId, mixed $active): array {
        $customer = User::findById($customerId);
        if (!$customer || $customer->getRole()?->role_name !== Role::CUSTOMER) {
            return $this->failure('Customer account not found.');
        }
        $isActive = filter_var($active, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($isActive === null) return $this->failure('Invalid customer account status.');
        $customer->is_active = $isActive;
        return $customer->save()
            ? $this->success(['id' => $customer->id, 'is_active' => $customer->is_active])
            : $this->failure('Unable to update customer account.');
    }
    private const MIN_PASSWORD_LENGTH = 12;
    private const MAX_PASSWORD_LENGTH = 128;
    private const MAX_NAME_LENGTH = 120;
    private const MAX_EMAIL_LENGTH = 254;
    private const SESSION_IDLE_LIFETIME_SECONDS = 7200;
    private const SESSION_ABSOLUTE_LIFETIME_SECONDS = 86400;
    private const DUMMY_PASSWORD_HASH = '$2y$12$Orrp0BWnrHGJxJKEbcr34OM4KZoAFhu7esQzaCO4SaTIAdTMNtbfe';

    public function register(string $name, string $email, string $password, ?string $phone = null, bool $termsAccepted = false, bool $privacyAcknowledged = false): array {
        if (!$termsAccepted || !$privacyAcknowledged) {
            return $this->failure('Please accept the current terms and acknowledge the privacy notice to create an account.');
        }
        $name = trim($name);
        $email = $this->normaliseEmail($email);
        $phone = $this->normalisePhone($phone);

        $error = $this->validateRegistrationInput($name, $email, $password, $phone);
        if ($error !== null) {
            return $this->failure($error);
        }

        $db = Database::getConnection();
        // Serialize account creation for this normalized email as well as the
        // rate-limit check. The database unique constraint remains the final
        // guard for writers that do not use this service.
        $registrationLock = 'fbk_reg_' . substr(hash('sha256', $email), 0, 56);
        $registrationLockAcquired = false;
        try {
            $lock = $db->prepare('SELECT GET_LOCK(?, 3)');
            $lock->execute([$registrationLock]);
            $registrationLockAcquired = (int) $lock->fetchColumn() === 1;
            if (!$registrationLockAcquired) {
                return $this->failure('Registration is busy. Please try again shortly.');
            }

            $db->beginTransaction();
            if (User::findByEmail($email) !== null) {
                $db->rollBack();
                return $this->registrationAcknowledgement();
            }

            $customerRole = Role::customer();
            if ($customerRole === null || $customerRole->id === null) {
                $db->rollBack();
                return $this->failure('Customer registration is unavailable.');
            }

            $user = new User(full_name: $name, email: $email, phone: $phone, role_id: $customerRole->id);
            $user->setPassword($password);
            if (!$user->save()) {
                $db->rollBack();
                if (User::findByEmail($email) !== null) {
                    return $this->registrationAcknowledgement();
                }
                return $this->failure('Unable to create the account.');
            }

            (new PolicyService())->recordCurrentVersions((int) $user->id);
            $verification = $this->createEmailVerificationToken((int) $user->id);
            $db->commit();

            if ($registrationLockAcquired) {
                $registrationLockAcquired = !$this->releaseRegistrationLock($db, $registrationLock);
            }

            $emailSent = $this->sendVerificationEmail($email, $name, $verification);
            if (!$emailSent) {
                error_log('Customer verification email delivery failed for user ' . $user->id . '.');
            }
            return $this->registrationAcknowledgement();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            // The unique constraint also protects registrations from writers
            // that do not acquire the service's per-email advisory lock.
            if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                return $this->registrationAcknowledgement();
            }
            return $this->failure('Unable to create the account.');
        } finally {
            if ($registrationLockAcquired) {
                $this->releaseRegistrationLock($db, $registrationLock);
            }
        }
    }

    public function login(string $email, string $password): array {
        $email = $this->normaliseEmail($email);
        if ($email === '' || $password === '') {
            RateLimitMiddleware::recordLoginFailure($email);
            return $this->failure('Invalid email or password.');
        }

        $user = User::findByEmail($email);
        if ($user === null) {
            password_verify($password, self::DUMMY_PASSWORD_HASH);
            RateLimitMiddleware::recordLoginFailure($email);
            return $this->failure('Invalid email or password.');
        }
        if (!$user->is_active || !$user->verifyPassword($password)) {
            RateLimitMiddleware::recordLoginFailure($email);
            return $this->failure('Invalid email or password.');
        }

        if ($user->getRole()?->role_name === Role::CUSTOMER && !$this->isEmailVerified((int) $user->id)) {
            return [
                'success' => false,
                'data' => ['email_verification_required' => true],
                'error' => 'Please verify your email before signing in. Check your inbox for the verification link or request a new one below.',
            ];
        }

        if (password_needs_rehash($user->password_hash, $this->passwordAlgorithm())) {
            $user->setPassword($password);
            if (!$user->save()) {
                return $this->failure('Unable to sign in at this time.');
            }
        }

        if ($user->getRole()?->role_name === Role::ADMIN && BusinessSettings::current()->admin_email_2fa_enabled) {
            return $this->startAdminLoginChallenge($user);
        }

        $this->establishSession($user);
        return $this->success(array_merge($this->publicUser($user), ['session_token' => session_id()]));
    }

    private function startAdminLoginChallenge(User $user): array {
        $token = bin2hex(random_bytes(32));
        $code = (string) random_int(100000, 999999);
        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $db->prepare('DELETE FROM admin_login_challenges WHERE expires_at <= NOW()')->execute();
            $db->prepare('DELETE FROM admin_login_challenges WHERE user_id = ?')->execute([(int) $user->id]);
            $stmt = $db->prepare(
                'INSERT INTO admin_login_challenges (token_hash, user_id, code_hash, expires_at, resend_after) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), DATE_ADD(NOW(), INTERVAL 60 SECOND))'
            );
            $stmt->execute([hash('sha256', $token), (int) $user->id, password_hash($code, PASSWORD_DEFAULT)]);
            $db->commit();
        } catch (Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->failure('Unable to start admin email verification. Please try again.');
        }

        if (!$this->sendAdminLoginCode($user, $code)) {
            $db->prepare('DELETE FROM admin_login_challenges WHERE token_hash = ?')->execute([hash('sha256', $token)]);
            return $this->failure('We could not send the admin verification code. Please try again later.');
        }

        // A browser may still present an older customer or staff session while
        // switching accounts. Do not leave that session usable during this challenge.
        $this->clearCurrentAuthenticationSession();

        return $this->success([
            'admin_verification_required' => true,
            'challenge_token' => $token,
            'email_hint' => $this->maskedEmail($user->email),
            'expires_in_seconds' => 600,
            'clear_session_token' => true,
        ]);
    }

    private function clearCurrentAuthenticationSession(): void {
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        $_SESSION = [];
        session_regenerate_id(true);
    }

    public function verifyAdminLoginCode(string $challengeToken, string $code): array {
        if (preg_match('/^[a-f0-9]{64}$/D', $challengeToken) !== 1 || preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return $this->failure('Enter the six-digit code sent to the administrator email address.');
        }
        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT id, user_id, code_hash, expires_at > NOW() AS is_valid, attempts FROM admin_login_challenges WHERE token_hash = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([hash('sha256', $challengeToken)]);
            $challenge = $stmt->fetch();
            if (!$challenge || !(bool) $challenge['is_valid'] || (int) $challenge['attempts'] >= 5) {
                if ($challenge) $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
                $db->commit();
                return $this->failure('This admin verification code is invalid or expired. Sign in again to request a new code.');
            }
            if (!password_verify($code, (string) $challenge['code_hash'])) {
                $attempts = (int) $challenge['attempts'] + 1;
                if ($attempts >= 5) {
                    $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
                } else {
                    $db->prepare('UPDATE admin_login_challenges SET attempts = ? WHERE id = ?')->execute([$attempts, (int) $challenge['id']]);
                }
                $db->commit();
                return $this->failure($attempts >= 5
                    ? 'Too many incorrect codes. Sign in again to request a new code.'
                    : 'That code is incorrect. Check the email and try again.');
            }

            $user = User::findById((int) $challenge['user_id']);
            if (!$user || !$user->is_active || $user->getRole()?->role_name !== Role::ADMIN) {
                $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
                $db->commit();
                return $this->failure('This administrator account is unavailable.');
            }
            $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
            $db->commit();
            $this->establishSession($user);
            return $this->success(array_merge($this->publicUser($user), ['session_token' => session_id()]));
        } catch (Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->failure('Unable to verify the admin code. Please try again.');
        }
    }

    public function resendAdminLoginCode(string $challengeToken): array {
        if (preg_match('/^[a-f0-9]{64}$/D', $challengeToken) !== 1) {
            return $this->failure('This admin sign-in request is invalid or expired. Sign in again.');
        }
        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $stmt = $db->prepare('SELECT id, user_id, expires_at > NOW() AS is_valid, resend_after <= NOW() AS can_resend FROM admin_login_challenges WHERE token_hash = ? LIMIT 1 FOR UPDATE');
            $stmt->execute([hash('sha256', $challengeToken)]);
            $challenge = $stmt->fetch();
            if (!$challenge || !(bool) $challenge['is_valid']) {
                if ($challenge) $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
                $db->commit();
                return $this->failure('This admin sign-in request is invalid or expired. Sign in again.');
            }
            if (!(bool) $challenge['can_resend']) {
                $db->rollBack();
                return $this->failure('Please wait before requesting another code.');
            }
            $user = User::findById((int) $challenge['user_id']);
            if (!$user || !$user->is_active || $user->getRole()?->role_name !== Role::ADMIN) {
                $db->prepare('DELETE FROM admin_login_challenges WHERE id = ?')->execute([(int) $challenge['id']]);
                $db->commit();
                return $this->failure('This administrator account is unavailable.');
            }
            $code = (string) random_int(100000, 999999);
            $db->prepare('UPDATE admin_login_challenges SET code_hash = ?, resend_after = DATE_ADD(NOW(), INTERVAL 60 SECOND) WHERE id = ?')
                ->execute([password_hash($code, PASSWORD_DEFAULT), (int) $challenge['id']]);
            $db->commit();
            if (!$this->sendAdminLoginCode($user, $code)) {
                return $this->failure('We could not send the admin verification code. Please try again after a short wait.');
            }
            return $this->success(['message' => 'A new verification code was sent to ' . $this->maskedEmail($user->email) . '.']);
        } catch (Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->failure('Unable to resend the admin code. Please try again.');
        }
    }

    private function sendAdminLoginCode(User $user, string $code): bool {
        $body = "Hi {$user->full_name},\n\nYour Food by K administrator sign-in code is {$code}. It expires in 10 minutes. If you did not attempt to sign in, you can ignore this email and consider changing your password.";
        try {
            return (new EmailService())->send($user->email, 'Your Food by K administrator sign-in code', $body);
        } catch (Throwable) {
            error_log('Administrator login code email delivery failed for user ' . $user->id . '.');
            return false;
        }
    }

    private function maskedEmail(string $email): string {
        [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return ($name === '' ? '*' : substr($name, 0, 1) . str_repeat('*', max(2, strlen($name) - 1))) . '@' . $domain;
    }

    public function verifyEmail(string $rawToken): array {
        if (preg_match('/^[a-f0-9]{64}$/i', $rawToken) !== 1) {
            return $this->failure('This verification link is invalid or has expired. Request a new verification email and try again.');
        }

        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $stmt = $db->prepare(
                'SELECT user_id FROM customer_email_verifications WHERE token_hash = ? AND expires_at > NOW() LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([hash('sha256', $rawToken)]);
            $userId = $stmt->fetchColumn();
            if ($userId === false) {
                $db->rollBack();
                return $this->failure('This verification link is invalid or has expired. Request a new verification email and try again.');
            }

            $db->prepare('UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE id = ?')->execute([(int) $userId]);
            $db->prepare('DELETE FROM customer_email_verifications WHERE user_id = ?')->execute([(int) $userId]);
            $db->commit();
            return $this->success(['verified' => true]);
        } catch (Throwable) {
            if ($db->inTransaction()) $db->rollBack();
            return $this->failure('Unable to verify this email right now. Please try again.');
        }
    }

    public function resendVerificationEmail(string $email): array {
        $email = $this->normaliseEmail($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->failure('Enter a valid email address.');
        }

        $user = User::findByEmail($email);
        if ($user && $user->getRole()?->role_name === Role::CUSTOMER && !$this->isEmailVerified((int) $user->id)) {
            try {
                $db = Database::getConnection();
                $db->beginTransaction();
                $token = $this->createEmailVerificationToken((int) $user->id);
                $db->commit();
                if (!$this->sendVerificationEmail($email, $user->full_name, $token)) {
                    error_log('Customer verification resend failed for user ' . $user->id . '.');
                }
            } catch (Throwable) {
                if (isset($db) && $db->inTransaction()) $db->rollBack();
                error_log('Customer verification resend could not be prepared for user ' . $user->id . '.');
            }
        }

        // Keep this response the same whether an account exists or not.
        return $this->success(['message' => 'If this address belongs to an unverified customer account, a new verification link will be sent.']);
    }

    public function isEmailVerified(int $userId): bool {
        $stmt = Database::getConnection()->prepare(
            'SELECT r.role_name, u.email_verified_at FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return !$row || $row['role_name'] !== Role::CUSTOMER || $row['email_verified_at'] !== null;
    }

    public function logout(): array {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
        }
        return $this->success(null);
    }
    // Staff set their password from the setup link sent by email.
    public function createStaffAccount(string $name, string $email, string $role, ?string $phone = null): array {
        $name = trim($name);
        $email = $this->normaliseEmail($email);
        $phone = $this->normalisePhone($phone);

        if (!in_array($role, [Role::STAFF, Role::ADMIN], true)) {
            return $this->failure('Invalid role.');
        }
        if ($name === '' || $this->stringLength($name) > self::MAX_NAME_LENGTH) {
            return $this->failure('Enter a valid full name.');
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->failure('Enter a valid email address.');
        }
        if (User::findByEmail($email) !== null) {
            return $this->failure('An account with this email already exists.');
        }

        $roleRow = Role::findOneBy('role_name', $role);
        if ($roleRow === null || $roleRow->id === null) {
            return $this->failure('That role is not configured.');
        }

        $user = new User(full_name: $name, email: $email, phone: $phone, role_id: $roleRow->id);
        $user->setPassword(bin2hex(random_bytes(32)));
        if (!$user->save()) {
            return $this->failure('Unable to create the account.');
        }

        $invite = PasswordReset::create($user->id, 72);
        if ($invite['success']) {
            if (!$this->sendAccountLink($email, $name, $invite['token'], true)) {
                PasswordReset::deleteForUser($user->id);
                $user->delete();
                return $this->failure('Unable to send the account setup email.');
            }
        } else {
            $user->delete();
            return $this->failure('Unable to create the account setup link.');
        }

        return $this->success(['id' => $user->id, 'full_name' => $user->full_name, 'email' => $user->email, 'role' => $role]);
    }

    public function updateStaffAccount(int $userId, array $input): array {
        $user = User::findById($userId);
        if ($user === null || $user->getRole()?->role_name !== Role::STAFF) {
            return $this->failure('Staff account not found.');
        }

        $name = trim((string) ($input['full_name'] ?? $user->full_name));
        $email = $this->normaliseEmail((string) ($input['email'] ?? $user->email));
        $phone = array_key_exists('phone', $input)
            ? $this->normalisePhone($input['phone'] === null ? null : (string) $input['phone'])
            : $user->phone;

        if ($name === '' || $this->stringLength($name) > self::MAX_NAME_LENGTH || preg_match('/[\p{C}]/u', $name) === 1) {
            return $this->failure('Enter a valid full name.');
        }
        if ($email === '' || strlen($email) > self::MAX_EMAIL_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->failure('Enter a valid email address.');
        }
        if ($phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) !== 1) {
            return $this->failure('Enter a valid phone number.');
        }
        $existing = User::findByEmail($email);
        if ($existing !== null && $existing->id !== $user->id) {
            return $this->failure('An account with this email already exists.');
        }

        if (array_key_exists('is_active', $input)) {
            $active = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($active === null) {
                return $this->failure('Invalid staff account status.');
            }
            $user->is_active = $active;
        }

        $user->full_name = $name;
        $user->email = $email;
        $user->phone = $phone;

        return $user->save()
            ? $this->success(['id' => $user->id, 'full_name' => $user->full_name, 'email' => $user->email, 'phone' => $user->phone, 'role' => Role::STAFF, 'is_active' => $user->is_active])
            : $this->failure('Unable to update staff account.');
    }

    public function deactivateStaffAccount(int $userId): array {
        $user = User::findById($userId);
        if ($user === null || $user->getRole()?->role_name !== Role::STAFF) {
            return $this->failure('Staff account not found.');
        }
        if (!$user->is_active) {
            return $this->success(['id' => $user->id, 'is_active' => false]);
        }

        $user->is_active = false;
        return $user->save()
            ? $this->success(['id' => $user->id, 'is_active' => false])
            : $this->failure('Unable to deactivate staff account.');
    }

    public function changePassword(User $user, string $currentPassword, string $newPassword): array {
        if ($user->id === null || !$user->is_active || !$user->verifyPassword($currentPassword)) {
            return $this->failure('Unable to change password.');
        }
        $error = $this->validatePassword($newPassword, $user->email, $user->full_name);
        if ($error !== null) {
            return $this->failure($error);
        }

        $user->setPassword($newPassword);
        if (!$user->save()) {
            return $this->failure('Unable to change password.');
        }
        $this->establishSession($user);
        return $this->success(null);
    }

    public function validateRegistrationInput(string $name, string $email, string $password, ?string $phone): ?string {
        if ($name === '' || $this->stringLength($name) > self::MAX_NAME_LENGTH || preg_match('/[\p{C}]/u', $name) === 1) {
            return 'Enter a valid full name.';
        }
        if ($email === '' || strlen($email) > self::MAX_EMAIL_LENGTH || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Enter a valid email address.';
        }
        if ($phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) !== 1) {
            return 'Enter a valid phone number.';
        }
        return $this->validatePassword($password, $email, $name);
    }

    public function validatePassword(string $password, string $email = '', string $name = ''): ?string {
        if (strlen($password) < self::MIN_PASSWORD_LENGTH || strlen($password) > self::MAX_PASSWORD_LENGTH) {
            return 'Password must be between 12 and 128 characters.';
        }

        if (preg_match('/\s/', $password) === 1 || preg_match('/[a-z]/', $password) !== 1
            || preg_match('/[A-Z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1
            || preg_match('/[^A-Za-z0-9]/', $password) !== 1) {
            return 'Password must include upper-case, lower-case, number, and symbol characters, with no spaces.';
        }

        $passwordLower = strtolower($password);
        foreach (array_filter([strtok(strtolower($email), '@') ?: '', strtolower(str_replace(' ', '', $name))]) as $personalValue) {
            if (strlen($personalValue) >= 3 && str_contains($passwordLower, $personalValue)) {
                return 'Password must not contain personal account information.';
            }
        }
        return null;
    }

    private function establishSession(User $user): void {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user->id;
        $_SESSION['authenticated_at'] = time();
        $_SESSION['last_activity'] = time();
    }

    public function getCurrentUser(): ?User {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }

        $userId = $_SESSION['user_id'] ?? null;
        $authenticatedAt = $_SESSION['authenticated_at'] ?? null;
        $lastActivity = $_SESSION['last_activity'] ?? null;
        $now = time();

        if (!is_int($userId) && !ctype_digit((string) $userId)
            || !is_int($authenticatedAt) || !is_int($lastActivity)
            || $now - $authenticatedAt >= self::SESSION_ABSOLUTE_LIFETIME_SECONDS
            || $now - $lastActivity >= self::SESSION_IDLE_LIFETIME_SECONDS) {
            $this->destroySession();
            return null;
        }

        $user = User::findById((int) $userId);
        if ($user === null) {
            $this->destroySession();
            return null;
        }

        $_SESSION['last_activity'] = $now;
        return $user;
    }

    public function getCurrentUserDetails(?User $user = null): array {
        $user ??= $this->getCurrentUser();
        if ($user === null) return $this->failure('Not authenticated.');

        $role = Role::findById($user->role_id);
        return $this->success([
            'id' => $user->id,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'phone' => $user->phone,
            'address' => $user->address,
            'city' => $user->city,
            'province' => $user->province,
            'role' => $role?->role_name,
            'policy_acceptance_required' => $role?->role_name === Role::CUSTOMER
                && !(new PolicyService())->hasAcceptedCurrentVersions((int) $user->id),
        ]);
    }

    public function acceptCurrentPolicies(User $user, array $input): array {
        if ($user->getRole()?->role_name !== Role::CUSTOMER) return $this->failure('Customer account not found.');
        return (new PolicyService())->acceptCurrent($user, $input);
    }

    public function deleteCustomerAccount(User $sessionUser, string $password): array {
        $db = Database::getConnection();
        try {
            $db->beginTransaction();
            $lock = $db->prepare('SELECT id, name, email, password_hash, role_id FROM users WHERE id = ? FOR UPDATE');
            $lock->execute([(int) $sessionUser->id]);
            $account = $lock->fetch(PDO::FETCH_ASSOC);
            $customerRole = Role::customer();
            if (!$account || !$customerRole || (int) $account['role_id'] !== (int) $customerRole->id
                || !password_verify($password, $account['password_hash'])) {
                $db->rollBack();
                return $this->failure('The password is incorrect or the customer account was not found.');
            }

            $active = $db->prepare("SELECT COUNT(*) FROM orders WHERE customer_id = ? AND status IN ('submitted','accepted','adjusted','charge_pending','payment_failed','paid','preparing','ready')");
            $active->execute([(int) $account['id']]);
            if ((int) $active->fetchColumn() > 0) {
                $db->rollBack();
                return $this->failure('Your account cannot be deleted while an order is in progress. Contact Food by K to resolve the order first.');
            }

            $addressIds = $db->prepare('SELECT a.id FROM addresses a WHERE a.customer_id = ? AND EXISTS (SELECT 1 FROM orders o WHERE o.address_id = a.id)');
            $addressIds->execute([(int) $account['id']]);
            foreach ($addressIds->fetchAll(PDO::FETCH_COLUMN) as $addressId) {
                $scrubAddress = $db->prepare("UPDATE addresses SET raw_address = 'Deleted customer address', street = NULL, postal_code = NULL, city = NULL, province = NULL, latitude = NULL, longitude = NULL, is_default = 0 WHERE id = ?");
                $scrubAddress->execute([(int) $addressId]);
            }
            $db->prepare('DELETE FROM addresses WHERE customer_id = ? AND id NOT IN (SELECT address_id FROM orders WHERE address_id IS NOT NULL)')->execute([(int) $account['id']]);
            $db->prepare('DELETE FROM cart_items WHERE customer_id = ?')->execute([(int) $account['id']]);
            $db->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([(int) $account['id']]);
            $db->prepare('DELETE FROM customer_payment_tokens WHERE user_id = ?')->execute([(int) $account['id']]);
            $db->prepare('DELETE FROM customer_payment_token_setups WHERE user_id = ?')->execute([(int) $account['id']]);
            // Remove support messages with the account so ticket text is not left identifiable after erasure.
            $db->prepare('DELETE FROM support_tickets WHERE user_id = ?')->execute([(int) $account['id']]);
            $db->prepare("UPDATE payments p JOIN orders o ON o.id = p.order_id SET p.gateway_token = NULL, p.status = IF(p.status = 'tokenized', 'voided', p.status) WHERE o.customer_id = ?")->execute([(int) $account['id']]);
            $db->prepare('UPDATE orders SET decline_reason = NULL, cancel_reason = NULL WHERE customer_id = ?')->execute([(int) $account['id']]);
            $db->prepare("UPDATE order_status_history h JOIN orders o ON o.id = h.order_id SET h.notes = NULL WHERE o.customer_id = ?")->execute([(int) $account['id']]);

            $deletedEmail = 'deleted-' . (int) $account['id'] . '-' . bin2hex(random_bytes(8)) . '@account.invalid';
            $deletedPassword = password_hash(bin2hex(random_bytes(32)), $this->passwordAlgorithm());
            $db->prepare("UPDATE users SET name = 'Deleted customer', email = ?, password_hash = ?, phone = NULL, address = NULL, city = NULL, province = NULL, profile_picture = NULL, loyalty_points = 0, is_active = 0, deleted_at = CURRENT_TIMESTAMP WHERE id = ?")
                ->execute([$deletedEmail, $deletedPassword, (int) $account['id']]);
            $db->prepare('DELETE FROM login_attempts WHERE identifier = ?')->execute([
                'login:email:' . hash('sha256', strtolower((string) $account['email'])),
            ]);
            $db->commit();
            $this->destroySession();
            return $this->success(['deleted' => true]);
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Customer account deletion failed: ' . $error->getMessage());
            return $this->failure('Unable to delete the account right now. Please contact Food by K.');
        }
    }

    public function updateCustomerProfile(User $sessionUser, array $input): array {
        $user = User::findById((int) $sessionUser->id);
        if ($user === null || $user->getRole()?->role_name !== Role::CUSTOMER) {
            return $this->failure('Customer account not found.');
        }

        $name = trim((string) ($input['full_name'] ?? ''));
        $email = $this->normaliseEmail((string) ($input['email'] ?? ''));
        $phone = $this->normalisePhone(isset($input['phone']) ? (string) $input['phone'] : null);
        $address = array_key_exists('address', $input) ? trim((string) $input['address']) : (string) ($user->address ?? '');
        $city = array_key_exists('city', $input) ? trim((string) $input['city']) : (string) ($user->city ?? '');
        $province = array_key_exists('province', $input) ? trim((string) $input['province']) : (string) ($user->province ?? '');

        if ($name === '' || $this->stringLength($name) > self::MAX_NAME_LENGTH || preg_match('/[\p{C}]/u', $name) === 1) {
            return $this->failure('Enter a valid full name.');
        }
        if ($email === '' || strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->failure('Enter a valid email address.');
        }
        if ($email !== $user->email) {
            return $this->failure('Your login email cannot be changed from this page. Contact Food by K for help updating it.');
        }
        if ($phone !== null && preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) !== 1) {
            return $this->failure('Enter a valid phone number with country code.');
        }
        if ($this->stringLength($address) > 255 || $this->stringLength($city) > 100 || $this->stringLength($province) > 100) {
            return $this->failure('Address, city, or province is too long.');
        }

        $existing = User::findByEmail($email);
        if ($existing !== null && $existing->id !== $user->id) {
            return $this->failure('An account with this email already exists.');
        }

        $user->full_name = $name;
        $user->email = $email;
        $user->phone = $phone;
        $user->address = $address === '' ? null : $address;
        $user->city = $city === '' ? null : $city;
        $user->province = $province === '' ? null : $province;

        return $user->save()
            ? $this->success([
                'id' => $user->id,
                'full_name' => $user->full_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'address' => $user->address,
                'city' => $user->city,
                'province' => $user->province,
                'role' => Role::CUSTOMER,
            ])
            : $this->failure('Unable to update your account details.');
    }

    private function destroySession(): void {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public function requestPasswordReset(string $email): array {
        $email = $this->normaliseEmail($email);
        $user = User::findByEmail($email);

        if($user == null){return $this->success(null);}

        $result = PasswordReset::create($user->id, 1);
        if ($result['success'] && !$this->sendAccountLink($email, $user->full_name, $result['token'], false)) {
            // Keep the public response generic to avoid revealing account
            // existence; never put the bearer token in application logs.
            error_log('Password reset email delivery failed for user ' . $user->id . '.');
        }

        return $this->success(null);
    }

     public function resetPassword(string $rawToken, string $newPassword): array {
        $reset = PasswordReset::findByToken($rawToken);
        if ($reset === null) {
            RateLimitMiddleware::recordResetFailure();
            return $this->failure('This reset link is invalid or has expired.');
        }

        $user = User::findById($reset->user_id);
        if ($user === null || !$user->is_active) {
            return $this->failure('This reset link is invalid or has expired.');
        }
         $error = $this->validatePassword($newPassword, $user->email, $user->full_name);
        if ($error !== null) {
            return $this->failure($error);
        }

        $user->setPassword($newPassword);
        if (!$user->save()) {
            return $this->failure('Unable to reset password at this time.');
        }

        // Invalidate any other reset links issued for this account.
        PasswordReset::deleteForUser($user->id);

        return $this->success(null);
    }

    private function normaliseEmail(string $email): string {
        return strtolower(trim($email));
    }

    private function sendAccountLink(string $email, string $name, string $token, bool $invite): bool {
        if (!defined('FRONTEND_URL') || FRONTEND_URL === '') {
            error_log('Account email was not sent: FRONTEND_URL is not configured.');
            return false;
        }
        $link = rtrim(FRONTEND_URL, '/') . '/pages/auth/reset-password.html?token=' . rawurlencode($token);
        $subject = $invite ? 'Set up your Food by K account' : 'Reset your Food by K password';
        $action = $invite ? 'set your password' : 'reset your password';
        $body = "Hi {$name},\n\nUse this link to {$action}: {$link}\n\nIf you did not request this, you can ignore this email.";
        return (new EmailService())->send($email, $subject, $body);
    }

    private function createEmailVerificationToken(int $userId): string {
        $token = bin2hex(random_bytes(32));
        $db = Database::getConnection();
        $db->prepare('DELETE FROM customer_email_verifications WHERE expires_at <= NOW()')->execute();
        $db->prepare('DELETE FROM customer_email_verifications WHERE user_id = ?')->execute([$userId]);
        $stmt = $db->prepare(
            'INSERT INTO customer_email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))'
        );
        $stmt->execute([$userId, hash('sha256', $token)]);
        return $token;
    }

    private function sendVerificationEmail(string $email, string $name, string $token): bool {
        if (!defined('FRONTEND_URL') || FRONTEND_URL === '') {
            error_log('Verification email was not sent: FRONTEND_URL is not configured.');
            return false;
        }
        $link = rtrim(FRONTEND_URL, '/') . '/pages/auth/verify-email.html?token=' . rawurlencode($token);
        $body = "Hi {$name},\n\nPlease verify your email address to activate your Food by K customer account:\n{$link}\n\nThis link expires in 24 hours. If you did not create this account, you can ignore this email.";
        return (new EmailService())->send($email, 'Verify your Food by K email address', $body);
    }

    private function stringLength(string $value): int {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    private function normalisePhone(?string $phone): ?string {
        if ($phone === null || trim($phone) === '') {
            return null;
        }
        $phone = preg_replace('/[\s\-().]/', '', trim($phone));
        if (str_starts_with($phone, '0')) {
            $phone = '+27' . substr($phone, 1);
        } elseif (!str_starts_with($phone, '+')) {
            $phone = '+' . $phone;
        }
        return $phone;
    }

    private function passwordAlgorithm(): string|int {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    private function publicUser(User $user): array {
        $role = Role::findById($user->role_id);
        return ['id' => $user->id, 'full_name' => $user->full_name, 'email' => $user->email, 'phone' => $user->phone, 'role' => $role?->role_name,
            'policy_acceptance_required' => $role?->role_name === Role::CUSTOMER && !(new PolicyService())->hasAcceptedCurrentVersions((int) $user->id)];
    }

    private function success(mixed $data): array {
        return ['success' => true, 'data' => $data, 'error' => null];
    }

    private function registrationAcknowledgement(): array {
        return $this->success([
            'verification_required' => true,
            'message' => 'If an account can be registered for this address, check your inbox for verification instructions. If you already registered, use the resend option if needed.',
        ]);
    }

    private function releaseRegistrationLock(PDO $db, string $lockName): bool {
        try {
            $release = $db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
            if ($release->fetchColumn() !== null) return true;
        } catch (Throwable) {}

        error_log('Customer registration lock release failed.');
        return false;
    }

    private function failure(string $error): array {
        return ['success' => false, 'data' => null, 'error' => $error];
    }
}
