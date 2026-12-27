<?php
/**
 * Luminal CMS — BlogManager 2.0: import & export actions (admin only, called from lib/api_actions.php)
 * @file /admin/modules/BlogManager/lib/import_export.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * the original importer and exporter (siteblog/SiteBlogImport.php, SiteBlogExport.php, lib/import/*) run INSIDE the
 * request: no exec(), no background worker, no cron (PLAN B3/B7.5). Before any adapter opens an upload:
 * size cap, extension allowlist, and for a zip an entry-count / uncompressed-size / path check (zip bombs,
 * ../ entries). Imports never overwrite a post that already exists (mode "skip").
 */
declare(strict_types=1);

require_once __DIR__ . '/engine.php';
require_once dirname(__DIR__) . '/siteblog/SiteBlogImport.php';
require_once dirname(__DIR__) . '/siteblog/SiteBlogExport.php';

const BM_IE_MAX_UPLOAD   = 64 * 1024 * 1024;     // one upload
const BM_IE_MAX_ENTRIES  = 5000;                 // files in a zip
const BM_IE_MAX_UNZIPPED = 300 * 1024 * 1024;    // all entries, uncompressed
const BM_IE_MAX_ENTRY    = 60 * 1024 * 1024;     // one entry, uncompressed

/** '' when the zip is safe to open, else the reason. */
function bm_ie_zip_problem(string $path): string
{
    if (!class_exists('ZipArchive')) return 'The zip PHP extension is missing on this server.';
    $z = new ZipArchive();
    if ($z->open($path) !== true) return 'The file is not a readable zip archive.';
    $n = $z->numFiles;
    if ($n > BM_IE_MAX_ENTRIES) { $z->close(); return 'The archive holds more than ' . BM_IE_MAX_ENTRIES . ' files.'; }
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $st = $z->statIndex($i);
        if (!$st) { $z->close(); return 'The archive is damaged.'; }
        $name = (string) $st['name'];
        if (strpos($name, '..') !== false || ($name !== '' && ($name[0] === '/' || $name[0] === '\\')) || preg_match('#^[A-Za-z]:#', $name)) {
            $z->close(); return 'The archive contains a file path that points outside it (' . mb_substr($name, 0, 80) . ').';
        }
        if ((int) $st['size'] > BM_IE_MAX_ENTRY) { $z->close(); return 'A file inside the archive is too large when unpacked.'; }
        $total += (int) $st['size'];
        if ($total > BM_IE_MAX_UNZIPPED) { $z->close(); return 'The archive is too large when unpacked.'; }
    }
    $z->close();
    return '';
}

function bm_ie_job_id(): string { return bin2hex(random_bytes(8)); }

function bm_ie_dispatch(string $action, array $in, array $files): array
{
    @set_time_limit(600);
    switch ($action) {
        case 'export_native':
        case 'export_markdown': {
            $r = $action === 'export_native' ? sb_export_native_zip() : sb_export_markdown_zip();
            return ['ok' => true, '__download' => ['path' => $r['path'], 'name' => $r['filename'], 'type' => 'application/zip']];
        }

        case 'import_analyze': {
            $f = (array) ($files['file'] ?? []);
            $tmpIn = (string) ($f['tmp_name'] ?? '');
            if ($tmpIn === '' || !is_file($tmpIn) || (!is_uploaded_file($tmpIn) && empty($GLOBALS['BM_TEST_UPLOADS']))) bm_api_fail('No file received.');
            if ((int) ($f['size'] ?? filesize($tmpIn)) > BM_IE_MAX_UPLOAD) bm_api_fail('The file is larger than ' . (BM_IE_MAX_UPLOAD >> 20) . ' MB.');
            $orig = (string) ($f['name'] ?? 'upload');
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            if (!in_array($ext, ['xml', 'wxr', 'json', 'zip'], true)) bm_api_fail('Choose a WordPress .xml, a Ghost .json or a .zip export.');
            sb_import_gc();
            $id = bm_ie_job_id();
            $dest = sb_import_tmp_dir() . '/' . $id . '.' . $ext;
            $moved = is_uploaded_file($tmpIn) ? @move_uploaded_file($tmpIn, $dest) : @copy($tmpIn, $dest);
            if (!$moved) bm_api_fail('Could not keep the upload.', 500);
            @chmod($dest, 0664);
            if ($ext === 'zip' && ($why = bm_ie_zip_problem($dest)) !== '') { @unlink($dest); bm_api_fail($why); }
            $format = sb_import_detect_format($dest, $orig);
            if ($format === null) { @unlink($dest); bm_api_fail('This file is not an export the blog can read (WordPress, Substack, Ghost or a blog export).'); }
            $a = sb_import_analyze($dest, $format);
            if (empty($a['ok'])) { @unlink($dest); bm_api_fail((string) ($a['error'] ?? 'The file could not be read.')); }
            $drafts = 0;
            foreach ($a['preview'] ?? [] as $p) if (($p['status'] ?? '') !== 'published') $drafts++;
            sb_import_write_job(['id' => $id, 'format' => $format, 'file' => basename($dest), 'status' => 'analyzed', 'total' => $a['summary']['total'] ?? 0,
                                 'created_at' => sb_now(), 'source_name' => mb_substr($orig, 0, 120)]);
            return ['ok' => true, 'job' => $id, 'format' => (string) ($a['label'] ?? $format), 'posts' => (int) ($a['summary']['total'] ?? 0),
                    'drafts' => $drafts, 'collisions' => (int) ($a['summary']['overwrite'] ?? 0), 'images' => (int) ($a['summary']['images_remote'] ?? 0),
                    'authors' => (int) ($a['summary']['authors'] ?? 0), 'series' => (int) ($a['summary']['series'] ?? 0),
                    'warnings' => array_slice(array_values($a['summary']['warnings'] ?? []), 0, 30)];
        }

        case 'import_commit': {
            $id = (string) ($in['job'] ?? '');
            $job = sb_import_load_job($id);
            if (!$job || ($job['status'] ?? '') !== 'analyzed') bm_api_fail('That import is no longer waiting. Check the file again.');
            $path = sb_import_tmp_dir() . '/' . basename((string) $job['file']);
            if (!is_file($path)) bm_api_fail('The uploaded file is gone (uploads are kept for a day). Check the file again.');
            if (sb_import_job_running()) bm_api_fail('Another import is running. Wait for it to finish.');
            $job['status'] = 'running'; $job['started_at'] = sb_now(); sb_import_write_job($job);
            try {
                $agg = sb_import_run($path, (string) $job['format'], [
                    'mode' => 'skip',
                    'sideload_images' => !empty($in['images']) && !empty(sb_get_config()['import_sideload_images']),
                    'as_draft' => empty($in['keep_published']),
                ]);
            } catch (\Throwable $e) {
                $job['status'] = 'error'; $job['error'] = $e->getMessage(); $job['finished_at'] = sb_now(); sb_import_write_job($job);
                @unlink($path);
                bm_api_fail('The import stopped: ' . $e->getMessage());
            }
            @unlink($path);
            $errors = [];
            $imgErr = 0;
            foreach ($agg['posts'] ?? [] as $p) {
                if (($p['result'] ?? '') === 'failed') $errors[] = ($p['title'] ?? $p['slug']) . ': ' . ($p['note'] ?? 'failed');
                $imgErr += count($p['image_errors'] ?? []) + (!empty($p['featured_image_error']) ? 1 : 0);
            }
            if ($imgErr) $errors[] = $imgErr . ' picture(s) could not be copied; those posts keep the original picture address.';
            $job = array_merge($job, ['status' => 'done', 'finished_at' => sb_now(), 'created' => $agg['created'] ?? 0, 'updated' => $agg['updated'] ?? 0,
                                      'skipped' => $agg['skipped'] ?? 0, 'failed' => $agg['failed'] ?? 0, 'posts' => $agg['posts'] ?? []]);
            sb_import_write_job($job);
            return ['ok' => true, 'imported' => (int) ($agg['created'] ?? 0), 'skipped' => (int) ($agg['skipped'] ?? 0), 'failed' => (int) ($agg['failed'] ?? 0),
                    'images_failed' => $imgErr, 'errors' => array_merge(array_slice($errors, 0, 30), array_slice($agg['warnings'] ?? [], 0, 20))];
        }

        case 'import_jobs':   // a read: never create the folder
            return ['ok' => true, 'jobs' => is_dir(sb_get_data_dir() . '/import-jobs') ? sb_import_recent_jobs() : []];
    }
    bm_api_fail('Unknown action.');
}
