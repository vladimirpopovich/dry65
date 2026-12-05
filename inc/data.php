<?php
/* ============================================================
   Dry65 — site content data
   Povlači iz ACF/CPT sa fallback na hardkodovane defaultove.
   ============================================================ */

/* ---- safe wrapper za get_field, ako ACF nije aktivan ---- */
function dry65_get_field($key, $post_id = false) {
    if (!function_exists('get_field')) return '';
    return get_field($key, $post_id);
}

/* ---- helper za uzimanje ACF vrednosti sa Settings page-a ---- */
function dry65_setting($name, $default = '') {
    static $page_id = null;
    if ($page_id === null) {
        $page = get_page_by_path('dry65-podesavanja');
        $page_id = $page ? $page->ID : 0;
    }
    if (!$page_id || !function_exists('get_field')) return $default;
    $val = get_field($name, $page_id);
    return ($val === '' || $val === null || $val === false) ? $default : $val;
}

/* ---- BIZ ---- */
function dry65_biz() {
    return [
        'name'          => dry65_setting('biz_name', 'Dry65'),
        'tagline'       => dry65_setting('biz_tagline', 'Blowout Hair Bar'),
        'address'       => dry65_setting('biz_address', 'Omladinskih Brigada 86Ž, West65, Novi Beograd'),
        'phone_display' => dry65_setting('biz_phone_display', '+381 60 6900655'),
        'phone'         => dry65_setting('biz_phone', '+381606900655'),
        'email'         => dry65_setting('biz_email', 'office@dry65.com'),
        'instagram'     => dry65_setting('biz_instagram', '@dry65belgrade'),
        'instagram_url' => dry65_setting('biz_instagram_url', 'https://www.instagram.com/dry65belgrade'),
        'tiktok'        => dry65_setting('biz_tiktok', '@dry65belgrade'),
        'tiktok_url'    => dry65_setting('biz_tiktok_url', 'https://www.tiktok.com/@dry65belgrade'),
        'youtube'       => dry65_setting('biz_youtube', '@dry65belgrade'),
        'youtube_url'   => dry65_setting('biz_youtube_url', 'https://www.youtube.com/@dry65belgrade'),
        'maps_url'      => dry65_setting('biz_maps_url', 'https://www.google.com/maps/place/dry65/data=!4m2!3m1!1s0x0:0x7a2ec93c7757eebd?sa=X&ved=1t:2428&ictx=111'),
        'reviews_url'   => dry65_setting('biz_reviews_url', 'https://www.google.com/search?sca_esv=c378b476f9719619&si=AL3DRZEsmMGCryMMFSHJ3StBhOdZ2-6yYkXd_doETEE1OR-qOR6dpUKKNGrrr-_pFK37PHACJKHIDVlI3ia9lcLXcHI7gT4tEHi6TWaJcPQF5O-Iayxrj0tC1xRq-Jq-cxMN9mVHswUq&q=dry65+Reviews&sa=X&ved=2ahUKEwjErtGWw-6UAxUFNxAIHdcaM5IQ0bkNegQIJBAI'),
        'hours' => [
            ['day' => dry65_setting('h1_day', 'Ponedeljak – Petak'), 'time' => dry65_setting('h1_time', '08:00 – 20:00')],
            ['day' => dry65_setting('h2_day', 'Subota'),             'time' => dry65_setting('h2_time', '10:00 – 18:00')],
            ['day' => dry65_setting('h3_day', 'Nedelja'),            'time' => dry65_setting('h3_time', 'Ne radimo')],
        ],
    ];
}

/* ---- LENGTHS ---- */
function dry65_lengths() {
    // Slika za 5. duzinu: nadji u Media biblioteci po nazivu (radi i lokalno i na produkciji),
    // fallback na apsolutni URL ako attachment nije nadjen.
    $xg_img = '';
    foreach (['veoma-duga-gusta', 'veoma-duga-gusta-kosa'] as $xg_slug) {
        $xg_att = get_posts(['post_type' => 'attachment', 'name' => $xg_slug, 'posts_per_page' => 1, 'fields' => 'ids', 'post_status' => 'inherit']);
        if ($xg_att) { $xg_img = (string) wp_get_attachment_url($xg_att[0]); if ($xg_img) break; }
    }
    if (!$xg_img) $xg_img = 'https://dry65.com/wp-content/uploads/2026/09/veoma-duga-gusta-kosa.webp';

    $defaults = [
        ['id' => 'kratka',  'label' => 'Kratka',     'price' => 1400, 'img' => 'https://dry65.com/wp-content/uploads/2026/05/kratka-kosa.webp'],
        ['id' => 'srednja', 'label' => 'Srednja',    'price' => 1800, 'img' => 'https://dry65.com/wp-content/uploads/2026/05/srednja-kosa.webp'],
        ['id' => 'duga',    'label' => 'Duga',       'price' => 2000, 'img' => 'https://dry65.com/wp-content/uploads/2026/05/duga-kosa.webp'],
        ['id' => 'extra',   'label' => 'Extra duga', 'price' => 2200, 'img' => 'https://dry65.com/wp-content/uploads/2026/05/veoma-duga-kosa.webp'],
        ['id' => 'extra-gusta', 'label' => 'Extra duga gusta', 'price' => 2500, 'img' => $xg_img],
    ];
    $ids = ['kratka', 'srednja', 'duga', 'extra', 'extra-gusta'];
    $out = [];
    for ($i = 1; $i <= 5; $i++) {
        $out[] = [
            'id'    => $ids[$i-1],
            'label' => dry65_setting("l{$i}_label", $defaults[$i-1]['label']),
            'price' => (int) dry65_setting("l{$i}_price", $defaults[$i-1]['price']),
            'img'   => dry65_setting("l{$i}_img",   $defaults[$i-1]['img']),
        ];
    }
    return $out;
}

/* ---- PRICING (zadržano hardcoded — kompleksna struktura) ---- */
function dry65_pricing() {
    return [
        'styling' => [
            'title'  => 'Feniranje i stilizovanje',
            'kicker' => 'po dužini kose',
            'rows'   => [
                ['name' => 'Pranje i feniranje', 'prices' => [1400, 1800, 2000, 2200, 2500]],
                ['name' => 'Hair curler, lokne',  'prices' => [2800, 3600, 4000, 4400, 4800]],
                ['name' => 'Hair press, presovanje', 'prices' => [2800, 3600, 4000, 4400, 4800]],
            ],
        ],
        'wash' => [
            'title' => 'Samo pranje',
            'rows'  => [
                ['name' => 'Normalna kosa', 'price' => 800],
                ['name' => 'Gusta kosa',    'price' => 1200],
            ],
            'note'  => 'Gusta i duga kosa zahteva duže vreme sušenja.',
        ],
        'density' => [
            'title'  => 'Afro i nadogradnje',
            'kicker' => 'po gustini kose',
            'cols'   => ['Tanka', 'Standardna', 'Gusta'],
            'rows'   => [
                ['name' => 'Afro curls',                  'prices' => [4000, 5000, 6000]],
                ['name' => 'Feniranje na nadogradnje',    'prices' => [2800, 3600, 4000]],
            ],
            'notes'  => [
                'Afro curls: proces traje 1–2h i zahteva feniranje prethodnog dana. Cenu određuje gustina kose. Duga i extra duga kosa ne potpada pod ovu uslugu.',
                'Kosa sa ekstenzijama uglavnom zahteva duplo više vremena.',
            ],
        ],
        'care' => [
            'title'  => 'Nega i održavanje',
            'kicker' => 'tretmani',
            'groups' => [
                ['group' => 'Hair Infusion', 'items' => [['name' => 'Infuzija', 'price' => 1500]]],
                ['group' => 'Hair Mask', 'items' => [
                    ['name' => 'Basic',   'price' => 1800],
                    ['name' => 'Medium',  'price' => 2200],
                    ['name' => 'Premium', 'price' => 2600],
                ]],
                ['group' => 'Hair Mask, parna stanica', 'items' => [
                    ['name' => 'Basic',            'price' => 2800],
                    ['name' => 'Medium',           'price' => 3200],
                    ['name' => 'Premium',          'price' => 4600],
                    ['name' => 'Booster premium',  'price' => 6000],
                ]],
            ],
            'note' => 'Parna stanica i premium proizvodi produžavaju ceo proces za 20–25 minuta.',
        ],
    ];
}

/* ---- SERVICES (CPT dry65_service) ---- */
function dry65_services() {
    $posts = get_posts([
        'post_type'      => 'dry65_service',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    ]);

    if (empty($posts)) {
        // Fallback
        return [
            [
                'id' => 'feniranje',
                'kicker' => '01',
                'title' => 'Pranje i feniranje',
                'short' => 'Naš potpis. Pranje i savršeno feniranje koje drži danima.',
                'body' => 'Sve počinje pranjem, a završava se feniranjem. Ovo je naš potpis i ono što radimo najbolje. Tvoju kosu peremo profesionalnim Schwarzkopf Professional proizvodima, pripremamo je i feniramo prema tvojoj dužini i tipu kose. Feniranjem oblikujemo kosu na ravno, na unutra, na spolja, na volumen, a fenom i četkom postižemo i mekane lokne ili prirodne talase. Rezultat je sređena, sjajna frizura koja drži danima. Cena feniranja prati dužinu kose, sve bez zakazivanja.',
                'img' => 'assets/services/feniranje.webp',
                'points' => ['Pranje + feniranje', 'Schwarzkopf Professional', 'Bez zakazivanja'],
            ],
            [
                'id' => 'stilizovanje',
                'kicker' => '02',
                'title' => 'Stilizovanje kose: lokne, talasi i sleek',
                'short' => 'Lokne, talasi ili sleek glatko, look za svaku priliku.',
                'body' => 'Posle pranja i sušenja, kosu oblikujemo vrućim alatom, curlerima, peglom i specijalnim uređajima koji daju dugotrajniji i izraženiji izgled. Ovako stilizovane lokne i talasi drže znatno duže nego klasično feniranje, a baš na tanjoj kosi daju najbolji rezultat. Lokne dobijaju mekane, definisane uvojke, savršene za izlazak, proslavu ili kad želiš da se istakneš. Talasi izgledaju opuštenije i prirodnije, idealni za neobavezan stil koji ipak izgleda sređeno. A za glatku, sjajnu i potpuno ravnu kosu, sleek stilizovanje peglom daje uredan look koji se lako nosi u svakoj prilici. Svaki stil prilagođavamo tvojoj kosi i prilici, uz vrhunske preparate koji ga čuvaju duže. Sve bez zakazivanja, samo svrati.',
                'img' => 'assets/services/stilizovanje.webp',
                'points' => ['Lokne i talasi', 'Sleek pegla', 'Drži duže od feniranja'],
            ],
            [
                'id' => 'nega',
                'kicker' => '03',
                'title' => 'Nega i održavanje kose',
                'short' => 'Dubinska nega i tretmani koji vraćaju kosi snagu i sjaj.',
                'body' => 'Lepa frizura počinje od zdrave kose. Zato nudimo dubinsku negu i tretmane koji vraćaju kosi sjaj, snagu i hidrataciju: hair infusion, maske za kosu, parnu stanicu, bustere i ritualne nege premium klase. Posebno preporučujemo za farbanu kosu, sedu kosu, kosu posle keratina i sve kojima treba oporavak i zaštita. Nega kose je uključena uz mesečne pakete, a u zavisnosti od izbora paketa vrednost tretmana može ići i do 6.000 dinara. Sve u našem walk-in salonu u West65 na Novom Beogradu, bez zakazivanja.',
                'img' => 'assets/services/nega.webp',
                'points' => ['Hair Mask + Hair Infusion', 'Parna stanica', 'Uključeno uz pakete'],
            ],
        ];
    }

    // Fallback slike po slug-u
    $fallback_images = [
        'feniranje'    => 'assets/services/feniranje.webp',
        'stilizovanje' => 'assets/services/stilizovanje.webp',
        'nega'         => 'assets/services/nega.webp',
    ];

    $out = [];
    foreach ($posts as $p) {
        $points = array_filter([
            dry65_get_field('point_1', $p->ID),
            dry65_get_field('point_2', $p->ID),
            dry65_get_field('point_3', $p->ID),
        ]);
        $img = dry65_get_field('image', $p->ID);
        if (!$img && has_post_thumbnail($p->ID)) {
            $img = get_the_post_thumbnail_url($p->ID, 'large');
        }
        if (!$img) {
            $img = $fallback_images[$p->post_name] ?? 'assets/services/feniranje.webp';
        }
        $out[] = [
            'id'     => $p->post_name,
            'kicker' => dry65_get_field('kicker', $p->ID) ?: '',
            'title'  => $p->post_title,
            'short'  => dry65_get_field('short', $p->ID) ?: $p->post_excerpt,
            'body'   => dry65_get_field('body', $p->ID) ?: $p->post_content,
            'img'    => $img,
            'points' => array_values($points),
            'url'    => get_permalink($p->ID),
        ];
    }
    return $out;
}

/* Slika usluge: ACF 'image' -> istaknuta -> fallback po slug-u. */
function dry65_service_image($post) {
    $img = function_exists('dry65_get_field') ? dry65_get_field('image', $post->ID) : '';
    if (!$img && has_post_thumbnail($post->ID)) $img = get_the_post_thumbnail_url($post->ID, 'large');
    if (!$img) {
        $map = ['feniranje' => 'assets/services/feniranje.webp', 'stilizovanje' => 'assets/services/stilizovanje.webp', 'nega' => 'assets/services/nega.webp'];
        $img = $map[$post->post_name] ?? 'assets/services/feniranje.webp';
    }
    return $img;
}

/* Galerija strane: vraća [ ['url'=>, 'alt'=>], ... ] iz ACF „Galerija — slika 1..6"
   polja (return_format 'id'). Alt se čita iz svake slike (Media biblioteka). */
function dry65_service_gallery($post_id) {
    $ids = [];
    if (function_exists('dry65_get_field')) {
        for ($i = 1; $i <= 6; $i++) {
            $v = dry65_get_field('galerija_' . $i, $post_id);
            if ($v) $ids[] = (int) $v;
        }
    }
    $out = [];
    foreach ($ids as $aid) {
        $url = wp_get_attachment_image_url($aid, 'large');
        if (!$url) continue;
        $alt = trim((string) get_post_meta($aid, '_wp_attachment_image_alt', true));
        $out[] = ['url' => $url, 'alt' => $alt];
    }
    return $out;
}

/* Stablo usluga: kategorije (parent=0) svaka sa svojom decom. Za /usluge grid. */
function dry65_service_tree() {
    $parents = get_posts(['post_type' => 'dry65_service', 'post_parent' => 0, 'posts_per_page' => -1, 'orderby' => 'menu_order', 'order' => 'ASC']);
    $out = [];
    foreach ($parents as $p) {
        $kids = get_posts(['post_type' => 'dry65_service', 'post_parent' => $p->ID, 'posts_per_page' => -1, 'orderby' => 'menu_order', 'order' => 'ASC']);
        $children = [];
        foreach ($kids as $c) {
            $children[] = [
                'title' => function_exists('dry65_svc_title') ? dry65_svc_title($c->ID) : $c->post_title,
                'short' => $c->post_excerpt,
                'url'   => get_permalink($c->ID),
                'img'   => dry65_service_image($c),
            ];
        }
        $intro = $p->post_excerpt ?: (function_exists('dry65_get_field') ? (dry65_get_field('short', $p->ID) ?: '') : '');
        if (function_exists('dry65_is_en') && dry65_is_en()) {
            // EN uvod: ACF short_en -> mapa (intro/short) -> SR
            $intro_en = function_exists('dry65_get_field') ? dry65_get_field('short_en', $p->ID) : '';
            if (($intro_en === '' || $intro_en === null) && function_exists('dry65_svc_map_val')) {
                $intro_en = dry65_svc_map_val($p->ID, 'intro');
                if ($intro_en === '') $intro_en = dry65_svc_map_val($p->ID, 'short');
            }
            if ($intro_en !== '' && $intro_en !== null) $intro = $intro_en;
        }
        $out[] = [
            'id'       => $p->ID,
            'title'    => function_exists('dry65_svc_title') ? dry65_svc_title($p->ID) : $p->post_title,
            'slug'     => $p->post_name,
            'intro'    => $intro,
            'url'      => get_permalink($p->ID),
            'img'      => dry65_service_image($p),
            'children' => $children,
        ];
    }
    return $out;
}

/* ---- PACKAGES (CPT dry65_package) ---- */
function dry65_packages() {
    $posts = get_posts([
        'post_type'      => 'dry65_package',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    ]);

    if (empty($posts)) {
        return [
            ['id' => 'essential', 'name' => 'Essential', 'img' => 'assets/packages/essential.webp', 'count' => 4, 'cadence' => '4 tretmana mesečno', 'blurb' => 'Savršen izbor za održavanje besprekorne frizure tokom nedelje.', 'gift' => 'Deep Hair Infusion na poklon', 'gift_val' => 2000, 'featured' => false, 'features' => ['4 tretmana feniranja mesečno', 'Bez zakazivanja, prioritet u redu', 'Deep Hair Infusion na poklon']],
            ['id' => 'signature', 'name' => 'Signature', 'img' => 'assets/packages/signature.webp', 'count' => 8, 'cadence' => '8 tretmana mesečno', 'blurb' => 'Kreirano za žene koje vole besprekoran styling dva puta nedeljno.', 'gift' => 'Signature Hair Mask na poklon', 'gift_val' => 4000, 'featured' => true, 'features' => ['8 tretmana feniranja mesečno', 'Prioritet u redu', 'Signature Hair Mask na poklon', 'Popust na dodatne usluge']],
            ['id' => 'premium', 'name' => 'Premium', 'img' => 'assets/packages/premium.webp', 'count' => 12, 'cadence' => '12 tretmana mesečno', 'blurb' => 'Ultimativni ritual za savršeno stilizovanu kosu tokom cele nedelje.', 'gift' => 'Premium Boost Steam Ritual na poklon', 'gift_val' => 6000, 'featured' => false, 'features' => ['12 tretmana feniranja mesečno', 'Najviši prioritet, dry65 Club', 'Premium Boost Steam Ritual na poklon', 'Popust na dodatne usluge']],
        ];
    }

    $fallback_pkg = [
        'essential' => 'assets/packages/essential.webp',
        'signature' => 'assets/packages/signature.webp',
        'premium'   => 'assets/packages/premium.webp',
    ];

    $out = [];
    foreach ($posts as $p) {
        $features = array_filter([
            dry65_get_field('feature_1', $p->ID),
            dry65_get_field('feature_2', $p->ID),
            dry65_get_field('feature_3', $p->ID),
            dry65_get_field('feature_4', $p->ID),
            dry65_get_field('feature_5', $p->ID),
        ]);
        $pimg = dry65_get_field('image', $p->ID);
        if (!$pimg) $pimg = $fallback_pkg[$p->post_name] ?? 'assets/packages/essential.webp';
        $out[] = [
            'id'       => $p->post_name,
            'name'     => $p->post_title,
            'img'      => $pimg,
            'count'    => (int) (dry65_get_field('count', $p->ID) ?: 0),
            'cadence'  => dry65_svc('cadence', $p->ID) ?: '',
            'blurb'    => dry65_svc('blurb', $p->ID) ?: '',
            'gift'     => dry65_svc('gift', $p->ID) ?: '',
            'gift_val' => (int) (dry65_get_field('gift_val', $p->ID) ?: 0),
            'featured' => (bool) dry65_get_field('featured', $p->ID),
            'features' => array_values($features),
        ];
    }
    return $out;
}

/* ---- TEAM (CPT dry65_team) ---- */
function dry65_team() {
    $posts = get_posts([
        'post_type'      => 'dry65_team',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    ]);

    if (empty($posts)) {
        return [
            ['name' => 'Jelena', 'role' => 'Hair stilista',          'bio' => 'Precizna i posvećena, tvoja kosa je kod nje u najboljim rukama.'],
            ['name' => 'Ema',    'role' => 'Hair stilista',          'bio' => 'Kraljica volumena i mekanih talasa. Brza ruka, topao osmeh.'],
            ['name' => 'Jovana', 'role' => 'Hair stilista',          'bio' => 'Preciznost i glatki finiš su njen potpis. Obožava sleek lookove.'],
            ['name' => 'Nikola', 'role' => 'Osnivač & glavni stilista', 'bio' => 'Iza Dry65 koncepta. Veruje da savršeno feniranje može da promeni ceo dan.'],
        ];
    }

    $out = [];
    foreach ($posts as $p) {
        $out[] = [
            'name'  => $p->post_title,
            'role'  => dry65_get_field('role', $p->ID) ?: '',
            'bio'   => dry65_get_field('bio', $p->ID) ?: '',
            'image' => dry65_get_field('image', $p->ID) ?: '',
        ];
    }
    return $out;
}

/* ---- OFFERS (CPT dry65_offer) ---- */
function dry65_offers() {
    $posts = get_posts([
        'post_type'      => 'dry65_offer',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order date',
        'order'          => 'DESC',
    ]);

    if (empty($posts)) return [];

    $today = date('Y-m-d');
    $out = [];
    foreach ($posts as $p) {
        $end_date = dry65_get_field('end_date', $p->ID);
        // Sakri istekle ponude
        if ($end_date && $end_date < $today) continue;

        $out[] = [
            'title'       => function_exists('dry65_svc_title') ? dry65_svc_title($p->ID) : $p->post_title,
            'badge'       => (function_exists('dry65_svc') ? dry65_svc('badge', $p->ID) : dry65_get_field('badge', $p->ID)) ?: '',
            'start_date'  => dry65_get_field('start_date', $p->ID) ?: '',
            'end_date'    => $end_date ?: '',
            'description' => (function_exists('dry65_svc') ? dry65_svc('description', $p->ID) : dry65_get_field('description', $p->ID)) ?: '',
            'image'       => dry65_get_field('image', $p->ID) ?: '',
            'btn_text'    => (function_exists('dry65_svc') ? dry65_svc('btn_text', $p->ID) : dry65_get_field('btn_text', $p->ID)) ?: (function_exists('t') ? t('Saznaj više') : 'Saznaj više'),
            'btn_url'     => (function_exists('dry65_localize_url') ? dry65_localize_url(dry65_get_field('btn_url', $p->ID) ?: '') : (dry65_get_field('btn_url', $p->ID) ?: '')),
        ];
    }
    return $out;
}

/* ---- FAQ podaci (centralni izvor za sve FAQ sekcije + FAQ stranicu) ---- */
function dry65_faqs_data() {
    $biz = dry65_biz();
    return [
        // /LIVE — pitanja o čekanju i walk-in (kategorija 'live', prikazuje se samo na /live strani)
        'live_walkin' => [
            'q' => 'Mogu li da dođem bez zakazivanja?',
            'a' => 'Da. Dry65 je walk-in salon za feniranje, samo dođete, bez termina. Ova stranica pokazuje trenutnu gužvu da odaberete pravo vreme za dolazak.',
            'cats' => ['live'],
        ],
        'live_koliko' => [
            'q' => 'Koliko se obično čeka za feniranje?',
            'a' => 'Zavisi od gužve, od bez čekanja kada smo slobodni do preko 45 minuta u špicu. Trenutnu procenu vidite na vrhu ove strane, uživo.',
            'cats' => ['live'],
        ],
        'live_pre_polaska' => [
            'q' => 'Kako da znam koliko se čeka pre nego što krenem?',
            'a' => 'Otvorite ovu stranicu (dry65.com/live) pre polaska. Status se ažurira uživo, pa vidite gužvu i procenu čekanja u realnom vremenu.',
            'cats' => ['live'],
        ],
        'live_najmanja_guzva' => [
            'q' => 'Kada je najmanja gužva u Dry65?',
            'a' => 'Najmirnije je obično radnim danima između 13h i 16h, pa ako Vam raspored dozvoljava, to je idealno vreme za opušteno feniranje uz najkraće čekanje. Pošto se gužva menja iz dana u dan, najsigurnije je da uživo proverite status na ovoj strani pre nego što krenete.',
            'cats' => ['live'],
        ],
        // ZA FIRME — B2B pitanja (kategorija 'za-firme', samo na /za-firme/ strani)
        'firme_kako' => [
            'q' => 'Kako funkcioniše feniranje kao benefit za zaposlene?',
            'a' => 'Firma izabere model (mesečni paket, deo firma ostatak zaposleni ili poklon vaučeri), a svaki zaposleni dobija svoj QR kod na telefonu. Zaposleni dolaze u Dry65 bez zakazivanja, pokažu QR kod na kasi i svaki dolazak se evidentira. Firma dobija jednu fakturu.',
            'cats' => ['za-firme'],
        ],
        'firme_cena' => [
            'q' => 'Koliko košta mesečni paket feniranja za firme?',
            'a' => 'Za pakete od 40 ili više feniranja mesečno cena je fiksna, 1.850 din po feniranju, bez obzira na dužinu kose. Za manji broj feniranja ili drugačiji dogovor, pošaljite prijavu i napravićemo ponudu po meri.',
            'cats' => ['za-firme'],
        ],
        'firme_deo' => [
            'q' => 'Može li firma da plati samo deo feniranja?',
            'a' => 'Može. U modelu „Deo firma, ostatak zaposleni" firma pokriva dogovoreni iznos svakog feniranja, a zaposleni na licu mesta doplaćuje razliku. Na kraju meseca firma dobija fakturu za broj stvarnih dolazaka, bez minimuma.',
            'cats' => ['za-firme'],
        ],
        'firme_vauceri' => [
            'q' => 'Da li prodajete poklon vaučere za zaposlene ili klijente?',
            'a' => 'Da. Digitalni poklon vaučer glasi na ime osobe, u iznosu koji vi odredite. Idealan je za Novu godinu, 8. mart ili rođendane. Osoba dobija QR kod, a posle usluge se iznos skida sa vaučera i ostatak ostaje za sledeći put.',
            'cats' => ['za-firme'],
        ],
        'firme_zakazivanje' => [
            'q' => 'Da li zaposleni moraju da zakazuju termin?',
            'a' => 'Ne. Dry65 je walk-in salon za feniranje, zaposleni dolaze kad im odgovara u radno vreme, ponedeljak do petak 08:00 do 20:00 i subotom 10:00 do 18:00. Trenutnu gužvu mogu da provere na dry65.com/live pre polaska.',
            'cats' => ['za-firme'],
        ],
        'firme_lokacija' => [
            'q' => 'Gde se nalazi salon i da li je blizu Airport City?',
            'a' => 'Dry65 je u kompleksu West 65 na Novom Beogradu, Omladinskih Brigada 86Ž, u blizini Airport City poslovne zone. Zaposleni iz okolnih kancelarija mogu da svrate pre posla, na pauzi ili posle radnog vremena.',
            'cats' => ['za-firme'],
        ],
        'firme_prijava' => [
            'q' => 'Kako da registrujem firmu?',
            'a' => 'Popunite online prijavu na ovoj strani: naziv firme, PIB, kontakt i model koji vas zanima. Javljamo vam se da potvrdimo detalje, a zatim zaposleni dobijaju svoje QR kodove. Prijava vas ni na šta ne obavezuje.',
            'cats' => ['za-firme'],
        ],
        // POKLON VAUČER (samo na /poklon-vaucer/)
        'vaucer_iznos' => [
            'q' => 'Na koji iznos može da glasi vaučer?',
            'a' => 'Iznos određujete vi. Feniranje košta od 1.400 din za kratku kosu, pa vaučer možete uzeti za jedan ili za više dolazaka.',
            'cats' => ['poklon-vaucer'],
        ],
        'vaucer_kupovina' => [
            'q' => 'Kako da kupim poklon vaučer za feniranje?',
            'a' => 'Pozovite ' . $biz['phone_display'] . ', pišite na Instagram ' . $biz['instagram'] . ' ili svratite u salon u West65.',
            'cats' => ['poklon-vaucer'],
        ],
        'vaucer_ostatak' => [
            'q' => 'Šta ako se ne potroši ceo iznos odjednom?',
            'a' => 'Posle usluge se skida samo njena cena, a ostatak ostaje na vaučeru za sledeći put.',
            'cats' => ['poklon-vaucer'],
        ],
        'vaucer_termin' => [
            'q' => 'Da li osoba sa vaučerom mora da zakaže?',
            'a' => 'Ne. Dry65 je walk-in salon, dolazi se kad odgovara, u radno vreme salona.',
            'cats' => ['poklon-vaucer'],
        ],
        // GENERALNA — za home + FAQ stranicu
        'zakazivanje' => [
            'q' => 'Da li treba da zakažem termin za feniranje u Dry65?',
            'a' => 'Ne, Dry65 je walk-in salon. Samo dođete kad Vam odgovara, bez zakazivanja i bez pritiska. Nalazimo se u lameli Ž kompleksa West 65 na Novom Beogradu, blizu West 65 mall-a.',
            'cats' => ['home', 'cenovnik', 'kontakt', 'faq'],
        ],
        'radno_vreme' => [
            'q' => 'Koje je radno vreme Dry65 salona?',
            'a' => 'Radimo od ponedeljka do petka 8:00 do 20:00, subotom 10:00 do 18:00. Nedeljom ne radimo.',
            'cats' => ['home', 'kontakt', 'faq'],
        ],
        'trajanje' => [
            'q' => 'Koliko traje jedno feniranje?',
            'a' => 'Standardno feniranje traje 20 do 45 minuta, u zavisnosti od dužine i gustine kose. Za extra dugu i gustu kosu potrebno je 45 do 60 minuta.',
            'cats' => ['home', 'usluge', 'faq'],
        ],
        'tehnike' => [
            'q' => 'Koje tehnike feniranja radite?',
            'a' => 'Radimo feniranje na talase, lokne, ravno, volumen, na četke i afro curls. Pored toga, imamo Hair Mask i Hair Infusion tretmane za dubinsku negu kose.',
            'cats' => ['home', 'usluge', 'faq'],
        ],
        'sisanje_farbanje' => [
            'q' => 'Da li radite šišanje ili farbanje?',
            'a' => 'Ne. Dry65 je specijalizovan isključivo za feniranje, stilizovanje i negu kose. Radimo jednu stvar, feniramo, i u tome smo najbolji.',
            'cats' => ['home', 'usluge', 'faq'],
        ],
        'proizvodi' => [
            'q' => 'Koje proizvode za kosu koristite?',
            'a' => 'Isključivo Schwarzkopf Professional preparate, vodeći svetski brend za profesionalnu salonsku negu kose.',
            'cats' => ['home', 'usluge', 'faq'],
        ],
        'hair_mask' => [
            'q' => 'Šta je Hair Mask tretman?',
            'a' => 'Hair Mask je dubinski tretman nege kose koji se radi uz feniranje. Dostupan u tri nivoa (Basic, Medium, Premium), sa opcijom parne stanice za dodatan efekat.',
            'cats' => ['usluge', 'faq'],
        ],

        // CENOVNIK
        'cena' => [
            'q' => 'Koliko košta feniranje u Dry65?',
            // dinamicki iz dry65_lengths() (sve duzine + EUR), po jeziku
            'a' => dry65_price_answer() . ' ' . t('Detaljan cenovnik svih usluga dostupan je na stranici Cenovnik.'),
            'cats' => ['home', 'cenovnik', 'faq'],
        ],
        'paketi_dostupni' => [
            'q' => 'Da li imate mesečne pakete?',
            'a' => 'Da. Imamo mesečne pakete od 4, 8 ili 12 feniranja mesečno, sa značajnom uštedom po feniranju. Uz svaki paket dobijate na poklon masažu glave i profesionalni tretman nege kose.',
            'cats' => ['cenovnik', 'paketi', 'faq'],
        ],
        'placanje' => [
            'q' => 'Kako se plaća, gotovina ili kartica?',
            'a' => 'Prihvatamo obе opcije: gotovinu i sve kartice (Visa, Mastercard, Maestro, Dinacard).',
            'cats' => ['cenovnik', 'kontakt', 'faq'],
        ],
        'poklon_vaucer' => [
            'q' => 'Da li dajete poklon vaučere?',
            'a' => 'Da. Poklon vaučer za feniranje ili mesečni paket je odličan poklon za prijateljicu, majku ili sestru. Za detalje pozovite ' . $biz['phone_display'] . ' ili pišite na Instagram ' . $biz['instagram'] . '.',
            'cats' => ['cenovnik', 'paketi', 'faq'],
        ],

        // PAKETI
        'paket_deljenje' => [
            'q' => 'Da li paket može da se deli sa drugom osobom?',
            'a' => 'Ne, mesečni paket je personalizovan. Ali odličan je za istu klijentkinju kojoj se sviđa da fenira više puta mesečno.',
            'cats' => ['paketi', 'faq'],
        ],
        'paket_prenos' => [
            'q' => 'Šta se dešava ako ne iskoristim sve termine u paketu?',
            'a' => 'Neiskorišćeni termini se ne prenose u sledeći mesec. Preporučujemo paket koji odgovara Vašoj realnoj frekvenciji, na primer 4 termina mesečno je odličan za nedeljno feniranje.',
            'cats' => ['paketi', 'faq'],
        ],
        'paket_nega' => [
            'q' => 'Da li paket uključuje tretmane nege kose?',
            'a' => 'Da, uz svaki mesečni paket dobijate na poklon masažu glave i profesionalni tretman nege kose (Hair Mask ili Hair Infusion).',
            'cats' => ['paketi', 'faq'],
        ],

        // LOKACIJA
        'lokacija' => [
            'q' => 'Gde se nalazi Dry65 salon?',
            'a' => 'Omladinskih Brigada 86Ž, lamela Ž, Novi Beograd, blizu West 65 mall-a i Airport City poslovne zone.',
            'cats' => ['home', 'kontakt', 'faq'],
        ],
        'engleski' => [
            'q' => 'Da li osoblje u Dry65 govori engleski?',
            'a' => 'Da, ceo tim u Dry65 govori engleski, pa nam rado dolaze i stranci koji žive ili borave u Beogradu. Nije potrebno zakazivanje, samo dođete.',
            'cats' => ['home', 'cenovnik', 'kontakt', 'faq'],
        ],
        'parking' => [
            'q' => 'Da li ima parking?',
            'a' => 'Da. U kompleksu West 65 prvi sat parkiranja je besplatan.',
            'cats' => ['kontakt', 'faq'],
        ],

        // OSTALO
        'trajanje_efekta' => [
            'q' => 'Koliko dugo drži feniranje?',
            'a' => 'Kvalitetno feniranje sa Schwarzkopf Professional preparatima drži 3 do 5 dana, u zavisnosti od tipa kose. Za produženo trajanje preporučujemo svilenu jastučnicu.',
            'cats' => ['home', 'usluge', 'faq'],
        ],
        'guzva' => [
            'q' => 'Ako je gužva, koliko čekam?',
            'a' => 'Prosek čekanja je 5 do 15 minuta. Za trenutan status pozovite ' . $biz['phone_display'] . ' pre dolaska.',
            'cats' => ['kontakt', 'faq'],
        ],
    ];
}

/* ---- Vrati FAQ pitanja po kategoriji (home, cenovnik, paketi, itd.) ---- */
function dry65_faqs_by_category($cat, $limit = null) {
    $all = dry65_faqs_data();
    $out = [];
    foreach ($all as $key => $item) {
        if (in_array($cat, $item['cats'], true)) {
            $out[$key] = ['q' => $item['q'], 'a' => $item['a']];
            if ($limit && count($out) >= $limit) break;
        }
    }
    return $out;
}

/* ---- Render FAQ sekcije (reusable — za home, cenovnik, paketi) ----
   Prikazuje FAQ u 2-kolonskom collapsible layout-u iznad footera.
   Automatski ispisuje FAQPage Schema markup za Google + AI. */
function dry65_render_faq_section($category, $title = null, $subtitle = null) {
    $faqs = dry65_faqs_by_category($category);
    if (empty($faqs)) return;

    $title    = $title    ?: 'Česta pitanja';
    $subtitle = $subtitle ?: 'Odgovori na najčešća pitanja o Dry65 salonu.';
    ?>
    <section class="section-sm bg-paper2" style="border-top:1px solid var(--sage-line);">
      <div class="wrap">
        <div style="display:flex;justify-content:space-between;align-items:flex-end;gap:20px;flex-wrap:wrap;margin-bottom:clamp(22px,3vw,36px);">
          <div>
            <span class="script" style="font-size:clamp(24px,3vw,36px);display:block;line-height:1;">FAQ</span>
            <h2 class="display" style="font-size:clamp(26px,3.6vw,42px);margin-top:4px;font-weight:400;"><?php echo esc_html($title); ?></h2>
            <?php if ($subtitle): ?>
              <p class="muted" style="margin-top:8px;font-size:15px;max-width:520px;"><?php echo esc_html($subtitle); ?></p>
            <?php endif; ?>
          </div>
          <?php $faq_page = get_page_by_path('faq'); if ($faq_page): ?>
            <a href="<?php echo esc_url(get_permalink($faq_page)); ?>" class="textlink"><?php echo t('Vidi sva pitanja'); ?></a>
          <?php endif; ?>
        </div>

        <div class="faq-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:clamp(12px,1.5vw,20px);">
          <?php foreach ($faqs as $item): ?>
            <details class="faq-item">
              <summary class="faq-q">
                <span><?php echo esc_html(t($item['q'])); ?></span>
                <span class="faq-icon" aria-hidden="true">+</span>
              </summary>
              <div class="faq-a"><?php echo wp_kses_post(t($item['a'])); ?></div>
            </details>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <?php
    // FAQPage Schema markup (JSON-LD) - direct AI SEO signal
    $schema = [
        '@context' => 'https://schema.org',
        '@type'    => 'FAQPage',
        'mainEntity' => [],
    ];
    foreach ($faqs as $item) {
        $schema['mainEntity'][] = [
            '@type' => 'Question',
            'name'  => t($item['q']),
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text'  => wp_strip_all_tags(t($item['a'])),
            ],
        ];
    }
    ?>
    <script type="application/ld+json"><?php echo wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?></script>
    <?php
}

/* ---- REVIEWS (CPT dry65_review) ---- */
function dry65_reviews() {
    $posts = get_posts([
        'post_type'      => 'dry65_review',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    ]);

    if (empty($posts)) {
        return [];
    }

    $out = [];
    foreach ($posts as $p) {
        $out[] = [
            'name'   => $p->post_title,
            'rating' => (int) (dry65_get_field('rating', $p->ID) ?: 5),
            'when'   => dry65_get_field('when', $p->ID) ?: '',
            'text'   => dry65_get_field('text', $p->ID) ?: '',
            'photo'  => dry65_get_field('photo', $p->ID) ?: '',
        ];
    }
    return $out;
}

/* ---- GALLERY (CPT dry65_gallery) ---- */
function dry65_gallery() {
    $posts = get_posts([
        'post_type'      => 'dry65_gallery',
        'posts_per_page' => -1,
        'orderby'        => 'menu_order',
        'order'          => 'ASC',
    ]);

    if (empty($posts)) {
        return [
            ['img' => 'assets/salon/s06.webp', 'tag' => 'Radne stanice'],
            ['img' => 'assets/salon/s01.webp', 'tag' => 'Salon'],
            ['img' => 'assets/salon/s14.webp', 'tag' => 'Zona za pranje'],
            ['img' => 'assets/salon/s02.webp', 'tag' => 'Zid sa fenovima'],
            ['img' => 'assets/salon/s05.webp', 'tag' => 'Ogledala'],
            ['img' => 'assets/salon/s10.webp', 'tag' => 'Čekaonica'],
            ['img' => 'assets/salon/s08.webp', 'tag' => 'Polica sa proizvodima'],
            ['img' => 'assets/salon/s04.webp', 'tag' => 'Lavabo'],
            ['img' => 'assets/salon/s13.webp', 'tag' => 'Enterijer'],
        ];
    }

    $out = [];
    foreach ($posts as $p) {
        $out[] = [
            'img' => dry65_get_field('image', $p->ID) ?: '',
            'tag' => dry65_get_field('tag', $p->ID) ?: $p->post_title,
        ];
    }
    return $out;
}

/* ---- NAV (static) ---- */
function dry65_nav() {
    $nav = [
        ['id' => 'o-nama',    'label' => 'O nama',    'slug' => 'o-nama'],
        ['id' => 'usluge',    'label' => 'Usluge',    'slug' => 'usluge'],
        ['id' => 'cenovnik',  'label' => 'Cenovnik',  'slug' => 'cenovnik'],
        ['id' => 'paketi',    'label' => 'Paketi',    'slug' => 'paketi'],
        ['id' => 'ambijent',  'label' => 'Ambijent',  'slug' => 'ambijent'],
        // ['id' => 'blog',      'label' => 'Blog',      'slug' => 'blog'], // privremeno sakriveno, vraćamo kad bude sadržaja
        ['id' => 'karijera',  'label' => 'Karijera',  'slug' => 'karijera'],
        ['id' => 'kontakt',   'label' => 'Kontakt',   'slug' => 'kontakt'],
    ];
    // Karijera se ne prikazuje na engleskoj verziji (samo SR)
    if (function_exists('dry65_is_en') && dry65_is_en()) {
        $nav = array_values(array_filter($nav, fn($i) => $i['slug'] !== 'karijera'));
    }
    return $nav;
}

function dry65_rsd($n) {
    return number_format($n, 0, ',', '.');
}
