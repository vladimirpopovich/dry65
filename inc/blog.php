<?php
/* ============================================================
   Blog i poklon vaučer: poziv na akciju u tekstovima, povezani
   tekstovi, merenje klikova i jednokratna podešavanja.
   Oba dela sajta su samo na srpskom.
   ============================================================ */

/* Ima li bar jedan objavljen tekst (link u footeru se ne prikazuje na prazan blog). */
function dry65_blog_has_posts() {
    return (int) wp_count_posts('post')->publish > 0;
}

/* Jednokratno, bez ručnog rada na produkciji:
   1) napravi stranu /poklon-vaucer/
   2) skini Yoast noindex sa strane Blog, tek kad postoji prvi tekst */
add_action('admin_init', function () {
    if (get_option('dry65_voucher_page_v') !== '1') {
        if (!get_page_by_path('poklon-vaucer')) {
            $id = wp_insert_post([
                'post_title'  => 'Poklon vaučer',
                'post_name'   => 'poklon-vaucer',
                'post_status' => 'publish',
                'post_type'   => 'page',
            ]);
            if ($id && !is_wp_error($id)) {
                update_post_meta($id, '_wp_page_template', 'page-poklon-vaucer.php');
            }
        }
        update_option('dry65_voucher_page_v', '1');
    }

    /* Yoast ključna fraza i opis za stranu vaučera */
    if (get_option('dry65_voucher_seo_v') !== '1' && ($page = get_page_by_path('poklon-vaucer'))) {
        $seo = dry65_seo_map()['poklon-vaucer'];
        update_post_meta($page->ID, '_yoast_wpseo_focuskw', 'poklon vaučer za feniranje');
        update_post_meta($page->ID, '_yoast_wpseo_title', $seo['title']);
        update_post_meta($page->ID, '_yoast_wpseo_metadesc', $seo['desc']);
        wp_update_post(['ID' => $page->ID]);
        update_option('dry65_voucher_seo_v', '1');
    }

    if (get_option('dry65_blog_index_v') !== '1' && dry65_blog_has_posts()) {
        $blog = get_page_by_path('blog');
        if ($blog) {
            delete_post_meta($blog->ID, '_yoast_wpseo_meta-robots-noindex');
            wp_update_post(['ID' => $blog->ID]); // Yoast osvežava svoj indeks
        }
        update_option('dry65_blog_index_v', '1');
    }
});

/* Akcija na kraju teksta, prema kategoriji:
   pokloni -> vaučer, paketi -> paketi, sve ostalo -> dolazak (/live). */
function dry65_blog_cta_data() {
    $biz = dry65_biz();
    if (has_category(['pokloni', 'vauceri'])) {
        return [
            'title' => 'Poklonite feniranje',
            'text'  => 'Vaučer na iznos koji vi odredite. Osoba dolazi kad joj odgovara, bez zakazivanja.',
            'main'  => ['label' => 'Pogledajte poklon vaučer', 'url' => home_url('/poklon-vaucer/')],
            'alt'   => ['label' => 'Pozovite nas', 'url' => 'tel:' . $biz['phone']],
        ];
    }
    if (has_category('paketi')) {
        return [
            'title' => 'Feniranje svake nedelje',
            'text'  => 'Mesečni paketi od 4, 8 ili 12 feniranja, uz tretman nege na poklon.',
            'main'  => ['label' => 'Pogledajte pakete', 'url' => home_url('/paketi/')],
            'alt'   => ['label' => 'Koliko se sada čeka', 'url' => home_url('/live/')],
        ];
    }
    return [
        'title' => 'Dođite bez zakazivanja',
        'text'  => 'Proverite koliko se trenutno čeka i svratite kad vam odgovara. West65, Novi Beograd.',
        'main'  => ['label' => 'Koliko se sada čeka', 'url' => home_url('/live/')],
        'alt'   => ['label' => 'Kako do nas', 'url' => $biz['maps_url']],
    ];
}

/* Do 3 povezana teksta: prvo iz iste kategorije, pa najnoviji. */
function dry65_blog_related($post_id, $limit = 3) {
    $base = ['post_type' => 'post', 'posts_per_page' => $limit, 'post__not_in' => [$post_id]];
    $cats = wp_get_post_categories($post_id);
    $out  = $cats ? get_posts($base + ['category__in' => $cats]) : [];
    if (count($out) < $limit) {
        $more = $base;
        $more['posts_per_page'] = $limit - count($out);
        $more['post__not_in']   = array_merge([$post_id], wp_list_pluck($out, 'ID'));
        $out = array_merge($out, get_posts($more));
    }
    return $out;
}

/* GA4 događaj "cta_klik" na blogu i vaučer strani: šta je kliknuto i sa koje strane. */
add_action('wp_footer', function () {
    if (!(is_home() || is_singular('post') || is_category() || is_page('poklon-vaucer'))) return;
    ?>
    <script data-no-optimize="1">
    document.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('a[href]');
      if (!a || typeof gtag !== 'function') return;
      var h = a.getAttribute('href'), cilj = '';
      if (h.indexOf('tel:') === 0) cilj = 'telefon';
      else if (h.indexOf('instagram.com') > -1) cilj = 'instagram';
      else if (h.indexOf('google.com/maps') > -1) cilj = 'mapa';
      else if (h.indexOf('google.com/search') > -1) cilj = 'recenzije';
      else if (/\/live\/?($|[?#])/.test(h)) cilj = 'live';
      else if (/\/poklon-vaucer\/?($|[?#])/.test(h)) cilj = 'vaucer';
      else if (/\/paketi\/?($|[?#])/.test(h)) cilj = 'paketi';
      if (cilj) gtag('event', 'cta_klik', { cilj: cilj, strana: location.pathname, send_to: 'G-LWNT24N69L' });
    });
    </script>
    <?php
});

/* Google Business kartica ispod teksta: ocena i broj recenzija iz Places API
   (keširano, bez ugrađene mape i bez Google skripti). Bez ocene ako API ne vrati podatke. */
function dry65_blog_google_card() {
    $biz = dry65_biz();
    $g   = function_exists('dry65_google_meta') ? dry65_google_meta() : ['rating' => 0, 'total' => 0];
    ?>
    <aside class="card google-card" style="margin-top:48px;padding:clamp(24px,3vw,32px);">
      <p class="muted" style="font-size:13px;">Dry65 na Google-u</p>
      <p class="display" style="font-size:clamp(24px,3vw,30px);font-weight:400;margin:6px 0 0;">Dry65, Blowout Hair Bar</p>
      <?php if ($g['rating'] > 0 && $g['total'] > 0): ?>
        <p style="margin-top:10px;">
          <strong><?php echo esc_html(number_format($g['rating'], 1, ',', '')); ?></strong>
          <span aria-hidden="true" style="color:var(--clay);">★★★★★</span>
          <span class="muted">(<?php echo (int) $g['total']; ?> recenzija)</span>
        </p>
      <?php endif; ?>
      <p style="margin-top:10px;"><?php echo esc_html($biz['address']); ?></p>
      <ul style="list-style:none;padding:0;margin:10px 0 0;font-size:15px;">
        <?php foreach ($biz['hours'] as $h): ?>
          <li><?php echo esc_html($h['day'] . ': ' . $h['time']); ?></li>
        <?php endforeach; ?>
      </ul>
      <div class="btn-row" style="margin-top:20px;">
        <a href="<?php echo esc_url($biz['maps_url']); ?>" target="_blank" rel="noopener" class="btn btn-dark">Otvori mapu</a>
        <a href="<?php echo esc_url($biz['reviews_url']); ?>" target="_blank" rel="noopener" class="btn btn-outline">Pročitaj recenzije</a>
      </div>
    </aside>
    <?php
}

/* [dry65_google] stavlja Google karticu na željeno mesto u tekstu.
   Bez njega se kartica ispisuje ispod teksta. */
add_shortcode('dry65_google', function () {
    ob_start();
    dry65_blog_google_card();
    return ob_get_clean();
});

/* [dry65_shorts ids="ID1,ID2"] — "Iz našeg salona": YouTube Shorts sa sličicom iz teme
   (assets/shorts/ID.webp). YouTube se učitava tek na klik. */
add_shortcode('dry65_shorts', function ($atts) {
    $atts = shortcode_atts(['ids' => '', 'naslov' => 'Iz našeg salona'], $atts);
    $items = [];
    foreach (explode(',', $atts['ids']) as $id) {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '', $id);
        if ($id && file_exists(get_template_directory() . "/assets/shorts/$id.webp")) $items[] = $id;
    }
    if (!$items) return '';
    ob_start(); ?>
    <div class="shorts">
      <h3><?php echo esc_html($atts['naslov']); ?></h3>
      <div class="shorts-row">
        <?php foreach ($items as $i => $id): ?>
          <a class="short" href="https://www.youtube.com/shorts/<?php echo esc_attr($id); ?>" data-yt="<?php echo esc_attr($id); ?>" target="_blank" rel="noopener" aria-label="Pusti video <?php echo $i + 1; ?> iz salona Dry65">
            <img src="<?php echo esc_url(get_template_directory_uri() . "/assets/shorts/$id.webp"); ?>" alt="Feniranje u salonu Dry65, video <?php echo $i + 1; ?>" width="400" height="598" loading="lazy" decoding="async">
          </a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
    return ob_get_clean();
});

/* Klik na sličicu otvara video u modalu (na telefonu kao donji list). YouTube se učitava
   tek tada i gasi se zatvaranjem. Bez JS-a link vodi na YouTube. */
add_action('wp_footer', function () {
    if (!is_singular('post') || !has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'dry65_shorts')) return;
    ?>
    <dialog class="video-modal" aria-label="Video iz salona Dry65">
      <button type="button" class="video-close" aria-label="Zatvori video">×</button>
      <div class="video-frame"></div>
    </dialog>
    <script data-no-optimize="1">
    (function () {
      var d = document.querySelector('.video-modal');
      if (!d || !d.showModal) return;
      var box = d.querySelector('.video-frame');
      document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a.short[data-yt]');
        if (!a || e.metaKey || e.ctrlKey) return;
        e.preventDefault();
        var f = document.createElement('iframe');
        f.src = 'https://www.youtube-nocookie.com/embed/' + a.dataset.yt + '?autoplay=1&playsinline=1&rel=0';
        f.allow = 'autoplay; encrypted-media; picture-in-picture';
        f.allowFullscreen = true;
        f.title = 'Video iz salona Dry65';
        box.replaceChildren(f);
        d.showModal();
        document.documentElement.style.overflow = 'hidden';
      });
      // klik na X ili na zatamnjenu pozadinu
      d.addEventListener('click', function (e) {
        if (e.target === d || e.target.closest('.video-close')) d.close();
      });
      d.addEventListener('close', function () {
        box.replaceChildren();
        document.documentElement.style.overflow = '';
      });
    })();
    </script>
    <?php
});

/* [dry65_recenzija ime="Marija"] — prava Google recenzija (iz keša), po imenu autora.
   Ako recenzija više nije dostupna, ništa se ne ispisuje. */
add_shortcode('dry65_recenzija', function ($atts) {
    $ime = shortcode_atts(['ime' => ''], $atts)['ime'];
    if (!$ime || !function_exists('dry65_google_reviews')) return '';
    foreach (dry65_google_reviews() as $r) {
        if (empty($r['text']) || (int) $r['rating'] < 4 || stripos($r['name'], $ime) === false) continue;
        return '<figure class="card post-review">'
            . '<div aria-label="Ocena ' . (int) $r['rating'] . ' od 5" class="post-review-stars">' . str_repeat('★', (int) $r['rating']) . '</div>'
            . '<blockquote>' . nl2br(esc_html($r['text'])) . '</blockquote>'
            . '<figcaption>' . esc_html($r['name']) . ', Google recenzija</figcaption>'
            . '</figure>';
    }
    return '';
});
