<?php
/**
 * Dry65 app: push obavestenja (Expo). Auth je u inc/app-auth.php (zasebne tabele app korisnika).
 * REST: POST /wp-json/dry65/v1/app/push-token  (Bearer)  {token:"ExponentPushToken[..]"} ili {token:""} za iskljucivanje.
 * Push se salje kad salon postane "slobodan" (dry65_live_status_changed), najvise jednom na 3h.
 */
if (!defined('ABSPATH')) exit;

if (!defined('DRY65_APP_PUSH_DB')) define('DRY65_APP_PUSH_DB', 1);
function dry65_app_push_table() { global $wpdb; return $wpdb->prefix . 'dry65_app_push'; }

add_action('init', function () {
    if ((int) get_option('dry65_app_push_db', 0) === DRY65_APP_PUSH_DB) return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = dry65_app_push_table();
    dbDelta("CREATE TABLE $t (
        user_id BIGINT UNSIGNED NOT NULL,
        token VARCHAR(190) NOT NULL,
        updated_at DATETIME NOT NULL,
        PRIMARY KEY (user_id),
        KEY token (token)
    ) " . $wpdb->get_charset_collate() . ";");
    update_option('dry65_app_push_db', DRY65_APP_PUSH_DB);
});

add_action('rest_api_init', function () {
    register_rest_route('dry65/v1', '/app/push-token', [
        'methods' => 'POST', 'permission_callback' => '__return_true',
        'callback' => function ($req) {
            $u = dry65_app_user_from_request($req);
            if (!$u) return new WP_Error('dry65_unauth', 'Prijavi se ponovo.', ['status' => 401]);
            global $wpdb;
            $t   = dry65_app_push_table();
            $tok = trim((string) $req->get_param('token'));
            if ($tok === '') { $wpdb->delete($t, ['user_id' => (int) $u->id], ['%d']); return ['ok' => true, 'push' => false]; }
            if (!preg_match('/^Expo(nent)?PushToken\[[A-Za-z0-9_-]+\]$/', $tok)) return new WP_Error('dry65_bad', 'Neispravan token.', ['status' => 400]);
            $wpdb->replace($t, ['user_id' => (int) $u->id, 'token' => $tok, 'updated_at' => current_time('mysql')], ['%d', '%s', '%s']);
            return ['ok' => true, 'push' => true];
        },
    ]);
});

function dry65_app_push_send($title, $body) {
    global $wpdb;
    $tokens = $wpdb->get_col("SELECT DISTINCT token FROM " . dry65_app_push_table() . " LIMIT 5000");
    foreach (array_chunk($tokens, 100) as $chunk) {
        $msgs = array_map(function ($t) use ($title, $body) {
            return ['to' => $t, 'title' => $title, 'body' => $body, 'sound' => 'default'];
        }, $chunk);
        wp_remote_post('https://exp.host/--/api/v2/push/send', [
            'timeout' => 8, 'blocking' => false,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body' => wp_json_encode($msgs),
        ]);
    }
    return count($tokens);
}

add_action('dry65_live_status_changed', function () {
    $st = dry65_live_resolve();
    $tier = (string) ($st['tier'] ?? '');
    $was_free = get_option('dry65_app_push_last_tier', '') === 'free';
    update_option('dry65_app_push_last_tier', $tier, false);
    if ($tier !== 'free' || $was_free) return;
    if (get_transient('dry65_app_push_cooldown')) return;
    set_transient('dry65_app_push_cooldown', 1, 3 * HOUR_IN_SECONDS);
    dry65_app_push_send('Dry65: slobodni smo', 'Možeš odmah da svratiš na feniranje.');
});
