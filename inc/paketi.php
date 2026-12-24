<?php
/* ============================================================
   Dry65 — PAKETI I VAUČERI
   ------------------------------------------------------------
   Jedan model: „nalog gosta sa stanjem koje se troši".
     - Paket:  stanje u broju (npr. 8 feniranja) -> svaki dolazak -1
     - Vaučer: stanje u dinarima (npr. 12.000)   -> potrošnja skida iznos
   Osoblje upravlja preko dashboarda; gost samo GLEDA preko
   tajnog linka /kartica/{kod} (read-only). Plaćanje je u salonu.

   Tabele:
     {p}dry65_accounts       nalozi
     {p}dry65_account_txns   istorija transakcija
   ============================================================ */

if (!defined('ABSPATH')) exit;

if (!defined('DRY65_PK_CAP')) define('DRY65_PK_CAP', 'edit_posts'); // ko sme da vodi (isto kao /live)
if (!defined('DRY65_PK_DB'))  define('DRY65_PK_DB', 9);             // verzija šeme
if (!defined('DRY65_PK_ADMIN_CAP')) define('DRY65_PK_ADMIN_CAP', 'manage_options'); // poništavanje = samo admin

// Salonski telefon: login sa „Remember Me" traje godinu dana (da osoblje ostaje ulogovano).
add_filter('auth_cookie_expiration', function ($length, $user_id, $remember) {
    return $remember ? YEAR_IN_SECONDS : $length;
}, 10, 3);

/* ---- Tabele ---- */
function dry65_pk_table()     { global $wpdb; return $wpdb->prefix . 'dry65_accounts'; }
function dry65_pk_txn_table() { global $wpdb; return $wpdb->prefix . 'dry65_account_txns'; }
function dry65_pk_cust_table(){ global $wpdb; return $wpdb->prefix . 'dry65_customers'; }

function dry65_pk_install() {
    if ((int) get_option('dry65_pk_db', 0) === DRY65_PK_DB) return;
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $acc  = dry65_pk_table();
    $txn  = dry65_pk_txn_table();
    $cust = dry65_pk_cust_table();
    $sql = "CREATE TABLE $cust (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        phone_norm VARCHAR(24) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        source VARCHAR(20) NOT NULL DEFAULT 'salon',
        wp_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        dob DATE NULL,
        note TEXT NULL,
        created_at DATETIME NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY phone (phone),
        KEY name (name),
        KEY phone_norm (phone_norm),
        KEY wp_user_id (wp_user_id)
    ) $charset;
    CREATE TABLE $acc (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        code VARCHAR(20) NOT NULL,
        name VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        type VARCHAR(10) NOT NULL DEFAULT 'paket',
        plan VARCHAR(120) NOT NULL DEFAULT '',
        reward VARCHAR(190) NOT NULL DEFAULT '',
        balance INT NOT NULL DEFAULT 0,
        initial INT NOT NULL DEFAULT 0,
        reward_used_at DATETIME NULL,
        expires_at DATE NULL,
        note TEXT NULL,
        created_at DATETIME NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (id),
        UNIQUE KEY code (code),
        KEY name (name),
        KEY customer_id (customer_id)
    ) $charset;
    CREATE TABLE $txn (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        account_id BIGINT UNSIGNED NOT NULL,
        delta INT NOT NULL DEFAULT 0,
        balance_after INT NOT NULL DEFAULT 0,
        note VARCHAR(190) NOT NULL DEFAULT '',
        staff_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        staff_name VARCHAR(120) NOT NULL DEFAULT '',
        reversed TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL,
        PRIMARY KEY (id),
        KEY account_id (account_id)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('dry65_pk_db', DRY65_PK_DB);
    dry65_pk_migrate_customers();
    dry65_pk_migrate_phone_norm();
}
add_action('init', 'dry65_pk_install');

/* Jednokratno: popuni phone_norm (E.164) za postojeće kupce. */
function dry65_pk_migrate_phone_norm() {
    if (get_option('dry65_pk_phonenorm_v') === '1') return;
    global $wpdb;
    $ct = dry65_pk_cust_table();
    $rows = $wpdb->get_results("SELECT id, phone FROM $ct WHERE phone_norm = '' AND phone <> ''");
    if ($rows) {
        foreach ($rows as $r) {
            $n = dry65_pk_normalize_phone($r->phone);
            if ($n !== '') $wpdb->update($ct, ['phone_norm' => $n], ['id' => (int) $r->id], ['%s'], ['%d']);
        }
    }
    update_option('dry65_pk_phonenorm_v', '1');
}

/* Jednokratno preimenovanje nagrade Signature plana (postojeći nalozi). */
function dry65_pk_rename_rewards() {
    if (get_option('dry65_pk_reward_rename_v1') === '1') return;
    global $wpdb;
    $wpdb->update(dry65_pk_table(),
        ['reward' => 'Signature Hair Mask'],
        ['reward' => 'Medium Hair Treatment Mask'],
        ['%s'], ['%s']);
    update_option('dry65_pk_reward_rename_v1', '1');
}
add_action('init', 'dry65_pk_rename_rewards');

/* Jednokratno: poveži postojeće pakete sa kupcima po telefonu. Bezbedno, ništa se ne briše. */
function dry65_pk_migrate_customers() {
    if (get_option('dry65_pk_cust_migrated') === '1') return;
    global $wpdb;
    $acc  = dry65_pk_table();
    $rows = $wpdb->get_results("SELECT id, name, phone, email FROM $acc WHERE customer_id = 0");
    if ($rows) {
        foreach ($rows as $r) {
            if (trim((string) $r->phone) === '') continue; // bez telefona ne vežemo (retko/nikad)
            $cid = dry65_pk_customer_get_or_create($r->name, $r->phone, $r->email, 'salon');
            if ($cid) $wpdb->update($acc, ['customer_id' => $cid], ['id' => (int) $r->id], ['%d'], ['%d']);
        }
    }
    update_option('dry65_pk_cust_migrated', '1');
}

/* ---- Pomoćne ---- */

/* Beogradsko vreme (server je UTC) — isto kao /live. */
function dry65_pk_now() {
    return (new DateTime('now', new DateTimeZone('Europe/Belgrade')))->format('Y-m-d H:i:s');
}

/* Gotovi paketi (naziv + broj sesija + nagrada). Vaučer je poseban (dinari). */
function dry65_pk_presets() {
    return [
        'essential' => ['name' => 'Essential Plan', 'sessions' => 4,  'reward' => 'Hair Infusion'],
        'signature' => ['name' => 'Signature Plan', 'sessions' => 8,  'reward' => 'Signature Hair Mask'],
        'premium'   => ['name' => 'Premium Plan',   'sessions' => 12, 'reward' => 'Hair Booster Premium Mask'],
    ];
}

/* Podrazumevani rok: 1 mesec od danas (Beograd). */
function dry65_pk_default_expiry() {
    return (new DateTime('now', new DateTimeZone('Europe/Belgrade')))->modify('+1 month')->format('Y-m-d');
}

/* Nepogodljiv kod za /kartica/{kod} (bez 0/o/1/l). */
function dry65_pk_gen_code() {
    global $wpdb;
    $t = dry65_pk_table();
    $chars = 'abcdefghijkmnpqrstuvwxyz23456789';
    do {
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= $chars[random_int(0, strlen($chars) - 1)];
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE code = %s", $code));
    } while ($exists);
    return $code;
}

function dry65_pk_get($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . dry65_pk_table() . " WHERE id = %d", (int) $id));
}
function dry65_pk_get_by_code($code) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . dry65_pk_table() . " WHERE code = %s", (string) $code));
}
function dry65_pk_txns($account_id) {
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM " . dry65_pk_txn_table() . " WHERE account_id = %d ORDER BY id DESC", (int) $account_id
    ));
}

/* ---- Kupci (osoba iznad paketa; ključ = telefon) ---- */

/* Normalizuj telefon u E.164 (+381…), Srbija podrazumevano. Vrati '' ako ne može. */
function dry65_pk_normalize_phone($raw) {
    $s = trim((string) $raw);
    if ($s === '') return '';
    $plus   = (strpos($s, '+') === 0);
    $digits = preg_replace('/\D/', '', $s);
    if ($digits === '') return '';
    if (strpos($digits, '00') === 0) { $digits = substr($digits, 2); $plus = true; } // 00381… -> 381…
    if (strpos($digits, '381') === 0) return '+' . $digits;                 // 381… / +381…
    if (strpos($digits, '0') === 0)   return '+381' . substr($digits, 1);   // 06X… lokalno
    if ($plus)                        return '+' . $digits;                 // strani broj sa +
    if (strlen($digits) >= 8 && strlen($digits) <= 9) return '+381' . $digits; // 6X… bez 0
    return '+' . $digits;
}

/* Prikaz telefona u lokalnom obliku (06X…) iz E.164. */
function dry65_pk_display_phone($e164) {
    $e = trim((string) $e164);
    if (strpos($e, '+381') === 0) return '0' . substr($e, 4);
    return $e;
}

/* ---- Datum rođenja: samo dan + mesec (bez godine). Čuva se kao 2000-MM-DD. ---- */
function dry65_pk_dob_months() {
    return ['Januar','Februar','Mart','April','Maj','Jun','Jul','Avgust','Septembar','Oktobar','Novembar','Decembar'];
}
/* Dan+mesec -> '2000-MM-DD' (ili '' ako nije ispravno/nije uneto). */
function dry65_pk_dob_from_parts($day, $month, $year) {
    $d = (int) $day; $m = (int) $month; $y = (int) $year; $ny = (int) date('Y');
    if ($d < 1 || $m < 1 || $m > 12 || $y < 1926 || $y > $ny || !checkdate($m, $d, $y)) return '';
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}
/* „MEMBERSHIP" kicker (isti na svim Club stranama). */
function dry65_pk_membership_kicker() {
    return '<p class="mono" style="text-align:center;letter-spacing:0.3em;text-transform:uppercase;color:var(--clay);font-size:12px;font-weight:400;margin:0 0 2px;">Membership</p>';
}

/* „Nastavi sa Google-om" dugme (Nextend OAuth) — bez oslanjanja na shortcode. */
function dry65_pk_google_btn($redirect = '') {
    $url = add_query_arg('loginSocial', 'google', wp_login_url());
    if ($redirect) $url = add_query_arg('redirect', rawurlencode($redirect), $url);
    $g = '<svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true"><path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3c-1.6 4.7-6.1 8-11.3 8-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.9 1.2 8 3.1l5.7-5.7C34.6 6.1 29.6 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.3-.4-3.5z"/><path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.9 1.2 8 3.1l5.7-5.7C34.6 6.1 29.6 4 24 4 16.3 4 9.7 8.3 6.3 14.7z"/><path fill="#4CAF50" d="M24 44c5.5 0 10.5-2.1 14.3-5.6l-6.6-5.6C29.7 34.6 27 36 24 36c-5.2 0-9.6-3.3-11.3-7.9l-6.5 5C9.6 39.6 16.2 44 24 44z"/><path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.3-2.3 4.3-4.3 5.7l6.6 5.6C41.4 36.9 44 31 44 24c0-1.3-.1-2.3-.4-3.5z"/></svg>';
    return '<a href="' . esc_url($url) . '" style="display:inline-flex;align-items:center;justify-content:center;gap:10px;width:100%;box-sizing:border-box;background:#fff;border:1px solid #dadce0;border-radius:12px;padding:13px 16px;font-size:15px;font-weight:600;color:#3c4043;text-decoration:none;">' . $g . 'Nastavi sa Google-om</a>';
}

/* Polje „Datum rođenja" (dan number . mesec select . godina number), za forme. */
function dry65_pk_dob_field_html($day = '', $month = '', $year = '') {
    ob_start(); ?>
    <style>
      .pk-dob input[type=number]{-moz-appearance:textfield;}
      .pk-dob input[type=number]::-webkit-outer-spin-button,.pk-dob input[type=number]::-webkit-inner-spin-button{-webkit-appearance:none;margin:0;}
      .pk-dob select{appearance:none;-webkit-appearance:none;-moz-appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' viewBox='0 0 12 8'%3E%3Cpath d='M1 1l5 5 5-5' stroke='%23888' stroke-width='1.6' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 16px center;background-size:12px;padding-right:42px;}
    </style>
    <label class="pk-dob" style="font-size:14px;display:block;">Datum rođenja <span class="muted" style="font-weight:400;">(opciono)</span>
      <div style="display:flex;align-items:center;gap:8px;margin-top:4px;">
        <input type="number" name="dob_day" min="1" max="31" inputmode="numeric" placeholder="Dan" value="<?php echo esc_attr($day); ?>" oninput="this.value=this.value.replace(/\D/g,'').slice(0,2); if(+this.value>31)this.value=31; if(this.value!=='' && +this.value<1)this.value='';" style="width:74px;box-sizing:border-box;padding:12px 8px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
        <select name="dob_month" style="flex:1;box-sizing:border-box;padding:12px 12px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;background-color:#fff;">
          <option value="">Mesec</option>
          <?php foreach (dry65_pk_dob_months() as $i => $m): ?>
          <option value="<?php echo $i + 1; ?>"<?php selected((int) $month, $i + 1); ?>><?php echo esc_html($m); ?></option>
          <?php endforeach; ?>
        </select>
        <input type="number" name="dob_year" min="1926" max="<?php echo (int) date('Y'); ?>" inputmode="numeric" placeholder="Godina" value="<?php echo esc_attr($year); ?>" oninput="this.value=this.value.replace(/\D/g,'').slice(0,4); if(this.value.length===4){ if(+this.value><?php echo (int) date('Y'); ?>)this.value=<?php echo (int) date('Y'); ?>; if(+this.value<1926)this.value=1926; }" style="width:94px;box-sizing:border-box;padding:12px 8px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
      </div>
    </label>
    <?php return ob_get_clean();
}

function dry65_pk_customer_get($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . dry65_pk_cust_table() . " WHERE id = %d", (int) $id));
}
/* Nađi kupca po telefonu (poklapa se bez obzira na format: 06X…/+3816…). */
function dry65_pk_customer_by_phone($phone) {
    global $wpdb;
    $ct   = dry65_pk_cust_table();
    $norm = dry65_pk_normalize_phone($phone);
    if ($norm !== '') {
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $ct WHERE phone_norm = %s", $norm));
        if ($row) return $row;
    }
    $raw = trim((string) $phone);
    if ($raw === '') return null;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM $ct WHERE phone = %s", $raw)); // fallback za nemigrirane
}
function dry65_pk_customer_by_wp_user($uid) {
    global $wpdb;
    $uid = (int) $uid;
    if (!$uid) return null;
    return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . dry65_pk_cust_table() . " WHERE wp_user_id = %d", $uid));
}
/* Nađi kupca po telefonu ili napravi novog. Dopuni prazna polja. Vrati id (0 ako ne može). */
function dry65_pk_customer_get_or_create($name, $phone, $email = '', $source = 'salon') {
    global $wpdb;
    $ct    = dry65_pk_cust_table();
    $phone = trim((string) $phone);
    $name  = sanitize_text_field($name);
    $email = $email ? sanitize_email($email) : '';
    if ($phone === '' && $name === '') return 0;
    if ($phone !== '') {
        $existing = dry65_pk_customer_by_phone($phone);
        if ($existing) {
            $upd = []; $fmt = [];
            if ($existing->name === '' && $name !== '')   { $upd['name']  = $name;  $fmt[] = '%s'; }
            if ($existing->email === '' && $email !== '') { $upd['email'] = $email; $fmt[] = '%s'; }
            if (empty($existing->phone_norm)) { $upd['phone_norm'] = dry65_pk_normalize_phone($existing->phone ?: $phone); $fmt[] = '%s'; }
            if ($upd) $wpdb->update($ct, $upd, ['id' => (int) $existing->id], $fmt, ['%d']);
            return (int) $existing->id;
        }
    }
    $wpdb->insert($ct, [
        'name' => $name, 'phone' => $phone, 'phone_norm' => dry65_pk_normalize_phone($phone), 'email' => $email,
        'source' => $source, 'created_at' => dry65_pk_now(), 'created_by' => get_current_user_id(),
    ], ['%s','%s','%s','%s','%s','%s','%d']);
    return (int) $wpdb->insert_id;
}
/* Svi paketi/vaučeri jednog kupca (najnoviji prvo). */
function dry65_pk_customer_accounts($customer_id) {
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM " . dry65_pk_table() . " WHERE customer_id = %d ORDER BY id DESC", (int) $customer_id
    ));
}
/* Zbirovi za profil kupca. */
function dry65_pk_customer_stats($customer_id) {
    $accs = dry65_pk_customer_accounts($customer_id);
    $s = ['paketa' => 0, 'vaucera' => 0, 'fen_ukupno' => 0, 'fen_iskorisceno' => 0,
          'tretmani' => 0, 'aktivnih' => 0];
    foreach ($accs as $a) {
        if ($a->type === 'vaucer') { $s['vaucera']++; }
        else {
            $s['paketa']++;
            $s['fen_ukupno']      += (int) $a->initial;
            $s['fen_iskorisceno'] += max(0, (int) $a->initial - (int) $a->balance);
            if (!empty($a->reward_used_at)) $s['tretmani']++;
        }
        if (!dry65_pk_is_expired($a) && (int) $a->balance > 0) $s['aktivnih']++;
    }
    return $s;
}

/* Objedinjena istorija korišćenja kupca: svi dolasci/tretmani/otvaranja kroz SVE njegove pakete. */
function dry65_pk_customer_activity($customer_id) {
    global $wpdb;
    $t = dry65_pk_txn_table();
    $a = dry65_pk_table();
    return $wpdb->get_results($wpdb->prepare(
        "SELECT tx.created_at, tx.delta, tx.note, tx.reversed, tx.staff_name,
                ac.plan, ac.type, ac.code
         FROM $t tx JOIN $a ac ON ac.id = tx.account_id
         WHERE ac.customer_id = %d
         ORDER BY tx.created_at DESC, tx.id DESC",
        (int) $customer_id
    ));
}

/* Kratka labela jedne aktivnosti u istoriji kupca. */
function dry65_pk_activity_label($r) {
    $note = (string) $r->note;
    if (strpos($note, 'Poništeno') === 0)           return 'Poništeno';
    if (strpos($note, 'Tretman iskorišćen') === 0)  return 'Tretman';
    if ((int) $r->delta > 0)                          return $r->type === 'vaucer' ? 'Vaučer otvoren' : (($r->plan ?: 'Paket') . ' otvoren');
    if ($r->type === 'vaucer')                        return 'Potrošnja ' . number_format(abs((int) $r->delta), 0, ',', '.') . ' din';
    return 'Feniranje';
}

/* Izmeni ime/telefon/email kupca. Telefon je UNIQUE — proveri da nije zauzet. Vrati true ili poruku o grešci. */
function dry65_pk_customer_update($id, $name, $phone, $email) {
    global $wpdb;
    $id = (int) $id;
    if ($id <= 0) return 'Nepoznat kupac.';
    $ct    = dry65_pk_cust_table();
    $name  = sanitize_text_field($name);
    $phone = sanitize_text_field($phone);
    $email = $email ? sanitize_email($email) : '';
    if ($phone !== '') {
        $other = $wpdb->get_var($wpdb->prepare("SELECT id FROM $ct WHERE phone = %s AND id <> %d", $phone, $id));
        if ($other) return 'Taj telefon već koristi drugi kupac.';
    }
    $wpdb->update($ct, [
        'name' => $name, 'phone' => $phone, 'phone_norm' => dry65_pk_normalize_phone($phone), 'email' => $email,
    ], ['id' => $id], ['%s','%s','%s','%s'], ['%d']);
    return true;
}

add_action('admin_post_dry65_pk_customer_update', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_customer_update');
    $id  = (int) ($_POST['id'] ?? 0);
    $res = dry65_pk_customer_update($id, $_POST['name'] ?? '', $_POST['phone'] ?? '', $_POST['email'] ?? '');
    $arg = ($res === true) ? 'saved=1' : 'uerr=' . rawurlencode($res);
    wp_redirect(admin_url('admin.php?page=dry65-paketi&customer=' . $id . '&' . $arg));
    exit;
});

/* Obriši kupca + SVE njegove pakete, transakcije i log. Samo admin.
   Oslobađa telefon (UNIQUE) i email — briše i vezan WP nalog AKO je običan kupac
   (nikad osoblje/admin), da bi email bio potpuno slobodan za ponovnu registraciju. */
function dry65_pk_customer_delete($id) {
    global $wpdb;
    $id = (int) $id;
    if ($id <= 0) return false;
    $cust = dry65_pk_customer_get($id);
    $at = dry65_pk_table();
    $tt = dry65_pk_txn_table();
    $lt = dry65_pk_stamp_log_table();
    $ct = dry65_pk_cust_table();
    $acc_ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM $at WHERE customer_id = %d", $id));
    if ($acc_ids) {
        $in = implode(',', array_map('intval', $acc_ids));
        $wpdb->query("DELETE FROM $tt WHERE account_id IN ($in)");
    }
    $wpdb->query($wpdb->prepare("DELETE FROM $lt WHERE customer_id = %d", $id));
    $wpdb->delete($at, ['customer_id' => $id], ['%d']);
    $wpdb->delete($ct, ['id' => $id], ['%d']);
    // Oslobodi email: obriši vezan WP nalog, ali NIKAD osoblje/admina.
    if ($cust && (int) $cust->wp_user_id > 0) {
        $uid = (int) $cust->wp_user_id;
        if (!user_can($uid, DRY65_PK_CAP) && !user_can($uid, DRY65_PK_ADMIN_CAP)) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user($uid);
        }
    }
    return true;
}

add_action('admin_post_dry65_pk_customer_delete', function () {
    if (!current_user_can(DRY65_PK_ADMIN_CAP)) wp_die('Samo administrator može da briše kupce.');
    check_admin_referer('dry65_pk_customer_delete');
    dry65_pk_customer_delete((int) ($_POST['id'] ?? 0));
    wp_redirect(admin_url('admin.php?page=dry65-kupci&deleted=1'));
    exit;
});

/* Kreiraj nalog + početnu transakciju. Vrati id ili 0. */
function dry65_pk_create($name, $phone, $type, $initial, $expires_at = '', $note = '', $plan = '', $reward = '', $email = '', $customer_id = 0) {
    global $wpdb;
    $type    = ($type === 'vaucer') ? 'vaucer' : 'paket';
    $initial = max(0, (int) $initial);
    $code    = dry65_pk_gen_code();
    $now     = dry65_pk_now();
    $ok = $wpdb->insert(dry65_pk_table(), [
        'customer_id'=> (int) $customer_id,
        'code'       => $code,
        'name'       => $name,
        'phone'      => $phone,
        'email'      => $email,
        'type'       => $type,
        'plan'       => $plan,
        'reward'     => $reward,
        'balance'    => $initial,
        'initial'    => $initial,
        'expires_at' => $expires_at !== '' ? $expires_at : null,
        'note'       => $note,
        'created_at' => $now,
        'created_by' => get_current_user_id(),
    ], ['%d','%s','%s','%s','%s','%s','%s','%s','%d','%d','%s','%s','%s','%d']);
    if (!$ok) return 0;
    $id = (int) $wpdb->insert_id;
    $wpdb->insert(dry65_pk_txn_table(), [
        'account_id'    => $id,
        'delta'         => $initial,
        'balance_after' => $initial,
        'note'          => $type === 'vaucer' ? 'Vaučer otvoren' : ($plan !== '' ? $plan . ' otvoren' : 'Paket otvoren'),
        'staff_id'      => get_current_user_id(),
        'created_at'    => $now,
    ], ['%d','%d','%d','%s','%d','%s']);
    // Trajna wallet kartica: ako kupac već ima instaliranu karticu, dopuni je novim paketom (PATCH). Ako nema, 404 se tiho preskoči.
    do_action('dry65_stamp_changed', $id);
    return $id;
}

/* Produži/zamrzni rok: postavi novi datum isteka + zabeleži u istoriju. */
function dry65_pk_extend($id, $new_date, $note = '') {
    global $wpdb;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $new_date)) return false;
    $wpdb->update(dry65_pk_table(), ['expires_at' => $new_date], ['id' => (int) $id], ['%s'], ['%d']);
    $wpdb->insert(dry65_pk_txn_table(), [
        'account_id'    => (int) $id,
        'delta'         => 0,
        'balance_after' => (int) (dry65_pk_get($id)->balance),
        'note'          => 'Rok produžen do ' . $new_date . ($note !== '' ? ' (' . $note . ')' : ''),
        'staff_id'      => get_current_user_id(),
        'created_at'    => dry65_pk_now(),
    ], ['%d','%d','%d','%s','%d','%s']);
    return true;
}

/* ============================================================
   TIHO LOGOVANJE OČITAVANJA PEČATA (za buduću statistiku)
   ------------------------------------------------------------
   Zasebna, denormalizovana tabela: jedan red po svakom očitavanju
   (feniranje / tretman / potrošnja vaučera / poništeno). Nosi i tir,
   plan, kupca, radnicu i IZVOR (skener/kartica/dashboard) da dashboard
   kasnije ne mora da džojnuje. Vreme = Beograd (isto kao /live logovi).
   Prikaza nema — samo se skuplja istorija.
   ============================================================ */
if (!defined('DRY65_PK_STAMPLOG_DB')) define('DRY65_PK_STAMPLOG_DB', 2);

function dry65_pk_stamp_log_table() { global $wpdb; return $wpdb->prefix . 'dry65_stamp_log'; }

function dry65_pk_stamp_log_install() {
    if ((int) get_option('dry65_pk_stamplog_db', 0) === DRY65_PK_STAMPLOG_DB) return;
    global $wpdb;
    $charset = $wpdb->get_charset_collate();
    $t = dry65_pk_stamp_log_table();
    $sql = "CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        logged_at DATETIME NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        code VARCHAR(20) NOT NULL DEFAULT '',
        type VARCHAR(10) NOT NULL DEFAULT 'paket',
        event VARCHAR(16) NOT NULL DEFAULT '',
        delta INT NOT NULL DEFAULT 0,
        balance_after INT NOT NULL DEFAULT 0,
        tier VARCHAR(20) NOT NULL DEFAULT '',
        plan VARCHAR(120) NOT NULL DEFAULT '',
        source VARCHAR(12) NOT NULL DEFAULT '',
        staff_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        staff_name VARCHAR(120) NOT NULL DEFAULT '',
        PRIMARY KEY (id),
        KEY logged_at (logged_at),
        KEY account_id (account_id),
        KEY event (event)
    ) $charset;";
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);
    update_option('dry65_pk_stamplog_db', DRY65_PK_STAMPLOG_DB);
}
add_action('init', 'dry65_pk_stamp_log_install');

/* Upiši jedno očitavanje u log. $acc = red naloga (pre ili posle promene, svejedno).
   $event: feniranje | tretman | potrosnja | ponisteno. */
function dry65_pk_stamp_log($acc, $event, $delta, $balance_after, $staff_name = '', $source = '') {
    if (!is_object($acc)) return;
    global $wpdb;
    $tier = ($acc->type === 'paket' && function_exists('dry65_pk_card_theme')) ? dry65_pk_card_theme($acc)['tier'] : '';
    $wpdb->insert(dry65_pk_stamp_log_table(), [
        'logged_at'     => dry65_pk_now(),
        'account_id'    => (int) $acc->id,
        'customer_id'   => (int) ($acc->customer_id ?? 0),
        'code'          => (string) $acc->code,
        'type'          => (string) $acc->type,
        'event'         => (string) $event,
        'delta'         => (int) $delta,
        'balance_after' => (int) $balance_after,
        'tier'          => (string) $tier,
        'plan'          => (string) $acc->plan,
        'source'        => (string) $source,
        'staff_id'      => get_current_user_id(),
        'staff_name'    => (string) $staff_name,
    ], ['%s','%d','%d','%s','%s','%s','%d','%d','%s','%s','%s','%d','%s']);
    // Signal da se stanje naloga promenilo — wallet sloj (Google/Apple) se kači ovde.
    do_action('dry65_stamp_changed', (int) $acc->id);
}

/* Primeni promenu (delta<0 = potrošnja). Klampuje na [0..]. Vrati novo stanje. */
function dry65_pk_apply($id, $delta, $note = '', $staff_name = '', $source = '') {
    global $wpdb;
    $acc = dry65_pk_get($id);
    if (!$acc) return null;
    $bal = (int) $acc->balance;
    if ($delta < 0) $delta = -min($bal, -$delta); // ne ispod 0
    $new = $bal + $delta;
    $now = dry65_pk_now();
    $wpdb->update(dry65_pk_table(), ['balance' => $new], ['id' => $id], ['%d'], ['%d']);
    $wpdb->insert(dry65_pk_txn_table(), [
        'account_id'    => $id,
        'delta'         => $delta,
        'balance_after' => $new,
        'note'          => $note,
        'staff_id'      => get_current_user_id(),
        'staff_name'    => $staff_name,
        'created_at'    => $now,
    ], ['%d','%d','%d','%s','%d','%s','%s']);
    dry65_pk_stamp_log($acc, $acc->type === 'paket' ? 'feniranje' : 'potrosnja', $delta, $new, $staff_name, $source);
    return $new;
}

/* Da li paket ima bonus (tretman) koji još stoji — 1 po paketu, iskoristiv bilo kad. */
function dry65_pk_reward_available($acc) {
    return $acc->type === 'paket' && dry65_pk_effective_reward($acc) !== '' && empty($acc->reward_used_at);
}

/* Potroši jedini bonus: upiši datum + zabeleži u istoriju (ne dira broj feniranja). */
function dry65_pk_use_reward($id, $staff_name = '', $source = '') {
    global $wpdb;
    $acc = dry65_pk_get($id);
    if (!$acc || $acc->type !== 'paket' || !empty($acc->reward_used_at)) return false;
    $now = dry65_pk_now();
    $wpdb->update(dry65_pk_table(), ['reward_used_at' => $now], ['id' => (int) $id], ['%s'], ['%d']);
    $wpdb->insert(dry65_pk_txn_table(), [
        'account_id'    => (int) $id,
        'delta'         => 0,
        'balance_after' => (int) $acc->balance,
        'note'          => 'Tretman iskorišćen: ' . (dry65_pk_effective_reward($acc) ?: 'bonus'),
        'staff_id'      => get_current_user_id(),
        'staff_name'    => $staff_name,
        'created_at'    => $now,
    ], ['%d','%d','%d','%s','%d','%s','%s']);
    dry65_pk_stamp_log($acc, 'tretman', 0, (int) $acc->balance, $staff_name, $source);
    return true;
}

/* Dugme-forma za osoblje (kartica + dashboard): jedna akcija = jedan submit uz potvrdu.
   $return prazno = ostaje u dashboardu; postavljeno = vraća na /kartica/{kod}. */
function dry65_pk_action_form($acc, $act, $label, $return = '', $bg = '') {
    $bg = $bg !== '' ? $bg : 'var(--clay,#b07a5a)';
    ob_start(); ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0;" onsubmit="return confirm('<?php echo esc_js($label . ' — ' . $acc->name); ?>?');">
      <input type="hidden" name="action" value="dry65_pk_spend">
      <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
      <input type="hidden" name="act" value="<?php echo esc_attr($act); ?>">
      <?php if ($return !== '') echo '<input type="hidden" name="return" value="' . esc_url($return) . '">'; ?>
      <?php wp_nonce_field('dry65_pk_spend'); ?>
      <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:12px 24px;font-size:15px;font-weight:600;color:#fff;min-width:230px;background:<?php echo esc_attr($bg); ?>;"><?php echo esc_html($label); ?></button>
    </form>
    <?php return ob_get_clean();
}

/* ---- Radnice: PIN identifikacija na skeneru (skener radi bez WP prijave; /kasa i kartice i dalje traže prijavu) ----
   Čuva se u opciji dry65_pk_staff: [ ['id'=>.., 'name'=>.., 'pin_hash'=>..], .. ]. */
function dry65_pk_staff_all() {
    $s = get_option('dry65_pk_staff', []);
    return is_array($s) ? $s : [];
}
/* Vrati ime radnice čiji PIN odgovara, ili '' ako nema. */
function dry65_pk_staff_verify($pin) {
    $pin = preg_replace('/\D/', '', (string) $pin);
    if ($pin === '') return '';
    foreach (dry65_pk_staff_all() as $w) {
        if (!empty($w['pin_hash']) && password_verify($pin, $w['pin_hash'])) return (string) $w['name'];
    }
    return '';
}

/* ---- Ograničenje pogrešnih PIN pokušaja (skener je javan, bez WP prijave) ----
   Po uređaju/IP: 5 pogrešnih za 15 min. Ukupno za nepoznate uređaje: 30 na sat i 100 na dan,
   da se 4 cifre ne mogu pogoditi menjanjem IP adresa. Uređaj na kom je PIN već jednom
   uspešno unet dobija potpisan kolačić i ne zavisi od ukupnog limita (da tuđi napad ne
   zaključa salon). */
if (!defined('DRY65_PK_DEVICE_COOKIE')) define('DRY65_PK_DEVICE_COOKIE', 'dry65_pk_device');

/* ID poznatog uređaja iz kolačića, ili '' ako ga nema / potpis ne valja. */
function dry65_pk_device_id() {
    $raw = isset($_COOKIE[DRY65_PK_DEVICE_COOKIE]) ? (string) $_COOKIE[DRY65_PK_DEVICE_COOKIE] : '';
    if (!preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/', $raw, $m)) return '';
    return hash_equals(hash_hmac('sha256', $m[1], wp_salt('auth')), $m[2]) ? $m[1] : '';
}
function dry65_pk_device_remember() {
    if (headers_sent()) return;
    $id = dry65_pk_device_id() ?: bin2hex(random_bytes(16));
    setcookie(DRY65_PK_DEVICE_COOKIE, $id . '.' . hash_hmac('sha256', $id, wp_salt('auth')), [
        'expires'  => time() + 180 * DAY_IN_SECONDS,
        'path'     => COOKIEPATH ?: '/',
        'secure'   => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/* Sken QR koda kamerom telefona otvara karticu, ne /skener. Radnica (neulogovana) otuda prelazi
   na /skener, gde PIN otključava istu karticu. */
function dry65_pk_staff_scan_url($code) {
    return add_query_arg('kod', rawurlencode((string) $code), home_url('/skener/'));
}
/* Poznat salonski uređaj (PIN je na njemu već unet) ide pravo na PIN. Gost nema taj kolačić. */
function dry65_pk_maybe_staff_redirect($code) {
    if (current_user_can(DRY65_PK_CAP) || dry65_pk_device_id() === '') return;
    wp_safe_redirect(dry65_pk_staff_scan_url($code));
    exit;
}
/* Diskretan ulaz za radnicu na uređaju koji još nije „poznat". Bez PIN-a ne otključava ništa. */
function dry65_pk_staff_link($code) {
    return '<p style="text-align:center;margin:18px 0 0;"><a href="' . esc_url(dry65_pk_staff_scan_url($code)) . '" rel="nofollow" style="font-size:13px;color:#8a7f76;text-decoration:none;">Osoblje</a></p>';
}

/* Proveri PIN uz limit. Vraća ['name'=>ime] ili ['name'=>'', 'msg'=>.., 'status'=>..].
   Poruke namerno sadrže „PIN" (tako ih prepoznaje JS na karticama). */
function dry65_pk_pin_check($pin) {
    global $wpdb;
    $pin = preg_replace('/\D/', '', (string) $pin);
    if (!dry65_pk_staff_all()) return ['name' => '', 'msg' => 'Nijedan PIN nije podešen. Dodaj radnice u wp-adminu.', 'status' => 403];
    if ($pin === '') return ['name' => '', 'msg' => 'Unesi PIN radnice.', 'status' => 401];

    $device  = dry65_pk_device_id();
    $trusted = $device !== '' || current_user_can(DRY65_PK_CAP);
    $ip      = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
    $key     = md5($device !== '' ? 'd:' . $device : 'ip:' . $ip);

    // Brava: paralelni zahtevi ne smeju da zaobiđu brojač.
    $lock = $wpdb->prefix . 'dry65_pin';
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
        return ['name' => '', 'msg' => 'Provera PIN-a je zauzeta, probaj ponovo.', 'status' => 429];
    }
    $now = time();
    wp_cache_delete('dry65_pk_pin_fails', 'options');
    $fails = get_option('dry65_pk_pin_fails', []);
    $fails = array_values(array_filter(is_array($fails) ? $fails : [], function ($f) use ($now) { return $f['t'] > $now - DAY_IN_SECONDS; }));

    $mine = 0; $hour = 0; $day = 0;
    foreach ($fails as $f) {
        if ($f['k'] === $key && $f['t'] > $now - 15 * MINUTE_IN_SECONDS) $mine++;
        if (empty($f['d'])) { $day++; if ($f['t'] > $now - HOUR_IN_SECONDS) $hour++; }
    }

    if ($mine >= 5 || (!$trusted && ($hour >= 30 || $day >= 100))) {
        $res = ['name' => '', 'msg' => 'Previše pogrešnih PIN pokušaja. Sačekaj 15 minuta.', 'status' => 429];
    } else {
        $name = dry65_pk_staff_verify($pin);
        if ($name !== '') {
            $res = ['name' => $name];
        } else {
            $fails[] = ['t' => $now, 'k' => $key, 'd' => $trusted ? 1 : 0];
            update_option('dry65_pk_pin_fails', array_slice($fails, -500), false);
            $res = ['name' => '', 'msg' => 'Pogrešan PIN.', 'status' => 401];
        }
    }
    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    return $res;
}

function dry65_pk_staff_add($name, $pin) {
    $name = sanitize_text_field($name);
    $pin  = preg_replace('/\D/', '', (string) $pin);
    if ($name === '' || !preg_match('/^\d{4}$/', $pin)) return false;
    if (dry65_pk_staff_verify($pin) !== '') return false; // PIN već zauzet
    $all = dry65_pk_staff_all();
    // PIN se čuva i čitljivo (za prikaz adminu) i heširano (za proveru). PIN je oznaka „ko radi", ne lozinka.
    $all[] = ['id' => uniqid('r'), 'name' => $name, 'pin' => $pin, 'pin_hash' => password_hash($pin, PASSWORD_DEFAULT)];
    update_option('dry65_pk_staff', $all);
    return true;
}
function dry65_pk_staff_delete($id) {
    $all = array_values(array_filter(dry65_pk_staff_all(), function ($w) use ($id) {
        return ($w['id'] ?? '') !== $id;
    }));
    update_option('dry65_pk_staff', $all);
}

/* Poništi jednu transakciju (greška osoblja). Vrati stanje, ostavi trag. Samo admin. */
function dry65_pk_undo($txn_id) {
    global $wpdb;
    $tt = dry65_pk_txn_table();
    $t  = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tt WHERE id = %d", (int) $txn_id));
    if (!$t || (int) $t->reversed === 1) return false;
    $acc = dry65_pk_get($t->account_id);
    if (!$acc) return false;
    $now   = dry65_pk_now();
    $delta = (int) $t->delta;
    $is_treatment = (strpos((string) $t->note, 'Tretman iskorišćen') === 0);

    // Vrati stanje: poništi efekat delte (klampuj na 0).
    $new = max(0, (int) $acc->balance - $delta);
    $wpdb->update(dry65_pk_table(), ['balance' => $new], ['id' => (int) $acc->id], ['%d'], ['%d']);
    // Ako je bio tretman, vrati ga kao dostupan.
    if ($is_treatment && !empty($acc->reward_used_at)) {
        $wpdb->update(dry65_pk_table(), ['reward_used_at' => null], ['id' => (int) $acc->id], ['%s'], ['%d']);
    }
    // Kompenzaciona stavka (sama se ne poništava dalje).
    $label = $is_treatment ? (string) $t->note : dry65_pk_txn_desc($acc->type, $t);
    $wpdb->insert($tt, [
        'account_id'    => (int) $acc->id,
        'delta'         => -$delta,
        'balance_after' => $new,
        'note'          => 'Poništeno: ' . $label,
        'staff_id'      => get_current_user_id(),
        'staff_name'    => '',
        'reversed'      => 1,
        'created_at'    => $now,
    ], ['%d','%d','%d','%s','%d','%s','%d','%s']);
    // Označi original kao poništen.
    $wpdb->update($tt, ['reversed' => 1], ['id' => (int) $t->id], ['%d'], ['%d']);
    dry65_pk_stamp_log($acc, 'ponisteno', -$delta, $new, '', 'dashboard');
    return true;
}

/* Naslov iznad broja: paket = „Iskorišćeno", vaučer = „Preostalo". */
function dry65_pk_status_label($acc) {
    return $acc->type === 'vaucer' ? 'Preostalo' : 'Iskorišćeno';
}

/* Formatiranje stanja za prikaz. Paket = „X od Y feniranja" (iskorišćeno). */
function dry65_pk_balance_text($acc) {
    if ($acc->type === 'vaucer') {
        return number_format((int) $acc->balance, 0, ',', '.') . ' din';
    }
    $used = max(0, (int) $acc->initial - (int) $acc->balance);
    return $used . ' od ' . (int) $acc->initial . ' feniranja';
}

/* Da li je istekao (ako ima datum). */
function dry65_pk_is_expired($acc) {
    if (empty($acc->expires_at)) return false;
    $today = (new DateTime('now', new DateTimeZone('Europe/Belgrade')))->format('Y-m-d');
    return $acc->expires_at < $today;
}

/* Ljudski opis transakcije. */
function dry65_pk_txn_desc($acc_type, $txn) {
    $d = (int) $txn->delta;
    if ($acc_type === 'vaucer') {
        if ($d < 0) return 'Potrošeno ' . number_format(-$d, 0, ',', '.') . ' din';
        return 'Uplata ' . number_format($d, 0, ',', '.') . ' din';
    }
    if ($d < 0) return 'Iskorišćeno ' . (-$d) . ' feniranje' . ((-$d) === 1 ? '' : 'a');
    return 'Paket ' . $d . ' feniranja';
}

/* URL kartice gosta. */
function dry65_pk_card_url($code) {
    return home_url('/kartica/' . $code . '/');
}

/* ---- QR (generisan lokalno u browseru, bez eksternog servisa — kod je tajni) ---- */
function dry65_pk_qr_lib_url() {
    return get_template_directory_uri() . '/assets/js/qrcode.min.js';
}

/* Odštampaj <script src> QR biblioteke jednom po stranici. */
function dry65_pk_qr_lib_tag() {
    static $printed = false;
    if ($printed) return '';
    $printed = true;
    return '<script src="' . esc_url(dry65_pk_qr_lib_url()) . '"></script>' . "\n";
}

/* HTML za QR koji kodira $target (URL kartice). SVG, crta se u browseru. */
function dry65_pk_qr_html($target, $cell = 5) {
    $dom_id = 'dry65-qr-' . wp_generate_password(6, false, false);
    ob_start();
    echo dry65_pk_qr_lib_tag();
    ?>
    <div id="<?php echo esc_attr($dom_id); ?>" data-qr="<?php echo esc_attr($target); ?>" data-cell="<?php echo (int) $cell; ?>" style="display:inline-block;line-height:0;"></div>
    <script>
    (function(){
      var el=document.getElementById(<?php echo wp_json_encode($dom_id); ?>);
      if(!el) return;
      if(typeof qrcode==='undefined'){ el.style.lineHeight=''; el.textContent=el.getAttribute('data-qr'); return; }
      var qr=qrcode(0,'M'); qr.addData(el.getAttribute('data-qr')); qr.make();
      el.innerHTML=qr.createSvgTag({cellSize:parseInt(el.getAttribute('data-cell'),10)||5,margin:0,scalable:true});
      var svg=el.querySelector('svg'); if(svg){ svg.style.width='100%'; svg.style.height='auto'; svg.removeAttribute('width'); svg.removeAttribute('height'); }
    })();
    </script>
    <?php
    return ob_get_clean();
}

/* Pošalji link kartice gostu na email (wp_mail). Vrati true/false. */
/* HTML telo mejla sa karticom: link ka web kartici + „Dodaj u Google Wallet" (+ Apple kad bude). */
function dry65_pk_card_email_html($acc, $url, $gw = '', $aw = '') {
    $logo    = get_template_directory_uri() . '/assets/logo-square.png';
    $name    = esc_html($acc->name);
    $plan    = esc_html($acc->type === 'vaucer' ? 'Vaučer' : ($acc->plan ?: 'Paket'));
    $stanje  = esc_html(dry65_pk_balance_text($acc));
    $reward  = ($acc->type === 'paket' && !empty($acc->reward)) ? esc_html($acc->reward) : '';
    $expires = !empty($acc->expires_at) ? esc_html(date_i18n('d.m.Y.', strtotime($acc->expires_at))) : '';
    $btn = 'display:inline-block;padding:13px 24px;border-radius:999px;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;text-decoration:none;';
    ob_start(); ?>
<div style="background:#f7f1e7;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;color:#2a201a;">
  <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:16px;padding:28px 26px;">
    <div style="text-align:center;margin-bottom:16px;"><img src="<?php echo esc_url($logo); ?>" width="56" height="56" alt="Dry65" style="border-radius:50%;display:inline-block;"></div>
    <p style="font-size:16px;margin:0 0 6px;">Poštovani/a <?php echo $name; ?>,</p>
    <p style="font-size:15px;color:#555555;margin:0 0 18px;">Hvala što ste izabrali Dry65. Vaša kartica je spremna.</p>
    <div style="background:#f7f1e7;border-radius:12px;padding:14px 16px;margin:0 0 22px;font-size:15px;line-height:1.5;">
      <strong><?php echo $plan; ?></strong> &middot; <?php echo $stanje; ?><?php if ($reward) echo '<br>Po završetku dobijate: ' . $reward; ?><?php if ($expires) echo '<br>Važi do: ' . $expires; ?>
    </div>
    <div style="text-align:center;">
      <a href="<?php echo esc_url($url); ?>" style="<?php echo $btn; ?>background:#b07a5a;color:#ffffff;margin:0 0 12px;">Otvori karticu</a><br>
      <?php if ($gw): ?><a href="<?php echo esc_url($gw); ?>" style="<?php echo $btn; ?>background:#111111;color:#ffffff;margin:0 0 12px;">Dodaj u Google Wallet</a><br><?php endif; ?>
      <?php if ($aw): ?><a href="<?php echo esc_url($aw); ?>" style="<?php echo $btn; ?>background:#000000;color:#ffffff;">Dodaj u Apple Wallet</a><br><?php endif; ?>
    </div>
    <p style="font-size:13px;color:#888888;text-align:center;margin:20px 0 0;line-height:1.5;">Na Androidu koristite Google Wallet<?php echo $aw ? ', na iPhone-u Apple Wallet' : ''; ?>. Karticu pokažite osoblju u salonu.</p>
    <p style="font-size:12px;color:#aaaaaa;text-align:center;margin:16px 0 0;">Dry65, West 65, Novi Beograd</p>
  </div>
</div>
<?php
    return ob_get_clean();
}

function dry65_pk_send_email($acc) {
    if (empty($acc->email) || !is_email($acc->email)) return false;
    $url  = dry65_pk_card_url($acc->code);
    $gw   = function_exists('dry65_wallet_google_save_url') ? dry65_wallet_google_save_url($acc) : '';
    $aw   = function_exists('dry65_wallet_apple_pkpass_url') ? dry65_wallet_apple_pkpass_url($acc) : ''; // Apple: postaje aktivno kad se doda funkcija
    $html = dry65_pk_card_email_html($acc, $url, $gw, $aw);

    // Pošalji kao office@dry65.com, HTML (samo za ovaj mejl, filtere odmah skidamo).
    $from = (function_exists('dry65_biz') && !empty(dry65_biz()['email'])) ? dry65_biz()['email'] : 'office@dry65.com';
    $set_from  = function () use ($from) { return $from; };
    $set_name  = function () { return 'Dry65'; };
    $set_ctype = function () { return 'text/html'; };
    add_filter('wp_mail_from', $set_from);
    add_filter('wp_mail_from_name', $set_name);
    add_filter('wp_mail_content_type', $set_ctype);
    $ok = wp_mail($acc->email, 'Vaša Dry65 kartica', $html, ['Reply-To: Dry65 <' . $from . '>']);
    remove_filter('wp_mail_from', $set_from);
    remove_filter('wp_mail_from_name', $set_name);
    remove_filter('wp_mail_content_type', $set_ctype);
    return $ok;
}

/* ============================================================
   ADMIN
   ============================================================ */
add_action('admin_menu', function () {
    add_menu_page(
        'Paketi i vaučeri',
        'Paketi i vaučeri',
        DRY65_PK_CAP,
        'dry65-paketi',
        'dry65_pk_admin_page',
        'dashicons-tickets-alt',
        4
    );
    add_submenu_page('dry65-paketi', 'Kupci', 'Kupci', DRY65_PK_CAP, 'dry65-kupci', 'dry65_pk_customers_page');
    add_submenu_page('dry65-paketi', 'Radnice (PIN za skener)', 'Radnice', DRY65_PK_CAP, 'dry65-radnice', 'dry65_pk_staff_page');
});

/* Stranica „Radnice": dodaj ime + 4-cifreni PIN, obriši. PIN se čuva heširan. */
function dry65_pk_staff_page() {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    $staff = dry65_pk_staff_all();
    ?>
    <div class="wrap">
      <h1>Radnice</h1>
      <p style="max-width:640px;color:#555;">Svaka radnica ima svoj 4-cifreni PIN. Na strani <code>/skener</code> unese PIN da se zna KO skida pečate; kad završi, klikne „Izloguj se" pa sledeća unese svoj. Na <code>/skener</code> nije potrebna prijava na sajt, PIN je jedina zaštita, zato ga radnice ne treba da dele.</p>
      <?php if (isset($_GET['added'])): ?><div class="notice notice-success is-dismissible"><p>Radnica dodata.</p></div><?php endif; ?>
      <?php if (isset($_GET['err'])): ?><div class="notice notice-error is-dismissible"><p>Nije dodato — ime je obavezno, PIN mora biti tačno 4 cifre i ne sme se poklapati sa postojećim.</p></div><?php endif; ?>
      <?php if (isset($_GET['deleted'])): ?><div class="notice notice-success is-dismissible"><p>Radnica obrisana.</p></div><?php endif; ?>

      <div style="display:flex;gap:26px;flex-wrap:wrap;align-items:flex-start;margin-top:12px;">
        <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:18px 20px;max-width:320px;">
          <h2 style="margin-top:0;">Dodaj radnicu</h2>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="dry65_pk_staff_add">
            <?php wp_nonce_field('dry65_pk_staff_add'); ?>
            <p><label>Ime<br><input type="text" name="name" class="regular-text" required style="width:100%;"></label></p>
            <p><label>PIN (4 cifre)<br><input type="text" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" required style="width:100%;letter-spacing:0.3em;font-size:18px;"></label></p>
            <p><button type="submit" class="button button-primary">Dodaj</button></p>
          </form>
        </div>

        <div style="flex:1;min-width:320px;">
          <table class="widefat striped" style="max-width:520px;">
            <thead><tr><th>Ime</th><th>PIN</th><th></th></tr></thead>
            <tbody>
              <?php if (!$staff): ?>
                <tr><td colspan="3" style="color:#777;">Još nema radnica. Dodaj prvu levo.</td></tr>
              <?php else: foreach ($staff as $w): ?>
                <tr>
                  <td><?php echo esc_html($w['name']); ?></td>
                  <td>
                    <?php if (current_user_can(DRY65_PK_ADMIN_CAP)): ?>
                      <?php if (!empty($w['pin'])): ?>
                        <strong style="letter-spacing:0.25em;font-size:16px;"><?php echo esc_html($w['pin']); ?></strong>
                      <?php else: ?>
                        <span style="color:#999;">•••• <span style="font-size:12px;">(dodaj ponovo da bi se video)</span></span>
                      <?php endif; ?>
                    <?php else: ?>
                      <span style="color:#999;">••••</span>
                    <?php endif; ?>
                  </td>
                  <td style="text-align:right;">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Obrisati <?php echo esc_js($w['name']); ?>?');" style="display:inline;">
                      <input type="hidden" name="action" value="dry65_pk_staff_delete">
                      <input type="hidden" name="id" value="<?php echo esc_attr($w['id']); ?>">
                      <?php wp_nonce_field('dry65_pk_staff_delete'); ?>
                      <button type="submit" class="button button-small">Obriši</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <p style="color:#999;font-size:12px;max-width:520px;"><?php echo current_user_can(DRY65_PK_ADMIN_CAP) ? 'PIN vidiš samo ti (administrator) — radnice ga ne vide u ovoj tabeli.' : 'PIN se ne prikazuje.'; ?> Radnice dodate ranije nemaju sačuvan čitljiv PIN; njih dodaj ponovo da bi se prikazao.</p>
        </div>
      </div>
    </div>
    <?php
}

add_action('admin_post_dry65_pk_staff_add', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_staff_add');
    $ok = dry65_pk_staff_add($_POST['name'] ?? '', $_POST['pin'] ?? '');
    wp_redirect(admin_url('admin.php?page=dry65-radnice&' . ($ok ? 'added=1' : 'err=1')));
    exit;
});
add_action('admin_post_dry65_pk_staff_delete', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_staff_delete');
    dry65_pk_staff_delete(sanitize_text_field(wp_unslash($_POST['id'] ?? '')));
    wp_redirect(admin_url('admin.php?page=dry65-radnice&deleted=1'));
    exit;
});

function dry65_pk_admin_page() {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    global $wpdb;
    $acc_id = isset($_GET['account']) ? (int) $_GET['account'] : 0;
    if ($acc_id) { dry65_pk_admin_detail($acc_id); return; }
    $cust_id = isset($_GET['customer']) ? (int) $_GET['customer'] : 0;
    if ($cust_id) { dry65_pk_customer_detail($cust_id); return; }

    $s = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $where = '';
    if ($s !== '') {
        $like = '%' . $wpdb->esc_like($s) . '%';
        $where = $wpdb->prepare(" WHERE name LIKE %s OR phone LIKE %s OR code LIKE %s", $like, $like, $like);
    }
    $rows = $wpdb->get_results("SELECT * FROM " . dry65_pk_table() . "$where ORDER BY id DESC LIMIT 200");
    ?>
    <div class="wrap">
      <h1>Paketi i vaučeri</h1>
      <?php if (isset($_GET['wrefresh'])): $wr = array_map('intval', explode('-', sanitize_text_field(wp_unslash($_GET['wrefresh'])))); ?>
        <div class="notice notice-success is-dismissible"><p>Wallet kartice osvežene. Google: <?php echo (int) ($wr[0] ?? 0); ?> sačuvanih kartica ažurirano (od <?php echo (int) ($wr[1] ?? 0); ?> kupaca). Apple: poslato na <?php echo (int) ($wr[2] ?? 0); ?> kartica, telefoni povlače novu verziju za par minuta.</p></div>
      <?php endif; ?>
      <?php if (current_user_can('manage_options')): ?>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:8px 0 14px;" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Osvežavam…';">
        <input type="hidden" name="action" value="dry65_wallet_refresh_all">
        <?php wp_nonce_field('dry65_wallet_refresh_all'); ?>
        <button type="submit" class="button">Osveži sve Wallet kartice</button>
        <span class="description">Pošalji novi izgled svim karticama u Google i Apple Wallet-u (posle izmene dizajna kartice).</span>
      </form>
      <?php endif; ?>
      <?php if (isset($_GET['created'])): ?><div class="notice notice-success is-dismissible"><p>Nalog napravljen.</p></div><?php endif; ?>
      <?php if (isset($_GET['err'])): ?><div class="notice notice-error is-dismissible"><p>Nalog nije napravljen — ime i telefon su obavezni.</p></div><?php endif; ?>

      <div style="display:flex;gap:26px;flex-wrap:wrap;align-items:flex-start;margin-top:12px;">
        <!-- Novi nalog -->
        <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:18px 20px;max-width:340px;">
          <h2 style="margin-top:0;">Novi nalog</h2>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="dry65_pk_create">
            <?php wp_nonce_field('dry65_pk_create'); ?>
            <p><label>Ime i prezime<br><input type="text" name="name" class="regular-text" required style="width:100%;"></label></p>
            <p><label>Telefon <span style="color:#d63638;">*</span><br><input type="tel" name="phone" class="regular-text" required style="width:100%;"></label></p>
            <p><label>Email (opciono, za slanje linka kartice)<br><input type="email" name="email" class="regular-text" style="width:100%;"></label></p>
            <p><label>Tip<br>
              <select name="type" id="dry65-pk-type" style="width:100%;">
                <option value="paket">Paket (feniranja)</option>
                <option value="vaucer">Vaučer (dinari)</option>
              </select>
            </label></p>
            <div id="dry65-pk-paket">
              <p><label>Plan<br>
                <select name="preset" style="width:100%;">
                  <?php foreach (dry65_pk_presets() as $k => $p): ?>
                  <option value="<?php echo esc_attr($k); ?>"><?php echo esc_html($p['name'] . ' — ' . $p['sessions'] . ' (' . $p['reward'] . ')'); ?></option>
                  <?php endforeach; ?>
                </select>
              </label></p>
            </div>
            <div id="dry65-pk-vaucer" style="display:none;">
              <p><label>Iznos (din)<br><input type="number" name="amount" min="0" step="1" value="12000" style="width:100%;"></label></p>
            </div>
            <p><label>Ističe (1 mesec po pravilu)<br><input type="date" name="expires_at" value="<?php echo esc_attr(dry65_pk_default_expiry()); ?>" style="width:100%;"></label></p>
            <p><label>Napomena (opciono)<br><input type="text" name="note" style="width:100%;"></label></p>
            <p><button type="submit" class="button button-primary">Napravi nalog</button></p>
          </form>
          <script>
            (function(){
              var t=document.getElementById('dry65-pk-type'),
                  pk=document.getElementById('dry65-pk-paket'),
                  vc=document.getElementById('dry65-pk-vaucer');
              function upd(){ var v=t.value==='vaucer'; pk.style.display=v?'none':''; vc.style.display=v?'':'none'; }
              if(t){ t.addEventListener('change',upd); upd(); }
            })();
          </script>
        </div>

        <!-- Lista / pretraga -->
        <div style="flex:1;min-width:360px;">
          <form method="get" style="margin-bottom:12px;">
            <input type="hidden" name="page" value="dry65-paketi">
            <input type="search" name="s" value="<?php echo esc_attr($s); ?>" placeholder="Pretraga: ime, telefon ili kod" style="width:280px;">
            <button class="button">Traži</button>
          </form>
          <table class="widefat striped">
            <thead><tr><th>Ime</th><th>Tip</th><th>Stanje</th><th>Telefon</th><th></th></tr></thead>
            <tbody>
              <?php if (!$rows): ?>
                <tr><td colspan="5"><em><?php echo $s !== '' ? 'Nema rezultata.' : 'Još nema naloga.'; ?></em></td></tr>
              <?php else: foreach ($rows as $r):
                $done = $r->type === 'paket' && (int) $r->balance === 0;
                $exp  = dry65_pk_is_expired($r);
              ?>
              <tr>
                <td><strong><?php echo esc_html($r->name); ?></strong></td>
                <td><?php echo $r->type === 'vaucer' ? 'Vaučer' : 'Paket'; ?></td>
                <td>
                  <?php echo esc_html(dry65_pk_balance_text($r)); ?>
                  <?php if ($done): ?><span style="color:#b26a00;font-weight:600;"> 🎁 nega</span><?php endif; ?>
                  <?php if ($exp): ?><span style="color:#a00;"> (isteklo)</span><?php endif; ?>
                </td>
                <td><?php echo esc_html($r->phone); ?></td>
                <td><a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=dry65-paketi&account=' . $r->id)); ?>">Otvori</a></td>
              </tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <?php
}

function dry65_pk_admin_detail($id) {
    $acc = dry65_pk_get($id);
    if (!$acc) { echo '<div class="wrap"><h1>Nalog ne postoji.</h1></div>'; return; }
    $txns = dry65_pk_txns($id);
    $url  = dry65_pk_card_url($acc->code);
    $done = $acc->type === 'paket' && (int) $acc->balance === 0;
    $exp  = dry65_pk_is_expired($acc);
    ?>
    <div class="wrap">
      <p><a href="<?php echo esc_url(admin_url('admin.php?page=dry65-paketi')); ?>">&larr; Svi nalozi</a></p>
      <h1><?php echo esc_html($acc->name); ?> <span style="font-size:14px;color:#666;font-weight:400;">(<?php echo esc_html($acc->type === 'vaucer' ? 'Vaučer' : ($acc->plan ?: 'Paket')); ?>)</span></h1>
      <?php if (!empty($acc->customer_id) && ($cust = dry65_pk_customer_get($acc->customer_id))): ?>
      <p style="margin:-6px 0 10px;">Kupac: <a href="<?php echo esc_url(admin_url('admin.php?page=dry65-paketi&customer=' . (int) $acc->customer_id)); ?>"><strong><?php echo esc_html($cust->name ?: $cust->phone); ?></strong></a> &middot; ceo profil i istorija</p>
      <?php endif; ?>
      <?php if (isset($_GET['done'])): ?><div class="notice notice-success is-dismissible"><p>Sačuvano.</p></div><?php endif; ?>
      <?php if (isset($_GET['mail'])): ?><div class="notice notice-<?php echo $_GET['mail'] === '1' ? 'success' : 'error'; ?> is-dismissible"><p><?php echo $_GET['mail'] === '1' ? 'Link poslat na email.' : 'Slanje nije uspelo — proveri email adresu / mail podešavanja servera.'; ?></p></div><?php endif; ?>

      <div style="display:flex;gap:26px;flex-wrap:wrap;align-items:flex-start;">
        <!-- Stanje + akcija -->
        <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px 22px;max-width:360px;">
          <div style="font-size:13px;color:#666;"><?php echo esc_html(dry65_pk_status_label($acc)); ?></div>
          <div style="font-size:30px;font-weight:700;margin:4px 0 2px;"><?php echo esc_html(dry65_pk_balance_text($acc)); ?></div>
          <?php if ($acc->type === 'paket' && $acc->reward): ?><p style="color:#555;margin:4px 0;font-size:13px;">Tretman (<strong><?php echo esc_html($acc->reward); ?></strong>): <?php echo empty($acc->reward_used_at) ? '<span style="color:#1f7a4d;font-weight:600;">dostupan</span>' : 'iskorišćen ' . esc_html(mysql2date('d.m.Y.', $acc->reward_used_at)); ?></p><?php endif; ?>
          <?php if ($done): ?><p style="color:#777;margin:6px 0;font-size:13px;">Sva feniranja iz paketa su iskorišćena.</p><?php endif; ?>
          <?php if ($exp): ?><p style="color:#a00;font-weight:600;margin:6px 0;">Kartica je istekla (<?php echo esc_html($acc->expires_at); ?>).</p><?php elseif (!empty($acc->expires_at)): ?><p style="color:#666;margin:6px 0;font-size:13px;">Važi do <?php echo esc_html($acc->expires_at); ?></p><?php endif; ?>

          <hr>
          <?php if ($acc->type === 'vaucer'): ?>
          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="dry65_pk_spend">
            <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
            <?php wp_nonce_field('dry65_pk_spend'); ?>
            <p><label>Skini iznos (din)<br><input type="number" name="amount" min="1" step="1" style="width:100%;" required></label></p>
            <p><label>Napomena (opciono)<br><input type="text" name="note" placeholder="npr. Feniranje" style="width:100%;"></label></p>
            <button type="submit" class="button button-primary" <?php disabled((int) $acc->balance, 0); ?>>Skini iznos</button>
          </form>
          <?php else:
            $canFen   = (int) $acc->balance > 0 && !$exp;
            $canBonus = dry65_pk_reward_available($acc) && !$exp;
          ?>
            <p style="color:#555;margin-top:0;">Zabeleži dolazak:</p>
            <div style="display:flex;flex-direction:column;gap:8px;align-items:flex-start;">
            <?php
            if ($canFen)              echo dry65_pk_action_form($acc, 'feniranje', 'Feniranje  (−1)');
            if ($canFen && $canBonus) echo dry65_pk_action_form($acc, 'feniranje_tretman', 'Feniranje + tretman');
            if ($canBonus)            echo dry65_pk_action_form($acc, 'tretman', 'Samo tretman' . ($acc->reward ? ' — ' . $acc->reward : ''), '', '#6b5b95');
            if (!$canFen && !$canBonus) echo '<p style="color:#777;margin:0;">' . ($exp ? 'Kartica je istekla.' : 'Paket završen (0 feniranja, tretman iskorišćen).') . '</p>';
            ?>
            </div>
          <?php endif; ?>
        </div>

        <!-- Kartica gosta (link) -->
        <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px 22px;max-width:360px;">
          <h2 style="margin-top:0;font-size:16px;">Kartica gosta (link za gledanje)</h2>
          <p style="color:#666;font-size:12.5px;margin-top:0;">Pošalji gostu ovaj link ili stavi QR na karticu. Samo za gledanje — gost ne može da menja.</p>
          <code style="display:block;background:#f0f0f1;padding:10px 12px;border-radius:6px;user-select:all;font-size:13px;word-break:break-all;"><?php echo esc_html($url); ?></code>
          <div style="margin-top:12px;width:150px;"><?php echo dry65_pk_qr_html($url, 4); ?></div>
          <p style="color:#666;font-size:12px;margin-top:6px;">QR za štampu na kartici / wallet. Osoblje ga skenira (ulogovano), otvara karticu i skida feniranje ili, za vaučer, unosi iznos.</p>
          <p style="margin-top:8px;"><a class="button" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener">Otvori karticu ↗</a></p>

          <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:14px;border-top:1px solid #eee;padding-top:12px;">
            <input type="hidden" name="action" value="dry65_pk_sendlink">
            <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
            <?php wp_nonce_field('dry65_pk_sendlink'); ?>
            <label style="font-size:12px;color:#555;">Email gosta (za slanje linka)</label>
            <input type="email" name="email" value="<?php echo esc_attr($acc->email); ?>" placeholder="ime@email.com" style="width:100%;margin:4px 0 8px;">
            <button type="submit" class="button">✉︎ Pošalji link na email</button>
            <span style="color:#999;font-size:12px;margin-left:6px;">SMS dolazi kasnije (uz provajdera)</span>
          </form>
          <p style="color:#999;font-size:12px;margin-top:10px;">Kod: <strong><?php echo esc_html($acc->code); ?></strong><?php if ($acc->phone) echo ' &middot; Tel: ' . esc_html($acc->phone); ?><?php if ($acc->expires_at) echo ' &middot; Ističe: ' . esc_html($acc->expires_at); ?></p>
        </div>
      </div>

      <!-- Produži / zamrzni rok -->
      <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:20px 22px;max-width:360px;margin-top:26px;">
        <h2 style="margin-top:0;font-size:16px;">Produži / zamrzni rok</h2>
        <p style="color:#666;font-size:12.5px;margin-top:0;">Ako je gost sprečen (bolest, put), pomeri datum isteka.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="dry65_pk_extend">
          <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
          <?php wp_nonce_field('dry65_pk_extend'); ?>
          <p><label>Novi rok<br><input type="date" id="dry65-pk-newexp" name="new_date" value="<?php echo esc_attr($acc->expires_at ?: dry65_pk_default_expiry()); ?>" required style="width:100%;"></label></p>
          <p style="display:flex;gap:6px;margin:0 0 10px;">
            <button type="button" class="button button-small dry65-pk-add" data-add="15">+15 dana</button>
            <button type="button" class="button button-small dry65-pk-add" data-add="30">+30 dana</button>
          </p>
          <p><label>Razlog (opciono)<br><input type="text" name="note" placeholder="npr. bolest, put" style="width:100%;"></label></p>
          <button type="submit" class="button button-primary">Sačuvaj rok</button>
        </form>
        <script>
          (function(){
            var inp=document.getElementById('dry65-pk-newexp');
            document.querySelectorAll('.dry65-pk-add').forEach(function(b){
              b.addEventListener('click',function(){
                var base=inp.value?new Date(inp.value):new Date();
                base.setDate(base.getDate()+parseInt(b.dataset.add,10));
                inp.value=base.toISOString().slice(0,10);
              });
            });
          })();
        </script>
      </div>

      <!-- Istorija -->
      <h2 style="margin-top:28px;">Istorija</h2>
      <?php $is_admin = current_user_can(DRY65_PK_ADMIN_CAP); ?>
      <table class="widefat striped" style="max-width:800px;">
        <thead><tr><th>Datum</th><th>Promena</th><th>Radnica</th><th>Stanje posle</th><?php if ($is_admin): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
          <?php foreach ($txns as $t):
            $actor = !empty($t->staff_name) ? $t->staff_name : '';
            if ($actor === '' && !empty($t->staff_id)) { $u = get_userdata((int) $t->staff_id); if ($u) $actor = $u->display_name; }
            $note_str     = (string) $t->note;
            $note_is_rev  = (strpos($note_str, 'Poništeno') === 0);
            $note_is_trt  = (strpos($note_str, 'Tretman iskorišćen') === 0);
            $desc         = ($note_is_rev || $note_is_trt) ? $note_str : dry65_pk_txn_desc($acc->type, $t);
            $was_reversed = ((int) $t->reversed === 1 && !$note_is_rev);
            $can_undo     = ((int) $t->reversed === 0 && ((int) $t->delta < 0 || $note_is_trt));
          ?>
          <tr<?php if ($was_reversed) echo ' style="opacity:0.6;"'; ?>>
            <td><?php echo esc_html(mysql2date('d.m.Y. H:i', $t->created_at)); ?></td>
            <td>
              <?php echo esc_html($desc); ?>
              <?php if (!$note_is_rev && !$note_is_trt && $note_str && $note_str !== 'Paket otvoren' && $note_str !== 'Vaučer otvoren') echo ' <span style="color:#888;">(' . esc_html($note_str) . ')</span>'; ?>
              <?php if ($was_reversed) echo ' <span style="color:#a00;font-size:12px;">(poništeno)</span>'; ?>
            </td>
            <td><?php echo $actor !== '' ? esc_html($actor) : '<span style="color:#bbb;">—</span>'; ?></td>
            <td><?php echo $acc->type === 'vaucer' ? esc_html(number_format((int) $t->balance_after, 0, ',', '.') . ' din') : (int) $t->balance_after; ?></td>
            <?php if ($is_admin): ?>
            <td style="text-align:right;">
              <?php if ($can_undo): ?>
              <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Poništiti ovu stavku i vratiti stanje?');" style="display:inline;">
                <input type="hidden" name="action" value="dry65_pk_undo">
                <input type="hidden" name="txn" value="<?php echo (int) $t->id; ?>">
                <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
                <?php wp_nonce_field('dry65_pk_undo'); ?>
                <button type="submit" class="button button-small">Poništi</button>
              </form>
              <?php endif; ?>
            </td>
            <?php endif; ?>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php
}

/* Lista kupaca (pretraga po imenu/telefonu/emailu). */
function dry65_pk_customers_page() {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    global $wpdb;
    $ct = dry65_pk_cust_table();
    $s  = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
    $where = '';
    if ($s !== '') {
        $like = '%' . $wpdb->esc_like($s) . '%';
        $where = $wpdb->prepare(" WHERE name LIKE %s OR phone LIKE %s OR email LIKE %s", $like, $like, $like);
    }
    $rows = $wpdb->get_results("SELECT * FROM $ct$where ORDER BY id DESC LIMIT 300");
    ?>
    <div class="wrap">
      <h1>Kupci</h1>
      <?php if (isset($_GET['deleted'])): ?><div class="notice notice-success is-dismissible"><p>Kupac obrisan.</p></div><?php endif; ?>
      <p style="color:#555;max-width:640px;">Osoba iznad paketa. Jedan kupac može kroz vreme imati više paketa; ovde vidiš njegovu istoriju i zbirove. Kupac se prepoznaje po telefonu.</p>
      <form method="get" style="margin:12px 0;">
        <input type="hidden" name="page" value="dry65-kupci">
        <input type="search" name="s" value="<?php echo esc_attr($s); ?>" placeholder="Ime, telefon ili email" style="width:280px;">
        <button class="button">Traži</button>
      </form>
      <table class="widefat striped" style="max-width:860px;">
        <thead><tr><th>Ime</th><th>Telefon</th><th>Email</th><th>Paketa</th><th>Aktivno</th><th>Član od</th></tr></thead>
        <tbody>
          <?php if (!$rows): ?><tr><td colspan="6" style="color:#777;">Nema kupaca<?php echo $s !== '' ? ' za tu pretragu' : ''; ?>.</td></tr>
          <?php else: foreach ($rows as $c): $st = dry65_pk_customer_stats($c->id); ?>
          <tr>
            <td><a href="<?php echo esc_url(admin_url('admin.php?page=dry65-paketi&customer=' . (int) $c->id)); ?>"><strong><?php echo esc_html($c->name ?: '(bez imena)'); ?></strong></a></td>
            <td><?php echo esc_html($c->phone); ?></td>
            <td><?php echo esc_html($c->email); ?></td>
            <td><?php echo (int) $st['paketa'] + (int) $st['vaucera']; ?></td>
            <td><?php echo (int) $st['aktivnih']; ?></td>
            <td><?php echo esc_html(mysql2date('d.m.Y.', $c->created_at)); ?></td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php
}

/* Profil kupca: zbirovi + svi paketi + „novi paket za kupca". */
function dry65_pk_customer_detail($id) {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    $c = dry65_pk_customer_get($id);
    if (!$c) { echo '<div class="wrap"><h1>Kupac ne postoji.</h1></div>'; return; }
    $accs = dry65_pk_customer_accounts($id);
    $st   = dry65_pk_customer_stats($id);
    ?>
    <div class="wrap">
      <p><a href="<?php echo esc_url(admin_url('admin.php?page=dry65-kupci')); ?>">&larr; Svi kupci</a></p>
      <h1><?php echo esc_html($c->name ?: '(bez imena)'); ?></h1>
      <p style="color:#555;margin-top:0;">
        <?php echo esc_html($c->phone); ?><?php if ($c->email) echo ' &middot; ' . esc_html($c->email); ?>
        &middot; Član od <?php echo esc_html(mysql2date('d.m.Y.', $c->created_at)); ?>
        <?php if ($c->source === 'web') echo ' &middot; <span style="color:#2271b1;">registrovao se online</span>'; ?>
      </p>

      <?php if (isset($_GET['saved'])): ?><div class="notice notice-success is-dismissible"><p>Podaci sačuvani.</p></div><?php endif; ?>
      <?php if (isset($_GET['uerr'])): ?><div class="notice notice-error is-dismissible"><p><?php echo esc_html(wp_unslash($_GET['uerr'])); ?></p></div><?php endif; ?>

      <details style="max-width:520px;margin:2px 0 22px;">
        <summary style="cursor:pointer;color:#2271b1;font-size:14px;">Izmeni ime / telefon / email</summary>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:16px 18px;margin-top:10px;display:grid;gap:10px;">
          <input type="hidden" name="action" value="dry65_pk_customer_update">
          <input type="hidden" name="id" value="<?php echo (int) $c->id; ?>">
          <?php wp_nonce_field('dry65_pk_customer_update'); ?>
          <label style="font-size:13px;color:#555;">Ime i prezime<br><input type="text" name="name" value="<?php echo esc_attr($c->name); ?>" style="width:100%;"></label>
          <label style="font-size:13px;color:#555;">Telefon<br><input type="tel" name="phone" value="<?php echo esc_attr($c->phone); ?>" style="width:100%;"></label>
          <label style="font-size:13px;color:#555;">Email<br><input type="email" name="email" value="<?php echo esc_attr($c->email); ?>" style="width:100%;"></label>
          <p style="margin:4px 0 0;"><button type="submit" class="button button-primary">Sačuvaj</button></p>
        </form>
      </details>

      <div style="display:flex;gap:14px;flex-wrap:wrap;margin:16px 0 24px;">
        <?php
        $cards = [
          ['Paketa', (int) $st['paketa']],
          ['Feniranja', (int) $st['fen_iskorisceno'] . ' / ' . (int) $st['fen_ukupno']],
          ['Tretmana', (int) $st['tretmani']],
          ['Aktivno sada', (int) $st['aktivnih']],
        ];
        if ((int) $st['vaucera']) $cards[] = ['Vaučera', (int) $st['vaucera']];
        foreach ($cards as $cd): ?>
          <div style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px 18px;min-width:120px;">
            <div style="font-size:12px;color:#666;"><?php echo esc_html($cd[0]); ?></div>
            <div style="font-size:24px;font-weight:700;"><?php echo esc_html($cd[1]); ?></div>
          </div>
        <?php endforeach; ?>
      </div>

      <h2>Paketi i vaučeri <span style="font-size:13px;color:#777;font-weight:400;">(<?php echo count($accs); ?> ukupno)</span></h2>
      <table class="widefat striped" style="max-width:920px;">
        <thead><tr><th>Plan</th><th>Stanje</th><th>Status</th><th>Tretman</th><th>Rok</th><th>Napravljen</th><th></th></tr></thead>
        <tbody>
          <?php if (!$accs): ?><tr><td colspan="7" style="color:#777;">Još nema paketa. Dodaj ispod.</td></tr>
          <?php else: foreach ($accs as $a):
            $exp = dry65_pk_is_expired($a); $done = $a->type === 'paket' && (int) $a->balance === 0;
            if ($done)      { $stt = '<span style="color:#777;">Završen</span>'; }
            elseif ($exp)   { $stt = '<span style="color:#a00;">Istekao</span>'; }
            else            { $stt = '<span style="color:#1f7a4d;font-weight:600;">Aktivan</span>'; }
          ?>
          <tr>
            <td><?php echo esc_html($a->type === 'vaucer' ? 'Vaučer' : ($a->plan ?: 'Paket')); ?></td>
            <td><?php echo esc_html(dry65_pk_balance_text($a)); ?><?php if ($done) echo ' ✓'; ?></td>
            <td><?php echo $stt; ?></td>
            <td><?php echo $a->type === 'paket' ? ($a->reward_used_at ? 'iskorišćen' : ($a->reward ? 'dostupan' : '—')) : '—'; ?></td>
            <td><?php echo $a->expires_at ? esc_html(mysql2date('d.m.Y.', $a->expires_at)) . ($exp ? ' (istekao)' : '') : '—'; ?></td>
            <td><?php echo esc_html(mysql2date('d.m.Y.', $a->created_at)); ?></td>
            <td><a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=dry65-paketi&account=' . (int) $a->id)); ?>">Otvori</a></td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>

      <?php $activity = dry65_pk_customer_activity($id); ?>
      <h2 style="margin-top:28px;">Istorija korišćenja</h2>
      <table class="widefat striped" style="max-width:920px;">
        <thead><tr><th style="width:150px;">Datum</th><th>Aktivnost</th><th>Paket</th><th>Radnica</th></tr></thead>
        <tbody>
          <?php
          $shown = 0;
          if ($activity) foreach ($activity as $r):
            if ((int) $r->reversed === 1) continue; // poništene preskačemo (prikazujemo efektivno stanje)
            $shown++;
          ?>
          <tr>
            <td><?php echo esc_html(mysql2date('d.m.Y. H:i', $r->created_at)); ?></td>
            <td><?php echo esc_html(dry65_pk_activity_label($r)); ?></td>
            <td style="color:#666;"><?php echo esc_html($r->type === 'vaucer' ? 'Vaučer' : ($r->plan ?: 'Paket')); ?></td>
            <td style="color:#666;"><?php echo esc_html($r->staff_name ?: '—'); ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$shown): ?><tr><td colspan="4" style="color:#777;">Još nema aktivnosti.</td></tr><?php endif; ?>
        </tbody>
      </table>

      <h2 style="margin-top:28px;">Novi paket za kupca</h2>
      <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:18px 20px;max-width:340px;">
        <input type="hidden" name="action" value="dry65_pk_create">
        <input type="hidden" name="customer_id" value="<?php echo (int) $c->id; ?>">
        <input type="hidden" name="name" value="<?php echo esc_attr($c->name); ?>">
        <input type="hidden" name="phone" value="<?php echo esc_attr($c->phone); ?>">
        <input type="hidden" name="email" value="<?php echo esc_attr($c->email); ?>">
        <?php wp_nonce_field('dry65_pk_create'); ?>
        <p><label>Tip<br>
          <select name="type" id="dry65-cust-type" style="width:100%;">
            <option value="paket">Paket (feniranja)</option>
            <option value="vaucer">Vaučer (dinari)</option>
          </select></label></p>
        <div id="dry65-cust-paket">
          <p><label>Plan<br><select name="preset" style="width:100%;">
            <?php foreach (dry65_pk_presets() as $k => $p): ?>
            <option value="<?php echo esc_attr($k); ?>"><?php echo esc_html($p['name'] . ' — ' . $p['sessions'] . ' (' . $p['reward'] . ')'); ?></option>
            <?php endforeach; ?>
          </select></label></p>
        </div>
        <div id="dry65-cust-vaucer" style="display:none;">
          <p><label>Iznos (din)<br><input type="number" name="amount" min="0" step="1" value="12000" style="width:100%;"></label></p>
        </div>
        <p><label>Ističe<br><input type="date" name="expires_at" value="<?php echo esc_attr(dry65_pk_default_expiry()); ?>" style="width:100%;"></label></p>
        <p><button type="submit" class="button button-primary">Napravi paket</button></p>
      </form>
      <script>
        (function(){var t=document.getElementById('dry65-cust-type'),pk=document.getElementById('dry65-cust-paket'),vc=document.getElementById('dry65-cust-vaucer');
        function u(){var v=t.value==='vaucer';pk.style.display=v?'none':'';vc.style.display=v?'':'none';}
        if(t){t.addEventListener('change',u);u();}})();
      </script>

      <?php if (current_user_can(DRY65_PK_ADMIN_CAP)): ?>
      <div style="margin-top:36px;border-top:1px solid #f0d5d5;padding-top:16px;max-width:520px;">
        <h2 style="color:#b32d2e;margin:0 0 6px;font-size:15px;">Opasna zona</h2>
        <p style="color:#777;font-size:13px;margin:0 0 10px;">Briše kupca <strong><?php echo esc_html($c->name ?: $c->phone); ?></strong> i <strong>sve njegove pakete i istoriju</strong>. Oslobađa telefon i email (briše i njegov WP nalog za prijavu ako ga ima), pa se mogu ponovo koristiti. Ne može da se poništi.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Obrisati kupca <?php echo esc_js($c->name ?: $c->phone); ?> i SVE pakete + istoriju? Ovo se NE može poništiti.');">
          <input type="hidden" name="action" value="dry65_pk_customer_delete">
          <input type="hidden" name="id" value="<?php echo (int) $c->id; ?>">
          <?php wp_nonce_field('dry65_pk_customer_delete'); ?>
          <button type="submit" class="button" style="color:#b32d2e;border-color:#d9a5a5;">Obriši kupca</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
    <?php
}

/* ---- Admin akcije ---- */
add_action('admin_post_dry65_pk_create', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_create');
    $name  = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
    $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
    $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    // Telefon obavezan; email opcion (Vlada: izbaci email kao obavezan).
    if ($name === '' || $phone === '') {
        wp_redirect(admin_url('admin.php?page=dry65-paketi&err=1')); exit;
    }
    $type = sanitize_key($_POST['type'] ?? 'paket');

    if ($type === 'vaucer') {
        $initial = (int) ($_POST['amount'] ?? 0);
        $plan = $reward = '';
    } else {
        $type    = 'paket';
        $presets = dry65_pk_presets();
        $key     = sanitize_key($_POST['preset'] ?? '');
        $p       = $presets[$key] ?? reset($presets);
        $initial = (int) $p['sessions'];
        $plan    = $p['name'];
        $reward  = $p['reward'];
    }

    $expiry = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['expires_at'] ?? '') ? $_POST['expires_at'] : dry65_pk_default_expiry();

    // Kupac: iz profila (posted customer_id) ili nađi/napravi po telefonu.
    $customer_id = (int) ($_POST['customer_id'] ?? 0);
    if (!$customer_id || !dry65_pk_customer_get($customer_id)) {
        $customer_id = dry65_pk_customer_get_or_create($name, $phone, $email, 'salon');
    }

    $id = dry65_pk_create(
        $name,
        $phone,
        $type,
        $initial,
        $expiry,
        sanitize_text_field(wp_unslash($_POST['note'] ?? '')),
        $plan,
        $reward,
        $email,
        $customer_id
    );
    wp_redirect(admin_url('admin.php?page=dry65-paketi&account=' . $id . '&created=1'));
    exit;
});

add_action('admin_post_dry65_pk_sendlink', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_sendlink');
    global $wpdb;
    $id  = (int) ($_POST['id'] ?? 0);
    $acc = dry65_pk_get($id);
    $sent = false;
    if ($acc) {
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if ($email !== '' && $email !== $acc->email) {
            $wpdb->update(dry65_pk_table(), ['email' => $email], ['id' => $id], ['%s'], ['%d']);
            $acc->email = $email;
        }
        $sent = dry65_pk_send_email($acc);
    }
    wp_redirect(admin_url('admin.php?page=dry65-paketi&account=' . $id . '&mail=' . ($sent ? '1' : '0')));
    exit;
});

add_action('admin_post_dry65_pk_undo', function () {
    if (!current_user_can(DRY65_PK_ADMIN_CAP)) wp_die('Samo administrator može da poništi.');
    check_admin_referer('dry65_pk_undo');
    dry65_pk_undo((int) ($_POST['txn'] ?? 0));
    wp_redirect(admin_url('admin.php?page=dry65-paketi&account=' . (int) ($_POST['id'] ?? 0) . '&done=1'));
    exit;
});

add_action('admin_post_dry65_pk_extend', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_extend');
    $id = (int) ($_POST['id'] ?? 0);
    dry65_pk_extend($id, (string) ($_POST['new_date'] ?? ''), sanitize_text_field(wp_unslash($_POST['note'] ?? '')));
    wp_redirect(admin_url('admin.php?page=dry65-paketi&account=' . $id . '&done=1'));
    exit;
});

add_action('admin_post_dry65_pk_spend', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_spend');
    $id     = (int) ($_POST['id'] ?? 0);
    $acc    = dry65_pk_get($id);
    $return = isset($_POST['return']) ? wp_unslash($_POST['return']) : '';
    // Ko radi (PIN). Na kartici (return != '') je obavezan ako su radnice podešene; u dashboardu nije (admin).
    $worker  = dry65_pk_staff_verify($_POST['pin'] ?? '');
    $is_card = ($return !== '');
    if ($is_card && $worker === '' && dry65_pk_staff_all()) {
        wp_safe_redirect(add_query_arg('pinreq', '1', $return)); exit;
    }
    $src = $is_card ? 'kartica' : 'dashboard'; // izvor očitavanja za statistiku
    if ($acc) {
        if ($acc->type === 'vaucer') {
            $amount = max(1, (int) ($_POST['amount'] ?? 0));
            $note   = sanitize_text_field(wp_unslash($_POST['note'] ?? ''));
            dry65_pk_apply($id, -$amount, $note !== '' ? $note : 'Potrošnja', $worker, $src);
        } else {
            // Paket: act = feniranje | feniranje_tretman | tretman
            $act = sanitize_key($_POST['act'] ?? 'feniranje');
            if ($act === 'tretman') {
                dry65_pk_use_reward($id, $worker, $src);                    // samo bonus, ne dira feniranja
            } elseif ($act === 'feniranje_tretman') {
                if ((int) $acc->balance > 0) dry65_pk_apply($id, -1, 'Feniranje', $worker, $src);
                dry65_pk_use_reward($id, $worker, $src);
            } else {
                dry65_pk_apply($id, -1, 'Feniranje', $worker, $src);        // jedan dolazak
            }
        }
    }
    if ($return !== '') {
        wp_safe_redirect(add_query_arg('sk', '1', $return)); exit;
    }
    wp_redirect(admin_url('admin.php?page=dry65-paketi&account=' . $id . '&done=1'));
    exit;
});

/* ============================================================
   FRONTEND — /kartica/{kod}  (read-only za gosta)
   ============================================================ */
add_action('init', function () {
    add_rewrite_rule('^kartica/([^/]+)/?$', 'index.php?dry65_kartica=$matches[1]', 'top');
    add_rewrite_rule('^skener/?$', 'index.php?dry65_skener=1', 'top');
    add_rewrite_rule('^registracija/?$', 'index.php?dry65_registracija=1', 'top');
    add_rewrite_rule('^moja-kartica/?$', 'index.php?dry65_moja=1', 'top');
    add_rewrite_rule('^login/?$', 'index.php?dry65_login=1', 'top');
    add_rewrite_rule('^privacy/?$', 'index.php?dry65_privacy=1', 'top');
    add_rewrite_rule('^terms/?$', 'index.php?dry65_terms=1', 'top');
    add_rewrite_rule('^zaboravljena-lozinka/?$', 'index.php?dry65_forgot=1', 'top');
    add_rewrite_rule('^reset/?$', 'index.php?dry65_reset=1', 'top');
    add_rewrite_rule('^kasa/?$', 'index.php?dry65_kasa=1', 'top');
    if (get_option('dry65_pk_rewrite_v') !== '10') {
        flush_rewrite_rules(false);
        update_option('dry65_pk_rewrite_v', '10');
    }
});
add_filter('query_vars', function ($vars) { $vars[] = 'dry65_kartica'; $vars[] = 'dry65_skener'; $vars[] = 'dry65_registracija'; $vars[] = 'dry65_moja'; $vars[] = 'dry65_login'; $vars[] = 'dry65_privacy'; $vars[] = 'dry65_terms'; $vars[] = 'dry65_forgot'; $vars[] = 'dry65_reset'; $vars[] = 'dry65_kasa'; return $vars; });

/* Boje kartice po planu (Essential/Signature/Premium). Premium = PRIVREMENO dok Vlada ne pošalje. */
function dry65_pk_card_theme($acc) {
    $init = (int) $acc->initial;
    $plan = strtolower((string) $acc->plan);
    if     (strpos($plan, 'essential') !== false || $init <= 4)  $tier = 'essential';
    elseif (strpos($plan, 'premium')   !== false || $init >= 12) $tier = 'premium';
    else                                                          $tier = 'signature';
    $themes = [
        'essential' => ['bg' => '#EADAC9', 'ink' => '#2a201a', 'sub' => '#7a6553', 'ring' => '#b89a86'],
        'signature' => ['bg' => '#783332', 'ink' => '#EFE1D2', 'sub' => '#d8b3ac', 'ring' => '#c39089'],
        'premium'   => ['bg' => '#2b2521', 'ink' => '#EADAC7', 'sub' => '#c3ad98', 'ring' => '#8f7562'], // PRIVREMENO (čeka Vladinu boju)
    ];
    $t = $themes[$tier]; $t['tier'] = $tier;
    return $t;
}
/* Asseti kartice (žig + ikonice bonusa). */
function dry65_pk_asset_url($file) { return get_template_directory_uri() . '/assets/packages/' . $file; }
function dry65_pk_stamp_url()       { return dry65_pk_asset_url('dry-stamp.svg'); }
function dry65_pk_bonus_icon_url($acc) {
    $tier = dry65_pk_card_theme($acc)['tier'];
    if ($tier === 'essential') return dry65_pk_asset_url('infusion.svg');
    return dry65_pk_asset_url('mask.svg'); // signature = maska; premium privremeno maska (booster ikonica nije stigla)
}
/* Bonus (nagrada) za prikaz: iz naloga, a ako je prazno — po planu/broju feniranja. */
function dry65_pk_effective_reward($acc) {
    if (!empty($acc->reward)) return $acc->reward;
    foreach (dry65_pk_presets() as $p) {
        if (strcasecmp($p['name'], (string) $acc->plan) === 0 || (int) $p['sessions'] === (int) $acc->initial) {
            return $p['reward'];
        }
    }
    return '';
}
/* Ikonica bonusa — PRIVREMENA (bočica). Vlada šalje prave pa ćemo zameniti. */
function dry65_pk_bonus_icon_svg($color) {
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="' . esc_attr($color) . '" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"><path d="M10 2h4M10 2.2v2.8M14 2.2v2.8M9 5h6l1 3.2V20a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1V8.2z"/><path d="M8.4 11.2h7.2"/></svg>';
}
/* Kratka labela transakcije za istoriju na kartici. */
function dry65_pk_card_txn_label($acc, $t) {
    if (strpos((string) $t->note, 'Tretman iskorišćen') === 0) return 'Tretman';
    $d = (int) $t->delta;
    if ($acc->type === 'vaucer') return $d < 0 ? 'Potrošeno ' . number_format(-$d, 0, ',', '.') . ' din' : 'Uplata';
    if ($d < 0) return 'Feniranje';
    return 'Otvoren paket';
}

/* „Gola" strana bez header/footer sajta (zadržava CSS+fontove preko wp_head). */
function dry65_pk_bare_head() {
    ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
  <meta charset="<?php bloginfo('charset'); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <?php wp_head(); ?>
</head>
<body <?php body_class('dry65-bare'); ?>><?php wp_body_open(); ?>
<?php
}
function dry65_pk_bare_foot() {
    wp_footer();
    ?>
</body>
</html>
<?php
}

add_action('template_redirect', function () {
    $code = get_query_var('dry65_kartica');
    if (!$code) return;
    $acc = dry65_pk_get_by_code($code);
    status_header($acc ? 200 : 404);
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 privatna kartica');
    if ($acc) dry65_pk_maybe_staff_redirect($acc->code);
    add_filter('wp_robots', 'wp_robots_no_robots'); // privatna kartica — ne indeksiraj
    add_filter('show_admin_bar', '__return_false');
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:26px 16px calc(40px + env(safe-area-inset-bottom));">
      <div style="text-align:center;margin-bottom:20px;">
        <img src="<?php echo esc_url(get_template_directory_uri() . '/assets/logo.svg'); ?>" alt="Dry65" style="display:block;height:30px;width:auto;margin:0 auto;">
      </div>
      <section>
        <div class="wrap" style="max-width:560px;margin:0 auto;">
          <?php if (!$acc): ?>
            <h1 class="display caps" style="font-size:clamp(28px,4vw,44px);">Kartica nije pronađena</h1>
            <p class="lead" style="margin-top:16px;">Proveri link ili se obrati salonu.</p>
          <?php else:
            $done      = $acc->type === 'paket' && (int) $acc->balance === 0;
            $exp       = dry65_pk_is_expired($acc);
            $txns      = dry65_pk_txns($acc->id);
            $can_staff = current_user_can(DRY65_PK_CAP);
            $card_url  = dry65_pk_card_url($acc->code);
            $th        = dry65_pk_card_theme($acc);
            $is_paket  = $acc->type === 'paket';
            $used      = max(0, (int) $acc->initial - (int) $acc->balance);
            $reward    = dry65_pk_effective_reward($acc);
            $has_staff = count(dry65_pk_staff_all()) > 0;
            $pin_nonce = $can_staff ? wp_create_nonce('dry65_pk_scan') : '';
          ?>
            <?php if ($can_staff): ?>
              <?php if (isset($_GET['pinreq'])): ?>
              <p style="max-width:400px;margin:0 auto 10px;text-align:center;color:#a00;font-weight:600;">Unesi PIN radnice pre skidanja.</p>
              <?php endif; ?>
              <div id="pk-card-worker" style="display:none;max-width:400px;margin:0 auto 16px;text-align:center;">
                <div style="font-size:14px;color:var(--ink);margin-bottom:10px;">Radnica: <strong id="pk-card-worker-name"></strong></div>
                <button type="button" id="pk-card-change" style="cursor:pointer;border:0;border-radius:999px;padding:12px 34px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Odjavi se</button>
              </div>
              <div id="pk-card-gate" style="display:none;max-width:340px;margin:0 auto 16px;background:#fff;border:1px solid var(--sage-line,#e5e5e0);border-radius:16px;padding:18px;text-align:center;">
                <div class="mono" style="font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:var(--clay);">Osoblje — ko radi?</div>
                <p class="muted" style="margin:4px 0 12px;font-size:13px;">Unesi svoj PIN da bi skidao.</p>
                <input id="pk-card-pin-input" type="password" inputmode="numeric" pattern="\d*" maxlength="4" autocomplete="off" style="width:150px;text-align:center;font-size:24px;letter-spacing:0.35em;padding:8px;border:1px solid var(--sage-line,#ccc);border-radius:10px;">
                <p id="pk-card-pin-status" class="muted" style="min-height:16px;margin:8px 0;font-size:13px;"></p>
                <button type="button" id="pk-card-pin-go" style="cursor:pointer;border:0;border-radius:999px;padding:10px 26px;font-size:15px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Prijavi se</button>
              </div>
            <?php endif; ?>
            <div style="max-width:400px;margin:6px auto 0;background:<?php echo $th['bg']; ?>;color:<?php echo $th['ink']; ?>;border-radius:26px;padding:clamp(26px,6vw,38px) clamp(20px,5vw,30px);text-align:center;box-shadow:0 18px 50px rgba(0,0,0,0.16);">
              <div class="mono" style="letter-spacing:0.22em;text-transform:uppercase;font-size:12px;color:<?php echo $th['sub']; ?>;"><?php echo esc_html($is_paket ? ($acc->plan ?: 'Paket') : 'Vaučer'); ?></div>
              <div style="font-family:'Cormorant Garamond',Cormorant,Georgia,serif;font-weight:600;font-size:clamp(30px,7.5vw,42px);line-height:1.04;margin-top:4px;"><?php echo esc_html($acc->name); ?></div>

              <div style="width:clamp(150px,44vw,178px);aspect-ratio:1;margin:clamp(20px,5vw,28px) auto;background:#fff;border-radius:20px;padding:14px;box-sizing:border-box;display:flex;align-items:center;justify-content:center;">
                <?php echo dry65_pk_qr_html($card_url, 5); ?>
              </div>

              <?php if ($is_paket): ?>
              <div class="mono" style="letter-spacing:0.1em;text-transform:uppercase;font-size:12px;color:<?php echo $th['sub']; ?>;margin-bottom:16px;"><?php echo (int) $acc->initial; ?> feniranja<?php if ($reward) echo ' + ' . esc_html($reward); ?></div>

              <?php
              $can_fen   = (int) $acc->balance > 0 && !$exp;
              $can_bonus = dry65_pk_reward_available($acc) && !$exp;
              $stamp_url = dry65_pk_stamp_url();
              $dot_empty = 'width:42px;height:42px;border-radius:50%;border:1.6px solid ' . $th['ring'] . ';background:transparent;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;padding:0;';
              $dot_full  = 'width:42px;height:42px;border-radius:50%;background:#fff;display:inline-flex;align-items:center;justify-content:center;box-sizing:border-box;';
              $bonus_style = 'width:46px;height:46px;border-radius:50%;background:#fff;display:inline-flex;align-items:center;justify-content:center;position:relative;box-sizing:border-box;padding:9px;';
              // Iskorišćen tretman (infuzija, maska, booster) dobija isti „dry" žig kao feniranje; kvačica ostaje.
              $bonus_img   = '<img src="' . esc_url(empty($acc->reward_used_at) ? dry65_pk_bonus_icon_url($acc) : $stamp_url) . '" alt="" style="max-width:100%;max-height:100%;">';
              ?>
              <div style="display:flex;flex-wrap:wrap;gap:11px;justify-content:center;align-items:center;">
                <?php if ($can_staff && $can_fen): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:contents;">
                  <input type="hidden" name="action" value="dry65_pk_spend">
                  <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
                  <input type="hidden" name="act" value="feniranje">
                  <input type="hidden" name="return" value="<?php echo esc_url($card_url); ?>">
                  <input type="hidden" name="pin" class="pk-card-pin" value="">
                  <?php wp_nonce_field('dry65_pk_spend'); ?>
                <?php endif; ?>
                  <?php for ($i = 0; $i < (int) $acc->initial; $i++): $on = $i < $used; ?>
                    <?php if ($on): ?>
                      <span style="<?php echo $dot_full; ?>"><img src="<?php echo esc_url($stamp_url); ?>" alt="" style="width:26px;height:auto;"></span>
                    <?php elseif ($can_staff && $can_fen): ?>
                      <button type="submit" title="Skini feniranje" style="<?php echo $dot_empty; ?>cursor:pointer;"></button>
                    <?php else: ?>
                      <span style="<?php echo $dot_empty; ?>"></span>
                    <?php endif; ?>
                  <?php endfor; ?>
                <?php if ($can_staff && $can_fen): ?>
                </form>
                <?php endif; ?>

                <?php if ($reward): ?>
                  <span style="font-size:22px;line-height:1;color:<?php echo $th['sub']; ?>;">+</span>
                  <?php if ($can_staff && $can_bonus): ?>
                  <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:contents;">
                    <input type="hidden" name="action" value="dry65_pk_spend">
                    <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
                    <input type="hidden" name="act" value="tretman">
                    <input type="hidden" name="return" value="<?php echo esc_url($card_url); ?>">
                    <input type="hidden" name="pin" class="pk-card-pin" value="">
                    <?php wp_nonce_field('dry65_pk_spend'); ?>
                    <button type="submit" title="Tretman: <?php echo esc_attr($reward); ?>" style="<?php echo $bonus_style; ?>cursor:pointer;"><?php echo $bonus_img; ?></button>
                  </form>
                  <?php else: ?>
                    <span style="<?php echo $bonus_style; ?>">
                      <?php echo $bonus_img; ?>
                      <?php if (!empty($acc->reward_used_at)): ?><span style="position:absolute;right:-4px;top:-4px;width:19px;height:19px;border-radius:50%;background:<?php echo $th['bg']; ?>;display:flex;align-items:center;justify-content:center;"><svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="<?php echo $th['ink']; ?>" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span><?php endif; ?>
                    </span>
                  <?php endif; ?>
                <?php endif; ?>
              </div>
              <?php if ($can_staff && $is_paket): ?><p style="margin:12px 0 0;font-size:12px;color:<?php echo $th['sub']; ?>;">Klik na krug će poništiti jedno feniranje, klik na tretman će poništiti tretman.</p><?php endif; ?>
              <?php else: ?>
              <div class="mono" style="letter-spacing:0.1em;text-transform:uppercase;font-size:12px;color:<?php echo $th['sub']; ?>;">Preostalo</div>
              <div style="font-family:'Cormorant Garamond',Cormorant,Georgia,serif;font-size:clamp(30px,8vw,46px);margin-top:2px;line-height:1;"><?php echo esc_html(number_format((int) $acc->balance, 0, ',', '.')); ?> din</div>
              <?php if ($can_staff && (int) $acc->balance > 0 && !$exp): ?>
              <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:20px auto 0;max-width:280px;display:grid;gap:10px;text-align:left;">
                <input type="hidden" name="action" value="dry65_pk_spend">
                <input type="hidden" name="id" value="<?php echo (int) $acc->id; ?>">
                <input type="hidden" name="return" value="<?php echo esc_url($card_url); ?>">
                <input type="hidden" name="pin" class="pk-card-pin" value="">
                <?php wp_nonce_field('dry65_pk_spend'); ?>
                <label style="font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:<?php echo $th['sub']; ?>;">Iznos za skidanje (din)
                  <input type="number" name="amount" min="1" max="<?php echo (int) $acc->balance; ?>" step="1" inputmode="numeric" required style="display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:12px 14px;border:1px solid rgba(17,28,29,0.18);border-radius:12px;font-size:20px;text-align:center;background:#fff;color:#2a201a;">
                </label>
                <input type="text" name="note" placeholder="Napomena (opciono), npr. Feniranje" style="width:100%;box-sizing:border-box;padding:10px 14px;border:1px solid rgba(17,28,29,0.18);border-radius:12px;font-size:15px;background:#fff;color:#2a201a;">
                <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:13px 20px;font-size:16px;font-weight:600;background:#fff;color:#2a201a;box-shadow:0 1px 2px rgba(17,28,29,0.08),0 8px 20px -10px rgba(17,28,29,0.30);">Skini iznos</button>
              </form>
              <?php endif; ?>
              <?php endif; ?>

              <?php if (isset($_GET['sk'])): ?><p style="margin:16px 0 0;font-weight:600;">Skinuto. Novo stanje je gore.</p><?php endif; ?>

              <?php if ($txns): ?>
              <div style="margin-top:clamp(22px,5vw,30px);text-align:left;">
                <div class="mono" style="letter-spacing:0.16em;text-transform:uppercase;font-size:11.5px;color:<?php echo $th['sub']; ?>;">Istorija</div>
                <div style="border-top:1px dashed <?php echo $th['ring']; ?>;margin-top:8px;">
                  <?php foreach ($txns as $t): if ((int) $t->reversed === 1) continue; ?>
                  <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:9px 0;border-bottom:1px dashed <?php echo $th['ring']; ?>66;">
                    <span style="text-transform:uppercase;letter-spacing:0.05em;font-size:12px;"><?php echo esc_html(dry65_pk_card_txn_label($acc, $t)); ?></span>
                    <span style="color:<?php echo $th['sub']; ?>;white-space:nowrap;font-size:12.5px;text-align:right;line-height:1.25;">
                      <?php echo esc_html(mysql2date('d.m.Y.', $t->created_at)); ?><br>
                      <span style="font-size:11px;opacity:0.85;"><?php echo esc_html(mysql2date('H:i', $t->created_at)); ?></span>
                    </span>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>

              <?php if ($exp): ?><p style="margin:16px 0 0;color:#f0c4c4;font-size:13px;">Kartica je istekla (<?php echo esc_html(date_i18n('d.m.Y.', strtotime($acc->expires_at))); ?>).</p>
              <?php elseif (!empty($acc->expires_at)): ?><p style="margin:16px 0 0;font-size:12.5px;color:<?php echo $th['sub']; ?>;">Važi do <?php echo esc_html(date_i18n('d.m.Y.', strtotime($acc->expires_at))); ?></p><?php endif; ?>
            </div>

            <?php if (!$can_staff): ?>
            <?php
              $gw = function_exists('dry65_wallet_google_button') ? dry65_wallet_google_button($acc) : '';
              $aw = function_exists('dry65_wallet_apple_button')  ? dry65_wallet_apple_button($acc)  : '';
            ?>
            <?php if ($gw || $aw): ?>
            <div style="display:flex;flex-direction:column;align-items:center;gap:10px;margin:16px 0 4px;">
              <?php if ($gw) echo $gw; ?>
              <?php if ($aw) echo $aw; ?>
            </div>
            <?php endif; ?>
            <p class="muted" style="text-align:center;margin:14px 0 0;font-size:13px;">Pokaži ovu karticu osoblju u salonu.</p>
            <?php echo dry65_pk_staff_link($acc->code); ?>
            <?php endif; ?>

            <p class="muted" style="text-align:center;margin-top:22px;font-size:14px;">Dry65, West 65, Novi Beograd.</p>
          <?php endif; ?>
        </div>
      </section>
    </main>
    <?php if ($acc && current_user_can(DRY65_PK_CAP)): ?>
    <script>
    (function(){
      var HAS_STAFF=<?php echo $has_staff ? 'true' : 'false'; ?>;
      var AJAX=<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>, NONCE=<?php echo wp_json_encode($pin_nonce); ?>;
      var gate=document.getElementById('pk-card-gate'), bar=document.getElementById('pk-card-worker'),
          barName=document.getElementById('pk-card-worker-name'),
          pinInput=document.getElementById('pk-card-pin-input'), pinGo=document.getElementById('pk-card-pin-go'),
          pinStatus=document.getElementById('pk-card-pin-status'), changeBtn=document.getElementById('pk-card-change');
      var pins=document.querySelectorAll('input.pk-card-pin');
      var WORKER_PIN=localStorage.getItem('dry65_pk_worker_pin')||'', WORKER_NAME=localStorage.getItem('dry65_pk_worker_name')||'';
      function fill(){ for(var i=0;i<pins.length;i++) pins[i].value=WORKER_PIN; }
      function showWorker(){ fill(); if(bar){ bar.style.display=''; barName.textContent=WORKER_NAME; } if(gate) gate.style.display='none'; }
      function showGate(){ if(gate) gate.style.display=''; if(bar) bar.style.display='none'; setTimeout(function(){ try{ pinInput.focus(); }catch(e){} },60); }
      function submit(){
        var p=(pinInput.value||'').replace(/\D/g,''); if(p.length<4){ pinInput.focus(); return; }
        pinGo.disabled=true; pinStatus.textContent='Proveravam…';
        var done=false;
        function proceed(nm){ if(done) return; done=true; pinGo.disabled=false; WORKER_PIN=p; WORKER_NAME=nm||'Radnica'; localStorage.setItem('dry65_pk_worker_pin',p); localStorage.setItem('dry65_pk_worker_name',WORKER_NAME); pinStatus.textContent=''; showWorker(); }
        // Ako server ne odgovori za 5s, ipak nastavi — skidanje proverava PIN na serveru.
        var to=setTimeout(function(){ proceed(''); }, 5000);
        var fd=new FormData(); fd.append('action','dry65_pk_pin'); fd.append('nonce',NONCE); fd.append('pin',p);
        fetch(AJAX,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
          clearTimeout(to);
          if(j&&j.success){ proceed(j.data.name); }
          else if(j&&j.data&&j.data.msg && /pogre|PIN/i.test(j.data.msg)){ done=true; pinGo.disabled=false; pinStatus.textContent=j.data.msg; pinInput.value=''; }
          else { proceed(''); }
        }).catch(function(){ clearTimeout(to); proceed(''); });
      }
      if(pinGo){ pinGo.addEventListener('click',submit); pinInput.addEventListener('keydown',function(e){ if(e.key==='Enter'){ e.preventDefault(); submit(); } }); }
      if(changeBtn){ changeBtn.addEventListener('click',function(){ WORKER_PIN=''; WORKER_NAME=''; localStorage.removeItem('dry65_pk_worker_pin'); localStorage.removeItem('dry65_pk_worker_name'); fill(); showGate(); }); }
      if(HAS_STAFF && !WORKER_PIN){ showGate(); } else { showWorker(); }
    })();
    </script>
    <?php endif; ?>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* ============================================================
   SKENER (samo osoblje) — /skener + AJAX „skini pečat po kodu"
   ============================================================ */

/* Stanje naloga za JSON (bez telefona/emaila — samo za prikaz osoblju). */
function dry65_pk_public_state($acc) {
    return [
        'code'    => $acc->code,
        'name'    => $acc->name,
        'type'    => $acc->type,
        'plan'    => $acc->type === 'vaucer' ? 'Vaučer' : ($acc->plan ?: 'Paket feniranja'),
        'balance' => (int) $acc->balance,
        'initial' => (int) $acc->initial,
        'used'    => max(0, (int) $acc->initial - (int) $acc->balance),
        'reward'  => dry65_pk_effective_reward($acc),
        'bonus_icon' => dry65_pk_bonus_icon_url($acc),
        'reward_available' => dry65_pk_reward_available($acc),
        'reward_used'      => !empty($acc->reward_used_at),
        'expired' => dry65_pk_is_expired($acc),
        'done'    => $acc->type === 'paket' && (int) $acc->balance === 0,
        'text'    => dry65_pk_balance_text($acc),
        'label'   => dry65_pk_status_label($acc),
    ];
}

/* Skener radi bez WP prijave: svaki zahtev nosi PIN i server ga proverava. */
function dry65_pk_ajax_nocache() {
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 skener ajax');
}
function dry65_pk_scan_ajax() {
    dry65_pk_ajax_nocache();
    $pin = dry65_pk_pin_check(wp_unslash($_POST['pin'] ?? ''));
    if ($pin['name'] === '') wp_send_json_error(['msg' => $pin['msg'], 'need_pin' => true], $pin['status']);
    $worker = $pin['name'];
    $mode = sanitize_key($_POST['mode'] ?? 'lookup');
    $code = sanitize_text_field(wp_unslash($_POST['code'] ?? ''));
    // B2B QR je /b2b/{firma}/{kod}.
    if (preg_match('~/b2b/[^/]+/([^/?#\s]+)~', $code, $m)) dry65_b2b_scan_respond($m[1], $mode, $worker);
    // QR sadrži ceo URL /kartica/{kod} — izvuci kod; ručni unos je već sam kod.
    if (preg_match('~kartica/([^/?#\s]+)~', $code, $m)) $code = $m[1];
    $code = trim($code, "/ \t\n");
    if ($code === '') wp_send_json_error(['msg' => 'Prazan kod.'], 400);
    $acc = dry65_pk_get_by_code($code);
    if (!$acc) dry65_b2b_scan_respond($code, $mode, $worker); // ručno unet B2B kod (ili „nije pronađena")

    if ($mode === 'spend') {
        if (dry65_pk_is_expired($acc)) {
            wp_send_json_error(['msg' => 'Kartica je istekla.', 'state' => dry65_pk_public_state($acc)], 400);
        }
        $act = sanitize_key($_POST['act'] ?? 'feniranje');
        if ($acc->type === 'vaucer') { // vaučer: skida iznos u dinarima (isto kao na kartici)
            $amount = (int) ($_POST['amount'] ?? 0);
            if ($act !== 'iznos' || $amount < 1) {
                wp_send_json_error(['msg' => 'Unesi iznos.', 'state' => dry65_pk_public_state($acc)], 400);
            }
            if ((int) $acc->balance <= 0) {
                wp_send_json_error(['msg' => 'Vaučer je potrošen.', 'state' => dry65_pk_public_state($acc)], 400);
            }
            $note = sanitize_text_field(wp_unslash($_POST['note'] ?? ''));
            dry65_pk_apply($acc->id, -$amount, $note !== '' ? $note : 'Potrošnja', $worker, 'skener');
        } elseif ($act === 'tretman') {
            if (!dry65_pk_reward_available($acc)) {
                wp_send_json_error(['msg' => 'Tretman je već iskorišćen.', 'state' => dry65_pk_public_state($acc)], 400);
            }
            dry65_pk_use_reward($acc->id, $worker, 'skener');
        } elseif ($act === 'feniranje_tretman') {
            if ((int) $acc->balance <= 0 && !dry65_pk_reward_available($acc)) {
                wp_send_json_error(['msg' => 'Nema šta da se skine.', 'state' => dry65_pk_public_state($acc)], 400);
            }
            if ((int) $acc->balance > 0)          dry65_pk_apply($acc->id, -1, 'Feniranje', $worker, 'skener');
            if (dry65_pk_reward_available($acc))   dry65_pk_use_reward($acc->id, $worker, 'skener');
        } else { // feniranje
            if ((int) $acc->balance <= 0) {
                wp_send_json_error(['msg' => 'Paket je već završen (0 feniranja).', 'state' => dry65_pk_public_state($acc)], 400);
            }
            dry65_pk_apply($acc->id, -1, 'Feniranje', $worker, 'skener');
        }
        $acc = dry65_pk_get($acc->id);
    }
    wp_send_json_success(dry65_pk_public_state($acc));
}
add_action('wp_ajax_dry65_pk_scan', 'dry65_pk_scan_ajax');
add_action('wp_ajax_nopriv_dry65_pk_scan', 'dry65_pk_scan_ajax');

// Prijava radnice PIN-om (vrati ime ako PIN odgovara). Koriste je skener, /kasa i kartice.
function dry65_pk_pin_ajax() {
    dry65_pk_ajax_nocache();
    $pin = dry65_pk_pin_check(wp_unslash($_POST['pin'] ?? ''));
    if ($pin['name'] === '') wp_send_json_error(['msg' => $pin['msg']], $pin['status']);
    dry65_pk_device_remember();
    wp_send_json_success(['name' => $pin['name']]);
}
add_action('wp_ajax_dry65_pk_pin', 'dry65_pk_pin_ajax');
add_action('wp_ajax_nopriv_dry65_pk_pin', 'dry65_pk_pin_ajax');

add_action('template_redirect', function () {
    if (!get_query_var('dry65_skener')) return;
    // Bez WP prijave: stranica je prazna ljuska, sve podatke i radnje štiti PIN na serveru.
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    $ajax  = admin_url('admin-ajax.php');
    status_header(200);
    nocache_headers();
    header('X-LiteSpeed-Cache-Control: no-cache');
    do_action('litespeed_control_set_nocache', 'dry65 skener');
    add_filter('wp_robots', 'wp_robots_no_robots'); // interni alat osoblja — ne indeksiraj
    add_filter('show_admin_bar', '__return_false');
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:18px 14px calc(24px + env(safe-area-inset-bottom));">
      <section>
        <div class="wrap" style="max-width:460px;margin:0 auto;">

          <h1 id="pk-title" class="display" style="text-align:center;text-transform:none;font-size:clamp(28px,8vw,36px);margin:10px 0 20px;">Pečatiranje paketa</h1>

          <!-- Prijava radnice PIN-om -->
          <div id="pk-pin-gate" style="display:none;background:var(--paper,#fff);border:1px solid var(--sage-line,#e5e5e0);border-radius:var(--radius-lg,18px);padding:24px;text-align:center;max-width:320px;margin:0 auto;">
            <p class="mono" style="margin:0 0 6px;color:var(--clay);font-size:12px;letter-spacing:0.08em;text-transform:uppercase;">Ko radi?</p>
            <p class="muted" style="margin:0 0 14px;font-size:14px;">Unesi svoj PIN.</p>
            <input id="pk-pin-input" type="password" inputmode="numeric" pattern="\d*" maxlength="4" autocomplete="off" style="width:170px;text-align:center;font-size:28px;letter-spacing:0.4em;padding:10px;border:1px solid var(--sage-line,#ccc);border-radius:12px;">
            <p id="pk-pin-status" class="muted" style="min-height:18px;margin:10px 0;font-size:13px;"></p>
            <button id="pk-pin-go" style="cursor:pointer;border:0;border-radius:999px;padding:12px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Prijavi se</button>
          </div>

          <!-- Traka: ko je prijavljen -->
          <div id="pk-worker-bar" style="display:none;justify-content:center;align-items:baseline;gap:8px;margin:4px auto 20px;font-size:20px;">
            <span>Radnica: <strong id="pk-worker-name" style="font-size:28px;"></strong></span>
          </div>

          <div id="pk-scan-box" style="max-width:360px;margin:0 auto;">
            <div id="pk-reader" style="width:100%;border-radius:var(--radius-lg,18px);overflow:hidden;background:#000;"></div>
          </div>

          <p id="pk-scan-status" class="muted" style="text-align:center;margin:14px 0;font-size:14px;">Pokrećem kameru…</p>

          <!-- Rezultat: punch-kartica (tap krug = pečat) -->
          <style>
            #pk-res-punch{display:flex;flex-wrap:wrap;gap:12px;justify-content:center;align-items:center;}
            .pk-dot{width:48px;height:48px;border-radius:50%;border:1.8px solid #b89984;background:#fff;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;padding:0;transition:transform .08s,border-color .12s;-webkit-tap-highlight-color:transparent;}
            .pk-dot:not(.on):not([disabled]):hover{border-color:var(--clay,#b07a5a);}
            .pk-dot:not(.on):not([disabled]):active{transform:scale(.9);}
            .pk-dot.on{cursor:default;border-color:#6E3130;}
            .pk-dot[disabled]{cursor:default;}
            .pk-dot img{width:30px;height:30px;object-fit:contain;pointer-events:none;}
            .pk-dot svg{pointer-events:none;}
            .pk-plus{font-size:22px;color:var(--muted);}
          </style>
          <div id="pk-scan-result" style="display:none;background:var(--paper,#fff);border:1px solid var(--sage-line,#e5e5e0);border-radius:var(--radius-lg,18px);padding:22px;text-align:center;">
            <div id="pk-res-plan" class="mono" style="color:var(--clay);font-size:12px;letter-spacing:0.08em;text-transform:uppercase;"></div>
            <h2 id="pk-res-name" class="display" style="font-size:24px;margin:4px 0 16px;"></h2>
            <div id="pk-res-punch"></div>
            <p id="pk-res-hint" style="margin:14px 0 0;font-size:13px;color:var(--muted);"></p>
          </div>

          <p style="text-align:center;margin:14px 0 8px;">
            <button id="pk-scan-start" class="button" style="display:none;cursor:pointer;">Uključi kameru</button>
          </p>

          <!-- Potvrda pre svakog skidanja -->
          <div id="pk-confirm" role="dialog" aria-modal="true" aria-labelledby="pk-confirm-title" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(17,28,29,0.55);align-items:flex-end;justify-content:center;">
            <div id="pk-confirm-sheet" style="width:100%;max-width:460px;box-sizing:border-box;background:#fff;color:#111C1D;border-radius:26px 26px 0 0;padding:14px 22px calc(22px + env(safe-area-inset-bottom));text-align:center;box-shadow:0 -12px 40px rgba(0,0,0,0.22);transform:translateY(100%);transition:transform .22s ease;">
              <div aria-hidden="true" style="width:44px;height:5px;border-radius:999px;background:#ddd5cd;margin:0 auto 18px;"></div>
              <h2 id="pk-confirm-title" class="display" style="font-size:26px;margin:0 0 10px;"></h2>
              <p id="pk-confirm-name" style="margin:0;font-size:17px;font-weight:600;"></p>
              <p id="pk-confirm-plan" style="margin:2px 0 0;font-size:13px;color:#6b625c;"></p>
              <p id="pk-confirm-time" style="margin:18px 0 0;font-size:34px;font-weight:600;line-height:1;font-variant-numeric:tabular-nums;"></p>
              <p id="pk-confirm-date" style="margin:6px 0 20px;font-size:14px;color:#6b625c;"></p>
              <button type="button" id="pk-confirm-yes" style="display:block;width:100%;cursor:pointer;border:0;border-radius:999px;padding:15px;font-size:17px;font-weight:600;background:#1f7a4d;color:#fff;">Potvrdi</button>
              <button type="button" id="pk-confirm-no" style="display:block;width:100%;cursor:pointer;border:0;border-radius:999px;padding:13px;margin-top:10px;font-size:15px;font-weight:600;background:#f1ece6;color:#111C1D;">Otkaži</button>
            </div>
          </div>

          <!-- Uspeh posle skidanja -->
          <div id="pk-success" role="dialog" aria-modal="true" aria-labelledby="pk-success-title" style="display:none;position:fixed;inset:0;z-index:9999;background:var(--paper,#faf6f0);align-items:center;justify-content:center;padding:28px 22px calc(28px + env(safe-area-inset-bottom));">
            <div style="width:100%;max-width:360px;text-align:center;color:#111C1D;">
              <div style="width:88px;height:88px;border-radius:50%;background:#1f7a4d;color:#fff;font-size:46px;line-height:88px;margin:0 auto 22px;">✓</div>
              <h2 id="pk-success-title" class="display" style="font-size:clamp(30px,8vw,38px);text-transform:none;margin:0 0 14px;"></h2>
              <p id="pk-success-name" style="margin:0;font-size:19px;font-weight:600;"></p>
              <p id="pk-success-text" style="margin:6px 0 30px;font-size:16px;color:#6b625c;"></p>
              <button type="button" id="pk-success-ok" style="display:block;width:100%;cursor:pointer;border:0;border-radius:999px;padding:17px;font-size:18px;font-weight:600;background:#1f7a4d;color:#fff;">U redu</button>
            </div>
          </div>


          <button type="button" id="pk-worker-end" style="display:none;width:100%;cursor:pointer;border:0;border-radius:999px;padding:18px;margin-top:28px;font-size:19px;font-weight:600;background:var(--ink,#2a201a);color:#fff;">Izloguj se</button>
        </div>
      </section>
    </main>

    <script src="<?php echo esc_url(get_template_directory_uri() . '/assets/js/html5-qrcode.min.js'); ?>"></script>
    <script>
    (function(){
      var AJAX=<?php echo wp_json_encode($ajax); ?>, HAS_STAFF=<?php echo dry65_pk_staff_all() ? 'true' : 'false'; ?>;
      <?php $start = preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash(is_string($_GET['kod'] ?? null) ? $_GET['kod'] : '')); ?>
      var START_CODE=<?php echo wp_json_encode(substr($start, 0, 20)); ?>; // kartica otvorena kamerom telefona
      var pkTitle=document.getElementById('pk-title');
      var pinGate=document.getElementById('pk-pin-gate'), pinInput=document.getElementById('pk-pin-input'),
          pinStatus=document.getElementById('pk-pin-status'), pinGo=document.getElementById('pk-pin-go'),
          workerBar=document.getElementById('pk-worker-bar'), workerName=document.getElementById('pk-worker-name'),
          workerEnd=document.getElementById('pk-worker-end');
      var WORKER_PIN='', WORKER_NAME=''; // skener: uvek sveža prijava pri ulasku (ne pamti prethodnog)
      var statusEl=document.getElementById('pk-scan-status'),
          startBtn=document.getElementById('pk-scan-start'),
          box=document.getElementById('pk-scan-box'),
          result=document.getElementById('pk-scan-result'),
          resPlan=document.getElementById('pk-res-plan'), resName=document.getElementById('pk-res-name'),
          resPunch=document.getElementById('pk-res-punch'), resHint=document.getElementById('pk-res-hint');
      var STAMP_URL=<?php echo wp_json_encode(dry65_pk_stamp_url()); ?>;

      var viaPhone=false; // kartica otvorena kamerom telefona
      var scanning=false, current=null, hintTimer=null, html5qr=null, starting=false;

      function post(mode, code, act, extra){
        var fd=new FormData();
        fd.append('action','dry65_pk_scan');
        fd.append('mode',mode); fd.append('code',code);
        if(act) fd.append('act',act);
        if(extra) for(var k in extra) fd.append(k, extra[k]);
        if(WORKER_PIN) fd.append('pin',WORKER_PIN);
        return fetch(AJAX,{method:'POST',body:fd,credentials:'same-origin'})
          .then(function(r){return r.json().then(function(j){return {ok:r.ok, j:j};});});
      }

      function escapeHtml(s){ var d=document.createElement('div'); d.textContent=(s==null?'':s); return d.innerHTML; }
      function stampImg(){ return '<img src="'+STAMP_URL+'" alt="">'; }

      function showStatus(t){ statusEl.textContent=t; }

      function renderPunch(state){
        current=state;
        box.style.display='none'; statusEl.style.display='none'; startBtn.style.display='none';
        result.style.display='';
        if(!viaPhone){ startBtn.textContent='Skeniraj'; startBtn.style.display=''; }
        resPlan.textContent=state.plan;
        resName.textContent=state.name;
        if(state.type==='b2b'){ renderB2b(state); return; }
        if(state.type!=='paket'){
          var h2='<p class="muted" style="margin:0 0 12px;">Vaučer: '+escapeHtml(state.text)+'</p>';
          if(!state.expired && state.balance>0){
            h2+='<div style="display:grid;gap:10px;width:100%;max-width:280px;">'
              +'<input id="pk-v-amount" type="number" min="1" max="'+state.balance+'" step="1" inputmode="numeric" placeholder="Iznos za skidanje (din)" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:18px;text-align:center;">'
              +'<input id="pk-v-note" type="text" placeholder="Napomena (opciono)" style="width:100%;box-sizing:border-box;padding:10px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:15px;">'
              +'<button type="button" id="pk-v-go" style="cursor:pointer;border:0;border-radius:999px;padding:12px 26px;font-size:15px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Skini iznos</button>'
              +'</div>';
          }
          resPunch.innerHTML=h2;
          resHint.textContent=state.expired?'Kartica je istekla, skidanje onemogućeno.':(state.balance<=0?'Vaučer je potrošen.':'');
          return;
        }
        var lock=!!state.expired, h='';
        for(var i=0;i<state.initial;i++){
          var on=i<state.used, dis=on||lock;
          h+='<button type="button" class="pk-dot'+(on?' on':'')+'" data-act="feniranje"'+(dis?' disabled':'')+'>'+(on?stampImg():'')+'</button>';
        }
        if(state.reward){
          var bon=!!state.reward_used, dib=bon||lock;
          h+='<span class="pk-plus">+</span>';
          h+='<button type="button" class="pk-dot pk-bonus'+(bon?' on':'')+'" data-act="tretman"'+(dib?' disabled':'')+' title="'+escapeHtml(state.reward)+'">'+(bon?stampImg():'<img src="'+state.bonus_icon+'" alt="" style="max-width:64%;max-height:64%;">')+'</button>';
        }
        resPunch.innerHTML=h;
        if(lock) resHint.textContent='Kartica je istekla — skidanje onemogućeno.';
        else if(state.balance<=0 && (!state.reward||state.reward_used)) resHint.textContent='Sve iskorišćeno.';
        else resHint.textContent='Klik na krug će poništiti jedno feniranje, klik na tretman će poništiti tretman.';
      }

      function renderB2b(state){
        var pill='cursor:pointer;border:0;border-radius:999px;padding:12px 26px;font-size:15px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;';
        var h='<p class="muted" style="margin:0 0 12px;width:100%;">'+escapeHtml(state.text)+'</p>';
        if(!state.blocked){
          h+='<div style="display:grid;gap:10px;width:100%;max-width:280px;">';
          if(state.model==='vauceri'){
            h+='<input id="pk-v-amount" type="number" min="1" max="'+state.balance+'" step="1" inputmode="numeric" placeholder="Iznos za skidanje (din)" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:18px;text-align:center;">'
              +'<button type="button" id="pk-v-go" style="'+pill+'">Skini iznos</button>';
          } else {
            h+='<button type="button" id="pk-b2b-go" style="'+pill+'">'+(state.model==='sufinansiranje'?'Zabeleži feniranje':'Skini 1 feniranje')+'</button>';
          }
          h+='</div>';
        }
        resPunch.innerHTML=h;
        resHint.textContent=state.blocked||state.info||'';
      }

      var cfBox=document.getElementById('pk-confirm'), cfYes=document.getElementById('pk-confirm-yes'),
          cfNo=document.getElementById('pk-confirm-no'), cfSheet=document.getElementById('pk-confirm-sheet'), cfAction=null, cfClock=null;
      function cfTick(){
        var d=new Date(), tz={timeZone:'Europe/Belgrade'};
        document.getElementById('pk-confirm-time').textContent=d.toLocaleTimeString('sr-Latn-RS',Object.assign({hour:'2-digit',minute:'2-digit',hourCycle:'h23'},tz));
        document.getElementById('pk-confirm-date').textContent=d.toLocaleDateString('sr-Latn-RS',Object.assign({weekday:'long',day:'numeric',month:'long',year:'numeric'},tz));
      }
      function askConfirm(title, action){
        if(!current) return;
        document.getElementById('pk-confirm-title').textContent=title;
        document.getElementById('pk-confirm-name').textContent=current.name;
        document.getElementById('pk-confirm-plan').textContent=current.plan;
        cfAction=action; cfTick(); clearInterval(cfClock); cfClock=setInterval(cfTick,1000);
        cfBox.style.display='flex';
        cfSheet.offsetHeight; cfSheet.style.transform='translateY(0)'; // podigni sa dna
        cfNo.focus({preventScroll:true}); // fokus na „Otkaži": slučajan Enter ne skida
      }
      function closeConfirm(){ cfAction=null; clearInterval(cfClock); cfBox.style.display='none'; cfSheet.style.transform='translateY(100%)'; }
      cfYes.addEventListener('click', function(){ var a=cfAction; closeConfirm(); if(a) a(); });
      cfNo.addEventListener('click', closeConfirm);
      cfBox.addEventListener('click', function(e){ if(e.target===cfBox) closeConfirm(); });
      document.addEventListener('keydown', function(e){ if(e.key==='Escape') closeConfirm(); });

      var okBox=document.getElementById('pk-success');
      function showSuccess(state, act){
        document.getElementById('pk-success-title').textContent= act==='iznos' ? 'Uspešno ste skinuli iznos' : 'Uspešno ste dodali pečate';
        document.getElementById('pk-success-name').textContent=state.name;
        document.getElementById('pk-success-text').textContent=state.text;
        okBox.style.display='flex';
      }
      function closeSuccess(){ okBox.style.display='none'; }
      document.getElementById('pk-success-ok').addEventListener('click', closeSuccess);

      function needPin(res){
        if(!(res.j && res.j.data && res.j.data.need_pin)) return false;
        clearWorker(); pinStatus.textContent=res.j.data.msg||'Prijavi se PIN-om.'; showGate(); return true;
      }

      function stamp(dot, act, extra){
        if(!current) return;
        dot.setAttribute('disabled','');
        post('spend', current.code, act, extra).then(function(res){
          if(res.j && res.j.success){
            renderPunch(res.j.data);
            showSuccess(res.j.data, act);
            if(res.j.data.type==='b2b') resHint.textContent=res.j.data.model==='sufinansiranje'?'Feniranje zabeleženo.':'Skinuto.';
          }
          else if(needPin(res)){}
          else { dot.removeAttribute('disabled'); alert((res.j && res.j.data && res.j.data.msg) || 'Nije uspelo.'); if(res.j&&res.j.data&&res.j.data.state) renderPunch(res.j.data.state); }
        }).catch(function(){ dot.removeAttribute('disabled'); alert('Greška u vezi.'); });
      }
      resPunch.addEventListener('click', function(e){
        var go=e.target && e.target.closest ? e.target.closest('#pk-v-go') : null;
        if(go){
          if(go.hasAttribute('disabled') || !current) return;
          var amount=parseInt(document.getElementById('pk-v-amount').value,10)||0;
          if(amount<1){ alert('Unesi iznos.'); return; }
          amount=Math.min(amount, current.balance);
          var noteEl=document.getElementById('pk-v-note'), note=noteEl?noteEl.value:''; // B2B vaučer nema napomenu
          askConfirm('Skini '+amount.toLocaleString('sr-Latn-RS')+' din?', function(){ stamp(go, 'iznos', {amount:amount, note:note}); });
          return;
        }
        var one=e.target && e.target.closest ? e.target.closest('#pk-b2b-go') : null;
        if(one){
          if(one.hasAttribute('disabled') || !current) return;
          askConfirm(current.model==='sufinansiranje'?'Zabeleži feniranje?':'Skini 1 feniranje?', function(){ stamp(one, 'b2b'); });
          return;
        }
        var dot=e.target && e.target.closest ? e.target.closest('.pk-dot') : null;
        if(!dot || dot.classList.contains('on') || dot.hasAttribute('disabled')) return;
        var act=dot.getAttribute('data-act');
        askConfirm(act==='tretman' ? 'Iskoristi gratis tretman: '+current.reward+'?' : 'Skini 1 pečat?', function(){ stamp(dot, act); });
      });

      function lookup(code){
        showStatus('Tražim…');
        post('lookup', code).then(function(res){
          if(res.j && res.j.success){ renderPunch(res.j.data); }
          else if(needPin(res)){}
          else { flash((res.j && res.j.data && res.j.data.msg) || 'Greška.'); resume(); }
        }).catch(function(){ flash('Greška u vezi.'); resume(); });
      }

      var flashTimer=null;
      function flash(msg){ showStatus(msg); if(flashTimer)clearTimeout(flashTimer); flashTimer=setTimeout(function(){ if(scanning)showStatus('Skeniram…'); },2500); }

      function resume(){
        current=null; viaPhone=false;
        result.style.display='none';
        box.style.display='';
        statusEl.style.display='';
        startCamera();
      }
      function found(data){
        if(!scanning) return;
        scanning=false;
        if(hintTimer)clearTimeout(hintTimer);
        stopCamera();
        lookup(data);
      }

      function startCamera(){
        startBtn.style.display='none'; startBtn.textContent='Uključi kameru';
        if(!window.Html5Qrcode){ cameraFailed('Čitač nije učitan.'); return; }
        if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){ cameraFailed('Ovaj pregledač ne može da upali kameru.'); return; }
        if(scanning || starting) return;
        starting=true;
        showStatus('Pokrećem kameru…');
        if(!html5qr){ try { html5qr=new Html5Qrcode('pk-reader', {verbose:false}); } catch(e){ starting=false; cameraFailed('Greška pri pokretanju kamere.'); return; } }
        // Bez fiksnog qrbox-a: skeniraj veliki centralni deo kadra (bez aspectRatio da ne treperi).
        var cfg={ fps:10, qrbox:function(vw,vh){ var m=Math.floor(Math.min(vw,vh)*0.92); return {width:m,height:m}; } };
        var watchdog=setTimeout(function(){
          if(!starting) return;
          starting=false;
          cameraFailed('Kamera ne odgovara na ovom pregledaču.');
          try { if(html5qr && typeof html5qr.stop==='function') html5qr.stop().catch(function(){}); } catch(e){}
        }, 9000);
        html5qr.start({facingMode:'environment', width:{ideal:1920}, height:{ideal:1080}}, cfg,
          function(text){ found(text); },
          function(){ /* nema QR u frejmu — normalno, ignoriši */ }
        ).then(function(){
          clearTimeout(watchdog);
          starting=false; scanning=true;
          if(pinGate.style.display!=='none'){ stopCamera(); return; } // PIN odbijen dok se kamera palila
          showStatus('Skeniram… uperi u QR');
          if(hintTimer)clearTimeout(hintTimer);
          hintTimer=setTimeout(function(){ if(scanning) showStatus('Ako ne čita: priđi bliže i dobro osvetli QR.'); },8000);
        }).catch(function(err){
          clearTimeout(watchdog);
          starting=false;
          var name=(err && (err.name||err.message)) ? (err.name||err.message) : (''+err), m;
          if(location.protocol!=='https:' && location.hostname!=='localhost') m='Kamera radi samo preko https://.';
          else if(/NotAllowed|Permission|Denied/i.test(name)) m='Nema dozvole za kameru. Uključi je za ovaj sajt u podešavanjima pregledača.';
          else if(/NotFound|Overconstrained|NotReadable|Track|Starting/i.test(name)) m='Kamera zauzeta/nedostupna ('+name+'). Zatvori druge aplikacije sa kamerom.';
          else m='Kamera greška: '+name+'.';
          cameraFailed(m);
        });
      }
      startBtn.addEventListener('click', resume);

      function stopCamera(){
        scanning=false;
        if(hintTimer) clearTimeout(hintTimer);
        if(html5qr){
          try {
            if(typeof html5qr.getState==='function' && html5qr.getState()===2){ // 2 = SCANNING
              html5qr.stop().then(function(){ try{html5qr.clear();}catch(e){} }).catch(function(){});
            }
          } catch(e){}
        }
      }
      function clearWorker(){ WORKER_PIN=''; WORKER_NAME=''; }
      function showGate(){
        closeConfirm(); closeSuccess(); viaPhone=false;
        pinGate.style.display=''; pkTitle.style.display='';
        workerBar.style.display='none'; workerEnd.style.display='none';
        box.style.display='none'; statusEl.style.display='none'; startBtn.style.display='none';
        result.style.display='none';
        stopCamera();
        setTimeout(function(){ pinInput.value=''; try{ pinInput.focus(); }catch(e){} }, 50);
      }
      // Kad kamera u pregledaču ne radi: uputi na kameru telefona (ona vodi pravo na /skener).
      function cameraFailed(msg){
        showStatus(msg+' Skeniraj QR kamerom telefona.');
        startBtn.style.display='';
      }
      function pinSubmit(){
        var p=(pinInput.value||'').replace(/\D/g,'');
        if(p.length<4){ pinInput.focus(); return; }
        pinGo.disabled=true;
        // Prvo šaljemo PIN, pa tek onda palimo kameru: prijava ne sme da zavisi od kamere.
        var fd=new FormData(); fd.append('action','dry65_pk_pin'); fd.append('pin',p);
        fetch(AJAX,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
          pinGo.disabled=false;
          if(j && j.success){
            WORKER_PIN=p; WORKER_NAME=j.data.name;
            pinStatus.textContent=''; workerBar.style.display='flex'; workerEnd.style.display='block'; workerName.textContent=WORKER_NAME;
            if(START_CODE){
              var c=START_CODE; START_CODE=''; viaPhone=true;
              pinGate.style.display='none'; pkTitle.style.display='none'; statusEl.style.display='';
              lookup(c);
            }
          } else {
            clearWorker();
            pinStatus.textContent=(j&&j.data&&j.data.msg)||'Pogrešan PIN.'; pinInput.value='';
            showGate();
          }
        }).catch(function(){ pinGo.disabled=false; clearWorker(); pinStatus.textContent='Greška u vezi.'; showGate(); });

        if(START_CODE){ pinStatus.textContent='Proveravam…'; return; } // kartica je već poznata, kamera ne treba
        pinStatus.textContent='Proveravam…';
        // Kameru palimo u okviru istog tapa (iPhone traži gesture), dok se PIN proverava.
        pinGate.style.display='none'; pkTitle.style.display='none';
        box.style.display=''; statusEl.style.display='';
       
        WORKER_PIN=p; // ako kamera pročita QR pre odgovora, zahtev već nosi PIN (server ga proverava)
        try { startCamera(); } catch(e){ starting=false; cameraFailed('Kamera nije krenula.'); }
      }
      pinGo.addEventListener('click', pinSubmit);
      pinInput.addEventListener('keydown', function(e){ if(e.key==='Enter'){ e.preventDefault(); pinSubmit(); } });
      workerEnd.addEventListener('click', function(){ clearWorker(); showGate(); });

      // Init: uvek PIN kapija.
      showGate();
      if(!HAS_STAFF){ pinStatus.textContent='Nijedan PIN nije podešen. Dodaj radnice u wp-adminu.'; pinGo.disabled=true; }
    })();
    </script>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* ============================================================
   REGISTRACIJA — /registracija: Google ili ime+telefon+email+lozinka+DOB
   Pravi WP nalog + kupca (povezan), loguje i vodi na /moja-kartica.
   DOB (opciono) = poklon feniranje za rođendan.
   ============================================================ */
add_action('template_redirect', function () {
    if (!get_query_var('dry65_registracija')) return;
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 registracija');
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    $logo = get_template_directory_uri() . '/assets/logo.svg';

    if (is_user_logged_in()) { wp_safe_redirect(home_url('/moja-kartica/')); exit; }

    $errors = [];
    $vals = ['name' => '', 'phone' => '', 'email' => '', 'dob' => '', 'dob_day' => '', 'dob_month' => '', 'dob_year' => ''];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['dry65_reg_nonce']) && wp_verify_nonce($_POST['dry65_reg_nonce'], 'dry65_registracija')) {
        $hp = trim((string) ($_POST['website'] ?? ''));
        $vals['name']  = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $vals['phone'] = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
        $vals['email'] = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $dd = (int) ($_POST['dob_day'] ?? 0); $dm = (int) ($_POST['dob_month'] ?? 0); $dy = (int) ($_POST['dob_year'] ?? 0);
        $vals['dob_day'] = $dd ?: ''; $vals['dob_month'] = $dm ?: ''; $vals['dob_year'] = $dy ?: '';
        $vals['dob'] = dry65_pk_dob_from_parts($dd, $dm, $dy);
        $pass          = (string) ($_POST['pwd'] ?? '');
        if ($hp === '') {
            if ($vals['name'] === '')      $errors[] = 'Unesi ime i prezime.';
            if ($vals['phone'] === '')     $errors[] = 'Unesi broj telefona.';
            if (!is_email($vals['email'])) $errors[] = 'Unesi ispravan email.';
            if (strlen($pass) < 6)         $errors[] = 'Lozinka mora imati bar 6 karaktera.';
            if (($dd || $dm || $dy) && $vals['dob'] === '') $errors[] = 'Datum rođenja: proveri dan, mesec i godinu.';
            if (!$errors && email_exists($vals['email'])) $errors[] = 'Nalog sa tim emailom već postoji — <a href="' . esc_url(home_url('/login/')) . '">prijavi se</a>.';
            if (!$errors) {
                $uid = wp_insert_user([
                    'user_login'   => $vals['email'],
                    'user_email'   => $vals['email'],
                    'user_pass'    => $pass,
                    'display_name' => $vals['name'],
                    'first_name'   => $vals['name'],
                    'role'         => 'subscriber',
                ]);
                if (is_wp_error($uid)) {
                    $errors[] = 'Registracija nije uspela. Pokušaj ponovo.';
                } else {
                    $cid = dry65_pk_customer_get_or_create($vals['name'], $vals['phone'], $vals['email'], 'web');
                    if ($cid) {
                        dry65_pk_link_wp_user($cid, $uid);
                        if ($vals['dob'] !== '') {
                            global $wpdb;
                            $wpdb->update(dry65_pk_cust_table(), ['dob' => $vals['dob']], ['id' => (int) $cid], ['%s'], ['%d']);
                        }
                    }
                    wp_set_current_user($uid);
                    wp_set_auth_cookie($uid, true);
                    wp_safe_redirect(home_url('/moja-kartica/')); exit;
                }
            }
        }
    }

    status_header(200);
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:44px 16px;">
      <div style="max-width:420px;margin:0 auto;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:32px;width:auto;margin:0 auto 22px;display:block;">
        <?php echo dry65_pk_membership_kicker(); ?>
        <h1 class="display" style="text-align:center;text-transform:none;font-size:clamp(28px,5vw,40px);margin:0 0 20px;">Dry65 Club</h1>

        <div style="text-align:center;"><?php echo dry65_pk_google_btn(home_url('/moja-kartica/')); ?></div>
        <div style="display:flex;align-items:center;gap:10px;color:var(--muted);margin:18px 0;font-size:13px;">
          <span style="flex:1;height:1px;background:var(--sage-line,#ddd);"></span> ili <span style="flex:1;height:1px;background:var(--sage-line,#ddd);"></span>
        </div>

        <?php if ($errors): ?>
        <div style="background:#fff3f3;border:1px solid #e0b4b4;border-radius:12px;padding:12px 16px;margin:0 0 16px;">
          <?php foreach ($errors as $e): ?><p style="margin:4px 0;color:#a00;"><?php echo wp_kses($e, ['a' => ['href' => []]]); ?></p><?php endforeach; ?>
        </div>
        <?php endif; ?>

        <form method="post" style="display:grid;gap:12px;">
          <label style="font-size:14px;">Ime i prezime
            <input type="text" name="name" required value="<?php echo esc_attr($vals['name']); ?>" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <label style="font-size:14px;">Telefon
            <input type="tel" name="phone" required value="<?php echo esc_attr($vals['phone']); ?>" placeholder="06X XXX XXXX" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <label style="font-size:14px;">Email
            <input type="email" name="email" required value="<?php echo esc_attr($vals['email']); ?>" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <label style="font-size:14px;">Lozinka
            <input type="password" name="pwd" required minlength="6" autocomplete="new-password" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <?php echo dry65_pk_dob_field_html($vals['dob_day'], $vals['dob_month'], $vals['dob_year']); ?>
          <div style="position:absolute;left:-9999px;" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
          <?php wp_nonce_field('dry65_registracija', 'dry65_reg_nonce'); ?>
          <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:13px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Registruj se</button>
        </form>
        <p style="text-align:center;margin-top:16px;font-size:14px;">Imaš nalog? <a href="<?php echo esc_url(home_url('/login/')); ?>"><strong>Prijavi se</strong></a></p>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* ============================================================
   MOJA KARTICA — kupac (WP nalog) vidi svoju aktivnu karticu
   ============================================================ */

/* Aktivan paket kupca: nije istekao i (ima feniranja ILI dostupan tretman). Najnoviji. */
function dry65_pk_customer_active_account($customer_id) {
    $accs = dry65_pk_customer_accounts($customer_id);
    foreach ($accs as $a) {
        if ($a->type === 'paket' && !dry65_pk_is_expired($a) && ((int) $a->balance > 0 || dry65_pk_reward_available($a))) return $a;
    }
    foreach ($accs as $a) { if (!dry65_pk_is_expired($a)) return $a; } // fallback: bilo koji nenistekli
    return null;
}

/* Poveži WP korisnika sa kupcem (samo ako je slobodan). Vrati true/false. */
function dry65_pk_link_wp_user($customer_id, $uid) {
    global $wpdb;
    $c = dry65_pk_customer_get($customer_id);
    if (!$c) return false;
    if ((int) $c->wp_user_id === (int) $uid) return true;
    if ((int) $c->wp_user_id !== 0) return false; // već povezan sa drugim nalogom
    $wpdb->update(dry65_pk_cust_table(), ['wp_user_id' => (int) $uid], ['id' => (int) $customer_id], ['%d'], ['%d']);
    return true;
}

/* Posle logina: kupce (bez edit_posts) vodi na /moja-kartica; osoblje ostaje kako jeste. */
add_filter('login_redirect', function ($redirect_to, $requested, $user) {
    if ($user instanceof WP_User && !user_can($user, DRY65_PK_CAP)) {
        return home_url('/moja-kartica/');
    }
    return $redirect_to;
}, 20, 3);

add_action('template_redirect', function () {
    if (!get_query_var('dry65_moja')) return;
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 moja kartica');
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    $logo = get_template_directory_uri() . '/assets/logo.svg';

    global $wpdb;
    // Nije ulogovan -> na /login
    if (!is_user_logged_in()) {
        wp_safe_redirect(home_url('/login/')); exit;
    }

    $uid  = get_current_user_id();
    $u    = wp_get_current_user();
    $cust = dry65_pk_customer_by_wp_user($uid);

    // Auto-poveži po emailu WP naloga (ako salon ima taj email na kupcu)
    if (!$cust && $u && is_email($u->user_email)) {
        global $wpdb;
        $byemail = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . dry65_pk_cust_table() . " WHERE email = %s AND (wp_user_id = 0 OR wp_user_id = %d) LIMIT 1",
            $u->user_email, $uid
        ));
        if ($byemail && dry65_pk_link_wp_user($byemail->id, $uid)) $cust = dry65_pk_customer_get($byemail->id);
    }

    // Obrada unosa telefona
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['dry65_moja_nonce']) && wp_verify_nonce($_POST['dry65_moja_nonce'], 'dry65_moja')) {
        $phone = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
        $dob   = dry65_pk_dob_from_parts($_POST['dob_day'] ?? 0, $_POST['dob_month'] ?? 0, $_POST['dob_year'] ?? 0);
        $found = dry65_pk_customer_by_phone($phone);
        if ($found) {
            if (dry65_pk_link_wp_user($found->id, $uid)) $cust = dry65_pk_customer_get($found->id);
            else $err = 'Taj broj je već povezan sa drugim nalogom. Javi se salonu.';
        } else {
            $cid = dry65_pk_customer_get_or_create($u->display_name ?: '', $phone, $u->user_email ?? '', 'web');
            if ($cid && dry65_pk_link_wp_user($cid, $uid)) $cust = dry65_pk_customer_get($cid);
        }
        if ($cust && $dob !== '' && empty($cust->dob)) {
            $wpdb->update(dry65_pk_cust_table(), ['dob' => $dob], ['id' => (int) $cust->id], ['%s'], ['%d']);
        }
    }

    status_header(200);

    // Povezan + ima aktivnu karticu -> na karticu
    if ($cust) {
        $active = dry65_pk_customer_active_account($cust->id);
        if ($active) { wp_redirect(dry65_pk_card_url($active->code)); exit; }
    }

    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:44px 16px;">
      <div style="max-width:420px;margin:0 auto;text-align:center;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:30px;width:auto;margin:0 auto 22px;display:block;">
        <?php if (!$cust): ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Poslednji korak</h1>
          <p style="margin:12px 0 18px;font-size:16px;line-height:1.5;">Unesi broj telefona da nađemo tvoju karticu.</p>
          <?php if ($err): ?><p style="color:#a00;margin:0 0 12px;"><?php echo esc_html($err); ?></p><?php endif; ?>
          <form method="post" style="display:grid;gap:12px;max-width:320px;margin:0 auto;text-align:left;">
            <input type="tel" name="phone" required placeholder="06X XXX XXXX" style="padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;text-align:center;">
            <?php echo dry65_pk_dob_field_html(); ?>
            <?php wp_nonce_field('dry65_moja', 'dry65_moja_nonce'); ?>
            <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:12px 28px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Pronađi karticu</button>
          </form>
        <?php else: ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Hvala<?php echo $cust->name ? ', ' . esc_html($cust->name) : ' na registraciji'; ?>!</h1>
          <p class="lead" style="margin:12px 0 6px;">Sada ste deo Dry65 kluba.</p>
          <p style="margin:0 0 16px;font-size:15px;line-height:1.55;">Registracijom otvarate vrata brojnim pogodnostima. Evo šta vas čeka:</p>
          <ul style="list-style:none;padding:0;margin:0 auto 20px;text-align:left;display:inline-block;font-size:15px;line-height:2;">
            <li style="position:relative;padding-left:26px;"><span style="position:absolute;left:0;color:var(--clay,#b07a5a);font-weight:700;">✓</span>Pečat uz svako feniranje</li>
            <li style="position:relative;padding-left:26px;"><span style="position:absolute;left:0;color:var(--clay,#b07a5a);font-weight:700;">✓</span>Poklon tretman na dar</li>
            <li style="position:relative;padding-left:26px;"><span style="position:absolute;left:0;color:var(--clay,#b07a5a);font-weight:700;">✓</span>Kartica uvek uz vas, u telefonu</li>
          </ul>
          <p class="muted" style="font-size:14px;">Svratite u salon da vam otvorimo prvi paket, pa će se ovde pojaviti vaša kartica sa pečatima.</p>
        <?php endif; ?>
        <p style="margin-top:20px;font-size:13px;"><a href="<?php echo esc_url(wp_logout_url(home_url('/moja-kartica/'))); ?>">Odjavi se</a></p>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* ============================================================
   /login — brendirana prijava (Google + email/lozinka), bez wp-login.php
   ============================================================ */
add_action('template_redirect', function () {
    if (!get_query_var('dry65_login')) return;
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 login');
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    $logo = get_template_directory_uri() . '/assets/logo.svg';

    if (is_user_logged_in()) {
        wp_safe_redirect(current_user_can(DRY65_PK_CAP) ? admin_url() : home_url('/moja-kartica/')); exit;
    }

    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['dry65_login_nonce']) && wp_verify_nonce($_POST['dry65_login_nonce'], 'dry65_login')) {
        $user = wp_signon([
            'user_login'    => sanitize_text_field(wp_unslash($_POST['log'] ?? '')),
            'user_password' => (string) ($_POST['pwd'] ?? ''),
            'remember'      => true,
        ], is_ssl());
        if (is_wp_error($user)) $err = 'Pogrešan email ili lozinka.';
        else { wp_safe_redirect(user_can($user, DRY65_PK_CAP) ? admin_url() : home_url('/moja-kartica/')); exit; }
    }

    status_header(200);
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:44px 16px;">
      <div style="max-width:400px;margin:0 auto;text-align:center;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:32px;width:auto;margin:0 auto 26px;display:block;">
        <?php echo dry65_pk_membership_kicker(); ?>
        <h1 class="display caps" style="font-size:clamp(26px,4vw,38px);margin:2px 0 22px;">Login</h1>

        <?php echo dry65_pk_google_btn(home_url('/moja-kartica/')); ?>

        <div style="display:flex;align-items:center;gap:10px;color:var(--muted);margin:20px 0;font-size:13px;">
          <span style="flex:1;height:1px;background:var(--sage-line,#ddd);"></span> ili <span style="flex:1;height:1px;background:var(--sage-line,#ddd);"></span>
        </div>

        <?php if ($err): ?><p style="color:#a00;margin:0 0 12px;"><?php echo esc_html($err); ?></p><?php endif; ?>
        <form method="post" style="display:grid;gap:12px;text-align:left;">
          <label style="font-size:14px;">Email
            <input type="text" name="log" required autocomplete="username" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <label style="font-size:14px;">Lozinka
            <input type="password" name="pwd" required autocomplete="current-password" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
          </label>
          <?php wp_nonce_field('dry65_login', 'dry65_login_nonce'); ?>
          <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:13px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Prijavi se</button>
        </form>
        <p style="margin-top:16px;font-size:14px;">Nemaš nalog? <a href="<?php echo esc_url(home_url('/registracija/')); ?>"><strong>Registruj se</strong></a></p>
        <p style="margin-top:8px;font-size:13px;"><a href="<?php echo esc_url(home_url('/zaboravljena-lozinka/')); ?>">Zaboravljena lozinka?</a></p>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* Golu wp-login.php formu preusmeri na /login (ostavi OAuth callback, logout, lostpassword, POST). */
add_action('login_init', function () {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (isset($_GET['loginSocial']))                      return; // Nextend OAuth
    if (isset($_GET['interim-login']))                    return;
    if (!empty($_GET['action']) && $_GET['action'] !== 'login') return; // logout/lostpassword/rp/register…
    if (is_user_logged_in())                              return;
    wp_safe_redirect(home_url('/login/'));
    exit;
});

/* ============================================================
   PRAVNE STRANE — /privacy i /terms (za Dry65 Club / Google prijavu)
   ============================================================ */
function dry65_pk_legal_page($title, $body_html) {
    status_header(200);
    add_filter('show_admin_bar', '__return_false');
    dry65_pk_bare_head();
    $logo = get_template_directory_uri() . '/assets/logo.svg';
    ?>
    <main class="page-enter" style="min-height:100vh;padding:40px 18px calc(50px + env(safe-area-inset-bottom));">
      <div style="max-width:680px;margin:0 auto;">
        <a href="<?php echo esc_url(home_url('/')); ?>"><img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:28px;width:auto;display:block;margin:0 auto 26px;"></a>
        <h1 class="display caps" style="font-size:clamp(28px,4vw,40px);"><?php echo esc_html($title); ?></h1>
        <p class="muted" style="font-size:13px;margin:6px 0 22px;">Poslednje ažuriranje: <?php echo esc_html(date_i18n('d.m.Y.')); ?></p>
        <div style="font-size:15.5px;line-height:1.7;">
          <?php echo $body_html; /* interni, bezbedan HTML */ ?>
        </div>
        <p class="muted" style="margin-top:30px;font-size:13px;">Dry65, West 65, Novi Beograd · <a href="mailto:office@dry65.com">office@dry65.com</a></p>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
}

add_action('template_redirect', function () {
    if (!get_query_var('dry65_privacy')) return;
    $b = '';
    $b .= '<p>Ova politika objašnjava koje podatke Dry65 („mi") prikuplja u okviru <strong>Dry65 Club</strong> programa i kako ih koristimo. Ukratko: podatke koristimo <strong>isključivo za potrebe salona</strong> — vođenje tvojih paketa i pečata, obaveštenja i nagrade. Ne prodajemo ih i ne delimo trećim stranama u marketinške svrhe.</p>';
    $b .= '<h2>Koje podatke prikupljamo</h2><ul><li>Ime i prezime</li><li>Broj telefona</li><li>Email adresa</li><li>Datum rođenja (opciono — za poklon feniranje za rođendan)</li><li>Evidencija tvojih paketa, pečata (feniranja) i tretmana u salonu</li></ul>';
    $b .= '<p>Ako se prijaviš preko Google naloga, od Google-a preuzimamo samo <strong>ime i email</strong>, i to samo radi prijave.</p>';
    $b .= '<h2>Zašto ih koristimo</h2><ul><li>Da vodimo evidenciju tvojih paketa i pečata i da ih vidiš na svom nalogu</li><li>Da te obavestimo o stanju, isteku ili nagradama</li><li>Da ti damo nagrade (npr. poklon feniranje za rođendan)</li></ul>';
    $b .= '<h2>Deljenje podataka</h2><p>Ne prodajemo tvoje podatke i ne delimo ih trećim stranama radi marketinga. Koristimo pouzdane servise (npr. hosting i Google prijava) samo koliko je neophodno da usluga radi.</p>';
    $b .= '<h2>Obaveštenja</h2><p>Ako ti šaljemo obaveštenja, <strong>možeš da se odjaviš u svakom trenutku</strong> — putem linka za odjavu u poruci ili javljanjem na office@dry65.com.</p>';
    $b .= '<h2>Čuvanje i brisanje</h2><p>Podatke čuvamo dok si član kluba. U svakom trenutku možeš tražiti uvid, ispravku ili brisanje svojih podataka na <a href="mailto:office@dry65.com">office@dry65.com</a>.</p>';
    $b .= '<h2>Kolačići</h2><p>Koristimo neophodne kolačiće da bi prijava i nalog radili. Ne koristimo ih za profilisanje ni oglašavanje.</p>';
    $b .= '<h2>Izmene</h2><p>Politiku možemo povremeno ažurirati; važeća verzija je uvek na ovoj strani, sa datumom ažuriranja.</p>';
    $b .= '<h2>Kontakt</h2><p>Za sva pitanja o podacima: <a href="mailto:office@dry65.com">office@dry65.com</a>.</p>';
    dry65_pk_legal_page('Politika privatnosti', $b);
});

add_action('template_redirect', function () {
    if (!get_query_var('dry65_terms')) return;
    $b = '';
    $b .= '<p>Korišćenjem <strong>Dry65 Club</strong> naloga prihvataš ove uslove. Dry65 Club je program lojalnosti salona Dry65 (West 65, Novi Beograd).</p>';
    $b .= '<h2>Nalog</h2><p>Nalog praviš imenom, telefonom i emailom (ili preko Google-a). Odgovoran si za tačnost podataka i za čuvanje svoje lozinke. Jedan nalog je za jednu osobu.</p>';
    $b .= '<h2>Paketi i pečati</h2><p>Paketi, pečati (feniranja) i tretmani su <strong>evidencija usluga plaćenih u salonu</strong>. Nisu prenosivi, nemaju novčanu vrednost i ne mogu se zameniti za novac. Važe do roka naznačenog uz paket.</p>';
    $b .= '<h2>Nagrade</h2><p>Nagrade (npr. poklon feniranje za rođendan) dajemo na osnovu podataka koje uneseš i po pravilima salona. Salon zadržava pravo da menja ili ukine nagrade.</p>';
    $b .= '<h2>Povezivanje kartice</h2><p>Karticu povezujemo sa tvojim nalogom preko broja telefona koji uneseš. Unosi <strong>svoj</strong> broj — broj koji je već povezan sa drugim nalogom ne može se preuzeti.</p>';
    $b .= '<h2>Zloupotreba</h2><p>U slučaju zloupotrebe naloga ili pokušaja prevare, zadržavamo pravo da ukinemo nalog i pripadajuće pogodnosti.</p>';
    $b .= '<h2>Izmene uslova</h2><p>Uslove možemo menjati; nastavak korišćenja naloga znači prihvatanje izmena. Važeća verzija je na ovoj strani.</p>';
    $b .= '<h2>Kontakt</h2><p><a href="mailto:office@dry65.com">office@dry65.com</a></p>';
    dry65_pk_legal_page('Uslovi korišćenja', $b);
});

/* ============================================================
   ZABORAVLJENA LOZINKA — /zaboravljena-lozinka (zahtev) + /reset (nova)
   ============================================================ */
add_action('template_redirect', function () {
    if (!get_query_var('dry65_forgot')) return;
    nocache_headers();
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    if (is_user_logged_in()) { wp_safe_redirect(home_url('/moja-kartica/')); exit; }
    $logo = get_template_directory_uri() . '/assets/logo.svg';

    $sent = false; $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['dry65_forgot_nonce']) && wp_verify_nonce($_POST['dry65_forgot_nonce'], 'dry65_forgot')) {
        $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        if (!is_email($email)) {
            $err = 'Unesi ispravan email.';
        } else {
            $user = get_user_by('email', $email);
            if ($user) {
                $key = get_password_reset_key($user);
                if (!is_wp_error($key)) {
                    $link = home_url('/reset/?key=' . rawurlencode($key) . '&login=' . rawurlencode($user->user_login));
                    $from = 'office@dry65.com';
                    $set_from = function () use ($from) { return $from; };
                    $set_name = function () { return 'Dry65'; };
                    add_filter('wp_mail_from', $set_from);
                    add_filter('wp_mail_from_name', $set_name);
                    wp_mail($email, 'Dry65 — promena lozinke', implode("\n", [
                        'Poštovani,', '',
                        get_user_meta($user->ID, 'dry65_b2b_company_id', true) ? 'Zatražena je promena lozinke za Dry65 B2B panel vaše firme.' : 'Zatražena je promena lozinke za tvoj Dry65 Club nalog.',
                        'Klikni na link da postaviš novu lozinku:', $link, '',
                        'Ako nisi ti tražio/la ovo, samo ignoriši poruku.', '',
                        'Dry65, West 65, Novi Beograd.',
                    ]));
                    remove_filter('wp_mail_from', $set_from);
                    remove_filter('wp_mail_from_name', $set_name);
                }
            }
            $sent = true; // uvek isto (ne otkrivamo da li email postoji)
        }
    }

    status_header(200);
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:44px 16px;">
      <div style="max-width:400px;margin:0 auto;text-align:center;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:32px;width:auto;margin:0 auto 20px;display:block;">
        <?php echo dry65_pk_membership_kicker(); ?>
        <?php if ($sent): ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Proveri email</h1>
          <p class="lead" style="margin:12px 0 8px;">Ako postoji nalog sa tim emailom, poslali smo link za promenu lozinke.</p>
          <p class="muted" style="font-size:13px;">Ne vidiš poruku? Pogledaj i „Spam". <a href="<?php echo esc_url(home_url('/login/')); ?>">Nazad na prijavu</a></p>
        <?php else: ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Zaboravljena lozinka</h1>
          <p class="lead" style="margin:10px 0 20px;">Unesi email pa ti šaljemo link za novu lozinku.</p>
          <?php if ($err): ?><p style="color:#a00;margin:0 0 12px;"><?php echo esc_html($err); ?></p><?php endif; ?>
          <form method="post" style="display:grid;gap:12px;text-align:left;">
            <label style="font-size:14px;">Email
              <input type="email" name="email" required autocomplete="username" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
            </label>
            <?php wp_nonce_field('dry65_forgot', 'dry65_forgot_nonce'); ?>
            <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:13px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Pošalji link</button>
          </form>
          <p style="margin-top:16px;font-size:13px;"><a href="<?php echo esc_url(home_url('/login/')); ?>">Nazad na prijavu</a></p>
        <?php endif; ?>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
});

add_action('template_redirect', function () {
    if (!get_query_var('dry65_reset')) return;
    nocache_headers();
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    $logo = get_template_directory_uri() . '/assets/logo.svg';

    $key   = sanitize_text_field(wp_unslash($_REQUEST['key'] ?? ''));
    $login = sanitize_text_field(wp_unslash($_REQUEST['login'] ?? ''));
    $user  = check_password_reset_key($key, $login);
    $err = ''; $done = false;

    if (!is_wp_error($user) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['dry65_reset_nonce']) && wp_verify_nonce($_POST['dry65_reset_nonce'], 'dry65_reset')) {
        $p1 = (string) ($_POST['pwd'] ?? '');
        if (strlen($p1) < 6) $err = 'Lozinka mora imati bar 6 karaktera.';
        else { reset_password($user, $p1); $done = true; }
    }

    status_header(200);
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:44px 16px;">
      <div style="max-width:400px;margin:0 auto;text-align:center;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:32px;width:auto;margin:0 auto 26px;display:block;">
        <?php if ($done): ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Lozinka promenjena</h1>
          <p class="lead" style="margin:12px 0 18px;">Sad se možeš prijaviti novom lozinkom.</p>
          <?php $dest = (!is_wp_error($user) && $user && get_user_meta($user->ID, 'dry65_b2b_company_id', true)) ? home_url('/b2b/') : home_url('/login/'); // B2B firma ide na svoj panel ?>
          <a href="<?php echo esc_url($dest); ?>" style="display:inline-block;cursor:pointer;border-radius:999px;padding:12px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;text-decoration:none;">Prijavi se</a>
        <?php elseif (is_wp_error($user)): ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Link ne važi</h1>
          <p class="lead" style="margin:12px 0 18px;">Link za promenu lozinke je istekao ili je već iskorišćen.</p>
          <a href="<?php echo esc_url(home_url('/zaboravljena-lozinka/')); ?>" style="text-decoration:underline;">Zatraži novi link</a>
        <?php else: ?>
          <h1 class="display caps" style="font-size:clamp(24px,4vw,34px);">Nova lozinka</h1>
          <p class="lead" style="margin:10px 0 20px;">Postavi novu lozinku za svoj nalog.</p>
          <?php if ($err): ?><p style="color:#a00;margin:0 0 12px;"><?php echo esc_html($err); ?></p><?php endif; ?>
          <form method="post" style="display:grid;gap:12px;text-align:left;">
            <label style="font-size:14px;">Nova lozinka
              <input type="password" name="pwd" required minlength="6" autocomplete="new-password" style="width:100%;box-sizing:border-box;padding:12px 14px;border:1px solid var(--sage-line,#ccc);border-radius:12px;font-size:16px;">
            </label>
            <input type="hidden" name="key" value="<?php echo esc_attr($key); ?>">
            <input type="hidden" name="login" value="<?php echo esc_attr($login); ?>">
            <?php wp_nonce_field('dry65_reset', 'dry65_reset_nonce'); ?>
            <button type="submit" style="cursor:pointer;border:0;border-radius:999px;padding:13px 30px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Sačuvaj lozinku</button>
          </form>
        <?php endif; ?>
      </div>
    </main>
    <?php
    dry65_pk_bare_foot();
    exit;
});

/* ============================================================
   /kasa — front-end alat za radnice (bez wp-admina)
   ------------------------------------------------------------
   Ulogovan salonski telefon + PIN radnice (isti kao /skener).
   Radnica unese novog gosta (ili postojećeg po telefonu) i napravi
   mu karticu; onda gost tu skenira QR i doda u Wallet.
   ============================================================ */
add_action('admin_post_dry65_pk_kasa_create', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_kasa');
    $back = home_url('/kasa/');
    // PIN radnice (ako su radnice podešene, obavezan)
    $worker = dry65_pk_staff_verify($_POST['pin'] ?? '');
    if ($worker === '' && dry65_pk_staff_all()) { wp_safe_redirect(add_query_arg('pinreq', '1', $back)); exit; }

    $name    = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
    $phone   = sanitize_text_field(wp_unslash($_POST['phone'] ?? ''));
    $email   = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    $type    = (($_POST['type'] ?? 'paket') === 'vaucer') ? 'vaucer' : 'paket';
    $expires = sanitize_text_field($_POST['expires_at'] ?? '');
    if ($expires === '') $expires = dry65_pk_default_expiry();
    // Postojeći gost izabran iz pretrage -> veži na njega (bez duplikata). Inače nov po telefonu.
    $cid = (int) ($_POST['customer_id'] ?? 0);
    if ($cid > 0 && ($cust = dry65_pk_customer_get($cid))) {
        if ($name === '')  $name  = $cust->name;
        if ($phone === '') $phone = $cust->phone;
        if ($email === '') $email = $cust->email;
    } else {
        if ($phone === '' && $name === '') { wp_safe_redirect(add_query_arg('err', '1', $back)); exit; }
        $cid = dry65_pk_customer_get_or_create($name, $phone, $email, 'salon');
    }
    if ($type === 'vaucer') {
        $amount = max(1, (int) ($_POST['amount'] ?? 0));
        $id = dry65_pk_create($name, $phone, 'vaucer', $amount, $expires, '', '', '', $email, $cid);
    } else {
        $presets = dry65_pk_presets();
        $preset  = sanitize_key($_POST['preset'] ?? 'signature');
        $p = $presets[$preset] ?? $presets['signature'];
        $id = dry65_pk_create($name, $phone, 'paket', (int) $p['sessions'], $expires, '', $p['name'], $p['reward'], $email, $cid);
    }
    if (!$id) { wp_safe_redirect(add_query_arg('err', '1', $back)); exit; }

    // Gost je odmah iskoristio deo paketa (prekidači na formi, podrazumevano isključeni).
    if ($type === 'paket') {
        if (!empty($_POST['used_fen']))   dry65_pk_apply($id, -1, 'Feniranje', $worker, 'kasa');
        if (!empty($_POST['used_bonus'])) dry65_pk_use_reward($id, $worker, 'kasa');
    }

    $acc  = dry65_pk_get($id);
    wp_safe_redirect(add_query_arg(['done' => $acc->code], $back));
    exit;
});

/* /kasa: radnica šalje email sa karticom (dugme na ekranu posle pravljenja). */
add_action('admin_post_dry65_pk_kasa_email', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_die('Nemate dozvolu.');
    check_admin_referer('dry65_pk_kasa_email');
    $back = home_url('/kasa/');
    $acc  = dry65_pk_get_by_code(sanitize_text_field($_POST['code'] ?? ''));
    if (!$acc) { wp_safe_redirect($back); exit; }
    $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    if ($email && is_email($email) && $email !== $acc->email) {
        global $wpdb;
        $wpdb->update(dry65_pk_table(), ['email' => $email], ['id' => (int) $acc->id], ['%s'], ['%d']);
        if ((int) $acc->customer_id > 0) $wpdb->update(dry65_pk_cust_table(), ['email' => $email], ['id' => (int) $acc->customer_id], ['%s'], ['%d']);
        $acc->email = $email;
    }
    $ok = dry65_pk_send_email($acc);
    wp_safe_redirect(add_query_arg(['done' => $acc->code, 'mail' => $ok ? '1' : '0'], $back));
    exit;
});

/* Pretraga postojećih gostiju za /kasa (ime ili telefon). */
add_action('wp_ajax_dry65_pk_kasa_search', function () {
    if (!current_user_can(DRY65_PK_CAP)) wp_send_json_error([], 403);
    check_ajax_referer('dry65_pk_scan', 'nonce');
    $q = trim((string) ($_POST['q'] ?? ''));
    if (function_exists('mb_strlen') ? mb_strlen($q) < 2 : strlen($q) < 2) { wp_send_json_success(['items' => []]); }
    global $wpdb;
    $ct = dry65_pk_cust_table();
    $at = dry65_pk_table();
    $like = '%' . $wpdb->esc_like($q) . '%';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT c.id, c.name, c.phone, c.email,
                (SELECT COUNT(*) FROM $at a WHERE a.customer_id = c.id) AS pkgs
         FROM $ct c
         WHERE c.name LIKE %s OR c.phone LIKE %s
         ORDER BY c.name ASC LIMIT 8",
        $like, $like
    ));
    $items = [];
    foreach ((array) $rows as $r) {
        $items[] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'phone' => (string) $r->phone, 'email' => (string) $r->email, 'pkgs' => (int) $r->pkgs];
    }
    wp_send_json_success(['items' => $items]);
});

add_action('template_redirect', function () {
    if (!get_query_var('dry65_kasa')) return;
    if (!is_user_logged_in() || !current_user_can(DRY65_PK_CAP)) { auth_redirect(); exit; }
    nocache_headers();
    do_action('litespeed_control_set_nocache', 'dry65 kasa');
    add_filter('wp_robots', 'wp_robots_no_robots');
    add_filter('show_admin_bar', '__return_false');
    status_header(200);

    $done      = isset($_GET['done']) ? sanitize_text_field($_GET['done']) : '';
    $acc       = $done ? dry65_pk_get_by_code($done) : null;
    $has_staff = count(dry65_pk_staff_all()) > 0;
    $nonce     = wp_create_nonce('dry65_pk_scan');
    $ajax      = admin_url('admin-ajax.php');
    $logo      = get_template_directory_uri() . '/assets/logo.svg';
    dry65_pk_bare_head();
    ?>
    <main class="page-enter" style="min-height:100vh;padding:22px 16px calc(30px + env(safe-area-inset-bottom));">
      <div style="display:flex;justify-content:center;align-items:center;width:100%;margin:0 0 18px;">
        <img src="<?php echo esc_url($logo); ?>" alt="Dry65" style="height:40px;width:auto;">
      </div>
      <?php if (!$acc): ?>
      <div id="kasa-live-wrap" style="display:none;text-align:center;max-width:440px;margin:0 auto 20px;">
        <div id="kasa-live-ring" style="width:78px;height:78px;border-radius:50%;margin:0 auto 12px;background:#fff;border:4px solid #d0cfc7;display:flex;align-items:center;justify-content:center;box-sizing:border-box;">
          <span id="kasa-live-num" style="font-size:24px;font-weight:600;color:#2a201a;line-height:1;"></span>
        </div>
        <div id="kasa-live-head" style="font-family:'Cormorant Garamond',Cormorant,Georgia,serif;font-size:clamp(28px,8vw,36px);font-weight:400;color:var(--ink,#2a201a);line-height:1.1;">Učitavam…</div>
        <div id="kasa-live-wait" style="font-size:16px;color:var(--clay,#7a6553);margin-top:6px;"></div>
      </div>
      <?php endif; ?>
      <div class="wrap" style="max-width:440px;margin:0 auto;">

      <?php if ($acc && ($_GET['mail'] ?? '') === '1'): // ------- HVALA: kartica napravljena i mejl poslat ------- ?>
        <?php $what = $acc->type === 'vaucer' ? 'vaučer' : 'paket'; ?>
        <div style="background:#fff;border-radius:22px;padding:34px 24px;text-align:center;box-shadow:0 18px 50px rgba(0,0,0,0.10);">
          <div style="width:68px;height:68px;border-radius:50%;background:#1f7a4d;color:#fff;font-size:34px;line-height:68px;margin:0 auto 18px;">✓</div>
          <h1 class="display" style="font-size:clamp(26px,7vw,34px);margin:0 0 10px;text-transform:none;">Uspešno ste napravili novi <?php echo esc_html($what); ?></h1>
          <p style="margin:0;font-size:16px;color:#555;">Klijentkinji je poslat email.</p>
          <p style="margin:14px 0 0;font-size:14px;color:#777;"><?php echo esc_html($acc->name . ' · ' . $acc->email); ?></p>
        </div>
        <a href="<?php echo esc_url(home_url('/kasa/')); ?>" style="display:block;margin-top:16px;text-align:center;border-radius:999px;padding:14px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;text-decoration:none;">Nova kartica</a>
        <a href="<?php echo esc_url(add_query_arg('done', $acc->code, home_url('/kasa/'))); ?>" style="display:block;margin-top:14px;text-align:center;font-size:14px;color:var(--ink,#333);">Prikaži QR kod kartice</a>

      <?php elseif ($acc): // ------- USPEH: kartica napravljena ------- ?>
        <?php $card_url = dry65_pk_card_url($acc->code); ?>
        <div style="background:#fff;border:1px solid var(--sage-line,#e5e5e0);border-radius:18px;padding:22px;text-align:center;">
          <div style="color:#1f7a4d;font-weight:600;font-size:15px;">✓ Kartica napravljena</div>
          <div style="font-family:'Cormorant Garamond',Georgia,serif;font-size:26px;margin:4px 0 2px;"><?php echo esc_html($acc->name); ?></div>
          <div class="muted" style="font-size:13px;color:#777;"><?php echo esc_html($acc->type === 'vaucer' ? 'Vaučer' : ($acc->plan ?: 'Paket')); ?> &middot; <?php echo esc_html(dry65_pk_balance_text($acc)); ?><?php if (!empty($acc->reward_used_at)) echo ' &middot; tretman iskorišćen'; ?></div>
          <?php if (isset($_GET['mail'])): // uspešno slanje ide na „hvala" ekran iznad ?>
            <div style="margin-top:8px;font-size:13px;color:#a00;">Email nije poslat (proveri adresu).</div>
          <?php endif; ?>

          <div style="width:210px;height:210px;margin:16px auto 8px;background:#fff;border:1px solid var(--sage-line,#eee);border-radius:14px;padding:12px;box-sizing:border-box;display:flex;align-items:center;justify-content:center;">
            <?php echo dry65_pk_qr_html($card_url, 6); ?>
          </div>
          <p class="muted" style="font-size:13px;color:#555;margin:6px 0 0;">Neka gost <strong>skenira ovaj QR svojim telefonom</strong> i doda karticu u Google Wallet.</p>
          <code style="display:block;background:#f0f0f1;padding:9px 10px;border-radius:6px;user-select:all;font-size:12px;word-break:break-all;margin-top:12px;"><?php echo esc_html($card_url); ?></code>
        </div>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:16px;background:#fff;border:1px solid var(--sage-line,#e5e5e0);border-radius:14px;padding:14px 16px;">
          <input type="hidden" name="action" value="dry65_pk_kasa_email">
          <input type="hidden" name="code" value="<?php echo esc_attr($acc->code); ?>">
          <?php wp_nonce_field('dry65_pk_kasa_email'); ?>
          <label style="font-size:13px;color:#555;">Pošalji karticu na email gosta<br>
            <input type="email" name="email" value="<?php echo esc_attr($acc->email); ?>" placeholder="email@gosta.com" required style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;margin:6px 0 10px;"></label>
          <button type="submit" style="width:100%;cursor:pointer;border:0;border-radius:999px;padding:12px;font-size:15px;font-weight:600;background:var(--ink,#2a201a);color:#fff;">✉ Pošalji email sa karticom</button>
        </form>
        <div style="display:flex;gap:10px;margin-top:14px;">
          <a href="<?php echo esc_url(home_url('/kasa/')); ?>" style="flex:1;text-align:center;cursor:pointer;border:0;border-radius:999px;padding:13px;font-size:15px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;text-decoration:none;">Nova kartica</a>
          <a href="<?php echo esc_url($card_url); ?>" style="flex:1;text-align:center;border:1px solid var(--sage-line,#ccc);border-radius:999px;padding:13px;font-size:15px;color:var(--ink,#333);text-decoration:none;">Otvori karticu</a>
        </div>

      <?php else: // ------- FORMA: nova/postojeća kartica ------- ?>
        <?php if (isset($_GET['pinreq'])): ?><p style="text-align:center;color:#a00;font-weight:600;font-size:14px;">Unesi PIN pre pravljenja kartice.</p><?php endif; ?>
        <?php if (isset($_GET['err'])): ?><p style="text-align:center;color:#a00;font-weight:600;font-size:14px;">Nije napravljeno — telefon i ime su potrebni.</p><?php endif; ?>

        <!-- PIN gate -->
        <div id="kasa-gate" style="display:none;background:#fff;border:1px solid var(--sage-line,#e5e5e0);border-radius:16px;padding:20px;text-align:center;max-width:320px;margin:0 auto 14px;">
          <div class="mono" style="font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:var(--clay,#b07a5a);">Ko radi?</div>
          <p class="muted" style="margin:4px 0 12px;font-size:13px;color:#777;">Unesi svoj PIN.</p>
          <input id="kasa-pin" type="password" inputmode="numeric" pattern="\d*" maxlength="4" autocomplete="off" style="width:150px;text-align:center;font-size:24px;letter-spacing:0.35em;padding:8px;border:1px solid var(--sage-line,#ccc);border-radius:10px;">
          <p id="kasa-pin-status" class="muted" style="min-height:16px;margin:8px 0;font-size:13px;color:#a00;"></p>
          <button type="button" id="kasa-pin-go" style="cursor:pointer;border:0;border-radius:999px;padding:10px 26px;font-size:15px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Prijavi se</button>
        </div>

        <!-- Forma -->
        <div id="kasa-form-box" style="display:none;">
          <div id="kasa-worker" style="text-align:center;font-size:13px;color:#555;margin-bottom:14px;">Radnica: <strong id="kasa-worker-name"></strong> &middot; <a href="#" id="kasa-change" style="font-size:13px;">promeni</a></div>

          <!-- Izbor: nov ili postojeći nalog -->
          <div id="kasa-choice" style="display:none;">
            <button type="button" id="kasa-btn-new" style="width:100%;cursor:pointer;border:0;border-radius:14px;padding:22px;font-size:17px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;margin-bottom:12px;">+ Nov nalog</button>
            <button type="button" id="kasa-btn-exist" style="width:100%;cursor:pointer;border:1px solid var(--sage-line,#ccc);border-radius:14px;padding:22px;font-size:17px;font-weight:600;background:#fff;color:var(--ink,#333);">Postojeći nalog</button>
          </div>

          <!-- Forma (nova ILI postojeća) -->
          <form id="kasa-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:none;background:#fff;border:1px solid var(--sage-line,#e5e5e0);border-radius:16px;padding:18px 20px;">
            <input type="hidden" name="action" value="dry65_pk_kasa_create">
            <input type="hidden" name="pin" id="kasa-pin-hidden" value="">
            <?php wp_nonce_field('dry65_pk_kasa'); ?>
            <input type="hidden" name="customer_id" id="kasa-cid" value="">

            <div style="margin:0 0 14px;overflow:hidden;"><a href="#" id="kasa-back" style="font-size:14px;">← nazad</a> <span id="kasa-mode-label" style="float:right;font-size:13px;color:#777;font-weight:600;"></span></div>

            <!-- POSTOJEĆI: pretraga gosta -->
            <div id="ident-existing" style="display:none;">
              <div style="position:relative;margin:0 0 12px;">
                <label style="font-size:13px;color:#555;">Pretraži gosta (ime ili telefon)<br>
                  <input type="text" id="kasa-search" autocomplete="off" placeholder="npr. Sanda ili 06X…" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label>
                <div id="kasa-results" style="display:none;position:absolute;left:0;right:0;top:100%;z-index:30;background:#fff;border:1px solid var(--sage-line,#ccc);border-radius:10px;box-shadow:0 10px 28px rgba(0,0,0,0.14);max-height:260px;overflow:auto;margin-top:4px;"></div>
              </div>
              <div id="kasa-picked" style="display:none;background:#f4efe9;border:1px solid var(--sage-line,#e0d5c8);border-radius:10px;padding:11px 12px;margin:0 0 12px;font-size:14px;">
                <a href="#" id="kasa-picked-clear" style="float:right;font-size:13px;">promeni</a>
                <strong id="kasa-picked-name"></strong>
                <div id="kasa-picked-meta" style="color:#777;font-size:13px;margin-top:2px;"></div>
              </div>
            </div>

            <!-- NOV: ime i prezime (+ opciono telefon/email) -->
            <div id="ident-new" style="display:none;">
              <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Ime i prezime <span style="color:#d63638;">*</span><br>
                <input type="text" name="name" id="kasa-name" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label></p>
              <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Telefon (opciono)<br>
                <input type="tel" name="phone" id="kasa-phone" placeholder="06X XXX XXXX" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label></p>
              <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Email (za slanje linka, opciono)<br>
                <input type="email" name="email" id="kasa-email" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label></p>
            </div>

            <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Tip<br>
              <select name="type" id="kasa-type" style="width:100%;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;">
                <option value="paket">Paket (feniranja)</option>
                <option value="vaucer">Vaučer (dinari)</option>
              </select></label></p>
            <div id="kasa-paket">
              <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Plan<br>
                <select name="preset" style="width:100%;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;">
                  <?php foreach (dry65_pk_presets() as $k => $p): ?>
                  <option value="<?php echo esc_attr($k); ?>"<?php echo $k === 'signature' ? ' selected' : ''; ?>><?php echo esc_html($p['name'] . ' — ' . $p['sessions'] . ' (' . $p['reward'] . ')'); ?></option>
                  <?php endforeach; ?>
                </select></label></p>
              <style>
                .kasa-sw{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:0 0 10px;padding:12px 14px;border-radius:12px;background:#f7f3ee;font-size:15px;color:var(--ink,#2a201a);cursor:pointer;-webkit-tap-highlight-color:transparent;}
                .kasa-sw input{appearance:none;-webkit-appearance:none;flex:none;position:relative;width:50px;height:30px;margin:0;border:0;border-radius:999px;background:#cfc8c0;cursor:pointer;transition:background .15s;}
                .kasa-sw input::after{content:"";position:absolute;top:3px;left:3px;width:24px;height:24px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,0.25);transition:transform .15s;}
                .kasa-sw input:checked{background:#1f7a4d;}
                .kasa-sw input:checked::after{transform:translateX(20px);}
              </style>
              <label class="kasa-sw">Iskorišćeno feniranje <input type="checkbox" role="switch" name="used_fen" value="1" autocomplete="off"></label>
              <label class="kasa-sw">Iskorišćen tretman <input type="checkbox" role="switch" name="used_bonus" value="1" autocomplete="off"></label>
            </div>
            <div id="kasa-vaucer" style="display:none;">
              <p style="margin:0 0 10px;"><label style="font-size:13px;color:#555;">Iznos (din)<br>
                <input type="number" name="amount" min="0" step="1" value="12000" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label></p>
            </div>
            <p style="margin:0 0 12px;"><label style="font-size:13px;color:#555;">Ističe<br>
              <input type="date" name="expires_at" value="<?php echo esc_attr(dry65_pk_default_expiry()); ?>" style="width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid var(--sage-line,#ccc);border-radius:10px;font-size:16px;"></label></p>
            <button type="submit" style="width:100%;cursor:pointer;border:0;border-radius:999px;padding:14px;font-size:16px;font-weight:600;background:var(--clay,#b07a5a);color:#fff;">Napravi karticu</button>
          </form>
          </div>
      <?php endif; ?>

      </div>
    </main>
    <?php if (!$acc): ?>
    <script>
    (function(){
      var HAS_STAFF=<?php echo $has_staff ? 'true' : 'false'; ?>;
      var AJAX=<?php echo wp_json_encode($ajax); ?>, NONCE=<?php echo wp_json_encode($nonce); ?>;
      var gate=document.getElementById('kasa-gate'), box=document.getElementById('kasa-form-box'),
          nameEl=document.getElementById('kasa-worker-name'), pinHidden=document.getElementById('kasa-pin-hidden'),
          pinIn=document.getElementById('kasa-pin'), pinGo=document.getElementById('kasa-pin-go'), pinSt=document.getElementById('kasa-pin-status'),
          changeBtn=document.getElementById('kasa-change');
      var WP=localStorage.getItem('dry65_pk_worker_pin')||'', WN=localStorage.getItem('dry65_pk_worker_name')||'';
      var choiceEl=document.getElementById('kasa-choice'), formEl=document.getElementById('kasa-form'),
          identNew=document.getElementById('ident-new'), identExist=document.getElementById('ident-existing'),
          btnNew=document.getElementById('kasa-btn-new'), btnExist=document.getElementById('kasa-btn-exist'),
          backEl=document.getElementById('kasa-back'), modeLabel=document.getElementById('kasa-mode-label'),
          nameInput=document.getElementById('kasa-name'), liveWrap=document.getElementById('kasa-live-wrap');
      function showChoice(){ if(choiceEl) choiceEl.style.display=''; if(formEl) formEl.style.display='none'; [].forEach.call(document.querySelectorAll('.kasa-sw input'),function(i){ i.checked=false; }); }
      function showForm(){ pinHidden.value=WP; if(nameEl) nameEl.textContent=WN||'Radnica'; box.style.display=''; gate.style.display='none'; if(liveWrap) liveWrap.style.display='none'; showChoice(); }
      function showGate(){ gate.style.display=''; box.style.display='none'; if(liveWrap) liveWrap.style.display='block'; setTimeout(function(){try{pinIn.focus();}catch(e){}},60); }
      function decide(){ if(!HAS_STAFF){ showForm(); return; } if(WP){ showForm(); } else { showGate(); } }
      function startNew(){ if(choiceEl) choiceEl.style.display='none'; if(formEl) formEl.style.display=''; if(identNew) identNew.style.display=''; if(identExist) identExist.style.display='none'; var c=document.getElementById('kasa-cid'); if(c) c.value=''; if(nameInput){ nameInput.required=true; setTimeout(function(){try{nameInput.focus();}catch(e){}},60);} if(modeLabel) modeLabel.textContent='Nov nalog'; }
      function startExist(){ if(choiceEl) choiceEl.style.display='none'; if(formEl) formEl.style.display=''; if(identNew) identNew.style.display='none'; if(identExist) identExist.style.display=''; if(nameInput) nameInput.required=false; if(modeLabel) modeLabel.textContent='Postojeći nalog'; var s=document.getElementById('kasa-search'); if(s) setTimeout(function(){try{s.focus();}catch(e){}},60); }
      if(btnNew) btnNew.addEventListener('click',startNew);
      if(btnExist) btnExist.addEventListener('click',startExist);
      if(backEl) backEl.addEventListener('click',function(e){ e.preventDefault(); showChoice(); });
      if(formEl) formEl.addEventListener('submit',function(e){ var em=identExist&&identExist.style.display!=='none'; var c=document.getElementById('kasa-cid'); if(em&&(!c||!c.value)){ e.preventDefault(); alert('Izaberi gosta iz pretrage.'); } });
      if(pinGo) pinGo.addEventListener('click', function(){
        var p=(pinIn.value||'').replace(/\D/g,''); if(p.length<4){ pinIn.focus(); return; }
        pinGo.disabled=true; pinSt.textContent='Proveravam…';
        var fd=new FormData(); fd.append('action','dry65_pk_pin'); fd.append('nonce',NONCE); fd.append('pin',p);
        fetch(AJAX,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
          pinGo.disabled=false;
          if(j&&j.success){ WP=p; WN=j.data.name; localStorage.setItem('dry65_pk_worker_pin',p); localStorage.setItem('dry65_pk_worker_name',WN); pinSt.textContent=''; showForm(); }
          else { pinSt.textContent=(j&&j.data&&j.data.msg)||'Pogrešan PIN.'; pinIn.value=''; }
        }).catch(function(){ pinGo.disabled=false; pinSt.textContent='Greška, probaj ponovo.'; });
      });
      if(changeBtn) changeBtn.addEventListener('click', function(e){ e.preventDefault(); WP=''; localStorage.removeItem('dry65_pk_worker_pin'); showGate(); });
      var t=document.getElementById('kasa-type'), pk=document.getElementById('kasa-paket'), vc=document.getElementById('kasa-vaucer');
      if(t){ function u(){var v=t.value==='vaucer'; pk.style.display=v?'none':''; vc.style.display=v?'':'none';} t.addEventListener('change',u); u(); }

      // Pretraga postojećih gostiju -> izbor puni telefon/ime/email i veže customer_id
      var sEl=document.getElementById('kasa-search'), rEl=document.getElementById('kasa-results'),
          cid=document.getElementById('kasa-cid'), pick=document.getElementById('kasa-picked'),
          pickName=document.getElementById('kasa-picked-name'), pickMeta=document.getElementById('kasa-picked-meta'),
          pickClear=document.getElementById('kasa-picked-clear'),
          fPhone=document.getElementById('kasa-phone'), fName=document.getElementById('kasa-name'), fEmail=document.getElementById('kasa-email');
      var tmr=null;
      function esc(s){ return (s||'').replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
      function hideRes(){ if(rEl){ rEl.style.display='none'; rEl.innerHTML=''; } }
      function choose(it){
        if(cid) cid.value=it.id;
        if(fName) fName.value=it.name||''; if(fPhone) fPhone.value=it.phone||''; if(fEmail) fEmail.value=it.email||'';
        if(pickName) pickName.textContent=it.name||'(bez imena)';
        if(pickMeta) pickMeta.textContent=(it.phone||'')+(it.email?(' · '+it.email):'')+' · '+it.pkgs+' paketa do sada';
        if(pick) pick.style.display=''; if(sEl) sEl.value=''; hideRes();
      }
      function clearPick(){ if(cid) cid.value=''; if(pick) pick.style.display='none'; if(fName) fName.value=''; if(fPhone) fPhone.value=''; if(fEmail) fEmail.value=''; }
      if(pickClear) pickClear.addEventListener('click',function(e){ e.preventDefault(); clearPick(); if(sEl) sEl.focus(); });
      if(sEl) sEl.addEventListener('input',function(){
        var q=sEl.value.trim(); if(cid&&cid.value) clearPick();
        if(tmr) clearTimeout(tmr);
        if(q.length<2){ hideRes(); return; }
        tmr=setTimeout(function(){
          var fd=new FormData(); fd.append('action','dry65_pk_kasa_search'); fd.append('nonce',NONCE); fd.append('q',q);
          fetch(AJAX,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
            if(!j||!j.success||!j.data.items.length){ rEl.innerHTML='<div style="padding:10px 12px;color:#999;font-size:13px;">Nema poklapanja — biće nov gost.</div>'; rEl.style.display=''; return; }
            var items=j.data.items, html='';
            items.forEach(function(it){ html+='<div class="kasa-res" data-id="'+it.id+'" style="padding:10px 12px;cursor:pointer;border-bottom:1px solid #f0ece6;"><strong>'+esc(it.name||'(bez imena)')+'</strong><div style="color:#777;font-size:12px;">'+esc(it.phone||'')+(it.email?(' · '+esc(it.email)):'')+' · '+it.pkgs+' paketa</div></div>'; });
            rEl.innerHTML=html; rEl.style.display='';
            [].forEach.call(rEl.querySelectorAll('.kasa-res'),function(el){ el.addEventListener('click',function(){ var id=+el.getAttribute('data-id'); var it=items.filter(function(x){return x.id===id;})[0]; if(it) choose(it); }); });
          }).catch(function(){ hideRes(); });
        },220);
      });
      document.addEventListener('click',function(e){ if(rEl&&!rEl.contains(e.target)&&e.target!==sEl) hideRes(); });

      decide();
    })();
    </script>
    <?php endif; ?>
    <script>
    (function(){
      var ring=document.getElementById('kasa-live-ring'), num=document.getElementById('kasa-live-num'),
          head=document.getElementById('kasa-live-head'), wait=document.getElementById('kasa-live-wait');
      if(!ring) return;
      var COLORS={free:'#84B052',lime:'#C9DB5B',yellow:'#F6D63B',orange:'#F0A73C',red:'#E8472B',closed:'#D0CFC7',full:'#D0CFC7'};
      var AJAX=<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
      function poll(){
        fetch(AJAX+'?action=dry65_live_get&lang=sr',{cache:'no-store',credentials:'same-origin'})
          .then(function(r){return r.json();}).then(function(d){
            if(!d||!d.tier) return;
            var c=COLORS[d.tier]||'#d0cfc7';
            if(ring) ring.style.borderColor=c;
            if(head) head.textContent=d.headline||'';
            if(wait) wait.textContent=d.closed?'':(d.wait_label||'');
            if(num){
              if(d.tier==='free'){ num.textContent='✓'; num.style.color=c; }
              else if(d.closed||d.tier==='full'){ num.textContent='–'; num.style.color='#b0aea5'; }
              else { var m=(d.wait_label||'').match(/\d+/); num.textContent=m?m[0]:''; num.style.color='#2a201a'; }
            }
          }).catch(function(){});
      }
      poll(); setInterval(poll,40000);
    })();
    </script>
    <?php
    dry65_pk_bare_foot();
    exit;
});
