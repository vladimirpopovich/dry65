<?php
/* ============================================================
   Jednokratni uvoz prvih blog tekstova (inc/seed-blog/posts.json + slike).
   Pokreće se kad administrator otvori wp-admin. Postojeći tekst sa
   istom adresom se ne dira, pa kasnije izmene u adminu ostaju.
   ============================================================ */

add_action('admin_init', function () {
    if (get_option('dry65_seed_blog_v') === '1' || wp_doing_ajax() || !current_user_can('manage_options')) return;
    update_option('dry65_seed_blog_v', '1'); // odmah, da dva zahteva ne uvezu duplo
    dry65_seed_blog_run();
}, 5);

function dry65_seed_blog_image($img, $post_id) {
    foreach (['file', 'media', 'image'] as $f) require_once ABSPATH . "wp-admin/includes/$f.php";
    $tmp = wp_tempnam($img['file']);
    copy(__DIR__ . '/seed-blog/' . $img['file'], $tmp);
    $id = media_handle_sideload(['name' => $img['file'], 'tmp_name' => $tmp], $post_id, $img['alt']);
    if (is_wp_error($id)) { @unlink($tmp); return 0; }
    update_post_meta($id, '_wp_attachment_image_alt', $img['alt']);
    return $id;
}

function dry65_seed_blog_run($suffix = '') {
    $posts = json_decode((string) file_get_contents(__DIR__ . '/seed-blog/posts.json'), true);
    $made = [];
    if (!$posts) return $made;
    kses_remove_filters();
    foreach ($posts as $p) {
        $slug = $p['slug'] . $suffix;
        if (get_page_by_path($slug, OBJECT, 'post')) continue;

        $term = term_exists($p['category'][0], 'category') ?: wp_insert_term($p['category'][1], 'category', ['slug' => $p['category'][0]]);
        $id = wp_insert_post([
            'post_type'     => 'post',
            'post_status'   => 'publish',
            'post_name'     => $slug,
            'post_title'    => $p['title'],
            'post_excerpt'  => $p['excerpt'],
            'post_date'     => $p['date'],
            'post_date_gmt' => get_gmt_from_date($p['date']),
            'post_category' => is_wp_error($term) ? [] : [(int) $term['term_id']],
        ]);
        if (!$id || is_wp_error($id)) continue;

        $content = $p['content'];
        $by_file = [];
        foreach ($p['images'] as $img) {
            $html = '';
            if ($att = dry65_seed_blog_image($img, $id)) {
                $by_file[$img['file']] = $att;
                [$url, $w, $h] = wp_get_attachment_image_src($att, 'full');
                $html = '<!-- wp:image {"id":' . $att . ',"sizeSlug":"full"} -->' . "\n"
                    . '<figure class="wp-block-image size-full"><img src="' . esc_url(wp_make_link_relative($url)) . '" alt="' . esc_attr($img['alt']) . '" width="' . (int) $w . '" height="' . (int) $h . '" class="wp-image-' . $att . '"/></figure>' . "\n"
                    . '<!-- /wp:image -->';
            }
            $content = str_replace($img['token'], $html, $content);
        }
        wp_update_post(['ID' => $id, 'post_content' => wp_slash($content)]);

        $thumb = $by_file[$p['thumb']['file']] ?? dry65_seed_blog_image($p['thumb'], $id);
        if ($thumb) set_post_thumbnail($id, $thumb);
        foreach ($p['meta'] as $k => $v) update_post_meta($id, $k, $v);
        wp_update_post(['ID' => $id]); // Yoast osvežava svoj indeks
        $made[] = $id;
    }
    kses_init();
    return $made;
}
