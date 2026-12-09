<?php
/**
 * Tools for the Tough Days — Energy Tank check-ins, saved anonymously (burnout.html)
 *
 * Saved so we can analyse how people use the Energy Tank (June, 8 Dec 2026).
 * Anonymous: no account, name, email, IP address, user agent or ad click ID (fbclid/gclid) is stored,
 * and a row can't be linked to another visit: the id/token pair lives only in that page's memory.
 * The wording of a step the visitor wrote or changed is never sent, only that they did. The only
 * free text is the optional "Something else" topic (up to 500 characters).
 *
 * Nothing is saved until the visitor presses "Lock it in". The row is then updated as they carry on:
 * locking in an edited step, opening tools, choosing topics, pressing the Wellbeing Profile button.
 * sand and prod share this database, so `site` records which one saved the row.
 *
 * POST /api/energy-tank.php  JSON body, the page's whole current state each time:
 *   {id?, token?, tank, answers[4], step_source, step_suggestion, ideas_shown, tools[], topics[],
 *    topic_other, profile_clicked, utm_source?, utm_medium?, utm_campaign?, utm_content?}
 *   -> {id, token}. A matching id and token updates that row; otherwise a new row is created.
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/auth.php';
if (file_exists(__DIR__ . '/../config.php')) {
    require_once __DIR__ . '/../config.php';
}

header('Cache-Control: no-store');

// Question and suggestion set the keys below belong to. Change it when Nic changes the questions or suggestions.
const ET_CONTENT_VERSION = 'energy-tank-2026-12-07';

// Keys for the suggestions in assets/burnout/energy-tank.js (IDEA_KEYS). 'unlisted' = a suggestion the
// page had no key for (its wording changed without updating the keys).
const ET_SUGGESTIONS = [
    'gp',               // I’ll check what appointments my GP has available this week.
    'defer_task',       // I’ll choose one non-urgent task to put off today and let anyone who’s waiting on it know.
    'lunch_break',      // I’ll take a short break away from my work messages after lunch today.
    'tomorrow_list',    // Before I finish work today, I’ll write a list of things … and then I will close my computer.
    'talk_trusted',     // I’ll ask someone I trust for ten minutes to talk through what’s been hard in my life.
    'wash_hands',       // After I finish work today, when I wash my hands, I will take a moment to notice …
    'warm_cup',         // When I make my next tea or coffee, I’ll pause and notice the warmth of the cup …
    'check_capacity',   // Before I say yes to another job, I’ll say, “Let me check what I can manage …”
    'ask_priority',     // Tomorrow morning, I’ll ask which of two competing jobs needs to come first.
    'ask_help',         // Tomorrow, I’ll ask for help with one specific part of a job.
    'bedtime_reminder', // Before bed tonight, I’ll leave one short reminder for tomorrow and put the notebook aside.
    'walk_catchup',     // This week I’ll arrange a short walk or a catch-up with someone I enjoy spending time with.
    'first_action',     // Before starting a job that feels too big, I’ll write down just the first action and start there.
    'unlisted',
];
const ET_TOOLS = ['shift', 'note', 'breath'];
// "What would you most like a practical tool for next?" in page order (FEEDBACK_KEYS in the script).
const ET_TOPICS = [
    'switching_off', 'sleeping', 'rumination', 'too_much', 'boundaries', 'frustration',
    'motivation', 'relationships', 'money', 'time_for_self', 'life_change', 'other',
];
const ET_TOPIC_LIMIT = 3;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    json_error(405, 'METHOD_NOT_ALLOWED', 'POST required.');
}
$body = json_decode((string) file_get_contents('php://input', false, null, 0, 8000), true);
if (!is_array($body)) {
    json_error(400, 'INVALID_REQUEST', 'A JSON body is required.');
}

$row = et_validate($body);

try {
    et_ensure_table();

    $id = is_int($body['id'] ?? null) ? $body['id'] : 0;
    $token = is_string($body['token'] ?? null) ? $body['token'] : '';
    if ($id > 0 && preg_match('/^[0-9a-f]{32}$/', $token)) {
        $stmt = db()->prepare(
            'UPDATE energy_tank_checkins
             SET tank = ?, q_waking = ?, q_caring = ?, q_sleep = ?, q_duration = ?,
                 step_source = ?, step_suggestion = ?, ideas_shown = ?, tools = ?, topics = ?, topic_other = ?,
                 profile_clicked_at = IF(?, COALESCE(profile_clicked_at, NOW()), profile_clicked_at)
             WHERE id = ? AND client_token = ?'
        );
        $stmt->execute([
            $row['tank'], ...$row['answers'],
            $row['step_source'], $row['step_suggestion'], $row['ideas_shown'], $row['tools'], $row['topics'], $row['topic_other'],
            $row['profile_clicked'] ? 1 : 0,
            $id, $token,
        ]);
        // rowCount() is 0 both for "no such row" and "nothing changed", so check the pair exists.
        $found = db()->prepare('SELECT 1 FROM energy_tank_checkins WHERE id = ? AND client_token = ?');
        $found->execute([$id, $token]);
        if ($found->fetchColumn()) {
            json_ok(['id' => $id, 'token' => $token]);
        }
    }

    $token = bin2hex(random_bytes(16));
    db()->prepare(
        'INSERT INTO energy_tank_checkins
            (client_token, content_version, site, tank, q_waking, q_caring, q_sleep, q_duration,
             step_source, step_suggestion, ideas_shown, tools, topics, topic_other, profile_clicked_at,
             utm_source, utm_medium, utm_campaign, utm_content)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(?, NOW(), NULL), ?, ?, ?, ?)'
    )->execute([
        $token, ET_CONTENT_VERSION, et_site(), $row['tank'], ...$row['answers'],
        $row['step_source'], $row['step_suggestion'], $row['ideas_shown'], $row['tools'], $row['topics'], $row['topic_other'],
        $row['profile_clicked'] ? 1 : 0,
        $row['utm_source'], $row['utm_medium'], $row['utm_campaign'], $row['utm_content'],
    ]);
    json_ok(['id' => (int) db()->lastInsertId(), 'token' => $token], 201);
} catch (Throwable $e) {
    error_log('energy-tank: ' . get_class($e) . ' at ' . $e->getFile() . ':' . $e->getLine() . ': ' . $e->getMessage());
    json_error(500, 'SERVER_ERROR', 'Something went wrong.');
}

/** Checks the page's state and returns it ready for the table, or answers 422 and exits. */
function et_validate(array $b): array
{
    $int = static fn($v, int $min, int $max): ?int => is_int($v) && $v >= $min && $v <= $max ? $v : null;

    $tank = $int($b['tank'] ?? null, 0, 100);
    $answers = $b['answers'] ?? null;
    if ($tank === null || !is_array($answers) || count($answers) !== 4 || !array_is_list($answers)) {
        json_error(422, 'INVALID_CHECKIN', 'Unknown tank level or answers.');
    }
    foreach ($answers as $a) {
        if ($int($a, 0, 3) === null) {
            json_error(422, 'INVALID_CHECKIN', 'Unknown tank level or answers.');
        }
    }

    $source = $b['step_source'] ?? null;
    $suggestion = $b['step_suggestion'] ?? null;
    if (!in_array($source, ['suggestion', 'edited', 'own'], true)
        || ($source === 'own' ? $suggestion !== null : !in_array($suggestion, ET_SUGGESTIONS, true))) {
        json_error(422, 'INVALID_STEP', 'Unknown step choice.');
    }
    // Sent as a count of suggestions seen; capped rather than refused, it's only a rough measure.
    $ideasShown = is_int($b['ideas_shown'] ?? null) ? max(1, min(99, $b['ideas_shown'])) : 1;

    $tools = et_list($b['tools'] ?? [], ET_TOOLS, count(ET_TOOLS));
    $topics = et_list($b['topics'] ?? [], ET_TOPICS, ET_TOPIC_LIMIT);
    if ($tools === null || $topics === null) {
        json_error(422, 'INVALID_CHOICE', 'Unknown tool or topic.');
    }

    // "Something else" text, kept only while that topic is chosen. Control characters are dropped.
    $other = null;
    if (in_array('other', $topics, true) && is_string($b['topic_other'] ?? null)) {
        $other = trim((string) preg_replace('/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/u', '', $b['topic_other']));
        $other = $other === '' ? null : mb_substr($other, 0, 500);
    }

    $utm = [];
    foreach (['utm_source' => 64, 'utm_medium' => 64, 'utm_campaign' => 128, 'utm_content' => 255] as $k => $max) {
        $v = $b[$k] ?? null;
        $v = is_string($v) ? trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $v)) : '';
        $utm[$k] = $v === '' ? null : mb_substr($v, 0, $max);
    }

    return [
        'tank' => $tank,
        'answers' => $answers,
        'step_source' => $source,
        'step_suggestion' => $suggestion,
        'ideas_shown' => $ideasShown,
        'tools' => implode(',', $tools),
        'topics' => implode(',', $topics),
        'topic_other' => $other,
        'profile_clicked' => ($b['profile_clicked'] ?? false) === true,
    ] + $utm;
}

/** A list of distinct known keys, at most $max of them; null if anything else was sent. */
function et_list(mixed $v, array $known, int $max): ?array
{
    if (!is_array($v) || !array_is_list($v) || count($v) > $max) {
        return null;
    }
    foreach ($v as $k) {
        if (!in_array($k, $known, true)) {
            return null;
        }
    }
    return array_values(array_unique($v));
}

/** The host that saved the row (prod: www.toolsforthetoughdays.com.au), from SITE_URL in config.php. */
function et_site(): string
{
    $host = defined('SITE_URL') ? (string) parse_url(SITE_URL, PHP_URL_HOST) : '';
    return mb_substr($host !== '' ? $host : 'unknown', 0, 100);
}

function et_ensure_table(): void
{
    db()->exec(
        "CREATE TABLE IF NOT EXISTS energy_tank_checkins (
            id                 BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
            client_token       CHAR(32)         NOT NULL,
            content_version    VARCHAR(32)      NOT NULL COMMENT 'Question and suggestion set; energy-tank-2026-12-07 = Nic''s 7 Dec 2026 handover',
            site               VARCHAR(100)     NOT NULL COMMENT 'Host that saved the row: sand and prod share this database. Prod = www.toolsforthetoughdays.com.au',
            tank               TINYINT UNSIGNED NOT NULL COMMENT 'How full is your tank: 0 empty to 100 full',
            q_waking           TINYINT UNSIGNED NOT NULL COMMENT 'Waking on a workday: 0 Ready to go, 1 A bit flat, 2 Already tired, 3 Like I can''t face it',
            q_caring           TINYINT UNSIGNED NOT NULL COMMENT 'Work that used to matter: 0 I still care, 1 Care a bit less, 2 Going through the motions, 3 Stopped caring',
            q_sleep            TINYINT UNSIGNED NOT NULL COMMENT 'Sleep: 0 Mostly restful, 1 Hit and miss, 2 Tired but can''t sleep well, 3 Exhausted however much I sleep',
            q_duration         TINYINT UNSIGNED NOT NULL COMMENT 'How long: 0 I''m feeling okay, 1 A couple of weeks, 2 A few months, 3 Longer than I can remember',
            step_source        ENUM('suggestion','edited','own') NOT NULL COMMENT 'suggestion = used as is, edited = started from a suggestion and changed it, own = wrote their own. The step wording is never stored',
            step_suggestion    VARCHAR(32)          NULL DEFAULT NULL COMMENT 'Key of the suggestion used or started from; keys are listed in api/energy-tank.php',
            ideas_shown        TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'Suggestions seen, the first one included',
            tools              SET('shift','note','breath') NOT NULL DEFAULT '' COMMENT 'Tools opened: shift = Change the scene, note = Park an unfinished task, breath = breathing guide',
            topics             SET('switching_off','sleeping','rumination','too_much','boundaries','frustration','motivation','relationships','money','time_for_self','life_change','other') NOT NULL DEFAULT '' COMMENT 'What would you most like a practical tool for next? Up to three',
            topic_other        VARCHAR(500)         NULL DEFAULT NULL COMMENT 'Something else text, only while topics includes other',
            profile_clicked_at DATETIME             NULL DEFAULT NULL COMMENT 'Pressed Try the free Wellbeing Profile (UTC)',
            utm_source         VARCHAR(64)          NULL DEFAULT NULL COMMENT 'utm_* from this visit''s address, e.g. the Meta ad',
            utm_medium         VARCHAR(64)          NULL DEFAULT NULL,
            utm_campaign       VARCHAR(128)         NULL DEFAULT NULL,
            utm_content        VARCHAR(255)         NULL DEFAULT NULL,
            created_at         DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'First Lock it in (UTC)',
            updated_at         DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_etc_site_created (site, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
          COMMENT='Energy Tank (burnout.html) check-ins, saved anonymously; see api/energy-tank.php'"
    );
}
