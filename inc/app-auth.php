<?php
/* ============================================================
   dry65 app: nalozi gostiju (registracija / prijava)
   Zasebne tabele, NE WordPress korisnici (gost nikad ne dobija pristup adminu).
   REST: /wp-json/dry65/v1/app/register | login | me | logout   (google: sledeći korak)
   Token: nasumičan 64 hex, u bazi samo SHA-256 heš; app ga čuva u SecureStore.
   ============================================================ */
if (!defined('DRY65_APP_DB')) define('DRY65_APP_DB', 1);

function dry65_app_users_table()  { global $wpdb; return $wpdb->prefix . 'dry65_app_users'; }
function dry65_app_tokens_table() { global $wpdb; return $wpdb->prefix . 'dry65_app_tokens'; }

function dry65_app_install() {
    if ((int) get_option('dry65_app_db', 0) === DRY65_APP_DB) return;
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $users   = dry65_app_users_table();
    $tokens  = dry65_app_tokens_table();
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE $users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(190) NOT NULL,
        name VARCHAR(80) NOT NULL DEFAULT '',
        pass_hash VARCHAR(255) NOT NULL DEFAULT '',
        google_sub VARCHAR(64) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY email (email),
        KEY google_sub (google_sub)
    ) $charset;");
    dbDelta("CREATE TABLE $tokens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        created_at DATETIME NOT NULL,
        last_used DATETIME NOT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY token_hash (token_hash),
        KEY user_id (user_id)
    ) $charset;");
    update_option('dry65_app_db', DRY65_APP_DB);
}
add_action('init', 'dry65_app_install');

/* ---- pomoćne ---- */
function dry65_app_now() {
    return (new DateTime('now', new DateTimeZone('Europe/Belgrade')))->format('Y-m-d H:i:s');
}

function dry65_app_err($code, $msg, $status = 400) {
    return new WP_REST_Response(['ok' => false, 'error' => $code, 'message' => $msg], $status);
}

/* Najviše $max pokušaja po IP u $win sekundi (brute force / spam registracija). */
function dry65_app_rate_ok($bucket, $max = 10, $win = 600) {
    $ip  = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $key = 'dry65_app_rl_' . $bucket . '_' . md5($ip);
    $n   = (int) get_transient($key);
    if ($n >= $max) return false;
    set_transient($key, $n + 1, $win);
    return true;
}

function dry65_app_issue_token($user_id) {
    global $wpdb;
    $token = bin2hex(random_bytes(32));
    $now   = dry65_app_now();
    $wpdb->insert(dry65_app_tokens_table(), [
        'user_id'    => (int) $user_id,
        'token_hash' => hash('sha256', $token),
        'created_at' => $now,
        'last_used'  => $now,
    ], ['%d', '%s', '%s', '%s']);
    return $token;
}

function dry65_app_user_public($u) {
    return ['id' => (int) $u->id, 'email' => $u->email, 'name' => $u->name];
}

/* Korisnik iz Authorization: Bearer <token> ili null. */
function dry65_app_user_from_request($req) {
    $h = (string) $req->get_header('authorization');
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $h, $m)) return null;
    global $wpdb;
    $hash = hash('sha256', strtolower($m[1]));
    $tt = dry65_app_tokens_table();
    $ut = dry65_app_users_table();
    $u = $wpdb->get_row($wpdb->prepare(
        "SELECT u.* FROM $tt t JOIN $ut u ON u.id = t.user_id WHERE t.token_hash = %s", $hash));
    if (!$u) return null;
    $wpdb->update($tt, ['last_used' => dry65_app_now()], ['token_hash' => $hash]);
    return $u;
}

/* ---- rute ---- */
add_action('rest_api_init', function () {
    $ns = 'dry65/v1';
    register_rest_route($ns, '/app/register', ['methods' => 'POST', 'callback' => 'dry65_app_register', 'permission_callback' => '__return_true']);
    register_rest_route($ns, '/app/login',    ['methods' => 'POST', 'callback' => 'dry65_app_login',    'permission_callback' => '__return_true']);
    register_rest_route($ns, '/app/me',       ['methods' => 'GET',  'callback' => 'dry65_app_me',       'permission_callback' => '__return_true']);
    register_rest_route($ns, '/app/logout',   ['methods' => 'POST', 'callback' => 'dry65_app_logout',   'permission_callback' => '__return_true']);
});

function dry65_app_register($req) {
    if (!dry65_app_rate_ok('reg', 5, 3600)) return dry65_app_err('rate_limited', 'Previše pokušaja. Probaj kasnije.', 429);
    $email = strtolower(trim((string) $req->get_param('email')));
    $pass  = (string) $req->get_param('password');
    $name  = mb_substr(sanitize_text_field((string) $req->get_param('name')), 0, 80);

    if (!is_email($email) || strlen($email) > 190) return dry65_app_err('bad_email', 'Unesi ispravan email.');
    if (mb_strlen($pass) < 8)                       return dry65_app_err('weak_password', 'Lozinka mora imati bar 8 karaktera.');
    if ($name === '')                               return dry65_app_err('no_name', 'Unesi ime.');

    global $wpdb;
    $ut = dry65_app_users_table();
    if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $ut WHERE email = %s", $email))) {
        return dry65_app_err('email_taken', 'Nalog sa ovim emailom već postoji. Prijavi se.', 409);
    }
    $wpdb->insert($ut, [
        'email'      => $email,
        'name'       => $name,
        'pass_hash'  => password_hash($pass, PASSWORD_DEFAULT),
        'created_at' => dry65_app_now(),
    ], ['%s', '%s', '%s', '%s']);
    $id = (int) $wpdb->insert_id;
    if (!$id) return dry65_app_err('db', 'Greška pri upisu. Probaj ponovo.', 500);

    $user = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ut WHERE id = %d", $id));
    return new WP_REST_Response(['ok' => true, 'token' => dry65_app_issue_token($id), 'user' => dry65_app_user_public($user)], 201);
}

function dry65_app_login($req) {
    if (!dry65_app_rate_ok('login', 10, 600)) return dry65_app_err('rate_limited', 'Previše pokušaja. Probaj kasnije.', 429);
    $email = strtolower(trim((string) $req->get_param('email')));
    $pass  = (string) $req->get_param('password');
    global $wpdb;
    $ut = dry65_app_users_table();
    $u  = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ut WHERE email = %s", $email));
    // Ista poruka za „nema naloga" i „loša lozinka" (ne odajemo ko ima nalog).
    if (!$u || $u->pass_hash === '' || !password_verify($pass, $u->pass_hash)) {
        return dry65_app_err('bad_login', 'Pogrešan email ili lozinka.', 401);
    }
    return new WP_REST_Response(['ok' => true, 'token' => dry65_app_issue_token($u->id), 'user' => dry65_app_user_public($u)], 200);
}

function dry65_app_me($req) {
    $u = dry65_app_user_from_request($req);
    if (!$u) return dry65_app_err('unauthorized', 'Nisi prijavljen.', 401);
    return new WP_REST_Response(['ok' => true, 'user' => dry65_app_user_public($u)], 200);
}

function dry65_app_logout($req) {
    $h = (string) $req->get_header('authorization');
    if (preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $h, $m)) {
        global $wpdb;
        $wpdb->delete(dry65_app_tokens_table(), ['token_hash' => hash('sha256', strtolower($m[1]))], ['%s']);
    }
    return new WP_REST_Response(['ok' => true], 200);
}
