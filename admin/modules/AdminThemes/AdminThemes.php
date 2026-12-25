<?php
/**
 * @file admin/modules/AdminThemes/AdminThemes.php
 * @desc Admin theme picker + per-user Display & Accessibility controls.
 *       Picking applies live (admin-themes.js) and persists per user.
 *       v2 — rewritten simple: native controls + inline styles, no fancy
 *       panel classes that could collide/hide. Get it rendering, polish later.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) require_once __DIR__ . '/../../config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
require_once __DIR__ . '/theme_lib.inc.php';

$AT_AVAIL    = admin_themes_available();
$AT_PREFS    = admin_themes_load_prefs();
$AT_ACTIVE   = admin_themes_resolve();
$AT_DEFAULT  = $AT_PREFS['site_default'] ?? 'luminal';
$AT_ISADMIN  = admin_themes_is_admin();
$AT_DISP     = admin_themes_resolve_display();
$AT_PALETTES = admin_themes_palettes();
$AT_FONTS    = admin_themes_fonts();
$AT_CUSTOM   = (isset($AT_PREFS['custom_themes']) && is_array($AT_PREFS['custom_themes'])) ? $AT_PREFS['custom_themes'] : [];

$AT_PREVIEW = [
    'luminal' => ['bg' => 'linear-gradient(150deg,#0b0b0f,#10162e)', 'accent' => '#2e4fd6', 'controls' => 'none',    'desc' => 'The default Luminal admin look — dark glassmorphic blue.'],
    'macos'   => ['bg' => 'linear-gradient(150deg,#48267a,#0a84ff)', 'accent' => '#0a84ff', 'controls' => 'mac',     'desc' => 'macOS graphite — menubar with a theme switch and clock.'],
    'windows' => ['bg' => 'linear-gradient(160deg,#143c6e,#4cc2ff)', 'accent' => '#4cc2ff', 'controls' => 'windows', 'desc' => 'Windows 11 dark Mica — Segoe type, squared-soft surfaces.'],
    'linux'   => ['bg' => 'linear-gradient(160deg,#2c001e,#e95420)', 'accent' => '#e95420', 'controls' => 'linux',   'desc' => 'Ubuntu / GNOME (Yaru) — aubergine + orange header bars.'],
];

/* the Admin Panel's Dark / Light (also on My Account) — saved here before anything is printed. Guarded. */
if (is_file(SITE_ROOT . '/admin/includes/admin_mode.php')) { require_once SITE_ROOT . '/admin/includes/admin_mode.php'; am_mode_post(); }

require_once SITE_ROOT . '/admin/admin_header.php';
?>

<?php if (function_exists('am_mode_card')) am_mode_card();   /* Admin Panel theme, Dark / Light */ ?>

<?php $AT_GS = (isset($AT_PREFS['display']['site_default']) && is_array($AT_PREFS['display']['site_default'])) ? $AT_PREFS['display']['site_default'] : []; ?>
<?php if ($AT_ISADMIN): ?>
<!-- ================= GLOBAL SETTINGS · CMS-wide defaults (superadmin) ================= -->
<div id="atg" style="border:1px solid rgba(255,255,255,.2);border-radius:12px;background:linear-gradient(145deg,rgba(40,26,66,.55),rgba(15,20,40,.45));padding:15px 20px;margin:22px 0 22px;">
  <h2 style="margin:0 0 3px;font-size:1.15rem;font-weight:700;">🌐 Global Settings
    <span style="font-weight:400;font-size:11px;opacity:.55;">CMS-wide defaults · superadmin</span>
    <span id="atg-saved" style="font-size:12px;font-weight:600;color:#34d399;opacity:0;transition:opacity .25s;margin-left:6px;">✓ Saved</span>
  </h2>
  <p style="margin:0 0 13px;opacity:.8;font-size:12.5px;line-height:1.5;">Seeds <strong>every user on this site</strong> (the <code>site&nbsp;default</code> layer). A colour left on <em>built-in</em> changes nothing. Users can still override each colour in their personal panel&nbsp;&rarr;.</p>
  <div id="atg-editor"></div>
</div>
<?php endif; ?>

<!-- two-column layout: themes (left) · personal Display & Accessibility (right) -->
<div class="at-layout">

<!-- ================= DISPLAY & ACCESSIBILITY (right column) ================= -->
<div id="adx" style="border:1px solid rgba(255,255,255,.18);border-radius:12px;background:rgba(0,0,0,.28);padding:18px 20px;margin:0 0 26px;">
  <h2 style="margin:0 0 4px;font-size:1.3rem;font-weight:700;">🔆 Display &amp; Accessibility <span id="adx-saved" style="font-size:12px;font-weight:600;color:#34d399;opacity:0;transition:opacity .25s;">✓ Saved</span></h2>
  <p style="margin:0 0 16px;opacity:.8;font-size:13px;line-height:1.5;">Your personal settings, on top of any theme. Size, contrast, layout and type apply <strong>instantly and save automatically</strong>. Colours show in the Preview first and are kept when you press <strong>Save colours</strong> (or Save settings).</p>

  <div style="display:grid;grid-template-columns:130px 1fr;gap:13px 16px;align-items:center;">

    <label for="adx-scale">Text size</label>
    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <button type="button" id="adx-minus">A&minus;</button>
      <input type="range" id="adx-scale" min="0.85" max="1.6" step="0.01" value="<?= htmlspecialchars((string)$AT_DISP['scale']) ?>" style="flex:1;min-width:200px;max-width:340px;">
      <button type="button" id="adx-plus">A+</button>
      <span id="adx-scaleval" style="min-width:46px;font-weight:600;"><?= round($AT_DISP['scale'] * 100) ?>%</span>
    </div>

    <label for="adx-contrast">Contrast</label>
    <select id="adx-contrast">
      <option value="normal">Normal</option>
      <option value="high">High contrast</option>
    </select>

    <label for="adx-density">Density</label>
    <select id="adx-density">
      <option value="compact">Compact</option>
      <option value="cozy">Cozy</option>
      <option value="roomy">Roomy</option>
    </select>

    <label for="adx-tactile">Tactile UI</label>
    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;"><input type="checkbox" id="adx-tactile"> <span style="opacity:.75;font-size:12.5px;">drop shadows + bold hovers</span></label>

    <label for="adx-font">Typeface</label>
    <select id="adx-font">
      <option value="">Default (system)</option>
      <?php foreach ($AT_FONTS as $fk => $f): ?>
      <option value="<?= htmlspecialchars($fk) ?>"><?= htmlspecialchars($f['label']) ?></option>
      <?php endforeach; ?>
    </select>

    <label for="adx-palette">Background</label>
    <select id="adx-palette">
      <option value="">Default (dark)</option>
      <?php foreach ($AT_PALETTES as $pk => $p): ?>
      <option value="<?= htmlspecialchars($pk) ?>"><?= htmlspecialchars($p['label']) ?></option>
      <?php endforeach; ?>
    </select>

    <div id="adx-colours" style="grid-column:1/-1;"><!-- colour editor + live preview, built by the script below --></div>

    <label>Presets</label>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <button type="button" class="adx-preset" data-preset="comfort">Comfort</button>
      <button type="button" class="adx-preset" data-preset="large">Large + Contrast</button>
      <button type="button" class="adx-preset" data-preset="compact">Compact</button>
      <button type="button" class="adx-preset" data-preset="default">Default</button>
    </div>

    <?php if ($AT_ISADMIN): ?>
    <label>Save look <span class="adx-sub">as a reusable theme</span></label>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <button type="button" id="adx-save-theme" style="background:#4c6fff;border-color:#4c6fff;color:#fff;font-weight:700;">💾 Save as new theme…</button>
    </div>
    <?php endif; ?>

    <label>Theme file <span class="adx-sub">portable JSON</span></label>
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <button type="button" id="adx-export">⬇ Export JSON</button>
      <button type="button" id="adx-import">⬆ Import JSON</button>
    </div>

    <label></label>
    <div style="margin-top:2px;">
      <button type="button" id="adx-save" style="background:#34d399;border-color:#34d399;color:#04210f;font-weight:700;padding:8px 18px;">💾 Save settings</button>
      <span style="opacity:.6;font-size:12px;margin-left:8px;">changes also auto-save</span>
    </div>

  </div>
</div>

<!-- ================= THEME PICKER (left column) ================= -->
<div class="at-col-themes">
<h2 style="margin:0 0 10px;font-size:1.3rem;font-weight:700;">🎨 Theme</h2>
<div class="at-picker-intro" style="margin:0 0 16px;opacity:.85;max-width:760px;line-height:1.6;">
  Choose how <strong>your</strong> admin panel looks — saved to your account. Click a theme to apply it instantly.
  <?php if ($AT_ISADMIN): ?><br><span style="opacity:.75;">As an admin you can also set the <em>site default</em>.</span><?php endif; ?>
</div>

<div class="at-grid">
<?php foreach ($AT_AVAIL as $slug => $meta):
    $pv = $AT_PREVIEW[$slug] ?? $AT_PREVIEW['luminal'];
    $isActive  = ($slug === $AT_ACTIVE);
    $isDefault = ($slug === $AT_DEFAULT);
?>
  <div class="at-card<?= $isActive ? ' active' : '' ?>" data-slug="<?= htmlspecialchars($slug) ?>">
    <div class="at-card-preview" style="background:<?= $pv['bg'] ?>;">
      <div class="at-mock-window">
        <div class="at-mock-titlebar at-ctl-<?= $pv['controls'] ?>">
          <span class="at-mock-ctl c1"></span><span class="at-mock-ctl c2"></span><span class="at-mock-ctl c3"></span>
          <span class="at-mock-title">Dashboard</span>
        </div>
        <div class="at-mock-body">
          <span class="at-mock-line w70"></span><span class="at-mock-line w90"></span><span class="at-mock-line w50"></span>
          <span class="at-mock-chip" style="background:<?= $pv['accent'] ?>;"></span>
        </div>
      </div>
    </div>
    <div class="at-card-foot">
      <div class="at-card-name">
        <?= htmlspecialchars($meta['label']) ?>
        <?php if ($isDefault): ?><span class="at-badge">site default</span><?php endif; ?>
      </div>
      <div class="at-card-desc"><?= htmlspecialchars($pv['desc']) ?></div>
      <div class="at-card-actions">
        <button type="button" class="at-use<?= $isActive ? ' is-active' : '' ?>" data-slug="<?= htmlspecialchars($slug) ?>"><?= $isActive ? '✓ Active' : 'Use' ?></button>
        <?php if ($AT_ISADMIN): ?>
        <button type="button" class="at-default<?= $isDefault ? ' is-default' : '' ?>" data-slug="<?= htmlspecialchars($slug) ?>"><?= $isDefault ? 'Default' : 'Set default' ?></button>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endforeach; ?>
</div>

<?php if (!empty($AT_CUSTOM)): ?>
<h2 style="margin:24px 0 10px;font-size:1.05rem;font-weight:700;">💾 Saved themes</h2>
<div class="at-cgrid">
<?php foreach ($AT_CUSTOM as $cid => $ct):
    $cd = is_array($ct['display'] ?? null) ? $ct['display'] : [];
    $sw = function ($v, $def) { $v = (string)$v; return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : $def; };
?>
  <div class="at-ccard" data-id="<?= htmlspecialchars($cid, ENT_QUOTES) ?>" data-base="<?= htmlspecialchars($ct['base'] ?? 'luminal', ENT_QUOTES) ?>" data-display='<?= htmlspecialchars(json_encode($cd), ENT_QUOTES) ?>'>
    <div class="at-ccard-name"><?= htmlspecialchars($ct['name'] ?? 'Untitled') ?></div>
    <div class="at-ccard-swatches">
      <span class="at-ccard-sw" title="accent" style="background:<?= $sw($cd['accent'] ?? '', '#2e4fd6') ?>;"></span>
      <span class="at-ccard-sw" title="go" style="background:<?= $sw($cd['go'] ?? '', '#22c55e') ?>;"></span>
      <span class="at-ccard-sw" title="warn" style="background:<?= $sw($cd['warn'] ?? '', '#f5b301') ?>;"></span>
      <span class="at-ccard-sw" title="danger" style="background:<?= $sw($cd['danger'] ?? '', '#dc2626') ?>;"></span>
    </div>
    <div class="at-ccard-actions">
      <button type="button" class="at-cuse">Use</button>
      <?php if ($AT_ISADMIN): ?><button type="button" class="at-cdel" title="Delete">✕</button><?php endif; ?>
    </div>
  </div>
<?php endforeach; ?>
</div>
<?php endif; ?>
</div><!-- .at-col-themes -->
</div><!-- .at-layout -->

<style>
/* Display panel native controls — scoped, minimal */
#adx label { font-weight:600; font-size:13.5px; }
#adx .adx-sub { font-weight:400; font-size:11px; opacity:.55; }
#adx select, #adx button, #adx input[type=range] { font:inherit; }
#adx select { padding:6px 9px; border-radius:7px; background:rgba(255,255,255,.08); color:inherit; border:1px solid rgba(255,255,255,.25); min-width:180px; }
#adx button { padding:6px 13px; border-radius:7px; background:rgba(255,255,255,.1); color:inherit; border:1px solid rgba(255,255,255,.25); cursor:pointer; font-weight:600; }
#adx button:hover { background:rgba(255,255,255,.2); border-color:#4c6fff; }
#adx #adx-minus, #adx #adx-plus { padding:4px 10px; font-weight:700; }
#adx input[type=range] { accent-color:#4c6fff; }


/* ---- Colour editor + live preview ---- */
.adp-wrap { display:flex; gap:20px; flex-wrap:wrap; align-items:flex-start; }
.adp-list { flex:1 1 300px; min-width:0; display:flex; flex-direction:column; gap:9px; }
.adp-card { flex:1 1 260px; min-width:240px; max-width:380px; border:1px solid rgba(255,255,255,.2); border-radius:12px; padding:12px; background:rgba(0,0,0,.2); box-sizing:border-box; position:sticky; top:12px; }
.adp-title { font-weight:700; font-size:12px; letter-spacing:.06em; text-transform:uppercase; opacity:.7; margin-bottom:8px; }
.adp-row { display:flex; flex-direction:column; gap:3px; }
.adp-ctl { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.adp-ctl input[type=color] { width:44px; height:30px; padding:0; }
.adp-lab { font-size:13px; }
.adp-note { font-size:11.5px; padding:2px 8px; border-radius:99px; background:rgba(255,255,255,.08); opacity:.85; }
.adp-note[data-src="own"] { background:rgba(76,111,255,.25); }
#adx .adp-reset, #atg .adp-reset { padding:3px 9px; font-size:12px; }
#adx .adp-reset:disabled, #atg .adp-reset:disabled, #adx .adp-save:disabled, #atg .adp-save:disabled, #adx .adp-disc:disabled, #atg .adp-disc:disabled { opacity:.4; cursor:default; }
.adp-bar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-top:6px; }
#adx .adp-save, #atg .adp-save { background:#34d399; border-color:#34d399; color:#04210f; font-weight:700; }
#atg button { padding:6px 13px; border-radius:7px; background:rgba(255,255,255,.1); color:inherit; border:1px solid rgba(255,255,255,.25); cursor:pointer; font:inherit; font-weight:600; }
.adp-msg { font-size:12.5px; font-weight:600; } .adp-msg.good { color:#34d399; } .adp-msg.bad { color:#ff9d94; }
.adp-status { margin-top:8px; font-size:12.5px; font-weight:700; } .adp-status.dirty { color:#f5b301; } .adp-status.clean { color:#34d399; }
/* the sample panel — built-ins are the real admin's own look; vars are set per draft */
.adp-stage { background:#0f1016; border-radius:9px; padding:12px; }
.adp-panel { border-radius:10px; padding:12px 14px; color:#e8e8ee; border:1px solid rgba(255,255,255,.14); background:var(--p-surface, rgba(255,255,255,.05)); }
.adp-h { font-weight:700; font-size:15px; margin-bottom:8px; }
.adp-tabs { display:flex; gap:4px; margin-bottom:9px; border-bottom:1px solid rgba(255,255,255,.12); }
.adp-tab { padding:5px 11px; font-size:12.5px; border-bottom:2px solid transparent; opacity:.75; }
.adp-tab.on { opacity:1; color:#fff; background:rgba(255,255,255,.08); border-bottom-color:#7a8599; }
.adp-card[data-p-accent="on"] .adp-tab.on { background:color-mix(in srgb,var(--p-accent) 28%,transparent); border-bottom-color:var(--p-accent); }
.adp-p { font-size:12.5px; line-height:1.5; margin:0 0 9px; color:#c9cbd6; }
.adp-link { text-decoration:underline; }
.adp-card[data-p-accent="on"] .adp-link { color:var(--p-accent); }
.adp-notice { font-size:12.5px; padding:7px 10px; margin-bottom:10px; border-radius:6px; border-left:5px solid #e0a82e; background:rgba(224,168,46,.18); color:#f3e3bd; }
.adp-card .adp-notice { border-left-color:var(--p-warn,#e0a82e); background:color-mix(in srgb,var(--p-warn,#e0a82e) 20%,transparent); }
.adp-acts { display:flex; gap:8px; flex-wrap:wrap; }
.adp-act { padding:5px 13px; border-radius:8px; font-size:12.5px; font-weight:700; border:1px solid transparent; }
.adp-primary { background:var(--p-btnbg,#3b82f6); border-color:var(--p-btnbg,#3b82f6); color:var(--p-btntext,#fff); }
.adp-go { background:var(--p-go,rgba(210,255,6,.75)); border-color:var(--p-go,rgba(26,156,109,.6)); color:#fff; }
.adp-card:not([style*="--p-go"]) .adp-go { color:#0f1a03; }
.adp-card[style*="--p-btntext"] .adp-go { color:var(--p-btntext); }   /* Button text reaches the save buttons too */
.adp-danger { background:var(--p-danger,rgba(231,76,60,.75)); border-color:var(--p-danger,rgba(231,76,60,.5)); color:#fff; }
@media (max-width:520px) { .adp-card { max-width:none; position:static; } }

/* Theme cards */
.at-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(260px,1fr)); gap:18px; margin-bottom:30px; }
.at-card { border:1px solid rgba(255,255,255,.12); border-radius:14px; overflow:hidden; background:rgba(255,255,255,.04); transition:.15s; cursor:pointer; }
.at-card:hover { transform:translateY(-3px); box-shadow:0 16px 40px rgba(0,0,0,.4); }
.at-card.active { border-color:#4c6fff; box-shadow:0 0 0 2px rgba(76,111,255,.5); }
.at-card-preview { height:150px; padding:20px 20px 0; display:flex; align-items:flex-end; justify-content:center; cursor:pointer; }
.at-mock-window { width:100%; max-width:230px; background:rgba(20,20,24,.9); border-radius:9px 9px 0 0; overflow:hidden; box-shadow:0 10px 30px rgba(0,0,0,.45); border:1px solid rgba(255,255,255,.14); border-bottom:none; }
.at-mock-titlebar { height:26px; display:flex; align-items:center; gap:6px; padding:0 9px; background:rgba(255,255,255,.10); position:relative; }
.at-mock-ctl { width:9px; height:9px; border-radius:50%; background:rgba(255,255,255,.35); }
.at-mock-title { font-size:10px; opacity:.8; margin-left:8px; }
.at-ctl-mac .c1{background:#ff5f57}.at-ctl-mac .c2{background:#febc2e}.at-ctl-mac .c3{background:#28c840}
.at-ctl-mac .at-mock-title{ position:absolute; left:50%; transform:translateX(-50%); }
.at-ctl-windows .at-mock-ctl{ width:14px;height:14px;border-radius:0;background:transparent;order:2 }
.at-ctl-windows .c1{order:3}.at-ctl-windows .c3{order:1}
.at-ctl-windows .at-mock-title{ order:0; margin-left:0; margin-right:auto }
.at-ctl-windows{ justify-content:flex-end }
.at-ctl-linux .c1,.at-ctl-linux .c2{display:none}
.at-ctl-linux .c3{ margin-left:auto; width:14px;height:14px;background:rgba(255,255,255,.25) }
.at-ctl-none .at-mock-ctl{ background:rgba(255,255,255,.25) }
.at-mock-body { padding:12px 11px; display:flex; flex-direction:column; gap:7px; background:rgba(255,255,255,.05); }
.at-mock-line { height:7px; border-radius:4px; background:rgba(255,255,255,.18); }
.at-mock-line.w70{width:70%}.at-mock-line.w90{width:90%}.at-mock-line.w50{width:50%}
.at-mock-chip { height:16px; width:54px; border-radius:5px; margin-top:4px; }
.at-card-foot { padding:14px 16px 16px; display:flex; flex-direction:column; gap:10px; }
.at-card-name { font-size:16px; font-weight:600; display:flex; align-items:center; gap:8px; }
.at-badge { font-size:10px; text-transform:uppercase; letter-spacing:.06em; background:rgba(76,111,255,.25); color:#9db4ff; padding:2px 7px; border-radius:999px; }
.at-card-desc { font-size:12.5px; opacity:.72; line-height:1.5; }
.at-card-actions { display:flex; gap:8px; }
.at-card-actions button { flex:1; padding:8px 10px; border-radius:8px; cursor:pointer; font-size:12px; font-weight:600; border:1px solid rgba(255,255,255,.2); background:rgba(255,255,255,.06); color:#fff; }
.at-card-actions button:hover { border-color:#4c6fff; }
.at-use.is-active { background:#34d399; border-color:#34d399; color:#04210f; cursor:default; }
.at-default.is-default { background:rgba(76,111,255,.2); border-color:#4c6fff; color:#9db4ff; cursor:default; }

/* ---- Two-column layout: themes (left) · Display & Accessibility (right) ---- */
.at-layout { display:flex; gap:24px; align-items:flex-start; flex-wrap:wrap; }
.at-layout:first-child { margin-top:22px; }   /* breathing room when no global panel above */
.at-layout #adx { order:2; flex:1 1 420px; max-width:none; margin:0; }
.at-layout #adx select { width:100%; max-width:420px; }
.at-col-themes { order:1; flex:0 0 300px; max-width:320px; }
.at-col-themes h2 { font-size:1.15rem; }
.at-col-themes .at-grid { grid-template-columns:1fr; gap:20px; margin-bottom:0; }
.at-col-themes .at-card-preview { height:92px; padding:12px 14px 0; }
.at-col-themes .at-card-foot { padding:10px 13px 12px; gap:7px; }
.at-col-themes .at-card-name { font-size:14px; }
.at-col-themes .at-card-desc { font-size:11.5px; }
/* Saved (custom) themes */
.at-cgrid { display:grid; grid-template-columns:1fr; gap:12px; }
.at-ccard { border:1px solid rgba(255,255,255,.12); border-radius:12px; background:rgba(255,255,255,.04); padding:12px 13px; cursor:pointer; transition:.15s; display:flex; flex-direction:column; gap:9px; }
.at-ccard:hover { border-color:#4c6fff; transform:translateY(-2px); box-shadow:0 10px 26px rgba(0,0,0,.35); }
.at-ccard-name { font-size:14px; font-weight:600; }
.at-ccard-swatches { display:flex; gap:5px; }
.at-ccard-sw { width:20px; height:20px; border-radius:5px; border:1px solid rgba(255,255,255,.2); }
.at-ccard-actions { display:flex; gap:7px; align-items:center; }
.at-ccard-actions .at-cuse { flex:1; padding:6px 10px; border-radius:7px; cursor:pointer; font-size:12px; font-weight:600; border:1px solid rgba(255,255,255,.2); background:rgba(255,255,255,.06); color:#fff; }
.at-ccard-actions .at-cuse:hover { border-color:#4c6fff; }
.at-ccard-actions .at-cdel { padding:6px 9px; border-radius:7px; cursor:pointer; font-size:12px; border:1px solid rgba(255,255,255,.15); background:rgba(220,38,38,.12); color:#fca5a5; }
.at-ccard-actions .at-cdel:hover { background:rgba(220,38,38,.25); }
@media (max-width:860px) { .at-cgrid { grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); } }
@media (max-width:860px) {
  .at-layout { flex-direction:column; }
  .at-layout #adx { order:1; width:100%; }
  .at-col-themes { order:2; flex-basis:auto; max-width:none; width:100%; }
  .at-col-themes .at-grid { grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); }
}
</style>

<script>

function IP() { return window.InPlace || { ask: function () { return Promise.resolve(false); }, input: function () { return Promise.resolve(null); },
  say: function (a, m) { try { console.error(m); } catch (x) {} }, busy: function () { return function () {}; } }; }
(function () {
  /* ---- theme picker ---- */
  function apply(slug) {
    if (window.AdminThemes && typeof window.AdminThemes.select === 'function') window.AdminThemes.select(slug);
    else { fetch('/admin/modules/AdminThemes/api.php?action=set', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'theme='+encodeURIComponent(slug) }).then(function(){ location.reload(); }); }
    document.querySelectorAll('.at-card').forEach(function (c) {
      var on = c.dataset.slug === slug; c.classList.toggle('active', on);
      var b = c.querySelector('.at-use'); if (b) { b.classList.toggle('is-active', on); b.textContent = on ? '✓ Active' : 'Use'; }
    });
  }
  // Whole card selects the theme — preview, name, description, and Use button
  // all count. Only the separate "Set default" button opts out (its own action).
  document.querySelectorAll('.at-card').forEach(function (card) {
    card.addEventListener('click', function (e) {
      if (e.target.closest('.at-default')) return;
      apply(card.dataset.slug);
    });
  });
  document.querySelectorAll('.at-default').forEach(function (b) {
    b.addEventListener('click', function () {
      var slug = b.dataset.slug, was = b.textContent; b.disabled = true; b.textContent = 'Processing\u2026';
      function fail(m) { b.disabled = false; b.textContent = was; IP().say(b, m, { kind: 'error' }); }
      fetch('/admin/modules/AdminThemes/api.php?action=set_default', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'theme='+encodeURIComponent(slug) })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); }).then(function (j) {
          if (!j || !j.ok) { fail((j && j.message) || 'Could not set the site default.'); return; }
          b.disabled = false;
          document.querySelectorAll('.at-default').forEach(function (x) { var on = x.dataset.slug === slug; x.classList.toggle('is-default', on); x.textContent = on ? 'Default' : 'Set default'; });
        }).catch(function () { fail('Could not reach the server. Check the connection and try again.'); });
    });
  });

  /* ---- display & accessibility (wires to the working AdminThemes engine) ---- */
  var AT = window.AdminThemes || {};
  function g(id) { return document.getElementById(id); }
  function flashSaved() { var s = g('adx-saved'); if (s) { s.style.opacity = '1'; clearTimeout(s._t); s._t = setTimeout(function () { s.style.opacity = '0'; }, 1400); } }
  function set(p) { if (AT && typeof AT.setDisplay === 'function') AT.setDisplay(p); flashSaved(); }
  function cur() { return (AT && AT.display) || {}; }
  function toast(msg, good) {
    var t = g('adx-toast');
    if (!t) { t = document.createElement('div'); t.id = 'adx-toast'; t.style.cssText = 'position:fixed;bottom:30px;left:50%;transform:translateX(-50%) translateY(24px);padding:13px 26px;border-radius:11px;font-weight:700;font-size:14px;box-shadow:0 12px 34px rgba(0,0,0,.55);z-index:2147483600;opacity:0;transition:opacity .22s,transform .22s;border:1px solid rgba(255,255,255,.18);'; document.body.appendChild(t); }
    t.textContent = msg; t.style.background = good === false ? '#7f1d1d' : '#15803d'; t.style.color = '#fff';
    t.style.opacity = '1'; t.style.transform = 'translateX(-50%) translateY(0)';
    clearTimeout(t._h); t._h = setTimeout(function () { t.style.opacity = '0'; t.style.transform = 'translateX(-50%) translateY(24px)'; }, 2200);
  }
  function saveNow() {
    var btn = g('adx-save'), was = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Processing\u2026'; }
    function done(ok, m) { if (btn) { btn.disabled = false; btn.textContent = ok ? 'Saved \u2713' : was; setTimeout(function () { if (btn) btn.textContent = was; }, 1800); } toast(m, ok); }
    /* a colour picked or Reset in the editor is a draft; 'Save settings' keeps it too (it used to post the OLD colours, so a Reset or a hand-set colour was lost). */
    var hadDraft = !!(personal && personal.dirty());
    if (hadDraft && AT && typeof AT.setDisplay === 'function') AT.setDisplay(personal.draft(), { silent: true });
    var d = cur(), own = (AT && AT.own) || {};
    var body = 'scale=' + encodeURIComponent(d.scale || 1) + '&contrast=' + encodeURIComponent(d.contrast || 'normal') +
      '&tactile=' + (d.tactile ? '1' : '0') + '&density=' + encodeURIComponent(d.density || 'cozy') +
      '&accent=' + encodeURIComponent(own.accent || '') + '&palette=' + encodeURIComponent(d.palette || '') + '&font=' + encodeURIComponent(d.font || '') +
      '&btnbg=' + encodeURIComponent(own.btnbg || '') + '&btntext=' + encodeURIComponent(own.btntext || '') +
      '&go=' + encodeURIComponent(own.go || '') + '&warn=' + encodeURIComponent(own.warn || '') + '&danger=' + encodeURIComponent(own.danger || '') + '&surface=' + encodeURIComponent(own.surface || '');
    fetch('/admin/modules/AdminThemes/api.php?action=set_display', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body })
      .then(function (r) { return r.json(); }).then(function (j) { done(!!(j && j.ok), j && j.ok ? '✓ Settings saved' : 'Save failed'); if (j && j.ok && hadDraft && personal) personal.saved(); })
      .catch(function () { done(false, 'Could not reach the server'); });
  }

  function refresh() {
    var d = cur();
    if (g('adx-scale')) g('adx-scale').value = d.scale || 1;
    if (g('adx-scaleval')) g('adx-scaleval').textContent = Math.round((d.scale || 1) * 100) + '%';
    if (g('adx-contrast')) g('adx-contrast').value = d.contrast || 'normal';
    if (g('adx-density')) g('adx-density').value = d.density || 'cozy';
    if (g('adx-tactile')) g('adx-tactile').checked = !!d.tactile;
    if (g('adx-font')) g('adx-font').value = d.font || '';
    if (g('adx-palette')) g('adx-palette').value = d.palette || '';
  }
  refresh();

  if (g('adx-scale')) g('adx-scale').addEventListener('input', function () { set({ scale: parseFloat(this.value) }); if (g('adx-scaleval')) g('adx-scaleval').textContent = Math.round(this.value * 100) + '%'; });
  function bump(dl) { var s = Math.round(((cur().scale || 1) + dl) * 100) / 100; if (s < 0.85) s = 0.85; if (s > 1.6) s = 1.6; set({ scale: s }); refresh(); }
  if (g('adx-minus')) g('adx-minus').addEventListener('click', function () { bump(-0.02); });
  if (g('adx-plus')) g('adx-plus').addEventListener('click', function () { bump(0.02); });
  if (g('adx-contrast')) g('adx-contrast').addEventListener('change', function () { set({ contrast: this.value }); });
  if (g('adx-density')) g('adx-density').addEventListener('change', function () { set({ density: this.value }); });
  if (g('adx-tactile')) g('adx-tactile').addEventListener('change', function () { set({ tactile: this.checked }); });
  if (g('adx-font')) g('adx-font').addEventListener('change', function () { set({ font: this.value }); });
  if (g('adx-palette')) g('adx-palette').addEventListener('change', function () { set({ palette: this.value }); });

  /* ---- Colour editors: personal (#adx-colours) and Global Settings (#atg-editor) ----
     Colour changes are a DRAFT: the pickers update the preview only. Nothing is applied or
     saved until "Save colours". A blank colour = inherit (site default, else built-in). */
  var LABELS = { accent: 'Accent', btnbg: 'Button background', btntext: 'Button text', go: 'Go (save, success)', warn: 'Warning', danger: 'Danger (delete)', surface: 'Panel surface' };
  var SUBS = { accent: 'tabs, focus, highlights', btnbg: 'primary buttons', btntext: 'on those buttons', go: 'save and success', warn: 'cautions', danger: 'delete, errors', surface: 'panels and cards' };
  var PICK_FALLBACK = { accent: '#2e4fd6', btnbg: '#2e4fd6', btntext: '#ffffff', go: '#22c55e', warn: '#f5b301', danger: '#dc2626', surface: '#14141c' };
  var HEX = /^#[0-9a-f]{6}$/i;
  function mk(tag, cls, html) { var n = document.createElement(tag); if (cls) n.className = cls; if (html != null) n.innerHTML = html; return n; }

  function previewHTML() {
    return '<div class="adp-stage"><div class="adp-panel">' +
      '<div class="adp-h">Sample panel</div>' +
      '<div class="adp-tabs"><span class="adp-tab on">Overview</span><span class="adp-tab">Settings</span><span class="adp-tab">Help</span></div>' +
      '<p class="adp-p">Body text sits on the panel surface. <span class="adp-link">A link</span> follows the accent.</p>' +
      '<div class="adp-notice">Heads up: this change affects every page.</div>' +
      '<div class="adp-acts"><span class="adp-act adp-primary">Primary</span><span class="adp-act adp-go">Save</span><span class="adp-act adp-danger">Delete</span></div>' +
      '</div></div>';
  }
  function paintPreview(box, v) {
    var st = box.style;
    function set(n, val) { if (val) st.setProperty(n, val); else st.removeProperty(n); }
    set('--p-accent', v.accent); set('--p-btnbg', v.btnbg); set('--p-btntext', v.btntext);
    set('--p-go', v.go); set('--p-warn', v.warn); set('--p-danger', v.danger);
    set('--p-surface', v.surface ? 'color-mix(in srgb,' + v.surface + ' 55%,transparent)' : '');
    box.setAttribute('data-p-accent', v.accent ? 'on' : 'off');
  }

  /* o: { root, keys, saved(), inherited(k), save(draft)->Promise<{ok,message}>, resetAll()?, saveLabel, resetLabel, clearLabel } */
  function makeEditor(o) {
    var draft = {}, rows = {};
    o.keys.forEach(function (k) { draft[k] = (o.saved()[k] || ''); });
    var root = o.root; root.innerHTML = '';
    var wrap = mk('div', 'adp-wrap');
    var prev = mk('div', 'adp-card'); prev.innerHTML = '<div class="adp-title">Preview</div>' + previewHTML() + '<div class="adp-status" role="status"></div>';
    var list = mk('div', 'adp-list');
    wrap.appendChild(list); wrap.appendChild(prev); root.appendChild(wrap);
    var status = prev.querySelector('.adp-status');

    o.keys.forEach(function (k) {
      var row = mk('div', 'adp-row'), lab = mk('div', 'adp-lab', '<b>' + LABELS[k] + '</b> <span class="adx-sub">' + SUBS[k] + '</span>');
      var inp = mk('input'); inp.type = 'color'; inp.id = (o.idp || 'adx') + '-' + k; inp.setAttribute('aria-label', LABELS[k]);
      var note = mk('span', 'adp-note'); var rs = mk('button', 'adp-reset'); rs.type = 'button'; rs.textContent = o.clearLabel;
      function picked() {
        /* an unset row shows a stand-in colour (site default / built-in). A picker event that only repeats it
           (some native panels send one when they open or close) is not a choice — it used to save that stand-in as
           'your colour' (how '#ffffff' got saved as Button text) and undo a Reset. */
        if (!draft[k] && rows[k] && inp.value.toLowerCase() === rows[k].shown) return;
        draft[k] = inp.value; update();
      }
      inp.addEventListener('input', picked); inp.addEventListener('change', picked);   // some native colour panels only send 'change'
      rs.addEventListener('click', function () { draft[k] = ''; update(); });
      row.appendChild(lab); var ctl = mk('div', 'adp-ctl'); ctl.appendChild(inp); ctl.appendChild(note); ctl.appendChild(rs); row.appendChild(ctl);
      list.appendChild(row); rows[k] = { inp: inp, note: note, rs: rs };
    });
    var bar = mk('div', 'adp-bar');
    var bSave = mk('button', 'adp-save'); bSave.type = 'button'; bSave.textContent = o.saveLabel;
    var bDisc = mk('button', 'adp-disc'); bDisc.type = 'button'; bDisc.textContent = 'Discard changes';
    bar.appendChild(bSave); bar.appendChild(bDisc);
    var bAll = null;
    if (o.resetAll) { bAll = mk('button', 'adp-all'); bAll.type = 'button'; bAll.textContent = o.resetLabel; bar.appendChild(bAll); }
    var msg = mk('span', 'adp-msg'); msg.setAttribute('role', 'status'); bar.appendChild(msg);
    list.appendChild(bar);

    function eff(k) { return draft[k] || o.inherited(k) || ''; }
    function dirty() { return o.keys.some(function (k) { return (draft[k] || '') !== (o.saved()[k] || ''); }); }
    function update() {
      var v = {};
      o.keys.forEach(function (k) {
        var r = rows[k], e = eff(k); v[k] = e;
        r.inp.value = HEX.test(e) ? e : PICK_FALLBACK[k];
        r.shown = r.inp.value.toLowerCase();
        var src = draft[k] ? (o.ownLabel || 'your colour') : (o.inherited(k) ? 'site default' : 'built-in');
        r.note.textContent = src; r.note.setAttribute('data-src', draft[k] ? 'own' : (o.inherited(k) ? 'site' : 'builtin'));
        r.rs.disabled = !draft[k];
      });
      paintPreview(prev, v);
      var d = dirty();
      status.textContent = d ? 'Preview — not saved yet' : 'Preview — this is what is saved';
      status.className = 'adp-status ' + (d ? 'dirty' : 'clean');
      bSave.disabled = !d; bDisc.disabled = !d;
    }
    function busy(btn, on, txt) { btn.disabled = on; if (on) { btn._t = btn.textContent; btn.textContent = txt; } else if (btn._t != null) { btn.textContent = btn._t; btn._t = null; } }
    function say(cls, t) { msg.className = 'adp-msg ' + cls; msg.textContent = t; clearTimeout(msg._h); if (cls === 'good') msg._h = setTimeout(function () { msg.textContent = ''; }, 2500); }
    bSave.addEventListener('click', function () {
      busy(bSave, true, 'Processing…'); say('', '');
      Promise.resolve(o.save(Object.assign({}, draft))).then(function (r) {
        busy(bSave, false); if (r && r.ok) { say('good', 'Saved'); } else say('bad', (r && r.message) || 'Not saved. Please try again.');
        update();
      }).catch(function () { busy(bSave, false); say('bad', 'Could not reach the server. Check the connection and try again.'); update(); });
    });
    bDisc.addEventListener('click', function () { o.keys.forEach(function (k) { draft[k] = o.saved()[k] || ''; }); say('', ''); update(); });
    if (bAll) bAll.addEventListener('click', function () {
      busy(bAll, true, 'Processing…'); say('', '');
      Promise.resolve(o.resetAll()).then(function (r) {
        busy(bAll, false);
        if (r && r.ok) { o.keys.forEach(function (k) { draft[k] = o.saved()[k] || ''; }); say('good', 'Reset — now using the site default'); }
        else say('bad', (r && r.message) || 'Could not reset. Please try again.');
        update();
      }).catch(function () { busy(bAll, false); say('bad', 'Could not reach the server. Check the connection and try again.'); });
    });
    update();
    return {
      sync: function () { if (!dirty()) { o.keys.forEach(function (k) { draft[k] = o.saved()[k] || ''; }); } update(); },
      dirty: dirty,
      draft: function () { return Object.assign({}, draft); },
      saved: function () { say('good', 'Saved'); update(); }
    };
  }

  var AT_ = window.AdminThemes || {};
  var BASEURL = '/admin/modules/AdminThemes/api.php';
  function postForm(action, body) {
    return fetch(BASEURL + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
  }
  var personal = null;
  if (g('adx-colours')) {
    personal = makeEditor({
      root: g('adx-colours'), keys: ['accent', 'btnbg', 'btntext', 'go', 'warn', 'danger', 'surface'], idp: 'adx',
      saveLabel: 'Save colours', resetLabel: 'Reset all to site default', clearLabel: 'Reset',
      saved: function () { return AT_.own || {}; },
      inherited: function (k) { return (k === 'btnbg' || k === 'btntext') ? '' : ((AT_.site || {})[k] || ''); },
      save: function (draft) { AT_.setDisplay(draft, { silent: true }); return AT_.persistNow(); },
      resetAll: function () { return postForm('reset_colors', '').then(function (j) { if (j && j.ok) { AT_.resetColors(); } return j; }); }
    });
    document.addEventListener('admin-display-changed', function () { personal.sync(); });
  }
  var globalEd = null;
  if (g('atg-editor')) {
    var GS = <?= json_encode((object)array_intersect_key($AT_GS, array_flip(admin_themes_site_colour_keys())), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    globalEd = makeEditor({
      root: g('atg-editor'), keys: ['accent', 'go', 'warn', 'danger', 'surface'], idp: 'atg',
      saveLabel: 'Save site defaults', clearLabel: 'Clear', ownLabel: 'set for the site',
      saved: function () { return GS; },
      inherited: function () { return ''; },
      save: function (draft) {
        var body = ['accent', 'go', 'warn', 'danger', 'surface'].map(function (k) { return k + '=' + encodeURIComponent(draft[k] || ''); }).join('&');
        return postForm('set_global', body).then(function (j) {
          if (j && j.ok) { GS = j.site_default || {}; if (AT_.setSite) AT_.setSite(GS); }
          else if (j) j.message = j.message || 'Only admins can change site-wide settings.';
          return j;
        });
      }
    });
  }

  /* ---- Export / Import theme as portable JSON ---- */
  if (g('adx-export')) g('adx-export').addEventListener('click', function () {
    var theme = (window.AdminThemes && window.AdminThemes.active) || 'luminal';
    var disp = Object.assign({}, cur()); var own = (AT && AT.own) || {}; Object.keys(own).forEach(function (k) { disp[k] = own[k]; });
    var payload = { luminal_theme: 1, theme: theme, display: disp };
    var blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' });
    var a = document.createElement('a'); a.href = URL.createObjectURL(blob);
    a.download = 'luminal-theme-' + theme + '.json'; document.body.appendChild(a); a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 100);
    toast('✓ Theme exported');
  });
  function importClose() { var m = g('adx-import-modal'); if (m) m.style.display = 'none'; var t = g('adx-import-text'); if (t) t.value = ''; var f = g('adx-import-file'); if (f) f.value = ''; }
  if (g('adx-import')) g('adx-import').addEventListener('click', function () { var m = g('adx-import-modal'); if (m) m.style.display = 'flex'; });
  if (g('adx-import-cancel')) g('adx-import-cancel').addEventListener('click', importClose);
  if (g('adx-import-modal')) g('adx-import-modal').addEventListener('click', function (e) { if (e.target === this) importClose(); });
  if (g('adx-import-file')) g('adx-import-file').addEventListener('change', function () {
    var f = this.files && this.files[0]; if (!f) return;
    var r = new FileReader(); r.onload = function () { var t = g('adx-import-text'); if (t) t.value = String(r.result); }; r.readAsText(f);
  });
  if (g('adx-import-apply')) g('adx-import-apply').addEventListener('click', function () {
    var t = g('adx-import-text'); var txt = t ? t.value.trim() : '';
    if (!txt) { toast('Paste JSON or choose a file', false); return; }
    var obj; try { obj = JSON.parse(txt); } catch (e) { toast('Invalid JSON', false); return; }
    var disp = (obj && typeof obj.display === 'object') ? obj.display : obj;
    if (!disp || typeof disp !== 'object') { toast('No display settings found in JSON', false); return; }
    if (AT && typeof AT.setDisplay === 'function') AT.setDisplay(disp);   // applies + persists (server re-sanitizes)
    if (obj && obj.theme && window.AdminThemes && typeof window.AdminThemes.select === 'function') window.AdminThemes.select(obj.theme);
    refresh();
    toast('✓ Theme imported');
    importClose();
  });

  /* ---- Save current look as a reusable theme card ---- */
  if (g('adx-save-theme')) g('adx-save-theme').addEventListener('click', function () {
    var saveBtn = this;
    IP().input(saveBtn, 'Name this theme:', {}).then(function (name) {
    if (name === null) return;
    name = name.trim();
    if (!name) { toast('Give it a name', false); return; }
    var d = cur();
    var base = (window.AdminThemes && window.AdminThemes.active) || 'luminal';
    var body = 'name=' + encodeURIComponent(name) + '&base=' + encodeURIComponent(base) +
      '&scale=' + encodeURIComponent(d.scale || 1) + '&contrast=' + encodeURIComponent(d.contrast || 'normal') +
      '&tactile=' + (d.tactile ? '1' : '0') + '&density=' + encodeURIComponent(d.density || 'cozy') +
      '&accent=' + encodeURIComponent(d.accent || '') + '&palette=' + encodeURIComponent(d.palette || '') + '&font=' + encodeURIComponent(d.font || '') +
      '&btnbg=' + encodeURIComponent(d.btnbg || '') + '&btntext=' + encodeURIComponent(d.btntext || '') +
      '&go=' + encodeURIComponent(d.go || '') + '&warn=' + encodeURIComponent(d.warn || '') + '&danger=' + encodeURIComponent(d.danger || '') + '&surface=' + encodeURIComponent(d.surface || '');
    fetch('/admin/modules/AdminThemes/api.php?action=save_custom_theme', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
      .then(function (r) { return r.json(); }).then(function (j) {
        if (j && j.ok) { toast('✓ Saved "' + j.name + '"'); setTimeout(function () { location.reload(); }, 500); }
        else { toast('Save failed' + (j && j.error ? ': ' + j.error : ''), false); }
      }).catch(function () { toast('Save failed', false); });
    });
  });

  /* ---- Saved theme cards: click/Use applies base + display; ✕ deletes ---- */
  document.querySelectorAll('.at-ccard').forEach(function (card) {
    function applyCustom() {
      var base = card.getAttribute('data-base') || 'luminal';
      var disp = {}; try { disp = JSON.parse(card.getAttribute('data-display') || '{}'); } catch (e) {}
      if (window.AdminThemes && typeof window.AdminThemes.select === 'function') window.AdminThemes.select(base);
      if (AT && typeof AT.setDisplay === 'function') AT.setDisplay(disp);
      refresh();
      var nm = card.querySelector('.at-ccard-name');
      toast('✓ Applied "' + (nm ? nm.textContent : 'theme') + '"');
    }
    card.addEventListener('click', function (e) {
      if (e.target.closest('.at-cdel') || e.target.closest('.ipui-ask')) return;
      applyCustom();
    });
    var del = card.querySelector('.at-cdel');
    if (del) del.addEventListener('click', function (e) {
      e.stopPropagation();
      var nm = card.querySelector('.at-ccard-name');
      IP().ask(del, 'Delete saved theme "' + (nm ? nm.textContent : '') + '"?', { yes: 'Delete', danger: true }).then(function (ok) {
      if (!ok) return;
      fetch('/admin/modules/AdminThemes/api.php?action=delete_custom_theme', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: 'id=' + encodeURIComponent(card.getAttribute('data-id')) })
        .then(function (r) { return r.json(); }).then(function (j) { if (j && j.ok) { card.remove(); toast('Deleted'); } else { toast('Delete failed', false); } })
        .catch(function () { toast('Delete failed', false); });
      });
    });
  });
  if (g('adx-save')) g('adx-save').addEventListener('click', saveNow);
  document.querySelectorAll('.adx-preset').forEach(function (b) {
    b.addEventListener('click', function () { if (AT && AT.applyPreset) AT.applyPreset(b.getAttribute('data-preset')); setTimeout(refresh, 60); });
  });
  document.addEventListener('admin-display-changed', refresh);
})();
</script>

<!-- Import JSON theme modal (fixed overlay; escapes any backdrop-filter ancestor) -->
<div id="adx-import-modal" style="display:none;position:fixed;inset:0;z-index:2147483600;background:rgba(0,0,0,.6);align-items:center;justify-content:center;padding:20px;">
  <div style="background:#14141c;border:1px solid rgba(255,255,255,.2);border-radius:12px;max-width:520px;width:100%;padding:20px;box-shadow:0 20px 60px rgba(0,0,0,.6);">
    <h3 style="margin:0 0 8px;font-size:1.1rem;font-weight:700;">⬆ Import JSON theme</h3>
    <p style="margin:0 0 10px;opacity:.75;font-size:12.5px;line-height:1.5;">Paste an exported theme's JSON, or choose a <code>.json</code> file. Applies to <strong>your</strong> account (auto-saves).</p>
    <textarea id="adx-import-text" placeholder='{ "luminal_theme":1, "theme":"macos", "display":{ … } }' style="width:100%;min-height:150px;box-sizing:border-box;background:rgba(0,0,0,.4);color:#e8e8e8;border:1px solid rgba(255,255,255,.25);border-radius:8px;padding:10px;font-family:ui-monospace,Menlo,monospace;font-size:12px;resize:vertical;"></textarea>
    <div style="display:flex;gap:8px;align-items:center;margin-top:12px;flex-wrap:wrap;">
      <input type="file" id="adx-import-file" accept="application/json,.json" style="font-size:12px;max-width:200px;">
      <span style="flex:1;"></span>
      <button type="button" id="adx-import-cancel" style="padding:8px 14px;border-radius:8px;background:rgba(255,255,255,.1);color:inherit;border:1px solid rgba(255,255,255,.25);cursor:pointer;font-weight:600;">Cancel</button>
      <button type="button" id="adx-import-apply" style="padding:8px 16px;border-radius:8px;background:#34d399;border:1px solid #34d399;color:#04210f;cursor:pointer;font-weight:700;">Apply</button>
    </div>
  </div>
</div>

<?php require_once SITE_ROOT . '/admin/admin_footer.php'; ?>
