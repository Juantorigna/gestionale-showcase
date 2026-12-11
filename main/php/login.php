<?php
declare(strict_types=1);
ini_set('display_errors', '0');

// ════════════════════════════════════════════════════════════════
//  SECURITY HEADERS — sent before ANY output
// ════════════════════════════════════════════════════════════════
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: no-referrer");
header("Permissions-Policy: geolocation=(), camera=(), microphone=()");
header(
    "Content-Security-Policy: " .
    "default-src 'self'; " .
    "style-src 'self'; " .
    "script-src 'self'; " .
    "img-src 'self' data:; " .
    "form-action 'self'; " .
    "frame-ancestors 'none';"
);

// ════════════════════════════════════════════════════════════════
//  SESSION HARDENING — must happen before session_start()
// ════════════════════════════════════════════════════════════════
ini_set('session.cookie_httponly', '1');   // JS cannot read cookie
ini_set('session.cookie_secure',   '1');   // HTTPS only
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', '1');   // Reject unrecognised IDs
ini_set('session.use_only_cookies','1');   // No session ID in URL

// ── Already authenticated? Skip login ─────────────────────────
// A first-time visitor has no session cookie, so there is nothing to look up.
// Calling session_start() for them would create a file on the server for every
// anonymous GET (a flood of GETs would fill the disk). So the session is only
// opened when the browser presents a session cookie, and it is destroyed again
// at once if that cookie does not belong to a logged-in user: session_destroy()
// deletes the file session_start() may have just created. The session proper
// is created at the moment of a successful login (see SUCCESS below).
if (!empty($_COOKIE[session_name()])) {
    session_start();
    if (isset($_SESSION['user_id'])) {
        header('Location: interfaccia.php');
        exit();
    }
    session_destroy();   // stale, forged or logged-out cookie: nothing worth keeping
}

// ════════════════════════════════════════════════════════════════
//  ENV LOADER — reads gestionale.env outside the web root
// ════════════════════════════════════════════════════════════════

/**
 * Parses a .env file into an associative array.
 * Skips blank lines and lines starting with '#'.
 *
 * @throws RuntimeException if the file cannot be read.
 */
function load_env(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Cannot read: {$path}");
    }
    $vars = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        [$key, $val]     = explode('=', $line, 2);
        $vars[trim($key)] = trim($val);
    }
    return $vars;
}

// Adjust dirname() depth to match your actual directory layout.
// Current layout: /webs/example-site/gestionale/app-folder/main/php/login.php
// .env lives at:  /webs/example-site/gestionale.env  (outside web root)
// Dev override: GESTIONALE_ROOT (same variable bootstrap.php honours) points
// to the local dev folder. Unset in production, so the original path applies.
$env_path = (getenv('GESTIONALE_ROOT') ?: dirname(__DIR__, 4))
          . DIRECTORY_SEPARATOR . 'gestionale.env';

try {
    $env = load_env($env_path);
} catch (RuntimeException $e) {
    error_log('[Login] ENV load failure: ' . $e->getMessage());
    http_response_code(500);
    exit('Errore di configurazione. Contatta l\'amministratore.');
}

$pepper           = $env['APP_PEPPER']         ?? '';
$stored_user_hmac = $env['APP_USERNAME_HMAC']  ?? '';
$stored_pw_hash   = $env['APP_PASSWORD_HASH']  ?? '';

if ($pepper === '' || $stored_user_hmac === '' || $stored_pw_hash === '') {
    error_log('[Login] Incomplete credentials in gestionale.env');
    http_response_code(500);
    exit('Errore di configurazione. Contatta l\'amministratore.');
}

// ════════════════════════════════════════════════════════════════
//  RATE LIMITING — file-based, keyed by IP
//  5 failures → 15-minute lockout
// ════════════════════════════════════════════════════════════════
define('RATE_FILE',       sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gestionale_attempts.json');
define('MAX_ATTEMPTS',    5);
define('LOCKOUT_SECONDS', 900);   // 15 min

function rl_load(): array
{
    if (!file_exists(RATE_FILE)) {
        return [];
    }
    $data = json_decode(file_get_contents(RATE_FILE), true);
    if (!is_array($data)) {
        return [];
    }

    // GDPR storage limitation: an IP address is personal data. An entry is only
    // useful while its lockout window is open, so drop expired ones and save the
    // file right away. Without this a stale IP stayed on disk until that same
    // IP tried to log in again.
    $now  = time();
    $kept = array_filter(
        $data,
        static fn($e) => is_array($e) && isset($e['first']) && ($now - $e['first']) <= LOCKOUT_SECONDS
    );
    if (count($kept) !== count($data)) {
        rl_save($kept);
    }
    return $kept;
}

function rl_save(array $data): void
{
    file_put_contents(RATE_FILE, json_encode($data), LOCK_EX);
}

function rl_is_locked(string $ip): bool
{
    $data = rl_load();
    $now  = time();
    if (!isset($data[$ip])) {
        return false;
    }
    if (($now - $data[$ip]['first']) > LOCKOUT_SECONDS) {
        unset($data[$ip]);          // window expired — reset
        rl_save($data);
        return false;
    }
    return $data[$ip]['count'] >= MAX_ATTEMPTS;
}

function rl_record(string $ip): void
{
    $data = rl_load();
    $now  = time();
    if (!isset($data[$ip]) || ($now - $data[$ip]['first']) > LOCKOUT_SECONDS) {
        $data[$ip] = ['count' => 1, 'first' => $now];
    } else {
        $data[$ip]['count']++;
    }
    rl_save($data);
}

function rl_clear(string $ip): void
{
    $data = rl_load();
    unset($data[$ip]);
    rl_save($data);
}

// ════════════════════════════════════════════════════════════════
//  CSRF TOKEN — stateless ("signed double-submit cookie")
//
//  The token used to live in $_SESSION, which forced a session file for every
//  visitor. Now the server stores nothing:
//    • the browser holds a random value in the cookie "login_csrf";
//    • the form carries HMAC(cookie value, pepper), which only this server can compute;
//    • on POST the server recomputes the HMAC from the cookie it received and
//      compares it with the form field.
//  A forged cross-site POST fails: the attacker cannot read the victim's cookie
//  and cannot compute the HMAC without the pepper.
// ════════════════════════════════════════════════════════════════
define('CSRF_COOKIE', 'login_csrf');

/** Give the browser a fresh random cookie value and return it. */
function csrf_issue_cookie(): string
{
    $value = bin2hex(random_bytes(16));
    setcookie(CSRF_COOKIE, $value, [
        'expires'  => 0,          // dies with the browser session
        'path'     => '/',
        'secure'   => true,       // HTTPS only (same as the session cookie)
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    return $value;
}

/** The form token for a given cookie value. The "login-csrf|" prefix keeps this HMAC distinct from the username HMAC. */
function csrf_token_for(string $cookieValue, string $pepper): string
{
    return hash_hmac('sha256', 'login-csrf|' . $cookieValue, $pepper);
}

$csrf_cookie = (string)($_COOKIE[CSRF_COOKIE] ?? '');
if (!preg_match('/^[0-9a-f]{32}$/', $csrf_cookie)) {   // missing or malformed
    $csrf_cookie = csrf_issue_cookie();
}
$csrf_token = csrf_token_for($csrf_cookie, $pepper);

// ════════════════════════════════════════════════════════════════
//  POST HANDLER
// ════════════════════════════════════════════════════════════════
$error = '';
$ip    = filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF validation
    $submitted_csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($submitted_csrf) || !hash_equals($csrf_token, $submitted_csrf)) {
        $error = 'Richiesta non valida. Ricaricare la pagina.';
    }

    // 2. Rate limit check
    elseif (rl_is_locked($ip)) {
        $error = 'Troppi tentativi falliti. Riprova tra 15 minuti.';
        error_log("[Login] Rate-limited: {$ip}");
    }

    else {
        // 3. Basic input hygiene (length caps prevent DoS / hash-DoS)
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if (mb_strlen($username) > 64 || mb_strlen($password) > 256) {
            $error = 'Credenziali non valide.';
        }
        elseif ($username === '' || $password === '') {
            $error = 'Inserire username e password.';
        }
        else {
            // 4. Username: constant-time HMAC comparison (avoids timing leak)
            $submitted_hmac = hash_hmac('sha256', $username, $pepper);
            $user_ok        = hash_equals($stored_user_hmac, $submitted_hmac);

            // 5. Password: argon2id verify (pepper prepended before hashing)
            //    password_verify() is inherently constant-time
            $pw_ok = password_verify($password . $pepper, $stored_pw_hash);

            if ($user_ok && $pw_ok) {
                // ── SUCCESS ──────────────────────────────────────────────
                rl_clear($ip);

                // First moment a session is needed: create it now. (Nothing is
                // open at this point, see the top of the file.) The regenerate
                // call keeps the fixation defence even if that ever changes.
                session_start();
                session_regenerate_id(true);

                // Flag a rehash if argon2id cost parameters have been upgraded
                if (password_needs_rehash($stored_pw_hash, PASSWORD_ARGON2ID)) {
                    error_log('[Login] Stored hash needs rehash — rerun generate_credentials.php');
                }

                $_SESSION['user_id']       = bin2hex(random_bytes(16));  // opaque token
                $_SESSION['username']      = $username;
                $_SESSION['last_activity'] = time();
                
                // Rotate CSRF token post-login
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                header('Location: interfaccia.php');
                exit();

            } else {
                // ── FAILURE ──────────────────────────────────────────────
                // Generic message: never hint which field is wrong
                rl_record($ip);
                $error = 'Username o password non corretti.';
                error_log("[Login] Failed attempt — IP: {$ip}, user tried: " . substr($username, 0, 32));
            }
        }
    }

    // Rotate CSRF after any failed POST attempt (new cookie, new form token)
    $csrf_cookie = csrf_issue_cookie();
    $csrf_token  = csrf_token_for($csrf_cookie, $pepper);
}

// ════════════════════════════════════════════════════════════════
//  TEMPLATE HELPERS
// ════════════════════════════════════════════════════════════════
$csrf_safe = htmlspecialchars($csrf_token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error_safe = $error !== ''
    ? htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
    : '';
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login – Area Camper Demo</title>
    <!--
        CSP in the HTTP header already restricts stylesheets to 'self'.
        Adjust the path below to match your deployment structure.
    -->
    <link rel="stylesheet" href="../css/login.css">
</head>
<body>

    <div class="header">Area Camper Demo</div>

    <main class="login-container" role="main">
        <h1>Login</h1>

        <?php if ($error_safe !== ''): ?>
            <p class="error-msg" role="alert" aria-live="assertive">
                <?= $error_safe ?>
            </p>
        <?php endif; ?>

        <form method="POST" action="login.php" novalidate autocomplete="off">
            <!-- CSRF hidden field -->
            <input type="hidden" name="csrf_token" value="<?= $csrf_safe ?>">

            <label for="username">Username</label>
            <input
                type="text"
                id="username"
                name="username"
                autocomplete="username"
                maxlength="64"
                required
                spellcheck="false"
                autocorrect="off"
                autocapitalize="none"
            >

            <label for="password">Password</label>
            <div class="pw-wrapper">
                <input
                    type="password"
                    id="password"
                    name="password"
                    autocomplete="current-password"
                    maxlength="256"
                    required
                >
                <button
                    type="button"
                    id="pw-toggle"
                    class="pw-toggle-btn"
                    aria-label="Mostra password"
                    aria-controls="password"
                    aria-pressed="false"
                    title="Mostra / nascondi password"
                >
                    <span aria-hidden="true">👁</span>
                </button>
            </div>

            <button type="submit" class="btn-login">Accedi</button>
        </form>
    </main>

    <script src="../js/login.js"></script>
</body>
</html>