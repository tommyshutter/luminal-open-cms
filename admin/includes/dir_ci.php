<?php
/**
 * case-insensitive folder lookup — the "Highlander Rule" (one folder per name, whatever its case).
 * Linux is case-sensitive, so mkdir("right_panel") beside an existing "RIGHT_PANEL" made a twin; backups to
 * case-insensitive disks (exFAT, macOS, Drive) then collide. Every place the CMS creates a folder asks this first.
 */
declare(strict_types=1);

if (!function_exists('lum_dir_ci_match')) {
    /** The existing directory in $parent whose name equals $name ignoring case (exact name preferred), or null. */
    function lum_dir_ci_match(string $parent, string $name): ?string {
        $parent = rtrim($parent, '/');
        $pre = $parent === '' ? '/' : $parent . '/';
        if ($name === '' || !is_dir($pre)) return null;
        if (is_dir($pre . $name)) return $pre . $name;
        $want = strtolower($name);
        foreach (@scandir($pre) ?: [] as $e) {
            if ($e === '.' || $e === '..') continue;
            if (strtolower($e) === $want && is_dir($pre . $e)) return $pre . $e;
        }
        return null;
    }

    /** $path with each component matched to an existing case-variant where one exists (the rest kept as given). */
    function lum_dir_ci_resolve(string $path): string {
        $path = rtrim($path, '/');
        if ($path === '' || is_dir($path)) return $path === '' ? '/' : $path;
        $parent = dirname($path);
        if ($parent === $path || $parent === '.' ) return $path;
        $rp = lum_dir_ci_resolve($parent);
        return lum_dir_ci_match($rp, basename($path)) ?? (rtrim($rp, '/') . '/' . basename($path));
    }

    /** True when creating $parent/$name would make a case-twin of a DIFFERENT existing folder. */
    function lum_dir_would_twin(string $parent, string $name): ?string {
        $m = lum_dir_ci_match($parent, $name);
        return ($m !== null && basename($m) !== $name) ? $m : null;
    }
}
