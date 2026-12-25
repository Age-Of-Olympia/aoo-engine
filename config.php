<?php
use Classes\Ui;
use Classes\Db;

require_once(__DIR__.'/config/deploy_targets.php');

// --- Per-environment session isolation & hardening --------------------------
// prod, test and experimental now share a single o2switch account. Without a
// distinct cookie name and storage per env they would share PHP session cookies
// and files on the same host, leaking logins between environments.
if (PHP_SAPI !== 'cli') {
    $aooEnv = aoo_deploy_env($_SERVER['HTTP_HOST'] ?? null);

    // Distinct cookie name per env so prod/test/exp sessions never collide.
    session_name($aooEnv['session_name']);

    // Store sessions inside the docroot (web access blocked by .htaccess) so
    // each env writes to its own directory. Only when present + writable, to
    // avoid breaking local/CI where it is not provisioned.
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $aooSessionDir = $_SERVER['DOCUMENT_ROOT'] . '/sessions';
        if (is_dir($aooSessionDir) && is_writable($aooSessionDir)) {
            session_save_path($aooSessionDir);
        }
    }

    // Harden the session cookie. Secure only under HTTPS so local http works;
    // behind the host's TLS-terminating front-end $_SERVER['HTTPS'] is empty,
    // so X-Forwarded-Proto counts as HTTPS too.
    // domain '' keeps the cookie host-only: do NOT scope it to
    // .age-of-olympia.net or it would bleed across the subdomains.
    $aooHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $aooHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // Refuse attacker-chosen session ids instead of adopting them.
    ini_set('session.use_strict_mode', '1');
}

/* A script that only reads the session declares SESSION_READ_ONLY: the
 * lock is released at once, so the player's parallel requests (observe,
 * feeds, mail) no longer wait for each other. */
session_start(defined('SESSION_READ_ONLY') ? ['read_and_close' => true] : []);

// Authenticated, per-user responses: say so to every cache on the path.
// The prod cross-account incident was a host-level full-page cache storing
// a logged-in page — PHP's implicit nocache limiter is exactly what such
// caches ignore, so the headers are asserted explicitly.
if (PHP_SAPI !== 'cli') {
    header('Cache-Control: private, no-store, max-age=0');
    header('Vary: Cookie');
}

require_once(__DIR__.'/config/constants.php');
require_once(__DIR__.'/config/db_constants.php');
// Identifiants OneSignal (optionnel) ; absent -> provider no-op.
if(file_exists(__DIR__.'/config/onesignal_constants.php')){
    require_once(__DIR__.'/config/onesignal_constants.php');
}
require_once(__DIR__.'/config/bootstrap.php');
require_once(__DIR__.'/config/functions.php');

\App\Database\QueryCounter::reportOnXhr();

// Expired PHP session but a remembered browser: log back in, as login.php does
if(PHP_SAPI !== 'cli' && !isset($_SESSION['playerId']) && !empty($_COOKIE[\App\Service\LoginService::COOKIE])){

    if(defined('SESSION_READ_ONLY')){
        session_start();
    }

    (new \App\Service\LoginService())->resume();

    if(defined('SESSION_READ_ONLY')){
        session_write_close();
    }
}

if(!defined('NO_LOGIN') && !isset($_SESSION['playerId'])){

    // A script asked, not a page: it reads JSON and shows the reason
    if(str_starts_with($_SERVER['SCRIPT_NAME'] ?? '', '/api/')){
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        ExitError('Vous êtes déconnecté : reconnectez-vous dans un autre onglet, puis réessayez.');
    }

    $ui = new Ui('Connexion requise');
    exit('<div><a href="/index.php">Connectez-vous</a> pour accéder à cette page.</div>');
}

// SECURITY NOTE: Tutorial session vars ($_SESSION['in_tutorial'], $_SESSION['tutorial_player_id'])
// are ONLY set by:
// 1. api/tutorial/start.php when starting a new tutorial
// 2. api/tutorial/resume.php when explicitly resuming via JavaScript
//
// We do NOT auto-activate tutorial mode on every page load, as this would:
// - Switch the player's character unexpectedly
// - Be a major security/UX issue
//
// If you want to check for active tutorials, use the resume.php API endpoint explicitly.
