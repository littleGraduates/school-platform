<?php
// Session + PIN authentication helpers — unified across modules.

require_once __DIR__ . '/errors.php';   // friendly 500s — must load first
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/modules.php';

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require __DIR__ . '/config.php';
    }
    return $cfg;
}

// Use the school's timezone on every page, not only once a session starts.
// db() copies it to MySQL, so public forms, share links, the bot endpoints and
// MCP would otherwise save and compare times in the server's zone.
if (is_file(__DIR__ . '/config.php')) {
    date_default_timezone_set(app_config()['app']['timezone'] ?? 'Asia/Kolkata');
}

function start_session_once(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $cfg = app_config();
        session_name($cfg['app']['session_name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        date_default_timezone_set($cfg['app']['timezone'] ?? 'UTC');
    }
}

// ---------- PIN lock --------------------------------------------------------
// Wrong PINs are counted in the database for each person and network address,
// for the website and the app together. A count kept in the session is not
// enough: anyone can clear their cookies and go on guessing.

const PIN_MAX_FAILURES = 5;
const PIN_LOCK_MINUTES = 5;

function pin_client_ip(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

/** Seconds until this person may try again from this address (0 = allowed). */
function pin_locked_for(int $userId): int
{
    $st = db()->prepare('SELECT COUNT(*), MAX(failed_at) FROM api_login_failures
                          WHERE user_id = :u AND ip = :ip AND failed_at > NOW() - INTERVAL ' . PIN_LOCK_MINUTES . ' MINUTE');
    $st->execute([':u' => $userId, ':ip' => pin_client_ip()]);
    [$n, $last] = $st->fetch(PDO::FETCH_NUM);
    if ((int)$n < PIN_MAX_FAILURES || !$last) return 0;
    return max(1, strtotime((string)$last) + PIN_LOCK_MINUTES * 60 - time());
}

function pin_failure_record(int $userId): void
{
    db()->prepare('INSERT INTO api_login_failures (user_id, ip) VALUES (:u, :ip)')
        ->execute([':u' => $userId, ':ip' => pin_client_ip()]);
}

function pin_failures_clear(int $userId): void
{
    db()->prepare('DELETE FROM api_login_failures WHERE user_id = :u')->execute([':u' => $userId]);
}

// ---------- "Remember this device" ------------------------------------------
// Shared-hosting PHP sessions die after ~24 idle minutes and phone browsers
// drop session cookies when the app closes — which read as "always asks for
// login". A 30-day selector/validator cookie re-establishes the session
// transparently. Validator is stored hashed and rotated on every use.

const REMEMBER_COOKIE = 'LG_REMEMBER';
const REMEMBER_DAYS   = 30;

function remember_issue(int $userId): void
{
    try {
        $selector  = bin2hex(random_bytes(12));
        $validator = bin2hex(random_bytes(32));
        db()->prepare("
            INSERT INTO auth_tokens (user_id, selector, validator_hash, expires_at, user_agent)
            VALUES (:u, :s, :h, DATE_ADD(NOW(), INTERVAL :d DAY), :ua)
        ")->execute([
            ':u' => $userId, ':s' => $selector,
            ':h' => hash('sha256', $validator),
            ':d' => REMEMBER_DAYS,
            ':ua' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190),
        ]);
        // Keep at most 8 devices per user (old phones age out).
        db()->prepare("
            DELETE FROM auth_tokens WHERE user_id = :u AND id NOT IN (
                SELECT id FROM (SELECT id FROM auth_tokens WHERE user_id = :u2 ORDER BY id DESC LIMIT 8) keep
            )
        ")->execute([':u' => $userId, ':u2' => $userId]);
        setcookie(REMEMBER_COOKIE, $selector . ':' . $validator, [
            'expires'  => time() + 86400 * REMEMBER_DAYS,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } catch (Throwable $e) {
        // Table not migrated yet / cookie failure — login still works, it
        // just won't persist. Never block the login on this.
    }
}

function remember_clear(): void
{
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw !== '' && str_contains($raw, ':')) {
        [$selector] = explode(':', $raw, 2);
        try {
            db()->prepare("DELETE FROM auth_tokens WHERE selector = :s")->execute([':s' => $selector]);
        } catch (Throwable $e) { log_caught($e); /* best effort */ }
    }
    setcookie(REMEMBER_COOKIE, '', [
        'expires' => time() - 42000, 'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/** Try to log in from the remember cookie. Returns the user id or null. */
function remember_login(): ?int
{
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw === '' || !str_contains($raw, ':')) return null;
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) return null;
    try {
        $st = db()->prepare("
            SELECT t.id, t.user_id, t.validator_hash, u.active
            FROM auth_tokens t JOIN users u ON u.id = t.user_id
            WHERE t.selector = :s AND t.expires_at > NOW()
        ");
        $st->execute([':s' => $selector]);
        $row = $st->fetch();
        if (!$row || !(int)$row['active']) return null;
        if (!hash_equals((string)$row['validator_hash'], hash('sha256', $validator))) {
            // Cookie theft signature (right selector, wrong validator) —
            // burn every token for this user.
            db()->prepare("DELETE FROM auth_tokens WHERE user_id = :u")->execute([':u' => (int)$row['user_id']]);
            return null;
        }
        // Rotate the validator on every use; expiry slides 30 days.
        $newValidator = bin2hex(random_bytes(32));
        db()->prepare("
            UPDATE auth_tokens
            SET validator_hash = :h, last_used_at = NOW(),
                expires_at = DATE_ADD(NOW(), INTERVAL :d DAY)
            WHERE id = :id
        ")->execute([':h' => hash('sha256', $newValidator), ':d' => REMEMBER_DAYS, ':id' => (int)$row['id']]);
        setcookie(REMEMBER_COOKIE, $selector . ':' . $newValidator, [
            'expires'  => time() + 86400 * REMEMBER_DAYS,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return (int)$row['user_id'];
    } catch (Throwable $e) {
        return null;   // pre-migration DB etc. — behave as before
    }
}

function user_modules_from_row(array $row): array
{
    $raw = $row['modules'] ?? '';
    if ($raw === '' || $raw === null) return [];
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}

/**
 * Three possible states of the `users` table on the live DB:
 *   - 'missing'  → table doesn't exist at all.
 *   - 'legacy'   → table exists but lacks the `modules` column (usually a
 *                  leftover LG-style users table on the MTT database).
 *   - 'unified'  → the table we want (has `modules`).
 *
 * Login and migrate.php gate on this so the user doesn't see a generic 500
 * during any pre-unified state.
 */
function users_table_state(): string
{
    try {
        $pdo  = db();
        $stmt = $pdo->prepare("
            SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'users'
        ");
        $stmt->execute();
        if (!$stmt->fetchColumn()) return 'missing';

        $stmt = $pdo->prepare("
            SELECT 1 FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'modules'
        ");
        $stmt->execute();
        return $stmt->fetchColumn() ? 'unified' : 'legacy';
    } catch (Throwable $e) {
        return 'missing';
    }
}

/** True only when the table is in its final unified shape. */
function users_table_is_unified(): bool
{
    return users_table_state() === 'unified';
}

/** Back-compat with the first hotfix. */
function users_table_exists(): bool
{
    try {
        $stmt = db()->prepare("
            SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = 'users'
        ");
        $stmt->execute();
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function logout(): void
{
    start_session_once();
    remember_clear();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function current_user(): ?array
{
    start_session_once();
    if (!empty($_SESSION['_app_workspace'])) {
        require_once __DIR__ . '/app_workspace.php';
        if (!app_workspace_token_valid(db(), (int)($_SESSION['_app_token_id'] ?? 0), (int)($_SESSION['user_id'] ?? 0))) {
            // Keep the marker: remember-login must not revive a revoked app login.
            $_SESSION = ['_app_workspace' => true];
            return null;
        }
    }
    if (empty($_SESSION['user_id'])) {
        // Session expired or the phone browser dropped it — the remember
        // cookie re-establishes it without bothering the teacher.
        $uid = remember_login();
        if ($uid === null) {
            return null;
        }
        $_SESSION['user_id'] = $uid;
        session_regenerate_id(true);
    }
    $uid = (int)$_SESSION['user_id'];

    // Re-read modules + role + active from the DB on every request so that
    // when an admin grants a teacher new module access (or revokes one), the
    // change takes effect immediately — no need for the teacher to log out
    // and back in. Cached per request via a static so we hit the DB once
    // per page load, not once per current_user() call.
    static $cache = [];
    if (!isset($cache[$uid])) {
        try {
            $stmt = db()->prepare("SELECT name, role, modules, active FROM users WHERE id = :id");
            $stmt->execute([':id' => $uid]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            $row = null;
        }
        if (!$row || !(int)($row['active'] ?? 0)) {
            // User was deleted or deactivated — invalidate the session.
            session_unset();
            session_destroy();
            $cache[$uid] = null;
            return null;
        }
        $cache[$uid] = [
            'id'      => $uid,
            'name'    => $row['name'] ?? ($_SESSION['user_name'] ?? ''),
            'role'    => $row['role'] ?? 'teacher',
            'modules' => user_modules_from_row($row),
        ];
        // Keep session in sync so other code reading $_SESSION directly
        // (header nav, etc.) sees the fresh values too.
        $_SESSION['user_name']    = $cache[$uid]['name'];
        $_SESSION['user_role']    = $cache[$uid]['role'];
        $_SESSION['user_modules'] = $cache[$uid]['modules'];
    }
    return $cache[$uid];
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (!empty($_SESSION['_app_workspace'])) {
            require_once __DIR__ . '/app_workspace.php';
            app_workspace_error('Your session ended. Close this tool and sign in again.', 401);
        }
        header('Location: /login.php');
        exit;
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        echo 'Forbidden — admins only.';
        exit;
    }
    return $u;
}

/**
 * Gate a page on a module. Admins implicitly have access to all modules.
 * Non-admins must have the module in their `modules` SET on users.
 * A tool that is switched off for the school sends everyone back home.
 */
function require_module(string $module): array
{
    $u = require_login();
    if (!module_is_on($module)) {
        flash_set('error', module_names([$module]) . ' is switched off. Its records are kept, and an admin can switch it on again.');
        redirect('/index.php');
    }
    if ($u['role'] === 'admin') return $u;
    if (in_array($module, $u['modules'], true)) return $u;
    http_response_code(403);
    echo 'Forbidden — you do not have access to the ' . htmlspecialchars($module) . ' module.';
    exit;
}

function user_has_module(array $user, string $module): bool
{
    if (!module_is_on($module)) return false;
    if (($user['role'] ?? '') === 'admin') return true;
    return in_array($module, $user['modules'] ?? [], true);
}

function csrf_token(): string
{
    start_session_once();
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_check(): void
{
    start_session_once();
    $sent = $_POST['_csrf'] ?? '';
    $expected = $_SESSION['_csrf'] ?? '';
    if (!is_string($sent) || !is_string($expected) || $expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
        http_response_code(400);
        exit('Bad CSRF token.');
    }
}
