<?php
/*
Template Name: Poklon vaučer
*/
get_header();
$biz     = dry65_biz();
$lengths = dry65_lengths();
$maps    = $biz['maps_url'];

$steps = [
    ['n' => '1', 't' => 'Izaberete iznos', 'd' => 'Iznos određujete vi, za jedno feniranje ili za više dolazaka.'],
    ['n' => '2', 't' => 'Javite nam se', 'd' => 'Pozovite, pišite na Instagram ili svratite u salon i dogovaramo vaučer.'],
    ['n' => '3', 't' => 'Papirni vaučer ili QR kod', 'd' => 'Vaučer glasi na ime, a možete ga uručiti u koverti ili kao QR kod. Posle usluge iznos se skida, a ostatak ostaje za sledeći put.'],
];

$people = [
    'Poklon za mamu' => 'Poklonite mami malo vremena samo za sebe. Umesto još jednog poklona koji će stajati na polici, izaberite poklon vaučer za feniranje i pružite joj priliku da se opusti dok neko drugi brine o njenoj kosi.',
    'Poklon za devojku ili suprugu' => 'Bilo da se sprema za izlazak, proslavu ili važan događaj, lepo isfenirana kosa uvek je dobrodošla. Poklon vaučer za feniranje je lep način da je obradujete i poklonite joj malo vremena za sebe.',
    'Poklon za sestru ili prijateljicu' => 'Poklonite joj vaučer za feniranje, a možete i da dođete zajedno. Pretvorite običnu posetu salonu u mali zajednički ritual i provedite vreme zajedno.',
    'Poklon za koleginicu ili poslovnu saradnicu' => 'Tražite pažljiv i praktičan poklon za koleginicu, zaposlenu ili poslovnu saradnicu? Poklon vaučer za feniranje je lep znak pažnje koji pruža priliku za opuštanje i profesionalno stilizovanje kose. Za veći broj vaučera i objedinjeno fakturisanje pogledajte našu ponudu za <a href="' . esc_url(home_url('/za-firme/')) . '" class="textlink">feniranje za firme</a>.',
    'Poklon za prijateljicu koja voli da bude sređena' => 'Za prijateljicu koja voli lepu frizuru i redovno vodi računa o svojoj kosi, poklon vaučer za feniranje je pravi izbor. Poklonite joj iskustvo koje će zaista iskoristiti.',
];
?>

<main class="page-enter">

<section class="bg-paper2 section-sm" style="padding-top:clamp(24px,3vw,40px);">
  <div class="wrap">
    <span class="script" style="font-size:clamp(28px,3.6vw,44px);display:block;margin-bottom:4px;">Poklon</span>
    <h1 class="display caps" style="font-size:clamp(30px,4.2vw,52px);margin-top:4px;max-width:24ch;line-height:1.0;letter-spacing:0.01em;">
      Poklon vaučer za feniranje
    </h1>
    <p class="lead" style="margin-top:26px;max-width:640px;">
      Za Novu godinu, 8. mart ili rođendan. Poklonite mami, devojci, sestri ili koleginici feniranje u Dry65, a ona dolazi kad joj odgovara, bez zakazivanja.
    </p>
    <div class="btn-row" style="margin-top:26px;">
      <a href="tel:<?php echo esc_attr($biz['phone']); ?>" class="btn btn-dark">Pozovite za vaučer</a>
      <a href="<?php echo esc_url($biz['instagram_url']); ?>" target="_blank" rel="noopener" class="btn btn-outline">Pišite na Instagram</a>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <h2 class="display" style="font-size:clamp(26px,3.6vw,42px);font-weight:400;margin-bottom:28px;">Kako funkcioniše</h2>
    <div class="grid cols-3">
      <?php foreach ($steps as $s): ?>
        <div class="card" style="padding:28px;">
          <span class="chip"><?php echo esc_html($s['n']); ?></span>
          <h3 class="display" style="font-size:26px;margin-top:16px;font-weight:400;"><?php echo esc_html($s['t']); ?></h3>
          <p style="margin-top:10px;"><?php echo esc_html($s['d']); ?></p>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="section" style="padding-top:0;">
  <div class="wrap" style="max-width:720px;">
    <?php foreach ($people as $title => $text): ?>
      <h2 class="display" style="font-size:clamp(24px,2.8vw,32px);font-weight:400;margin-top:36px;"><?php echo esc_html($title); ?></h2>
      <p style="margin-top:10px;"><?php echo wp_kses_post($text); ?></p>
    <?php endforeach; ?>
  </div>
</section>

<section class="section bg-paper2">
  <div class="wrap" style="max-width:720px;">
    <h2 class="display" style="font-size:clamp(26px,3.6vw,42px);font-weight:400;">Koliki iznos pokloniti</h2>
    <p style="margin-top:14px;">Cena feniranja zavisi od dužine kose, pa vam ovo može pomoći da procenite iznos.</p>
    <ul style="list-style:none;padding:0;margin:22px 0 0;">
      <?php foreach ($lengths as $l): ?>
        <li class="row" style="justify-content:space-between;gap:16px;padding:14px 0;border-bottom:1px solid var(--sage-line);">
          <span><?php echo esc_html($l['label']); ?> kosa</span>
          <span><?php echo esc_html(dry65_rsd($l['price'])); ?> din</span>
        </li>
      <?php endforeach; ?>
    </ul>
    <p style="margin-top:22px;">
      Za redovno feniranje pogledajte i <a href="<?php echo esc_url(home_url('/paketi/')); ?>" class="textlink">mesečne pakete</a>.
    </p>
    <div class="btn-row" style="margin-top:26px;">
      <a href="tel:<?php echo esc_attr($biz['phone']); ?>" class="btn btn-dark"><?php echo esc_html($biz['phone_display']); ?></a>
      <a href="<?php echo esc_url($maps); ?>" target="_blank" rel="noopener" class="btn btn-outline">Kako do salona</a>
    </div>
  </div>
</section>

<?php dry65_render_faq_section('poklon-vaucer', 'Pitanja o vaučeru', 'Najčešća pitanja o poklon vaučeru za feniranje.'); ?>

</main>

<?php get_footer(); ?>
