<?php
declare(strict_types=1);

/**
 * Shared bootstrap: configuration, secure session, PDO connection, CSRF helpers.
 * Loaded by every public script.
 */

const APP_ROOT = __DIR__ . '/..';
const SESSION_NAME = 'hisaab_sid';

function app_db_path(): string
{
    return getenv('HISAAB_DB') ?: APP_ROOT . '/database/hisaabkitab.sqlite';
}

/** One PDO connection per request. Exceptions on error, assoc fetch, real prepared statements. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        @mkdir(dirname(app_db_path()), 0775, true);
        $pdo = new PDO('sqlite:' . app_db_path(), null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 3000');
        // First run: create the tables automatically if the database file is new.
        if (!$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn()) {
            $pdo->exec(file_get_contents(APP_ROOT . '/database/schema.sql'));
        }
    }
    return $pdo;
}

function security_headers(): void
{
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com data:; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'httponly' => true,           // JavaScript cannot read the session id
        'samesite' => 'Lax',          // not sent on cross-site POSTs
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

/** Output encoding for HTML. Use on every user-controlled value placed in a page. */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------------------------- CSRF protection ---------------------------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_valid(?string $supplied): bool
{
    return is_string($supplied) && $supplied !== ''
        && isset($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $supplied);   // constant-time comparison
}

/* ------------------------------ Auth helpers ----------------------------- */

function current_user_id(): ?int
{
    return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
}

/** Returns the id of the trip owned by the logged-in user (the "session ownership" check). */
function current_trip_id(): ?int
{
    $uid = current_user_id();
    if ($uid === null) {
        return null;
    }
    $st = db()->prepare('SELECT id FROM trips WHERE user_id = :u');
    $st->execute([':u' => $uid]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}
