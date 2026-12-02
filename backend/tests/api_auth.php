<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';
require dirname(__DIR__) . '/src/bootstrap.php';

$t = new TestRunner();
$admin = new ApiClient(testBase());

// Health
[$status, $body] = $admin->request('GET', '/health');
$t->check('health returns 200', $status === 200, "status=$status");
$t->check('health reports db connected', ($body['db'] ?? '') === 'connected', json_encode($body));

// Admin login + me
$adminUser = $admin->login('admin', adminPasswords());
$admin->ensureReady(testNewPassword());
$t->check('admin login role', ($adminUser['role'] ?? '') === 'admin');
[$status, $me] = $admin->request('GET', '/auth/me');
$t->check('me returns csrf token', $status === 200 && !empty($me['data']['csrf']));

// Create a temporary BHW that must change its password.
[$status, $puroks] = $admin->request('GET', '/puroks');
$purokId = (int) ($puroks['data'][0]['id'] ?? 0);
$username = 'tmpbhw' . random_int(1000, 9999);
$tempPassword = testRandomPassword();
$tempNewPassword = testRandomPassword();
[$status, $created] = $admin->request('POST', '/users', [
    'username' => $username,
    'password' => $tempPassword,
    'role' => 'bhw',
    'firstName' => 'Temp',
    'lastName' => 'Tester',
    'assignedPuroks' => [$purokId],
], true);
$t->check('admin can create temp user', $status === 201 && ($created['data']['must_change_password'] ?? 0) == 1, "status=$status");
$tempUserId = (int) ($created['data']['id'] ?? 0);

// must_change_password gate.
$temp = new ApiClient(testBase());
$temp->login($username, [$tempPassword]);
[$status, $gate] = $temp->request('GET', '/children');
$t->check('must_change_password blocks other endpoints', $status === 403 && ($gate['error']['details']['reason'] ?? '') === 'PASSWORD_CHANGE_REQUIRED', "status=$status");
[$status, $changed] = $temp->changePassword($tempPassword, $tempNewPassword);
$t->check('change-password succeeds', $status === 200, "status=$status");
[$status, $children] = $temp->request('GET', '/children');
$t->check('access allowed after password change', $status === 200, "status=$status");

// Invalid input and absolute-session expiration.
[$status, $badUser] = $admin->request('POST', '/users', [
    'username' => 'invalidrole',
    'password' => 'short',
    'role' => 'superadmin',
    'firstName' => '',
    'lastName' => '',
], true);
$t->check('invalid user input returns 422', $status === 422, "status=$status");

$pdo = Database::pdo();
$pdo->prepare('UPDATE user_sessions SET expires_at = ? WHERE user_id = ?')
    ->execute([date('Y-m-d H:i:s', time() - 60), $tempUserId]);
[$status, $expired] = $temp->request('GET', '/auth/me');
$t->check('expired session is invalidated', $status === 401, "status=$status");

// Re-login so the normal logout invalidation check can run.
$temp->login($username, [$tempNewPassword]);

// Logout invalidates the session.
[$status, $logout] = $temp->request('POST', '/auth/logout', [], true);
$t->check('logout returns ok', $status === 200, "status=$status");
[$status, $after] = $temp->request('GET', '/auth/me');
$t->check('session invalid after logout', $status === 401, "status=$status");

// Rate limiting: 5 failed attempts for one username -> 429.
$victim = 'nouser' . random_int(100000, 999999);
$limited = false;
for ($i = 1; $i <= 6; $i++) {
    [$status] = $admin->request('POST', '/auth/login', ['username' => $victim, 'password' => 'wrong-pass']);
    if ($i <= 5) {
        $t->check("failed login #$i returns 401", $status === 401, "status=$status");
    } else {
        $limited = $status === 429;
        $t->check('6th failed login returns 429', $status === 429, "status=$status");
    }
}

// Cleanup temp user.
[$status] = $admin->request('DELETE', "/users/$tempUserId", null, true);
$t->check('admin can delete temp user', $status === 200, "status=$status");

$t->finish('api_auth');
