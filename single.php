<?php get_header(); ?>

<main class="page-enter">
<?php while (have_posts()): the_post(); $cats = get_the_category(); ?>

<section class="bg-paper2 section-sm" style="padding-top:clamp(24px,3vw,40px);padding-bottom:clamp(20px,2.5vw,32px);">
  <div class="wrap" style="max-width:800px;">
    <a href="<?php echo esc_url(get_post_type_archive_link('post')); ?>" class="textlink" style="font-size:13px;margin-bottom:24px;display:inline-flex;">Blog</a>
    <div>
      <?php if ($cats) echo '<span class="chip">' . esc_html($cats[0]->name) . '</span>'; ?>
    </div>
    <h1 class="display" style="font-size:clamp(32px,4.6vw,56px);margin-top:14px;line-height:1.08;font-weight:400;">
      <?php the_title(); ?>
    </h1>
    <p class="muted" style="font-size:14px;margin-top:16px;"><?php echo esc_html(get_the_date('j.n.Y.')); ?></p>
  </div>
</section>

<article class="section">
  <div class="wrap" style="max-width:800px;">
    <?php // naslovna se ne ponavlja ako je ista slika već u tekstu
    if (has_post_thumbnail() && !has_shortcode(get_the_content(), 'dry65_shorts') && strpos(get_the_content(), 'wp-image-' . get_post_thumbnail_id()) === false): ?>
    <div style="aspect-ratio:16/9;border-radius:var(--radius-lg);overflow:hidden;margin-bottom:clamp(32px,5vw,56px);">
      <?php the_post_thumbnail('full', ['style' => 'width:100%;height:100%;object-fit:cover;display:block;']); ?>
    </div>
    <?php endif; ?>
    <div class="entry-content post-body">
      <?php the_content(); ?>
    </div>

    <?php $cta = dry65_blog_cta_data(); ?>
    <aside class="card" style="margin-top:48px;padding:clamp(24px,3vw,36px);">
      <h2 class="display" style="font-size:clamp(24px,3vw,34px);font-weight:400;margin:0;"><?php echo esc_html($cta['title']); ?></h2>
      <p style="margin-top:10px;"><?php echo esc_html($cta['text']); ?></p>
      <div class="btn-row" style="margin-top:22px;">
        <a href="<?php echo esc_url($cta['main']['url']); ?>" class="btn btn-dark"><?php echo esc_html($cta['main']['label']); ?></a>
        <a href="<?php echo esc_url($cta['alt']['url']); ?>" class="btn btn-outline"><?php echo esc_html($cta['alt']['label']); ?></a>
      </div>
    </aside>

    <?php if (!has_shortcode(get_the_content(), 'dry65_google')) dry65_blog_google_card(); ?>
  </div>
</article>

<?php $related = dry65_blog_related(get_the_ID()); if ($related): ?>
<section class="section-sm bg-paper2">
  <div class="wrap">
    <h2 class="display" style="font-size:clamp(24px,3vw,36px);font-weight:400;margin-bottom:24px;">Pročitajte i</h2>
    <div class="grid cols-3">
      <?php foreach ($related as $r): ?>
        <a class="card hover" href="<?php echo esc_url(get_permalink($r)); ?>" style="display:block;padding:26px;">
          <span class="muted" style="font-size:13px;"><?php echo esc_html(get_the_date('j.n.Y.', $r)); ?></span>
          <h3 class="display" style="font-size:24px;margin-top:8px;font-weight:400;"><?php echo esc_html(get_the_title($r)); ?></h3>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php endwhile; ?>
</main>

<?php get_footer(); ?>
