<?php
/**
 * @file: /admin/ajax/get_frontend_background_settings.php
 * @version: 2025.08.07.FIXED
 * @description: The definitive frontend API endpoint. This version correctly parses the RGBA color string from the settings file into separate hex color and opacity values, ensuring the overlay applies correctly on the live site.
 * @change: Added RGBA parsing logic.
 */

header('Content-Type: application/json');

require_once dirname(__DIR__, 4) . '/utils.php';

$response = [
    'success' => false,
    'message' => 'Failed to load background settings.'
];

try {
    $bg_settings = loadJsonData('background_settings.json');
    if (!$bg_settings) {
        throw new Exception('background_settings.json could not be loaded or is empty.');
    }

    // --- FIX START: Parse RGBA color and opacity from the saved setting ---
    $overlay_color_hex = '#000000';
    $overlay_opacity = 0.5;
    if (isset($bg_settings['overlay']['color_rgba']) && preg_match('/rgba\((\d+),(\d+),(\d+),([\d\.]+)\)/', $bg_settings['overlay']['color_rgba'], $matches)) {
        $overlay_color_hex = sprintf("#%02x%02x%02x", $matches[1], $matches[2], $matches[3]);
        $overlay_opacity = floatval($matches[4]);
    }
    // --- FIX END ---

    $response = [
        'success' => true,
        'message' => 'Settings loaded successfully.',
        'background_mode' => $bg_settings['active_mode'] ?? 'none',
        'background_sizing' => $bg_settings['background_sizing'] ?? 'cover',
        'overlay_color' => $overlay_color_hex,
        'overlay_opacity' => $overlay_opacity,
        'slideshow_interval' => $bg_settings['slideshow']['duration'] ?? 5000,
        'selected_images' => [],
        'selected_videos' => []
    ];

    if ($response['background_mode'] === 'image' && !empty($bg_settings['single']['image_url'])) {
        $response['selected_images'][] = ['id' => 'bg_image', 'url' => $bg_settings['single']['image_url']];
    }
    elseif ($response['background_mode'] === 'slideshow' && !empty($bg_settings['slideshow']['playlist_name'])) {
        $all_slideshows = loadJsonData('background_slide_shows.json');
        if ($all_slideshows) {
            foreach ($all_slideshows as $playlist) {
                if (isset($playlist['name']) && $playlist['name'] === $bg_settings['slideshow']['playlist_name']) {
                    // Master settings duration is authoritative (set via Save Settings button).
                    // Playlist-level duration is only used as fallback if master has no value.
                    if (empty($bg_settings['slideshow']['duration']) && !empty($playlist['duration'])) {
                        $response['slideshow_interval'] = (int)$playlist['duration'];
                    }
                    // Legacy image-only playlists. A playlist saved by the editor
                    // carries BOTH images[] and slides[] (same images), so read
                    // images[] only when there is no slides[] — reading both made
                    // every image play twice on the site.
                    if (empty($playlist['slides']) && !empty($playlist['images'])) {
                        foreach ($playlist['images'] as $index => $imageUrl) {
                            $response['selected_images'][] = ['id' => 'slide_' . $index, 'url' => $imageUrl];
                        }
                    }
                    // Combined playlists with slides array (images + videos)
                    if (!empty($playlist['slides'])) {
                        foreach ($playlist['slides'] as $index => $slide) {
                            $type = $slide['type'] ?? 'image';
                            $url  = $slide['path'] ?? $slide['source_path'] ?? '';
                            if ($type === 'video') {
                                $vtype = (strpos($url, 'youtube.com') !== false || strpos($url, 'youtu.be') !== false) ? 'youtube' : 'local_video';
                                $response['selected_videos'][] = ['id' => 'slide_v_' . $index, 'type' => $vtype, 'url' => $url];
                            } else {
                                $response['selected_images'][] = ['id' => 'slide_' . $index, 'url' => $url];
                            }
                        }
                    }
                    break;
                }
            }
        }
    }
    elseif ($response['background_mode'] === 'video' && isset($bg_settings['video'])) {
        $video_settings = $bg_settings['video'];
        $video_data = [ 'id' => 'bg_video', 'type' => $video_settings['source_type'] ?? 'local', 'url' => '' ];
        if ($video_data['type'] === 'youtube' && !empty($video_settings['youtube_id'])) {
            $video_data['url'] = 'https://www.youtube.com/watch?v=' . $video_settings['youtube_id'];
        } else {
            $video_data['url'] = $video_settings['url'] ?? '';
        }
        $response['selected_videos'][] = $video_data;
    }

} catch (Exception $e) {
    $response['message'] = $e->getMessage();
}

/* fallback pictures, shown at once and kept under a video, so a phone or iPad that will not
   autoplay video (Low Power Mode, Brave autoplay blocking) shows a picture instead of black. Order: the active
   slideshow's images, else any slideshow's images, else the newest article images, else the single image.
   The page picks one at random. Read-only; nothing is written. */
$response['fallback_images'] = [];
try {
    $fb = []; $root = dirname(__DIR__, 4);
    $okImg = function ($u) use ($root) {
        $u = (string)$u;
        if ($u === '' || $u[0] !== '/' || strpos($u, '..') !== false) return false;
        if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $u)) return false;
        return is_file($root . rawurldecode($u));
    };
    $shows = function_exists('loadJsonData') ? loadJsonData('background_slide_shows.json') : null;
    if (is_array($shows)) {
        $want = (string)($bg_settings['slideshow']['playlist_name'] ?? '');
        $lists = [];
        foreach ($shows as $pl) { if (is_array($pl)) { if (($pl['name'] ?? '') === $want) array_unshift($lists, $pl); else $lists[] = $pl; } }
        foreach ($lists as $pl) {
            $urls = [];
            foreach ((array)($pl['slides'] ?? []) as $s) { if (is_array($s) && ($s['type'] ?? 'image') !== 'video') $urls[] = $s['path'] ?? $s['source_path'] ?? ''; }
            if (!$urls) $urls = (array)($pl['images'] ?? []);
            foreach ($urls as $u) { if (is_string($u) && $okImg($u)) $fb[$u] = 1; }
            if (count($fb) >= 24) break;
        }
    }
    if (!$fb) {
        $arts = glob($root . '/media/images/articles/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [];
        usort($arts, fn($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($arts, 0, 24) as $p) $fb['/media/images/articles/' . rawurlencode(basename($p))] = 1;
    }
    if (!$fb && !empty($bg_settings['single']['image_url']) && $okImg($bg_settings['single']['image_url'])) $fb[$bg_settings['single']['image_url']] = 1;
    $response['fallback_images'] = array_slice(array_keys($fb), 0, 24);
} catch (Throwable $e) { /* fallback is optional */ }

echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>