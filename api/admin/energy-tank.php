<?php
/**
 * Tools for the Tough Days — Admin Energy Tank (Burnout) report API
 *
 * GET /api/admin/energy-tank.php?action=summary&site=live&start=2026-12-01&end=2026-12-31
 *     totals, answer spread, steps, tools, topics, "Something else" texts and a by-ad table
 * GET /api/admin/energy-tank.php?action=list&site=live&start=…&end=…&page=1
 *     the check-ins themselves, newest first, 25 a page
 * GET /api/admin/energy-tank.php?action=export&site=live&start=…&end=…
 *     CSV of every check-in in range
 *
 * Rows come from energy_tank_checkins, which api/energy-tank.php fills anonymously from
 * burnout.html (one row per "Lock it in"). Page views and drop-off before "Lock it in" are only
 * in GA4 (energy_tank_* events), not here.
 *
 * site: live = www.toolsforthetoughdays.com.au, test = any other host (sand shares this
 * database), all = both. Dates are whole days in Sydney time; rows store UTC.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/admin_auth.php';

const ETA_LIVE_SITE = 'www.toolsforthetoughdays.com.au';
const ETA_TIMEZONE  = 'Australia/Sydney';
const ETA_TOOLS     = ['shift', 'note', 'breath'];
const ETA_TOPICS    = ['switching_off', 'sleeping', 'rumination', 'too_much', 'boundaries', 'frustration',
                       'motivation', 'relationships', 'money', 'time_for_self', 'life_change', 'other'];
const ETA_QUESTIONS = ['q_waking', 'q_caring', 'q_sleep', 'q_duration'];
// Same bands as tankWord() in assets/burnout/energy-tank.js: [label key, from, below]
const ETA_TANK_BANDS = [['empty', 0, 12], ['low', 12, 35], ['getting_by', 35, 60], ['mostly_full', 60, 85], ['full', 85, 101]];
// Every column except client_token, which only pairs a row with the page that saved it.
const ETA_EXPORT_COLUMNS = ['id', 'created_at', 'updated_at', 'site', 'content_version', 'tank', 'q_waking', 'q_caring',
                            'q_sleep', 'q_duration', 'step_source', 'step_suggestion', 'ideas_shown', 'tools', 'topics',
                            'topic_other', 'profile_clicked_at', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content'];

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$admin = require_admin_auth();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_error(405, 'METHOD_NOT_ALLOWED', 'GET required.');
}

$action = $_GET['action'] ?? '';
if (!in_array($action, ['summary', 'list', 'export'], true)) {
    json_error(400, 'INVALID_ACTION', 'Unknown action.');
}

[$where, $params, $period] = eta_filter();

try {
    match ($action) {
        'summary' => eta_summary($where, $params, $period),
        'list'    => eta_list($where, $params),
        'export'  => eta_export($where, $params, $period, $admin),
    };
} catch (PDOException $e) {
    // The table is created by the first "Lock it in" (api/energy-tank.php), so a new database has none yet:
    // answer as an empty period.
    if ($e->getCode() === '42S02') {
        if ($action === 'export') {
            fclose(eta_csv_start($period));
            exit;
        }
        json_ok($action === 'list'
            ? ['checkins' => [], 'page' => 1, 'page_size' => 25, 'total' => 0, 'total_pages' => 0]
            : ['period' => $period, 'no_table' => true, 'checkins' => 0]);
    }
    error_log('admin/energy-tank: ' . $e->getMessage());
    json_error(500, 'SERVER_ERROR', 'Could not load the Energy Tank report.');
}

/**
 * WHERE clause for the site and date filters.
 * @return array{0:string,1:array,2:array}
 */
function eta_filter(): array
{
    $site  = $_GET['site'] ?? 'live';
    $start = trim($_GET['start'] ?? '');
    $end   = trim($_GET['end'] ?? '');

    if (!in_array($site, ['live', 'test', 'all'], true)) {
        json_error(422, 'INVALID_FILTER', 'site must be one of: live, test, all.');
    }
    if (!eta_valid_date($start) || !eta_valid_date($end)) {
        json_error(422, 'INVALID_DATE_RANGE', 'start and end must be dates in YYYY-MM-DD format.');
    }
    if ($start > $end) {
        json_error(422, 'INVALID_DATE_RANGE', 'start must not be after end.');
    }

    $tz  = new DateTimeZone(ETA_TIMEZONE);
    $utc = new DateTimeZone('UTC');
    $from  = (new DateTimeImmutable($start . ' 00:00:00', $tz))->setTimezone($utc)->format('Y-m-d H:i:s');
    $until = (new DateTimeImmutable($end . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');

    $conditions = ['created_at >= ?', 'created_at < ?'];
    $params     = [$from, $until];
    if ($site === 'live') {
        $conditions[] = 'site = ?';
        $params[] = ETA_LIVE_SITE;
    } elseif ($site === 'test') {
        $conditions[] = 'site <> ?';
        $params[] = ETA_LIVE_SITE;
    }

    return [implode(' AND ', $conditions), $params, ['site' => $site, 'start' => $start, 'end' => $end]];
}

function eta_valid_date(string $value): bool
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return false;
    }
    [$y, $m, $d] = array_map('intval', explode('-', $value));
    return checkdate($m, $d, $y);
}

function eta_ints(array $row): array
{
    return array_map(static fn($v) => $v === null ? 0 : (int) $v, $row);
}

// ─────────────────────────────────────────────
// SUMMARY
// ─────────────────────────────────────────────
function eta_summary(string $where, array $params, array $period): never
{
    $cols = [
        'COUNT(*) AS checkins',
        "SUM(tools <> '') AS opened_tool",
        "SUM(topics <> '') AS chose_topic",
        'SUM(profile_clicked_at IS NOT NULL) AS profile_clicked',
        "SUM(step_source = 'suggestion') AS step_suggestion",
        "SUM(step_source = 'edited') AS step_edited",
        "SUM(step_source = 'own') AS step_own",
        'SUM(tank) AS tank_sum',
        'SUM(ideas_shown) AS ideas_sum',
    ];
    foreach (ETA_TANK_BANDS as [$key, $from, $below]) {
        $cols[] = "SUM(tank >= {$from} AND tank < {$below}) AS tank_{$key}";
    }
    foreach (ETA_QUESTIONS as $q) {
        for ($v = 0; $v <= 3; $v++) {
            $cols[] = "SUM({$q} = {$v}) AS {$q}_{$v}";
        }
    }
    foreach (ETA_TOOLS as $t) {
        $cols[] = "SUM(FIND_IN_SET('{$t}', tools) > 0) AS tool_{$t}";
    }
    foreach (ETA_TOPICS as $t) {
        $cols[] = "SUM(FIND_IN_SET('{$t}', topics) > 0) AS topic_{$t}";
    }

    $stmt = db()->prepare('SELECT ' . implode(', ', $cols) . " FROM energy_tank_checkins WHERE {$where}");
    $stmt->execute($params);
    $r = eta_ints($stmt->fetch());
    $n = $r['checkins'];

    $answers = [];
    foreach (ETA_QUESTIONS as $q) {
        $answers[$q] = [$r["{$q}_0"], $r["{$q}_1"], $r["{$q}_2"], $r["{$q}_3"]];
    }

    $suggStmt = db()->prepare(
        "SELECT step_suggestion AS suggestion,
                SUM(step_source = 'suggestion') AS as_is,
                SUM(step_source = 'edited') AS edited,
                COUNT(*) AS total
         FROM energy_tank_checkins
         WHERE {$where} AND step_suggestion IS NOT NULL
         GROUP BY step_suggestion
         ORDER BY total DESC, step_suggestion"
    );
    $suggStmt->execute($params);
    $suggestions = array_map(static fn($row) => ['suggestion' => $row['suggestion']] + eta_ints(array_slice($row, 1)), $suggStmt->fetchAll());

    $adStmt = db()->prepare(
        "SELECT utm_source, utm_campaign, utm_content,
                COUNT(*) AS checkins,
                SUM(tank) AS tank_sum,
                SUM(tools <> '') AS opened_tool,
                SUM(topics <> '') AS chose_topic,
                SUM(profile_clicked_at IS NOT NULL) AS profile_clicked
         FROM energy_tank_checkins
         WHERE {$where}
         GROUP BY utm_source, utm_campaign, utm_content
         ORDER BY checkins DESC
         LIMIT 200"
    );
    $adStmt->execute($params);
    $byAd = array_map(static fn($row) => [
        'utm_source'   => $row['utm_source'],
        'utm_campaign' => $row['utm_campaign'],
        'utm_content'  => $row['utm_content'],
    ] + eta_ints(array_slice($row, 3)), $adStmt->fetchAll());

    $otherStmt = db()->prepare(
        "SELECT created_at, topic_other
         FROM energy_tank_checkins
         WHERE {$where} AND topic_other IS NOT NULL AND topic_other <> ''
         ORDER BY created_at DESC
         LIMIT 500"
    );
    $otherStmt->execute($params);

    json_ok([
        'period'          => $period,
        'checkins'        => $n,
        'avg_tank'        => $n ? round($r['tank_sum'] / $n) : null,
        'avg_ideas_shown' => $n ? round($r['ideas_sum'] / $n, 1) : null,
        'opened_tool'     => $r['opened_tool'],
        'chose_topic'     => $r['chose_topic'],
        'profile_clicked' => $r['profile_clicked'],
        'step_source'     => ['suggestion' => $r['step_suggestion'], 'edited' => $r['step_edited'], 'own' => $r['step_own']],
        'tank_bands'      => array_combine(array_column(ETA_TANK_BANDS, 0), array_map(static fn($b) => $r['tank_' . $b[0]], ETA_TANK_BANDS)),
        'answers'         => $answers,
        'tools'           => array_combine(ETA_TOOLS, array_map(static fn($t) => $r['tool_' . $t], ETA_TOOLS)),
        'topics'          => array_combine(ETA_TOPICS, array_map(static fn($t) => $r['topic_' . $t], ETA_TOPICS)),
        'suggestions'     => $suggestions,
        'by_ad'           => $byAd,
        'other_texts'     => $otherStmt->fetchAll(),
    ]);
}

// ─────────────────────────────────────────────
// LIST (newest first, paginated)
// ─────────────────────────────────────────────
function eta_list(string $where, array $params): never
{
    $page     = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = 25;
    $offset   = ($page - 1) * $pageSize;

    $countStmt = db()->prepare("SELECT COUNT(*) AS total FROM energy_tank_checkins WHERE {$where}");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetch()['total'];

    $stmt = db()->prepare(
        "SELECT id, created_at, site, tank, q_waking, q_caring, q_sleep, q_duration,
                step_source, step_suggestion, ideas_shown, tools, topics, topic_other,
                profile_clicked_at, utm_source, utm_campaign, utm_content
         FROM energy_tank_checkins
         WHERE {$where}
         ORDER BY created_at DESC, id DESC
         LIMIT {$pageSize} OFFSET {$offset}"
    );
    $stmt->execute($params);

    $rows = array_map(static function (array $row): array {
        foreach (['id', 'tank', 'q_waking', 'q_caring', 'q_sleep', 'q_duration', 'ideas_shown'] as $k) {
            $row[$k] = (int) $row[$k];
        }
        $row['tools']  = $row['tools'] === '' ? [] : explode(',', $row['tools']);
        $row['topics'] = $row['topics'] === '' ? [] : explode(',', $row['topics']);
        return $row;
    }, $stmt->fetchAll());

    json_ok([
        'checkins'    => $rows,
        'page'        => $page,
        'page_size'   => $pageSize,
        'total'       => $total,
        'total_pages' => (int) ceil($total / $pageSize),
    ]);
}

// ─────────────────────────────────────────────
// EXPORT (CSV, every row in range)
// ─────────────────────────────────────────────
function eta_export(string $where, array $params, array $period, array $admin): never
{
    audit('admin.energy_tank.export', null, $period, (int) $admin['id']);

    // Query first, so a database error is still answered as JSON rather than a broken file.
    $stmt = db()->prepare(
        'SELECT ' . implode(', ', ETA_EXPORT_COLUMNS) . " FROM energy_tank_checkins WHERE {$where} ORDER BY created_at DESC, id DESC"
    );
    $stmt->execute($params);

    $out = eta_csv_start($period);
    while ($row = $stmt->fetch()) {
        fputcsv($out, array_map('eta_csv_cell', array_values($row)));
    }
    fclose($out);
    exit;
}

/** Sends the CSV download headers and header row; returns the output handle. */
function eta_csv_start(array $period)
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="energy-tank-' . $period['start'] . '-to-' . $period['end'] . '.csv"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the "Something else" text as UTF-8
    fputcsv($out, array_map(
        static fn($c) => in_array($c, ['created_at', 'updated_at', 'profile_clicked_at'], true) ? $c . '_utc' : $c,
        ETA_EXPORT_COLUMNS
    ));
    return $out;
}

// Visitors write topic_other and the utm_* values (any link can carry them), so keep a
// spreadsheet from reading one as a formula.
function eta_csv_cell($value): string
{
    $value = (string) ($value ?? '');
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}
