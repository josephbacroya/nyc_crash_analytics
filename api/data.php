<?php
/**
 * api/data.php — Dashboard analytics data endpoint
 * NYC Crash Analytics 25/26
 *
 * DATA SOURCE: NYC Open Data — Motor Vehicle Collisions (h9gi-nx95)
 * API endpoint: https://data.cityofnewyork.us/api/v3/views/h9gi-nx95/query.json
 *
 * Uses the v3 inline SQL query API (backtick column names, floating_timestamp casting).
 * Responses are cached in /tmp for CACHE_TTL seconds to avoid hammering the
 * API on every dashboard refresh.
 *
 * Supported GET params:
 *   date_from=YYYY-MM-DD   (default: 2025-01-01)
 *   date_to=YYYY-MM-DD     (default: today)
 *   borough=BRONX          (or comma-separated: BRONX,QUEENS)
 *   vehicle_type=Sedan
 *   mode=filters           → returns borough + vehicle_type option lists
 *
 * Response shape:
 * {
 *   success: true,
 *   data: { kpis, monthly, borough, severity, factors, vehicles },
 *   filters_applied: { date_from, date_to, borough, vehicle_type },
 *   source: string,
 *   generated_at: ISO8601
 * }
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/cache.php';

header('Content-Type: application/json; charset=UTF-8');

require_auth();

// ── NYC Open Data v3 API settings ─────────────────────────────
const NYC_API_BASE  = 'https://data.cityofnewyork.us/api/v3/views/h9gi-nx95/query.json';
const NYC_API_LIMIT = 50000;   // rows per page

// ── Mode: return available filter options ─────────────────────
if (isset($_GET['mode']) && $_GET['mode'] === 'filters') {
    $cacheKey = 'nyc_filters_v3';
    $cached   = cache_get($cacheKey);
    if ($cached !== null) { echo $cached; exit; }

    $boroughs = ['BRONX', 'BROOKLYN', 'MANHATTAN', 'QUEENS', 'STATEN ISLAND'];

    // Top 30 vehicle types via aggregate SQL
    $sql = "SELECT `vehicle_type_code1` AS vehicle_type, COUNT(*) AS cnt "
         . "WHERE `vehicle_type_code1` IS NOT NULL "
         . "AND `vehicle_type_code1` != '' "
         . "AND upper(`vehicle_type_code1`) != 'UNKNOWN' "
         . "GROUP BY `vehicle_type_code1` "
         . "ORDER BY cnt DESC "
         . "LIMIT 30";

    $vtData   = nyc_fetch($sql);
    $vehicles = [];
    if ($vtData !== null) {
        foreach ($vtData as $row) {
            if (!empty($row['vehicle_type'])) {
                $vehicles[] = $row['vehicle_type'];
            }
        }
    }

    $out = json_encode(['success' => true, 'boroughs' => $boroughs, 'vehicles' => $vehicles], JSON_UNESCAPED_UNICODE);
    cache_set($cacheKey, $out);
    echo $out;
    exit;
}

// ── Parse & validate filter params ───────────────────────────
$dateFrom = $_GET['date_from'] ?? '2025-01-01';
$dateTo   = $_GET['date_to']   ?? '2025-12-31';

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = '2025-01-01';
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = '2025-12-31';

$boroughParam  = trim($_GET['borough']      ?? '');
$vehicleParam  = trim($_GET['vehicle_type'] ?? '');

$boroughFilter = [];
if ($boroughParam !== '') {
    $boroughFilter = array_values(array_filter(
        array_map('strtoupper', array_map('trim', explode(',', $boroughParam))),
        fn($b) => in_array($b, ['BRONX', 'BROOKLYN', 'MANHATTAN', 'QUEENS', 'STATEN ISLAND'], true)
    ));
}

// ── Check cache ───────────────────────────────────────────────
$cacheKey = 'nyc_data_v3_' . md5($dateFrom . $dateTo . implode(',', $boroughFilter) . $vehicleParam);
$cached   = cache_get($cacheKey);
if ($cached !== null) {
    echo $cached;
    exit;
}

// ── Build WHERE clause ────────────────────────────────────────
// v3 API uses inline SQL with :: floating_timestamp casting
$whereClause = "`crash_date` BETWEEN \"{$dateFrom}T00:00:00\" :: floating_timestamp "
             . "AND \"{$dateTo}T23:59:59\" :: floating_timestamp";

if (!empty($boroughFilter)) {
    $quoted       = implode(',', array_map(fn($b) => "'" . addslashes($b) . "'", $boroughFilter));
    $whereClause .= " AND upper(`borough`) IN ({$quoted})";
}

if ($vehicleParam !== '') {
    $whereClause .= " AND `vehicle_type_code1` = '" . addslashes($vehicleParam) . "'";
}

// ── Build SELECT SQL ──────────────────────────────────────────
$selectCols = implode(', ', [
    '`crash_date`',
    '`borough`',
    '`number_of_persons_injured`',
    '`number_of_persons_killed`',
    '`number_of_pedestrians_injured`',
    '`number_of_pedestrians_killed`',
    '`number_of_cyclist_injured`',
    '`number_of_cyclist_killed`',
    '`number_of_motorist_injured`',
    '`number_of_motorist_killed`',
    '`contributing_factor_vehicle_1`',
    '`contributing_factor_vehicle_2`',
    '`contributing_factor_vehicle_3`',
    '`contributing_factor_vehicle_4`',
    '`contributing_factor_vehicle_5`',
    '`vehicle_type_code1`',
    '`vehicle_type_code2`',
    '`vehicle_type_code_3`',
    '`vehicle_type_code_4`',
    '`vehicle_type_code_5`',
]);

// ── Fetch all rows with pagination ────────────────────────────
$rows = nyc_fetch_all($selectCols, $whereClause);

if ($rows === null) {
    http_response_code(502);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to reach the NYC Open Data API. Please try again shortly.',
    ]);
    exit;
}

// ── Aggregate ─────────────────────────────────────────────────
$int = static fn(mixed $v): int => (int)($v ?? 0);

$monthlyAgg    = [];
$boroughAgg    = [];
$factorCounts  = [];
$vehicleCounts = [];
$totalCrashes  = 0;
$totalInjured  = 0;
$totalKilled   = 0;
$boroughsSeen  = [];

// Breakdown accumulators (new fields available in v3)
$totalPedestriansInjured = 0;
$totalPedestriansKilled  = 0;
$totalCyclistsInjured    = 0;
$totalCyclistsKilled     = 0;
$totalMotoristsInjured   = 0;
$totalMotoristsKilled    = 0;

foreach ($rows as $row) {
    $totalCrashes++;

    $injured       = $int($row['number_of_persons_injured'] ?? 0);
    $killed        = $int($row['number_of_persons_killed']  ?? 0);
    $totalInjured += $injured;
    $totalKilled  += $killed;

    $totalPedestriansInjured += $int($row['number_of_pedestrians_injured'] ?? 0);
    $totalPedestriansKilled  += $int($row['number_of_pedestrians_killed']  ?? 0);
    $totalCyclistsInjured    += $int($row['number_of_cyclist_injured']     ?? 0);
    $totalCyclistsKilled     += $int($row['number_of_cyclist_killed']      ?? 0);
    $totalMotoristsInjured   += $int($row['number_of_motorist_injured']    ?? 0);
    $totalMotoristsKilled    += $int($row['number_of_motorist_killed']     ?? 0);

    // Monthly — crash_date arrives as "2025-03-15T00:00:00.000"
    $rawDate = (string)($row['crash_date'] ?? '');
    $month   = substr($rawDate, 0, 7);
    if (strlen($month) === 7) {
        $monthlyAgg[$month] ??= ['crashes' => 0, 'injured' => 0, 'killed' => 0];
        $monthlyAgg[$month]['crashes']++;
        $monthlyAgg[$month]['injured'] += $injured;
        $monthlyAgg[$month]['killed']  += $killed;
    }

    // Borough
    $borough = strtoupper(trim((string)($row['borough'] ?? '')));
    if ($borough === '') $borough = 'UNKNOWN';
    $boroughAgg[$borough] ??= ['crashes' => 0, 'injured' => 0, 'killed' => 0];
    $boroughAgg[$borough]['crashes']++;
    $boroughAgg[$borough]['injured'] += $injured;
    $boroughAgg[$borough]['killed']  += $killed;
    if ($borough !== 'UNKNOWN') $boroughsSeen[$borough] = true;

    // Contributing factors (all 5 slots)
    for ($i = 1; $i <= 5; $i++) {
        $fKey   = "contributing_factor_vehicle_{$i}";
        $factor = trim((string)($row[$fKey] ?? ''));
        if ($factor !== '' && strtolower($factor) !== 'unspecified') {
            $factorCounts[$factor] = ($factorCounts[$factor] ?? 0) + 1;
        }
    }

    // Vehicle types (all 5 slots)
    static $vtKeys = [
        'vehicle_type_code1',
        'vehicle_type_code2',
        'vehicle_type_code_3',
        'vehicle_type_code_4',
        'vehicle_type_code_5',
    ];
    foreach ($vtKeys as $vKey) {
        $vt = trim((string)($row[$vKey] ?? ''));
        if ($vt !== '' && strtoupper($vt) !== 'UNKNOWN') {
            $vehicleCounts[$vt] = ($vehicleCounts[$vt] ?? 0) + 1;
        }
    }
}

// ── Monthly trend (chronological) ────────────────────────────
ksort($monthlyAgg);
$monthly = [];
foreach ($monthlyAgg as $mon => $agg) {
    $monthly[] = ['month' => $mon, 'total_crashes' => $agg['crashes'], 'total_injured' => $agg['injured'], 'total_killed' => $agg['killed']];
}

// ── Borough breakdown (desc) ──────────────────────────────────
$boroughData = [];
foreach ($boroughAgg as $name => $agg) {
    $boroughData[] = ['borough' => $name, 'total_crashes' => $agg['crashes'], 'total_injured' => $agg['injured'], 'total_killed' => $agg['killed']];
}
usort($boroughData, fn($a, $b) => $b['total_crashes'] <=> $a['total_crashes']);

// ── Top 10 factors & vehicle types ────────────────────────────
arsort($factorCounts);
arsort($vehicleCounts);

$factors  = [];
$vehicles = [];
$n = 0;
foreach ($factorCounts as $f => $c)  { if ($n++ >= 10) break; $factors[]  = ['contributing_factor' => $f, 'count' => $c]; }
$n = 0;
foreach ($vehicleCounts as $v => $c) { if ($n++ >= 10) break; $vehicles[] = ['vehicle_type' => $v, 'count' => $c]; }

// ── Build & cache response ────────────────────────────────────
$out = json_encode([
    'success'         => true,
    'data'            => [
        'kpis'     => [
            'total_crashes'      => $totalCrashes,
            'total_injured'      => $totalInjured,
            'total_killed'       => $totalKilled,
            'boroughs_affected'  => count($boroughsSeen),
        ],
        'monthly'  => $monthly,
        'borough'  => $boroughData,
        'severity' => [
            'total_injured'           => $totalInjured,
            'total_killed'            => $totalKilled,
            'total_crashes'           => $totalCrashes,
            'pedestrians_injured'     => $totalPedestriansInjured,
            'pedestrians_killed'      => $totalPedestriansKilled,
            'cyclists_injured'        => $totalCyclistsInjured,
            'cyclists_killed'         => $totalCyclistsKilled,
            'motorists_injured'       => $totalMotoristsInjured,
            'motorists_killed'        => $totalMotoristsKilled,
        ],
        'factors'  => $factors,
        'vehicles' => $vehicles,
    ],
    'filters_applied' => [
        'date_from'    => $dateFrom,
        'date_to'      => $dateTo,
        'borough'      => $boroughFilter ?: null,
        'vehicle_type' => $vehicleParam  ?: null,
    ],
    'source'          => 'NYC Open Data — Motor Vehicle Collisions (h9gi-nx95) v3 API',
    'generated_at'    => date('c'),
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

cache_set($cacheKey, $out);
echo $out;


// ════════════════════════════════════════════════════════════
// Helper functions
// ════════════════════════════════════════════════════════════

/**
 * Fetch ALL rows matching the WHERE clause, paginating through
 * Socrata's 50 000-row page limit using LIMIT/OFFSET in the SQL.
 */
function nyc_fetch_all(string $selectCols, string $whereClause): ?array
{
    $all    = [];
    $offset = 0;
    $limit  = NYC_API_LIMIT;

    while (true) {
        $sql  = "SELECT {$selectCols} WHERE {$whereClause} "
              . "ORDER BY `crash_date` ASC "
              . "LIMIT {$limit} OFFSET {$offset}";

        $page = nyc_fetch($sql);
        if ($page === null) return ($offset > 0) ? $all : null;

        $all    = array_merge($all, $page);
        $offset += $limit;

        if (count($page) < $limit || $offset >= 500000) break;
    }

    return $all;
}

/**
 * Execute a single SQL query against the v3 query API.
 * The v3 endpoint wraps results in {"data": [...]} — we unwrap it.
 * Returns a flat array of row objects, or null on error.
 */
function nyc_fetch(string $sql): ?array
{
    $url = NYC_API_BASE . '?query=' . rawurlencode($sql);

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_USERAGENT      => 'NYCCrashAnalytics/2.0',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'X-App-Token: ' . NYC_OPEN_DATA_APP_TOKEN,
        ],
    ]);

    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $err) {
        error_log("[NYC API v3] cURL error: {$err}");
        return null;
    }
    if ($code < 200 || $code >= 300) {
        error_log("[NYC API v3] HTTP {$code} — " . substr((string)$body, 0, 300));
        return null;
    }

    $decoded = json_decode((string)$body, true);
    if (!is_array($decoded)) return null;

    // v3 wraps rows: {"data": [[val, val, ...], ...], "columns": [...]}
    // OR returns an array of objects directly — handle both shapes.
    if (isset($decoded['data']) && is_array($decoded['data'])) {
        // Column-oriented format: need to zip column names with values
        if (isset($decoded['columns']) && is_array($decoded['columns'])) {
            $cols = array_column($decoded['columns'], 'name');
            $rows = [];
            foreach ($decoded['data'] as $rowArr) {
                $rows[] = array_combine($cols, $rowArr);
            }
            return $rows;
        }
        // data is already an array of objects
        return $decoded['data'];
    }

    // Flat array of objects (SoQL-style fallback)
    if (isset($decoded[0]) && is_array($decoded[0])) {
        return $decoded;
    }

    return null;
}
