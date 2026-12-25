<?php
/**
 * AudienceBuilder Form Renderer
 *
 * Renders [[ab-form:slug]] shortcodes as HTML forms with data-ab-form.
 * The existing ab-form-hook.js auto-wires the submit to ab-submit.php.
 *
 * @module  AudienceBuilder
 * @version 1.0.0
 */
declare(strict_types=1);

if (!function_exists('render_ab_form')) {
function render_ab_form(string $slug, array $attrs = []): string {
    if ($slug === '') return '<!-- ab-form: no slug -->';

    $safeSlug = preg_replace('/[^a-z0-9_-]/i', '', $slug);
    $formFile = SITE_ROOT . '/admin/data/AudienceBuilder/forms/' . $safeSlug . '.json';

    if (!is_file($formFile)) {
        return '<!-- ab-form: "' . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . '" not found -->';
    }

    $form = json_decode((string)file_get_contents($formFile), true);
    if (!is_array($form) || empty($form['fields'])) {
        return '<!-- ab-form: "' . htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') . '" has no fields -->';
    }

    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $formId    = $h($safeSlug);
    $title     = $form['title'] ?? '';
    $submitTxt = $form['submit_text'] ?? 'Submit';
    $successMs = $form['success_message'] ?? 'Thank you! Your submission has been received.';
    $cssClass  = trim($form['css_class'] ?? '');
    $fields    = $form['fields'] ?? [];

    // Tracking data attributes
    $pixelId = trim($form['tracking']['pixel_id'] ?? '');
    $convEvt = trim($form['tracking']['conversion_event'] ?? '');
    $trackAttrs = '';
    if ($pixelId !== '') $trackAttrs .= ' data-ab-track-pixel="' . $h($pixelId) . '"';
    if ($convEvt !== '') $trackAttrs .= ' data-ab-track-event="' . $h($convEvt) . '"';

    $formStyle    = trim($form['form_style'] ?? 'default');
    $customCss    = $form['custom_css'] ?? '';
    $displayMode  = trim($form['display_mode'] ?? 'embedded');   // embedded | lightbox | float
    $floatSide    = (($form['float_side'] ?? '') === 'left') ? 'left' : 'right';
    // the shortcode can float a form, or keep a floating one in place: float="left|right|off"
    $fa = strtolower(trim((string)($attrs['float'] ?? '')));
    if ($fa === 'left' || $fa === 'right') { $displayMode = 'float'; $floatSide = $fa; }
    elseif ($fa === 'off' || $fa === 'no' || $fa === 'false') { $displayMode = 'embedded'; }
    $triggerLabel = trim($form['trigger_label'] ?? '') ?: ($title !== '' ? $title : 'Open Form');

    $wrapClass = 'ab-form-wrap' . ($cssClass !== '' ? ' ' . $h($cssClass) : '');
    $styleAttr = ($formStyle !== '' && $formStyle !== 'default') ? ' data-ab-style="' . $h($formStyle) . '"' : '';

    // Build the form body (.ab-form-wrap) into $wrap; embedded inlines it,
    // lightbox wraps it in a trigger + modal overlay (submit stays AJAX).
    $wrap = '<div class="' . $wrapClass . '"' . $styleAttr . '>' . "\n";

    if ($title !== '') {
        $wrap .= '  <h3 class="ab-form-title">' . $h($title) . '</h3>' . "\n";
    }

    $sgCfg = SITE_ROOT . '/admin/data/AudienceBuilder/config.json';   // optional minimum fill time (spam_min_ms, off by default)
    $sgCfg = is_file($sgCfg) ? json_decode((string)file_get_contents($sgCfg), true) : null;
    $timed = is_array($sgCfg) && (int)($sgCfg['spam_min_ms'] ?? 0) > 0 ? ' data-ab-timed' : '';
    $wrap .= '  <form data-ab-form data-form-id="' . $formId . '"' . $trackAttrs . $timed . ' novalidate>' . "\n";

    // a hidden field people never see; bots fill every text box (admin/lib/SpamGuard.php)
    $sgLib = SITE_ROOT . '/admin/lib/SpamGuard.php';
    if (is_file($sgLib)) { require_once $sgLib; if (function_exists('spamguard_trap_html')) $wrap .= '    ' . spamguard_trap_html() . "\n"; }

    // Group consecutive half-width fields into rows
    $i = 0;
    $total = count($fields);
    while ($i < $total) {
        $field = $fields[$i];
        $width = $field['width'] ?? 'full';
        $type  = $field['type'] ?? 'text';

        if ($width === 'half' && $type !== 'hidden') {
            // Start a row — collect consecutive half-width fields
            $wrap .= '    <div class="ab-field-row">' . "\n";
            while ($i < $total) {
                $f = $fields[$i];
                if (($f['width'] ?? 'full') !== 'half' || ($f['type'] ?? 'text') === 'hidden') break;
                $wrap .= _ab_render_field($f, $h, 'half');
                $i++;
            }
            $wrap .= '    </div>' . "\n";
        } elseif ($type === 'hidden') {
            $wrap .= '    <input type="hidden" name="' . $h($field['name'] ?? '') . '" value="' . $h($field['default'] ?? '') . '">' . "\n";
            $i++;
        } else {
            $wrap .= _ab_render_field($field, $h, 'full');
            $i++;
        }
    }

    $wrap .= '    <div class="ab-field ab-field-full">' . "\n";
    $wrap .= '      <button type="submit" class="ab-submit">' . $h($submitTxt) . '</button>' . "\n";
    $wrap .= '    </div>' . "\n";
    $wrap .= '  </form>' . "\n";

    // Success message (hidden, revealed by ab-form-hook.js)
    $wrap .= '  <div class="ab-form-success" id="ab-form-' . $formId . '-success" style="display:none;">' . "\n";
    $wrap .= '    <i class="fa-solid fa-circle-check"></i> ' . $h($successMs) . "\n";
    $wrap .= '  </div>' . "\n";
    $wrap .= '</div>' . "\n";

    // Assemble output: optional custom CSS, then embedded inline OR lightbox.
    $out = '';
    if ($formStyle === 'custom' && $customCss !== '') {
        $out .= '<style>' . $customCss . '</style>' . "\n";
    }
    if ($displayMode === 'float') {
        // collapsed to a tab on one edge; stays in view while the page scrolls.
        $flId = 'ab-float-' . $formId;
        $out .= '<div class="ab-float ab-float--' . $floatSide . '" id="' . $flId . '" data-ab-float>' . "\n";
        $out .= '  <button type="button" class="ab-float-tab" data-ab-float-toggle aria-expanded="false" aria-controls="' . $flId . '-panel">' . $h($triggerLabel) . '</button>' . "\n";
        $out .= '  <div class="ab-float-panel" id="' . $flId . '-panel" role="dialog" aria-label="' . $h($triggerLabel) . '" hidden>' . "\n";
        $out .= '    <button type="button" class="ab-float-close" data-ab-float-toggle aria-label="Close">&times;</button>' . "\n";
        $out .= $wrap;
        $out .= '  </div>' . "\n";
        $out .= '</div>' . "\n";
    } elseif ($displayMode === 'lightbox') {
        $lbId = 'ab-lb-' . $formId;
        $out .= '<div class="ab-lightbox-launch">' . "\n";
        $out .= '  <button type="button" class="ab-submit ab-lightbox-trigger" data-ab-lightbox-open="' . $lbId . '">' . $h($triggerLabel) . '</button>' . "\n";
        $out .= '</div>' . "\n";
        $out .= '<div class="ab-lightbox-overlay" id="' . $lbId . '" data-ab-lightbox hidden>' . "\n";
        $out .= '  <div class="ab-lightbox-box">' . "\n";
        $out .= '    <button type="button" class="ab-lightbox-close" data-ab-lightbox-close aria-label="Close">&times;</button>' . "\n";
        $out .= $wrap;
        $out .= '  </div>' . "\n";
        $out .= '</div>' . "\n";
    } else {
        $out .= $wrap;
    }

    // Tell footer.php a form is on this page, so it links the form styles and
    // the submit hook even where config.json was never written.
    $GLOBALS['ab_form_rendered'] = true;
    $GLOBALS['ab_forms_on_page'][$safeSlug] = true;   // the footer floats only forms not already here

    return $out;
}
}

if (!function_exists('ab_render_sitewide_floats')) {
/** forms set to "also float on every other page" — a floating tab on each page that does not
 *  already show that form, and never on the home page. Called by footer.php. */
function ab_render_sitewide_floats(): string {
    if (!defined('SITE_ROOT')) return '';
    $p      = (string)($_GET['p'] ?? '');
    $home   = (string)($GLOBALS['homeSlug'] ?? 'home');
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (($script === 'index.php' || $script === '') && ($p === '' || $p === $home)) return '';
    $out = '';
    foreach (glob(SITE_ROOT . '/admin/data/AudienceBuilder/forms/*.json') ?: [] as $f) {
        $j = json_decode((string)@file_get_contents($f), true);
        if (!is_array($j) || empty($j['float_inner']) || empty($j['fields'])) continue;
        $slug = basename($f, '.json');
        if (!empty($GLOBALS['ab_forms_on_page'][$slug])) continue;
        $out .= render_ab_form($slug, ['float' => (($j['float_side'] ?? '') === 'left') ? 'left' : 'right']);
    }
    return $out;
}
}

if (!function_exists('_ab_render_field')) {
function _ab_render_field(array $field, callable $h, string $widthClass): string {
    $type   = $field['type'] ?? 'text';
    $name   = $field['name'] ?? '';
    $label  = $field['label'] ?? '';
    $ph     = $field['placeholder'] ?? '';
    $req    = !empty($field['required']);
    $opts   = $field['options'] ?? [];
    $id     = 'ab-fld-' . $h($name);

    $reqAttr = $req ? ' required' : '';
    $reqStar = $req ? ' <span class="req">*</span>' : '';

    $cls = 'ab-field ab-field-' . $h($widthClass);
    $out = '      <div class="' . $cls . '">' . "\n";

    if ($type !== 'checkbox' && $label !== '') {
        $out .= '        <label for="' . $id . '">' . $h($label) . $reqStar . '</label>' . "\n";
    }

    switch ($type) {
        case 'textarea':
            $out .= '        <textarea id="' . $id . '" name="' . $h($name) . '" placeholder="' . $h($ph) . '"' . $reqAttr . ' rows="4"></textarea>' . "\n";
            break;

        case 'select':
            $out .= '        <select id="' . $id . '" name="' . $h($name) . '"' . $reqAttr . '>' . "\n";
            $out .= '          <option value="">' . ($ph !== '' ? $h($ph) : '— Select —') . '</option>' . "\n";
            foreach ($opts as $opt) {
                $out .= '          <option value="' . $h($opt) . '">' . $h($opt) . '</option>' . "\n";
            }
            $out .= '        </select>' . "\n";
            break;

        case 'radio':
            $out .= '        <div class="ab-radio-group">' . "\n";
            foreach ($opts as $idx => $opt) {
                $rid = $id . '-' . $idx;
                $out .= '          <label class="ab-radio-label"><input type="radio" name="' . $h($name) . '" value="' . $h($opt) . '" id="' . $rid . '"' . ($idx === 0 && $req ? ' required' : '') . '> ' . $h($opt) . '</label>' . "\n";
            }
            $out .= '        </div>' . "\n";
            break;

        case 'range':   // a slider across named stops; the hidden input carries the label
            $stops = array_values(array_filter(array_map('strval', (array)$opts), fn($o) => $o !== ''));
            if (!$stops) $stops = ['—'];
            $at = array_search((string)($field['default'] ?? ''), $stops, true);
            $at = $at === false ? (int)floor((count($stops) - 1) / 2) : (int)$at;
            $js = "var s=JSON.parse(this.dataset.stops),w=this.closest('.ab-range');"
                . "w.querySelector('output').textContent=s[this.value];w.querySelector('input[type=hidden]').value=s[this.value];"
                . "this.setAttribute('aria-valuetext',s[this.value]);";
            $out .= '        <div class="ab-range">' . "\n";
            $out .= '          <input type="range" id="' . $id . '" min="0" max="' . (count($stops) - 1) . '" step="1" value="' . $at . '"'
                  . ' data-stops="' . $h(json_encode($stops, JSON_UNESCAPED_UNICODE)) . '" aria-valuetext="' . $h($stops[$at]) . '"'
                  . ' oninput="' . $h($js) . '">' . "\n";
            $out .= '          <output class="ab-range-out" for="' . $id . '">' . $h($stops[$at]) . '</output>' . "\n";
            $out .= '          <input type="hidden" name="' . $h($name) . '" value="' . $h($stops[$at]) . '">' . "\n";
            $out .= '          <div class="ab-range-ends" aria-hidden="true"><span>' . $h($stops[0]) . '</span><span>' . $h($stops[count($stops) - 1]) . '</span></div>' . "\n";
            $out .= '        </div>' . "\n";
            break;

        case 'checkbox':
            $out .= '        <label class="ab-checkbox-label"><input type="checkbox" name="' . $h($name) . '" value="1" id="' . $id . '"' . $reqAttr . '> ' . $h($label) . $reqStar . '</label>' . "\n";
            break;

        default: // text, email, tel, url, number, date
            $validTypes = ['text','email','tel','url','number','date'];
            $inputType = in_array($type, $validTypes) ? $type : 'text';
            $out .= '        <input type="' . $inputType . '" id="' . $id . '" name="' . $h($name) . '" placeholder="' . $h($ph) . '"' . $reqAttr . '>' . "\n";
            break;
    }

    $out .= '      </div>' . "\n";
    return $out;
}
}
