# NYC Crash Analytics — Live API Migration Guide

## What changed

| File | Change |
|------|--------|
| `api/data.php` | **Replaced** — now fetches from NYC Open Data API instead of local MySQL |
| `includes/config.php` | **Updated** — added `NYC_OPEN_DATA_APP_TOKEN` constant |
| `includes/cache.php` | **New** — file-based cache to avoid hammering the API on every refresh |

The `users` table and all auth files (`login.php`, `register.php`, `logout.php`, `csrf.php`, `security.php`, `db.php`) are **unchanged** — the database is still used for authentication only.

---

## Step 1 — Get a free NYC Open Data app token

1. Go to **https://data.cityofnewyork.us/profile/app_tokens**
2. Sign in (or create a free account)
3. Click **Create New App Token**
4. Copy the **App Token** value

Without a token the API still works but is rate-limited to ~1 000 req/day. With a token the limit rises to 1 000 000 req/day — plenty for a dashboard.

---

## Step 2 — Set the token

**Option A — Edit `includes/config.php` directly** (simple, works on InfinityFree):

```php
define('NYC_OPEN_DATA_APP_TOKEN', 'abc123yourTokenHere');
```

**Option B — Environment variable** (preferred for production, keeps secrets out of code):

```bash
# In your server's environment or .htaccess:
SetEnv NYC_APP_TOKEN abc123yourTokenHere
```

`config.php` already reads `getenv('NYC_APP_TOKEN')` and falls back to the hardcoded value.

---

## Step 3 — Deploy the files

Upload to your server maintaining the same folder structure:

```
/                           ← web root
├── index.html              (unchanged)
├── assets/
│   ├── index-Cmg0tng-.js   (unchanged)
│   └── index-kqC5QR5S.css  (unchanged)
├── api/
│   ├── data.php            ← REPLACE with new version
│   ├── csrf.php            (unchanged)
│   ├── login.php           (unchanged)
│   ├── logout.php          (unchanged)
│   └── register.php        (unchanged)
└── includes/
    ├── config.php          ← REPLACE with new version
    ├── cache.php           ← NEW FILE — upload this
    ├── db.php              (unchanged)
    └── security.php        (unchanged)
```

---

## How the API integration works

### API endpoint

```
GET https://data.cityofnewyork.us/resource/h9gi-nx95.json
```

This is the NYC Motor Vehicle Collisions dataset (NYPD). The same dataset you were seeding into your SQL table.

### SoQL query example (what `data.php` sends)

```
GET /resource/h9gi-nx95.json
  ?$select=crash_date,borough,number_of_persons_injured,...
  &$where=crash_date >= '2025-01-01T00:00:00.000' AND crash_date <= '2025-12-31T23:59:59.000'
  &$order=crash_date ASC
  &$limit=50000
  &$offset=0
```

Socrata's max `$limit` is 50 000 rows per request. `data.php` paginates automatically until all matching rows are fetched (up to a 500 000-row safety cap).

### Caching

Responses are cached in `/tmp/nyc_crash_cache/` for **15 minutes** (configurable via `CACHE_TTL` in `cache.php`). The cache key includes all filter parameters so different filter combinations get their own cache entries.

To force a refresh, just wait 15 minutes — or delete the `/tmp/nyc_crash_cache/` directory on the server.

---

## Troubleshooting

| Symptom | Fix |
|---------|-----|
| Dashboard shows "Failed to reach the NYC Open Data API" | Check that your server can make outbound HTTPS requests to `data.cityofnewyork.us`. InfinityFree restricts outbound connections on free plans — consider upgrading or proxying. |
| Data looks stale | Delete `/tmp/nyc_crash_cache/` on the server to clear the cache. |
| `403 Forbidden` from API | Your app token may be invalid or not activated — re-check Step 1. |
| Very slow first load | Normal for large date ranges (the API returns 50 000+ rows). Subsequent loads hit the cache and are instant. Consider narrowing the default date range in `data.php`. |

---

## InfinityFree outbound request note

InfinityFree's **free plan** blocks most outbound HTTP/HTTPS requests from PHP (`file_get_contents`, `curl`). If you see cURL errors in your PHP error log, you have two options:

1. **Upgrade to InfinityFree's paid plan** (or move to a host that allows outbound cURL).
2. **Add a proxy layer** — create a small Cloudflare Worker or Vercel Edge Function that fetches from the NYC API and passes the response back to your PHP backend.

The auth flow (login/register) is unaffected because it only talks to the local MySQL database.
