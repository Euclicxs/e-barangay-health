<?php
declare(strict_types=1);

/**
 * Tiny cURL-based API test client with a persistent cookie jar.
 */
final class ApiClient
{
    private string $base;
    private string $cookieJar;
    public ?string $csrf = null;
    public ?string $lastPassword = null;

    public function __construct(?string $base = null)
    {
        $this->base = rtrim($base ?: (getenv('EBH_API_BASE') ?: 'http://localhost/e-barangay-health/backend/public/api'), '/');
        $this->cookieJar = tempnam(sys_get_temp_dir(), 'ebh_cookie_');
    }

    public function __destruct()
    {
        if (is_file($this->cookieJar)) {
            @unlink($this->cookieJar);
        }
    }

    /** @return array{0:int,1:array} */
    public function request(string $method, string $path, ?array $body = null, bool $csrf = false): array
    {
        $ch = curl_init($this->base . $path);
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        if ($csrf && $this->csrf) {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $this->cookieJar,
            CURLOPT_COOKIEFILE => $this->cookieJar,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException("HTTP request failed: $err");
        }
        $decoded = json_decode((string) $raw, true);
        return [$status, is_array($decoded) ? $decoded : ['raw' => $raw]];
    }

    public function login(string $username, array $candidates): array
    {
        foreach ($candidates as $password) {
            [$status, $body] = $this->request('POST', '/auth/login', ['username' => $username, 'password' => $password]);
            if ($status === 200 && ($body['ok'] ?? false)) {
                $this->lastPassword = $password;
                $this->refreshCsrf();
                return $body['data'];
            }
        }
        throw new RuntimeException("Could not log in as $username");
    }

    public function refreshCsrf(): ?string
    {
        [$status, $body] = $this->request('GET', '/auth/me');
        if ($status === 200 && ($body['ok'] ?? false)) {
            $this->csrf = $body['data']['csrf'] ?? null;
        }
        return $this->csrf;
    }

    public function changePassword(string $current, string $new): array
    {
        return $this->request('POST', '/auth/change-password', [
            'current_password' => $current,
            'new_password' => $new,
        ], true);
    }

    /** Updates legacy test credentials that still have a forced-change flag. */
    public function ensureReady(string $newPassword): void
    {
        [$status, $me] = $this->request('GET', '/auth/me');
        if ($status === 200 && !empty($me['data']['user']['mustChangePassword'])) {
            [$changeStatus, $changed] = $this->changePassword((string) $this->lastPassword, $newPassword);
            if ($changeStatus !== 200 || empty($changed['ok'])) {
                throw new RuntimeException('Could not complete the required test-account password change.');
            }
            $this->lastPassword = $newPassword;
            $this->refreshCsrf();
        }
    }
}

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    public function check(string $label, bool $condition, string $detail = ''): void
    {
        if ($condition) {
            $this->passed++;
            echo "  PASS  $label\n";
        } else {
            $this->failed++;
            echo "  FAIL  $label" . ($detail !== '' ? "  ($detail)" : '') . "\n";
        }
    }

    public function finish(string $suite): never
    {
        echo "\n$suite: {$this->passed} passed, {$this->failed} failed\n";
        exit($this->failed === 0 ? 0 : 1);
    }
}

function testBase(): string
{
    return getenv('EBH_API_BASE') ?: 'http://localhost/e-barangay-health/backend/public/api';
}

function adminPasswords(): array
{
    return [testRequiredEnv('EBH_TEST_ADMIN_PASSWORD'), testNewPassword()];
}

function bhwPasswords(string $id): array
{
    $envName = 'EBH_TEST_' . strtoupper($id) . '_PASSWORD';
    return [testRequiredEnv($envName), testNewPassword()];
}

function testNewPassword(): string
{
    $password = testRequiredEnv('EBH_TEST_NEW_PASSWORD');
    if (strlen($password) < 12) {
        throw new RuntimeException('EBH_TEST_NEW_PASSWORD must be at least 12 characters.');
    }
    return $password;
}

function testRequiredEnv(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Set $name before running the API tests.");
    }
    return $value;
}

function testRandomPassword(): string
{
    return bin2hex(random_bytes(16)) . 'aA1!';
}
