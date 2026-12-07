<?php
/**
 * Tools for the Tough Days — Brevo marketing webhook
 *
 * Brevo campaigns carry Brevo's own unsubscribe link. Someone who unsubscribes
 * there is blocklisted in Brevo only, so this endpoint carries the same
 * unsubscribe into our DB (users + lead_magnet_signups newsletter_opt_in).
 * A spam complaint is treated as an unsubscribe.
 *
 * Registered in Brevo → Settings → Campaigns → Webhooks → Outbound webhook:
 *   URL  https://www.toolsforthetoughdays.com.au/webhooks/brevo.php
 *   Authentication method "Token" = BREVO_WEBHOOK_SECRET (sent as Authorization)
 *   Events: Unsubscribed, Marked as spam
 * ?secret=<BREVO_WEBHOOK_SECRET> in the URL also works.
 *
 * Accepts a single event object or a batch (JSON array of events).
 * No confirmation email is sent: Brevo already showed the person its own
 * unsubscribe confirmation.
 */

declare(strict_types=1);

// ── Security ──────────────────────────────────────────────────────────────────
$secret = (string) (getenv('BREVO_WEBHOOK_SECRET') ?: '');
// Apache doesn't pass Authorization into $_SERVER here, so read the request headers.
$auth = '';
foreach ((function_exists('getallheaders') ? getallheaders() : []) as $name => $value) {
    if (strcasecmp((string) $name, 'Authorization') === 0) {
        $auth = trim((string) $value);
    }
}
// Brevo's "Token" authentication: accept the header with or without "Bearer ".
$provided = $auth !== ''
    ? trim((string) preg_replace('/^Bearer\s+/i', '', $auth))
    : (string) ($_GET['secret'] ?? '');
if ($secret === '' || !hash_equals($secret, $provided)) {
    if ($secret === '') {
        error_log('BREVO_WEBHOOK_SECRET is not set — Brevo webhook refused.');
    }
    http_response_code(403);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

// ── Bootstrap ─────────────────────────────────────────────────────────────────
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/newsletter.php';
if (file_exists(__DIR__ . '/../config.php')) {
    require_once __DIR__ . '/../config.php';
}

header('Content-Type: application/json; charset=utf-8');

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON']);
    exit;
}

// A batched webhook posts a list of events; a plain one posts a single event.
$events = array_is_list($payload) ? $payload : [$payload];

// Brevo has used both spellings for the unsubscribe event.
$unsubscribeEvents = ['unsubscribe', 'unsubscribed', 'spam'];

$handled = 0;
$unsubscribed = 0; // how many of them were still subscribed on our side
foreach ($events as $event) {
    if (!is_array($event)) {
        continue;
    }
    $type  = strtolower((string) ($event['event'] ?? ''));
    $email = strtolower(trim((string) ($event['email'] ?? '')));
    if (!in_array($type, $unsubscribeEvents, true) || $email === '') {
        // Acknowledged and ignored. Log the event's shape (names only, no
        // values but the event type) so a change in Brevo's format shows up.
        error_log('Brevo webhook skipped event: ' . json_encode([
            'event' => $type,
            'keys'  => brevo_key_shape($event),
        ]));
        continue;
    }

    $wasSubscribed = unsubscribe_from_newsletter($email);
    audit('newsletter.unsubscribe', null, [
        'email'          => $email,
        'was_subscribed' => $wasSubscribed,
        'source'         => 'brevo',
        'event'          => $type,
        'campaign_id'    => $event['camp_id'] ?? null,
    ]);
    $handled++;
    if ($wasSubscribed) {
        $unsubscribed++;
    }
}

error_log("Brevo webhook: " . count($events) . " event(s), handled $handled, still subscribed $unsubscribed");
echo json_encode(['ok' => true, 'handled' => $handled, 'unsubscribed' => $unsubscribed]);

/** Key names of an event, two levels deep, without any values. */
function brevo_key_shape(array $data, int $depth = 0): array
{
    $shape = [];
    foreach ($data as $key => $value) {
        $shape[$key] = (is_array($value) && $depth < 1 && !array_is_list($value))
            ? brevo_key_shape($value, $depth + 1)
            : gettype($value);
    }
    return $shape;
}
