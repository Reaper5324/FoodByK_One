<?php

class RateLimitMiddleware implements Middleware {
    public function __construct(
        private string $scope,
        private int $maxAttempts = 5,
        private int $windowSeconds = 300
    ) {
        if (!in_array($this->scope, ['login', 'register', 'reset', 'request', 'assistant', 'verification', 'admin_verification'], true)
            || $this->maxAttempts < 1 || $this->windowSeconds < 1) {
            throw new InvalidArgumentException('Invalid rate-limit configuration.');
        }
    }

    public function handle(Request $request): ?Response {
        $keys = $this->keysFor($request);
        $db = Database::getConnection();
        // Serialize registration checks by each shared key so concurrent
        // requests cannot all pass an empty IP or email window.
        $lockNames = [];
        if (in_array($this->scope, ['assistant', 'register'], true)) {
            $lockKeys = $this->scope === 'assistant' ? [implode('|', $keys)] : $keys;
            sort($lockKeys, SORT_STRING);
            $lock = $db->prepare('SELECT GET_LOCK(?, 3)');
            foreach ($lockKeys as $key) {
                $lockName = 'fbk_rl_' . substr(hash('sha256', $key), 0, 56);
                $lock->execute([$lockName]);
                if ((int) $lock->fetchColumn() !== 1) {
                    foreach (array_reverse($lockNames) as $heldLock) {
                        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$heldLock]);
                    }
                    $message = $this->scope === 'assistant'
                        ? 'The assistant is busy. Please try again shortly.'
                        : 'Registration is busy. Please try again shortly.';
                    return Response::error($message, 429);
                }
                $lockNames[] = $lockName;
            }
        }

        try {
            // Compare TIMESTAMP values against the database session clock, not PHP's
            // Africa/Johannesburg timezone, which may differ from MySQL's timezone.
            $cutoff = (string) $db->query(sprintf(
                'SELECT DATE_SUB(CURRENT_TIMESTAMP, INTERVAL %d SECOND)',
                $this->windowSeconds
            ))->fetchColumn();
            $db->prepare('DELETE FROM login_attempts WHERE attempted_at <= ?')->execute([$cutoff]);

            foreach ($keys as $key) {
                $stmt = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND attempted_at > ?');
                $stmt->execute([$key, $cutoff]);
                $limit = match (true) {
                    str_starts_with($key, 'login:ip:') => max(25, $this->maxAttempts),
                    str_starts_with($key, 'register:email:') => min(3, $this->maxAttempts),
                    default => $this->maxAttempts,
                };
                if ((int) $stmt->fetchColumn() >= $limit) {
                    $message = $this->scope === 'assistant'
                        ? 'Please wait four minutes between Food by K assistant questions.'
                        : 'Too many attempts. Please try again later.';
                    return Response::error($message, 429);
                }
            }

            // Limit reset requests and assistant calls so these endpoints cannot
            // be spammed by repeating requests from the same client.
            if (in_array($this->scope, ['request', 'assistant', 'verification', 'admin_verification', 'register'], true)) {
                self::storeKeys($db, $keys);
            }
        } finally {
            foreach (array_reverse($lockNames) as $lockName) {
                $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            }
        }
        return null;
    }

    public static function recordLoginFailure(string $email): void {
        $keys = ['login:ip:' . self::clientIp()];
        $email = InputValidator::normaliseEmail($email);
        if ($email !== '') {
            $keys[] = 'login:email:' . hash('sha256', $email);
        }
        self::storeKeys(Database::getConnection(), $keys);
    }

    public static function recordResetFailure(): void {
        self::storeKeys(Database::getConnection(), ['reset:ip:' . self::clientIp()]);
    }

    private function keysFor(Request $request): array {
        $ip = self::clientIp();
        if ($this->scope === 'reset') return ['reset:ip:' . $ip];
        if ($this->scope === 'request') return ['request:ip:' . $ip];
        if ($this->scope === 'assistant') return ['assistant:ip:' . $ip];
        if ($this->scope === 'register') {
            $email = InputValidator::normaliseEmail($request->input('email', ''));
            $keys = ['register:ip:' . $ip];
            if ($email !== '') $keys[] = 'register:email:' . hash('sha256', $email);
            return $keys;
        }
        if ($this->scope === 'verification') {
            $email = InputValidator::normaliseEmail($request->input('email', ''));
            $keys = ['verification:ip:' . $ip];
            if ($email !== '') $keys[] = 'verification:email:' . hash('sha256', $email);
            return $keys;
        }
        if ($this->scope === 'admin_verification') {
            $challenge = strtolower(trim((string) $request->input('challenge_token', '')));
            $keys = ['admin-verification:ip:' . $ip];
            if (preg_match('/^[a-f0-9]{64}$/D', $challenge) === 1) {
                $keys[] = 'admin-verification:challenge:' . hash('sha256', $challenge);
            }
            return $keys;
        }

        $email = InputValidator::normaliseEmail($request->input('email', ''));
        $keys = ['login:ip:' . $ip];
        if ($email !== '') $keys[] = 'login:email:' . hash('sha256', $email);
        return $keys;
    }

    private static function clientIp(): string {
        // Railway's public HTTP edge sets X-Real-IP to the actual client IP.
        // Use it when valid so all customers are not grouped under the app
        // proxy's REMOTE_ADDR; local/direct deployments fall back to the peer.
        $realIp = trim((string) ($_SERVER['HTTP_X_REAL_IP'] ?? ''));
        if (filter_var($realIp, FILTER_VALIDATE_IP) !== false) return $realIp;
        $remoteIp = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return filter_var($remoteIp, FILTER_VALIDATE_IP) !== false ? $remoteIp : 'unknown';
    }

    private static function storeKeys(PDO $db, array $keys): void {
        $stmt = $db->prepare('INSERT INTO login_attempts (identifier) VALUES (?)');
        foreach (array_unique($keys) as $key) $stmt->execute([$key]);
    }
}
