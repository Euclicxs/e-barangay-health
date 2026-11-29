<?php
declare(strict_types=1);

/**
 * e-Barangay Health API front controller.
 * All routes are JSON. Same-origin cookies + CSRF for mutations.
 */

require dirname(__DIR__, 2) . '/src/bootstrap.php';

use EBH\Repositories\AnalyticsRepository;
use EBH\Repositories\BiteRepository;
use EBH\Repositories\BpRepository;
use EBH\Repositories\ChildRepository;
use EBH\Repositories\MaternalRepository;
use EBH\Repositories\PatientRepository;
use EBH\Repositories\PurokRepository;
use EBH\Repositories\ReferralRepository;
use EBH\Repositories\UserRepository;
use EBH\Repositories\FollowUpRepository;
use EBH\Repositories\ReportRepository;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$config = $GLOBALS['EBH_CONFIG'];
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$uri = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$base = rtrim((string) ($config['app']['base_path'] ?? ''), '/');
$prefixes = [
    $base . '/backend/public/api',
    '/backend/public/api',
    '/api',
];
$path = $uri;
foreach ($prefixes as $prefix) {
    if ($prefix !== '' && str_starts_with($uri, $prefix)) {
        $path = substr($uri, strlen($prefix));
        break;
    }
}
$path = '/' . trim($path, '/');
if ($path === '/') {
    $path = '/';
}

Auth::startSession();

// Public health check (exact shape: {ok, db}).
if ($method === 'GET' && $path === '/health') {
    try {
        $pdo = Database::pdo();
        $pdo->query('SELECT 1');
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'db' => 'connected', 'time' => date('c'), 'version' => 'phase-1']);
    } catch (Throwable $e) {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'db' => 'unavailable']);
    }
    exit;
}

try {
    dispatch($method, $path);
} catch (PDOException $e) {
    error_log('[pdo] ' . $e->getMessage());
    if (($e->errorInfo[0] ?? '') === '23000' || str_contains($e->getMessage(), 'Duplicate entry')) {
        Response::duplicate('A record with these values already exists.');
    }
    Response::error('SERVER_ERROR', 'A database error occurred.', 500);
} catch (Throwable $e) {
    error_log('[api] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    Response::error('SERVER_ERROR', 'An unexpected server error occurred.', 500);
}

function dispatch(string $method, string $path): void
{
    // ---- Auth ------------------------------------------------------------
    if ($method === 'POST' && $path === '/auth/login') {
        $data = Validator::input();
        $v = new Validator($data);
        $v->required('username')->required('password');
        $v->validate();
        $user = Auth::login((string) $data['username'], (string) $data['password']);
        Response::ok(publicUser($user));
    }

    if ($method === 'POST' && $path === '/auth/logout') {
        Auth::requireAuth();
        Csrf::verify();
        Auth::logout();
        Response::ok(['logged_out' => true]);
    }

    // Everything below requires authentication.
    $user = Auth::requireAuth();

    $mustChange = (bool) $user['must_change_password'];
    $allowedWhileMustChange = ['/auth/me', '/auth/change-password', '/auth/logout'];
    if ($mustChange && !in_array($path, $allowedWhileMustChange, true)) {
        Response::error(
            'FORBIDDEN',
            'You must change your password before continuing.',
            403,
            ['reason' => 'PASSWORD_CHANGE_REQUIRED']
        );
    }

    Csrf::verify();

    // Reject explicit requests for puroks outside the caller's scope.
    if (isset($_GET['purok_id']) && (int) $_GET['purok_id'] > 0 && !Rbac::canAccessPurok($user, (int) $_GET['purok_id'])) {
        Response::forbidden('You do not have access to this purok.');
    }

    if ($method === 'GET' && $path === '/auth/me') {
        $repo = new AnalyticsRepository();
        $bootstrap = $repo->bootstrap($user);
        Response::ok([
            'user' => $bootstrap['user'],
            'csrf' => $bootstrap['csrf'],
        ]);
    }

    if ($method === 'POST' && $path === '/auth/change-password') {
        $data = Validator::input();
        $v = new Validator($data);
        $v->required('current_password')->required('new_password');
        $v->validate();
        if (mb_strlen((string) $data['new_password']) < 8) {
            Response::validation(['new_password' => 'New password must be at least 8 characters.']);
        }
        Auth::changePassword((int) $user['id'], (string) $data['current_password'], (string) $data['new_password']);
        Response::ok(['changed' => true]);
    }

    if ($method === 'GET' && $path === '/bootstrap') {
        $repo = new AnalyticsRepository();
        $data = $repo->bootstrap($user);
        if ($user['role'] !== 'admin') {
            // BHWs do not manage users; keep only their own profile + peers' display data.
            $data['admin'] = null;
        }
        Response::ok($data);
    }

    // ---- Users (admin) ---------------------------------------------------
    if ($path === '/users' && $method === 'GET') {
        Rbac::requireAdmin($user);
        $repo = new UserRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/users' && $method === 'POST') {
        Rbac::requireAdmin($user);
        $repo = new UserRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/users/(\d+)$#', $path, $m)) {
        Rbac::requireAdmin($user);
        $repo = new UserRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }
    if (preg_match('#^/users/(\d+)/reset-password$#', $path, $m) && $method === 'POST') {
        Rbac::requireAdmin($user);
        $repo = new UserRepository();
        $data = Validator::input();
        Response::ok($repo->resetPassword($user, (int) $m[1], $data['password'] ?? null));
    }
    if (preg_match('#^/users/(\d+)/status$#', $path, $m) && $method === 'PUT') {
        Rbac::requireAdmin($user);
        $repo = new UserRepository();
        $data = Validator::input();
        Response::ok($repo->setStatus($user, (int) $m[1], (string) ($data['status'] ?? '')));
    }

    // ---- Puroks ----------------------------------------------------------
    if ($path === '/puroks' && $method === 'GET') {
        $repo = new PurokRepository();
        [$rows] = $repo->list($user, $_GET);
        Response::ok($rows, ['total' => count($rows)]);
    }
    if ($path === '/puroks' && $method === 'POST') {
        Rbac::requireAdmin($user);
        $repo = new PurokRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/puroks/(\d+)$#', $path, $m)) {
        $repo = new PurokRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }

    // ---- Patients --------------------------------------------------------
    if ($path === '/patients' && $method === 'GET') {
        $repo = new PatientRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/patients' && $method === 'POST') {
        $repo = new PatientRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/patients/(\d+)$#', $path, $m)) {
        $repo = new PatientRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }

    // ---- Children + immunizations ---------------------------------------
    if ($path === '/children' && $method === 'GET') {
        $repo = new ChildRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/children' && $method === 'POST') {
        $repo = new ChildRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/children/(\d+)$#', $path, $m)) {
        $repo = new ChildRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }
    if (preg_match('#^/children/(\d+)/immunizations$#', $path, $m)) {
        $repo = new ChildRepository();
        if ($method === 'GET') {
            Response::ok($repo->get($user, (int) $m[1])['immunizations']);
        }
        if ($method === 'POST') {
            Response::created($repo->addImmunization($user, (int) $m[1], Validator::input()));
        }
    }
    if (preg_match('#^/immunizations/(\d+)$#', $path, $m) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $m[1];
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT i.*, c.purok_id FROM immunization_records i JOIN children c ON c.id = i.child_id WHERE i.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::notFound();
        }
        Rbac::assertPurok($user, (int) $row['purok_id']);
        if ($method === 'DELETE') {
            $pdo->prepare('DELETE FROM immunization_records WHERE id = ?')->execute([$id]);
            Audit::log((int) $user['id'], 'delete', 'immunization_records', $id, $row, null);
            Response::ok(['deleted' => true]);
        }
        $data = Validator::input();
        $stmt = $pdo->prepare(
            'UPDATE immunization_records SET vaccine = COALESCE(?, vaccine), dose = COALESCE(?, dose),
                    scheduled_date = COALESCE(?, scheduled_date), administered_date = COALESCE(?, administered_date),
                    status = COALESCE(?, status), notes = COALESCE(?, notes) WHERE id = ?'
        );
        $stmt->execute([
            $data['vaccine'] ?? null,
            isset($data['dose']) ? (int) $data['dose'] : null,
            $data['scheduled_date'] ?? null,
            $data['administered_date'] ?? null,
            $data['status'] ?? null,
            $data['notes'] ?? null,
            $id,
        ]);
        Audit::log((int) $user['id'], 'update', 'immunization_records', $id, $row, $data);
        Response::ok(['updated' => true]);
    }

    // ---- Maternal + prenatal visits -------------------------------------
    if ($path === '/maternal-records' && $method === 'GET') {
        $repo = new MaternalRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/maternal-records' && $method === 'POST') {
        $repo = new MaternalRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/maternal-records/(\d+)$#', $path, $m)) {
        $repo = new MaternalRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }
    if (preg_match('#^/maternal-records/(\d+)/visits$#', $path, $m)) {
        $repo = new MaternalRepository();
        if ($method === 'GET') {
            Response::ok($repo->listVisits($user, (int) $m[1]));
        }
        if ($method === 'POST') {
            Response::created($repo->addVisit($user, (int) $m[1], Validator::input()));
        }
    }
    if (preg_match('#^/prenatal-visits/(\d+)$#', $path, $m) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $m[1];
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT pv.*, m.purok_id FROM prenatal_visits pv JOIN maternal_records m ON m.id = pv.maternal_record_id WHERE pv.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::notFound();
        }
        Rbac::assertPurok($user, (int) $row['purok_id']);
        if ($method === 'DELETE') {
            $pdo->prepare('DELETE FROM prenatal_visits WHERE id = ?')->execute([$id]);
            Audit::log((int) $user['id'], 'delete', 'prenatal_visits', $id, $row, null);
            Response::ok(['deleted' => true]);
        }
        $data = Validator::input();
        $stmt = $pdo->prepare(
            'UPDATE prenatal_visits SET visit_date = COALESCE(?, visit_date), weight_kg = COALESCE(?, weight_kg),
                    bp_systolic = COALESCE(?, bp_systolic), bp_diastolic = COALESCE(?, bp_diastolic),
                    pulse_rate = COALESCE(?, pulse_rate), temperature_c = COALESCE(?, temperature_c),
                    tt_dose = COALESCE(?, tt_dose), iron = COALESCE(?, iron), notes = COALESCE(?, notes) WHERE id = ?'
        );
        $stmt->execute([
            $data['visit_date'] ?? null,
            $data['weight_kg'] ?? null,
            $data['bp_systolic'] ?? null,
            $data['bp_diastolic'] ?? null,
            $data['pulse_rate'] ?? null,
            $data['temperature_c'] ?? null,
            isset($data['tt_dose']) ? (int) preg_replace('/\D/', '', (string) $data['tt_dose']) : null,
            isset($data['iron']) ? (int) (bool) $data['iron'] : null,
            $data['notes'] ?? null,
            $id,
        ]);
        Audit::log((int) $user['id'], 'update', 'prenatal_visits', $id, $row, $data);
        Response::ok(['updated' => true]);
    }

    // ---- BP records ------------------------------------------------------
    if ($path === '/bp-records' && $method === 'GET') {
        $repo = new BpRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/bp-records' && $method === 'POST') {
        $repo = new BpRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/bp-records/(\d+)$#', $path, $m)) {
        $repo = new BpRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }

    // ---- Animal bites + PEP doses ---------------------------------------
    if ($path === '/animal-bite-cases' && $method === 'GET') {
        $repo = new BiteRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/animal-bite-cases' && $method === 'POST') {
        $repo = new BiteRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/animal-bite-cases/(\d+)$#', $path, $m)) {
        $repo = new BiteRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }
    if (preg_match('#^/animal-bite-cases/(\d+)/pep-doses$#', $path, $m)) {
        $repo = new BiteRepository();
        if ($method === 'GET') {
            Response::ok($repo->listDoses($user, (int) $m[1]));
        }
        if ($method === 'POST') {
            Response::created($repo->addDose($user, (int) $m[1], Validator::input()));
        }
    }
    if (preg_match('#^/pep-doses/(\d+)$#', $path, $m) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $m[1];
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT pd.*, b.purok_id FROM pep_doses pd JOIN animal_bite_cases b ON b.id = pd.animal_bite_id WHERE pd.id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::notFound();
        }
        Rbac::assertPurok($user, (int) $row['purok_id']);
        if ($method === 'DELETE') {
            $pdo->prepare('DELETE FROM pep_doses WHERE id = ?')->execute([$id]);
            Audit::log((int) $user['id'], 'delete', 'pep_doses', $id, $row, null);
            Response::ok(['deleted' => true]);
        }
        $data = Validator::input();
        $stmt = $pdo->prepare(
            'UPDATE pep_doses SET dose_code = COALESCE(?, dose_code), administered_date = COALESCE(?, administered_date) WHERE id = ?'
        );
        $stmt->execute([$data['dose_code'] ?? null, $data['administered_date'] ?? null, $id]);
        Audit::log((int) $user['id'], 'update', 'pep_doses', $id, $row, $data);
        Response::ok(['updated' => true]);
    }

    // ---- Referrals -------------------------------------------------------
    if ($path === '/referrals' && $method === 'GET') {
        $repo = new ReferralRepository();
        [$rows, $meta] = $repo->list($user, $_GET);
        Response::ok($rows, $meta);
    }
    if ($path === '/referrals' && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::created($repo->create($user, Validator::input()));
    }
    if (preg_match('#^/referrals/(\d+)$#', $path, $m)) {
        $repo = new ReferralRepository();
        $id = (int) $m[1];
        if ($method === 'GET') {
            Response::ok($repo->get($user, $id));
        }
        if ($method === 'PUT') {
            Response::ok($repo->update($user, $id, Validator::input()));
        }
        if ($method === 'DELETE') {
            $repo->delete($user, $id);
            Response::ok(['deleted' => true]);
        }
    }
    if (preg_match('#^/referrals/verify/([a-fA-F0-9]{64})$#', $path, $m) && $method === 'GET') {
        $repo = new ReferralRepository();
        Response::ok($repo->verify($user, strtolower($m[1])));
    }
    if (preg_match('#^/referrals/(\d+)/receive$#', $path, $m) && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::ok($repo->receive($user, (int) $m[1], Validator::input()));
    }
    if (preg_match('#^/referrals/(\d+)/follow-up$#', $path, $m) && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::ok($repo->followUp($user, (int) $m[1], Validator::input()));
    }
    if (preg_match('#^/referrals/(\d+)/complete$#', $path, $m) && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::ok($repo->complete($user, (int) $m[1], Validator::input()));
    }
    if (preg_match('#^/referrals/(\d+)/reject$#', $path, $m) && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::ok($repo->reject($user, (int) $m[1], Validator::input()));
    }
    if (preg_match('#^/referrals/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
        $repo = new ReferralRepository();
        Response::ok($repo->cancel($user, (int) $m[1], Validator::input()));
    }

    // ---- Audit (admin) ---------------------------------------------------
    if ($path === '/audit-logs' && $method === 'GET') {
        Rbac::requireAdmin($user);
        [$page, $perPage, $offset] = pagination($_GET);
        $where = ['1 = 1'];
        $params = [];
        if (!empty($_GET['action'])) {
            $where[] = 'a.action = ?';
            $params[] = (string) $_GET['action'];
        }
        if (!empty($_GET['entity'])) {
            $where[] = 'a.entity_type = ?';
            $params[] = (string) $_GET['entity'];
        }
        if (!empty($_GET['role'])) {
            $where[] = 'a.actor_role = ?';
            $params[] = (string) $_GET['role'];
        }
        $sqlWhere = implode(' AND ', $where);
        $stmt = Database::pdo()->prepare(
            "SELECT a.*, u.username FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             WHERE $sqlWhere ORDER BY a.id DESC LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);
        $count = Database::pdo()->prepare("SELECT COUNT(*) FROM audit_logs a WHERE $sqlWhere");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        Response::ok($stmt->fetchAll(), ['page' => $page, 'per_page' => $perPage, 'total' => $total]);
    }
    // ---- Field follow-up monitoring -------------------------------------
    if ($path === '/follow-ups/queue' && $method === 'GET') {
        $repo = new FollowUpRepository();
        Response::ok($repo->queue($user, $_GET));
    }
    if ($path === '/follow-ups/records' && $method === 'GET') {
        $repo = new FollowUpRepository();
        Response::ok($repo->listRecords($user, $_GET));
    }
    if ($path === '/follow-ups/records' && $method === 'POST') {
        $repo = new FollowUpRepository();
        Response::created($repo->create($user, Validator::input()));
    }

    // ---- Database reports -----------------------------------------------
    $reportTypes = [
        'patients' => 'patients',
        'maternal' => 'maternal',
        'immunization' => 'immunization',
        'blood-pressure' => 'bloodPressure',
        'animal-bites' => 'animalBites',
        'referrals' => 'referrals',
        'puroks' => 'puroks',
        'follow-ups' => 'followUps',
        'bhw-workload' => 'bhwWorkload',
    ];
    if ($method === 'GET' && preg_match('#^/reports/([a-z-]+)$#', $path, $m) && isset($reportTypes[$m[1]])) {
        $repo = new ReportRepository();
        $methodName = $reportTypes[$m[1]];
        Response::ok($repo->$methodName($user, $_GET));
    }

    if ($path === '/login-attempts' && $method === 'GET') {
        Rbac::requireAdmin($user);
        [$page, $perPage, $offset] = pagination($_GET);
        $stmt = Database::pdo()->prepare(
            "SELECT la.*, u.username FROM login_attempts la LEFT JOIN users u ON u.id = la.user_id
             ORDER BY la.id DESC LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute();
        $total = (int) Database::pdo()->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn();
        Response::ok($stmt->fetchAll(), ['page' => $page, 'per_page' => $perPage, 'total' => $total]);
    }

    // ---- Parity analytics/reports ---------------------------------------
    if ($path === '/analytics/puroks' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->puroksFiltered($user, $_GET));
    }
    if ($path === '/analytics/immunization' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->immunizationFiltered($user, $_GET));
    }
    if ($path === '/analytics/maternal' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->maternalFiltered($user, $_GET));
    }
    if ($path === '/analytics/blood-pressure' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->bloodPressureFiltered($user, $_GET));
    }
    if ($path === '/analytics/animal-bite' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->animalBiteFiltered($user, $_GET));
    }
    if ($path === '/analytics/bhw-workload' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->bhwWorkloadFiltered($user, $_GET));
    }
    if ($path === '/analytics/prescriptive' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->prescriptiveFiltered($user, $_GET));
    }
    if ($path === '/analytics/overview-filtered' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->overviewFiltered($user, $_GET));
    }
    if ($path === '/analytics/overview' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->overviewFiltered($user, $_GET));
    }
    if ($path === '/reports/summary' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->reportsSummary($user));
    }
    if ($path === '/reports/vaccines' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->reportsVaccines($user));
    }
    if ($path === '/reports/maternal' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->reportsMaternal($user));
    }
    if ($path === '/reports/bites-referrals' && $method === 'GET') {
        $repo = new AnalyticsRepository();
        Response::ok($repo->reportsBitesReferrals($user));
    }

    Response::notFound('Unknown API route: ' . $method . ' ' . $path);
}

function publicUser(array $user): array
{
    return [
        'id' => (int) $user['id'],
        'username' => $user['username'],
        'role' => $user['role'],
        'firstName' => $user['first_name'],
        'middleInitial' => $user['middle_initial'],
        'lastName' => $user['last_name'],
        'fullName' => trim($user['first_name'] . ' ' . ($user['middle_initial'] ? $user['middle_initial'] . '. ' : '') . $user['last_name']),
        'mustChangePassword' => (bool) $user['must_change_password'],
    ];
}

function pagination(array $q): array
{
    $page = max(1, (int) ($q['page'] ?? 1));
    $perPage = max(1, min(200, (int) ($q['per_page'] ?? 50)));
    return [$page, $perPage, ($page - 1) * $perPage];
}
