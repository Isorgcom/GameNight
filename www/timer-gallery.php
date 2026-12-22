<?php
require_once __DIR__ . '/auth.php';
// Public: a look at what the tournament timer can show, before signing up.
$current = current_user();
$site_name  = get_setting('site_name', 'Game Night');
$nav_active = 'help';

// Same descriptions the editor's Library shows (BUILTIN_CARDS in timer_layouts.js).
$builtins = [
    'showcase'    => ['Default Layout', 'Navy and gold: a big clock, the blinds in a gold box, the next level and break, players, average stack and prize pool, a QR code, and a Phone screen for anyone who scans it.'],
    'classic'     => ['Classic', 'Royal blue with the clock in the middle, the game’s numbers down both sides and the payouts along the bottom.'],
    'black_green' => ['Black & Green', 'Black with green bars: a huge clock, the blinds in green, and the counts tucked into the strips at the top and bottom.'],
    'minimalist'  => ['Minimalist', 'Just the clock and the blinds, white on black, readable from across any room.'],
    'two_column'  => ['Two Column', 'A column of game numbers and payouts on the left, the clock and blinds on green on the right.'],
    'pcf'         => ['PCF Poker Chip Forum', 'Glossy plates on dark felt, made for the Poker Chip Forum: an orange blinds plate, the stats panel, a payout bar, a seat map at the final table, and its own stacked screens for a phone, in play and on a break.'],
    'cardroom'    => ['Card Room', 'A casino tournament clock in green: payouts down both sides, the level and clock in the middle, blinds and chip counts below, and a ticker along the bottom.'],
];

// Ready-made layouts the site admin shared with every host, with their card picture.
$shared = [];
foreach (get_db()->query('SELECT name, layout FROM timer_layouts WHERE is_global = 1 ORDER BY LOWER(name)')->fetchAll() as $r) {
    $doc = json_decode((string)$r['layout'], true);
    $lib = (is_array($doc) && is_array($doc['library'] ?? null)) ? $doc['library'] : [];
    $pic = is_string($lib['preview'] ?? null) ? $lib['preview'] : '';
    if ($pic === '' || !preg_match('#^/uploads/timer_layouts/[A-Za-z0-9_.-]+\.(jpe?g|png|webp)$#', $pic)) continue;
    $f = __DIR__ . $pic;
    $shared[] = ['name' => $r['name'], 'desc' => is_string($lib['description'] ?? null) ? $lib['description'] : '',
                 'src' => $pic . '?v=' . (@filemtime($f) ?: 0)];
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Timer Gallery &mdash; <?= $h($site_name) ?></title>
    <?php render_seo_meta('Timer Gallery', 'Example tournament timer displays: the built-in layouts and the ready-made looks any host can put on a TV, a projector or a phone.', 'timer-gallery.php'); ?>
    <link rel="stylesheet" href="/style.css?v=<?= $h(APP_VERSION . '.' . (@filemtime(__DIR__ . '/style.css') ?: 0)) ?>">
    <style>
        .tg { max-width: 1200px; margin: 0 auto 4rem; padding: 2.5rem 1.5rem 0; }
        .tg-head { max-width: 760px; margin-bottom: 1rem; }
        .tg-head h1 { font-size: 2.2rem; margin: 0 0 .5rem; color: var(--fg-0f172a, #0f172a); }
        .tg-head p { color: var(--fg-475569, #475569); margin: 0; font-size: 1.05rem; line-height: 1.65; }
        .tg-sec { margin-top: 2.75rem; }
        .tg-sec h2 { font-size: 1.25rem; margin: 0 0 .25rem; color: var(--fg-0f172a, #0f172a); }
        .tg-sec > p { margin: 0 0 1.1rem; color: var(--fg-64748b, #64748b); font-size: .95rem; }
        .tg-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 330px), 1fr)); gap: 1.4rem; }
        .tg-card { margin: 0; display: flex; flex-direction: column; background: var(--bg-ffffff, #ffffff);
                   border: 1px solid var(--bd-e2e8f0, #e2e8f0); border-radius: 12px; overflow: hidden;
                   box-shadow: 0 1px 3px rgba(15, 23, 42, .08); transition: transform .2s cubic-bezier(.4,0,.2,1), box-shadow .2s cubic-bezier(.4,0,.2,1); }
        .tg-card:hover { transform: translateY(-3px); box-shadow: 0 10px 24px rgba(15, 23, 42, .16); }
        /* The pictures are screens: a black well looks right in both modes. */
        .tg-shot { display: block; aspect-ratio: 16 / 9; background: #0b0f19; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0); }
        .tg-shot img { width: 100%; height: 100%; object-fit: contain; display: block; }
        .tg-card figcaption { padding: .9rem 1.1rem 1.1rem; }
        .tg-card strong { display: block; font-size: 1.02rem; color: var(--fg-0f172a, #0f172a); margin-bottom: .3rem; }
        .tg-card figcaption span { display: block; color: var(--fg-475569, #475569); font-size: .9rem; line-height: 1.55; }
        .tg-wide { display: grid; grid-template-columns: minmax(0, 3fr) minmax(0, 2fr); max-width: none; }
        .tg-wide .tg-shot { aspect-ratio: auto; border-bottom: 0; border-right: 1px solid var(--bd-e2e8f0, #e2e8f0); }
        .tg-wide .tg-shot img { height: auto; object-fit: initial; }
        .tg-wide figcaption { align-self: center; padding: 1.5rem; }
        .tg-wide strong { font-size: 1.15rem; }
        .tg-wide figcaption span { font-size: .95rem; }
        @media (max-width: 760px) {
            .tg-wide { grid-template-columns: 1fr; }
            .tg-wide .tg-shot { border-right: 0; border-bottom: 1px solid var(--bd-e2e8f0, #e2e8f0); }
        }
        @media (prefers-reduced-motion: reduce) { .tg-card, .tg-card:hover { transition: none; transform: none; } }
        .tg-back { display: inline-block; margin-top: 2.75rem; }
    </style>
</head>
<body>
<?php require __DIR__ . '/_nav.php'; ?>
<main class="tg">
    <header class="tg-head">
    <h1>Timer Gallery</h1>
    <p>A few of the displays the tournament timer can put on a TV, a projector or a phone. Every one of these is a layout you can use as it is, change in the layout editor, or start from to build your own. See the <a href="/help-timer.php">Timer Guide</a> for how.</p>
    </header>

<?php if ($shared): ?>
    <section class="tg-sec">
    <h2>Ready-made</h2>
    <p>Shared with every host. Pick one in the Library and it is on your display.</p>
    <div class="tg-grid">
<?php foreach ($shared as $s): ?>
        <figure class="tg-card">
            <a class="tg-shot" href="<?= $h($s['src']) ?>" target="_blank" rel="noopener"><img src="<?= $h($s['src']) ?>" alt="<?= $h($s['name']) ?> timer layout" loading="lazy"></a>
            <figcaption><strong><?= $h($s['name']) ?></strong><span><?= $h($s['desc']) ?></span></figcaption>
        </figure>
<?php endforeach; ?>
    </div>
    </section>
<?php endif; ?>

    <section class="tg-sec">
    <h2>Built-in</h2>
    <p>Always there, in every game&rsquo;s Load&hellip; list.</p>
    <div class="tg-grid">
<?php foreach ($builtins as $k => [$name, $desc]):
        $src = '/img/timer_library/' . $k . '.jpg?v=' . (@filemtime(__DIR__ . '/img/timer_library/' . $k . '.jpg') ?: 0); ?>
        <figure class="tg-card">
            <a class="tg-shot" href="<?= $h($src) ?>" target="_blank" rel="noopener"><img src="<?= $h($src) ?>" alt="<?= $h($name) ?> timer layout" loading="lazy"></a>
            <figcaption><strong><?= $h($name) ?></strong><span><?= $h($desc) ?></span></figcaption>
        </figure>
<?php endforeach; ?>
    </div>
    </section>

    <section class="tg-sec">
    <h2>Make your own</h2>
<?php $ed = '/img/help/timer-editor.jpg?v=' . (@filemtime(__DIR__ . '/img/help/timer-editor.jpg') ?: 0); ?>
    <figure class="tg-card tg-wide">
        <a class="tg-shot" href="<?= $h($ed) ?>" target="_blank" rel="noopener"><img src="<?= $h($ed) ?>" alt="The timer layout editor: a live preview, the layout tree and the cell inspector" loading="lazy"></a>
        <figcaption><strong>The layout editor</strong><span>Start from any layout above or a blank screen and change anything: colours, fonts, pictures, what each cell shows, break and phone screens, sounds and a live video feed. The preview follows every edit. <a href="/help-timer.php#building">How to build a layout</a>.</span></figcaption>
    </figure>
    </section>

    <a class="tg-back" href="/help-timer.php">&larr; Back to the Timer Guide</a>
</main>
<?php require __DIR__ . '/_footer.php'; ?>
</body>
</html>
