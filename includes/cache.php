<?php
/**
 * includes/cache.php — Simple file-based cache for NYC Open Data API responses
 * NYC Crash Analytics 25/26
 *
 * WHY: The NYC Open Data API is fast but rate-limited and slow on large date
 * ranges (50 000+ rows). Caching avoids hammering the API on every dashboard
 * refresh and makes the UI feel instant on repeat loads.
 *
 * Cache files are stored in /tmp (InfinityFree allows this) and expire after
 * CACHE_TTL seconds (default: 15 minutes).
 *
 * Usage:
 *   $cached = cache_get($key);
 *   if ($cached !== null) { echo $cached; exit; }
 *   // ... build response ...
 *   cache_set($key, $json);
 *
 * Cache key should encode all parameters that affect the output, e.g.:
 *   $key = 'nyc_data_' . md5($dateFrom . $dateTo . $borough . $vehicle);
 */

declare(strict_types=1);

define('CACHE_TTL',  900);   // seconds — 15 minutes
define('CACHE_DIR',  sys_get_temp_dir() . '/nyc_crash_cache');

// ── Ensure cache directory exists ────────────────────────────
if (!is_dir(CACHE_DIR)) {
    @mkdir(CACHE_DIR, 0700, true);
}

/**
 * Retrieve a cached value if it exists and is not expired.
 *
 * @param  string      $key
 * @return string|null  The cached string, or null if miss/expired.
 */
function cache_get(string $key): ?string
{
    $file = cache_path($key);

    if (!file_exists($file)) {
        return null;
    }

    if ((time() - filemtime($file)) > CACHE_TTL) {
        @unlink($file);
        return null;
    }

    $content = @file_get_contents($file);
    return ($content !== false) ? $content : null;
}

/**
 * Store a value in the cache.
 *
 * @param string $key
 * @param string $value  Any string (typically JSON).
 */
function cache_set(string $key, string $value): void
{
    $file = cache_path($key);
    @file_put_contents($file, $value, LOCK_EX);
}

/**
 * Invalidate (delete) a specific cache entry.
 */
function cache_delete(string $key): void
{
    @unlink(cache_path($key));
}

/**
 * Build the filesystem path for a cache key.
 * Keys are hashed so they are filesystem-safe and fixed-length.
 */
function cache_path(string $key): string
{
    return CACHE_DIR . '/' . hash('sha256', $key) . '.cache';
}
