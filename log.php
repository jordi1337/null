<?php
// ============================================================
// api/log.php
// ============================================================

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS, GET');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

define('WEBHOOK_URL', 'https://discord.com/api/webhooks/1535943084406472714/_dV1JtgcPoX4I44zzrJKbXQ4-d2JbSyASlBgBxbHXKjvyVkE0SfF_UqP3u-9cML2KiJ_?with_components=true&wait=true');

$RATE_LIMITS = [
    'gameLog' => ['max' => 20, 'windowSec' => 60],
    'logIp'   => ['max' => 30, 'windowSec' => 60],
];

function loggerRL(string $identifier, string $action): bool {
    global $RATE_LIMITS;
    $limit = $RATE_LIMITS[$action] ?? null;
    if (!$limit) return true;
    $windowStart = date('Y-m-d H:i:s', time() - $limit['windowSec']);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE identifier=? AND action=? AND created_at>=?');
    $stmt->execute([$identifier, $action, $windowStart]);
    if ((int)$stmt->fetchColumn() >= $limit['max']) return false;
    $pdo->prepare('INSERT INTO rate_limits (identifier, action) VALUES (?, ?)')->execute([$identifier, $action]);
    if (mt_rand(0, 99) === 0)
        $pdo->prepare('DELETE FROM rate_limits WHERE created_at < ?')->execute([date('Y-m-d H:i:s', time() - 600)]);
    return true;
}

function getClientIP(): string {
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']))
        return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
    return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

function curlGet(string $url, int $timeout = 8): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'Null Trace-Bridge/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!$body || $code !== 200) return null;
    $data = json_decode($body, true);
    return is_array($data) ? $data : null;
}

function curlGetText(string $url, int $timeout = 8): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'Null Trace-Bridge/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: text/html'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body && $code === 200) ? $body : null;
}

$ROBLOX_BASES     = ['https://games.roblox.com',      'https://games.roproxy.com'];
$THUMBNAILS_BASES = ['https://thumbnails.roblox.com', 'https://thumbnails.roproxy.com'];

function fetchFromBases(array $bases, string $path): ?array {
    foreach ($bases as $base) {
        $data = curlGet($base . $path);
        if ($data !== null) return $data;
    }
    return null;
}

function firstDataRecord(?array $resp): ?array {
    if (!$resp) return null;
    $data = $resp['data'] ?? $resp;
    if (is_array($data) && isset($data[0]) && is_array($data[0])) return $data[0];
    return null;
}

function isUnavailable($value): bool {
    if (!is_string($value) || !trim($value)) return true;
    return (bool)preg_match('/^(?:Unknown Game|Unknown|\[(?:TITLE|DESCRIPTION) UNAVAILABLE\]|\[UNKNOWN\])$/i', trim($value));
}

function positiveId($value): ?string {
    if (is_int($value) && $value > 0) return (string)$value;
    if (is_string($value) && preg_match('/^\d+$/', $value) && (int)$value > 0) return $value;
    return null;
}

function decodeHtmlEntities(string $val): string {
    return html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function metaContent(string $html, string $attr, string $value): ?string {
    $pat = '/<meta[^>]+' . preg_quote($attr, '/') . '=["\']' . preg_quote($value, '/') . '["\'][^>]+content=["\']([^"\']*)["\'][^>]*>/i';
    $rev = '/<meta[^>]+content=["\']([^"\']*)["\'][^>]+' . preg_quote($attr, '/') . '=["\']' . preg_quote($value, '/') . '["\'][^>]*>/i';
    if (preg_match($pat, $html, $m)) return decodeHtmlEntities($m[1]);
    if (preg_match($rev, $html, $m)) return decodeHtmlEntities($m[1]);
    return null;
}

function fetchPublicGameMetadata(string $placeId): array {
    $html = curlGetText('https://www.roblox.com/games/' . urlencode($placeId));
    if (!$html) return ['title' => null, 'creatorName' => null];
    $title = metaContent($html, 'property', 'og:title');
    if (preg_match('/data-creatorid=["\'](\d+)["\']/', $html, $m)) {
        $user        = curlGet("https://users.roblox.com/v1/users/{$m[1]}");
        $creatorName = isset($user['name']) ? (string)$user['name'] : null;
    } else {
        $creatorName = null;
    }
    return compact('title', 'creatorName');
}

function logGameOpen(string $title, string $primaryUser, array $extra = []): void {
    try {
        db()->prepare(
            'INSERT INTO game_logs
               (id, game_name, username, place_id, universe_id, job_id,
                creator_name, creator_id, creator_type, rig_type,
                max_players, player_count, version,
                group_owner_id, group_owner_name, campaign, players)
             VALUES (UUID(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $title, $primaryUser,
            $extra['placeId']        ?? null,
            $extra['universeId']     ?? null,
            $extra['jobId']          ?? null,
            $extra['creatorName']    ?? null,
            $extra['creatorId']      ?? null,
            $extra['creatorType']    ?? null,
            $extra['rigType']        ?? null,
            $extra['maxPlayers']     ?? null,
            $extra['playerCount']    ?? null,
            $extra['version']        ?? null,
            $extra['groupOwnerId']   ?? null,
            $extra['groupOwnerName'] ?? null,
            $extra['campaign']       ?? null,
            $extra['players']        ?? null,
        ]);
    } catch (Throwable) {
        try {
            db()->prepare('INSERT INTO game_logs (id, game_name, username) VALUES (UUID(), ?, ?)')
                 ->execute([$title, $primaryUser]);
        } catch (Throwable) {}
    }
}

function normalizeInput(array $body): array {
    global $ROBLOX_BASES, $THUMBNAILS_BASES;

    $placeId    = positiveId($body['placeid']  ?? $body['placeId']    ?? null);
    $universeId = positiveId($body['gameid']   ?? $body['universeId'] ?? null);
    $jobId      = trim((string)($body['jobid'] ?? $body['jobId']      ?? ''));

    $luaTitle   = trim((string)($body['game_name']    ?? $body['title']   ?? ''));
    $luaCreator = trim((string)($body['creator_name'] ?? $body['creator'] ?? ''));

    $maxPlayers  = (int)($body['max_players'] ?? $body['maxPlayers']  ?? 0);
    $playerCount = (int)($body['players']     ?? $body['playerCount'] ?? 0);
    $version     = (int)($body['version']     ?? 0);
    $rigType     = (string)($body['rig_type'] ?? $body['rigType']     ?? 'Unknown');
    $creatorId   = isset($body['creator_id']) && is_numeric($body['creator_id'])
        ? (int)$body['creator_id'] : null;
    $creatorType = trim((string)($body['creator_type'] ?? $body['creatorType'] ?? '')) ?: 'User';
    $groupOwnerId   = isset($body['group_owner_id']) && is_numeric($body['group_owner_id'])
        ? (int)$body['group_owner_id'] : null;
    $groupOwnerName = trim((string)($body['group_owner_name'] ?? $body['groupOwnerName'] ?? '')) ?: null;
    $campaign    = trim((string)($body['campaign'] ?? 'HONORED')) ?: 'AGM';

    $title   = !isUnavailable($luaTitle)   ? $luaTitle   : null;
    $creator = !isUnavailable($luaCreator) ? $luaCreator : null;
    $visits  = 0;

    // Visits her zaman API'den çek
    $universe     = $universeId ? fetchFromBases($ROBLOX_BASES, "/v1/games?universeIds={$universeId}") : null;
    $universeGame = firstDataRecord($universe);
    $visits       = (int)($universeGame['visits'] ?? 0);
    $maxPlayers   = $maxPlayers > 0 ? $maxPlayers : (int)($universeGame['maxPlayers'] ?? 0);

    if (!$title || !$creator) {
        $apiTitle   = $universeGame['name']                    ?? null;
        $apiCreator = ($universeGame['creator'] ?? [])['name'] ?? null;

        if (!$title)   $title   = !isUnavailable($apiTitle)   ? $apiTitle   : null;
        if (!$creator) $creator = !isUnavailable($apiCreator) ? $apiCreator : null;

        if ((!$title || !$creator) && $placeId) {
            $pageMeta = fetchPublicGameMetadata($placeId);
            if (!$title)   $title   = $pageMeta['title']       ?? null;
            if (!$creator) $creator = $pageMeta['creatorName'] ?? null;
        }
    }

    $title   = $title   ?: 'Unknown Game';
    $creator = $creator ?: 'Unknown';

    $icon = $bannerThumb = null;
    if ($universeId) {
        $icons   = fetchFromBases($THUMBNAILS_BASES, "/v1/games/icons?universeIds={$universeId}&size=512x512&format=Png&isCircular=false");
        $iconRec = firstDataRecord($icons);
        $icon    = $iconRec['imageUrl'] ?? null;

        $banners    = fetchFromBases($THUMBNAILS_BASES, "/v1/games/multiget/thumbnails?universeIds={$universeId}&countPerUniverse=1&defaults=true&size=384x216&format=Png");
        $bannerData = firstDataRecord($banners);
        if ($bannerData && is_array($bannerData['thumbnails'] ?? null) && count($bannerData['thumbnails'])) {
            $bannerThumb = $bannerData['thumbnails'][0]['imageUrl'] ?? null;
        }
    }

    return compact(
        'placeId', 'universeId', 'jobId',
        'title', 'creator', 'creatorId', 'creatorType',
        'maxPlayers', 'playerCount', 'version', 'visits',
        'rigType', 'groupOwnerId', 'groupOwnerName', 'campaign',
        'icon', 'bannerThumb'
    );
}

function sendDiscordLog(array $d): void {
    $joinScript = sprintf('Roblox.GameLauncher.joinGameInstance(%s, "%s");', $d['placeId'], $d['jobId']);

    $isGroup = ($d['creatorType'] === 'Group');

    $creatorUrl = $isGroup
        ? "https://www.roblox.com/groups/{$d['creatorId']}"
        : "https://www.roblox.com/users/{$d['creatorId']}/profile";

    $creatorLink = $d['creatorId']
        ? "[{$d['creator']}]({$creatorUrl})"
        : $d['creator'];

    if ($isGroup) {
        $creatorLine = "<:icons_text2:1177613266214719623> {$creatorLink}";
        if ($d['groupOwnerName']) {
            $ownerUrl  = $d['groupOwnerId']
                ? "https://www.roblox.com/users/{$d['groupOwnerId']}/profile"
                : null;
            $ownerLink = $ownerUrl
                ? "[@{$d['groupOwnerName']}]({$ownerUrl})"
                : "@{$d['groupOwnerName']}";
            $creatorLine .= "\n<:icons_text1:1177613250171514940> {$ownerLink}";
        }
    } else {
        $creatorLine = "<:icons_text1:1177613250171514940> {$creatorLink}";
    }

    $id      = 0;
    $inner   = [];
    $nextId  = function () use (&$id): int { return ++$id; };
    $text    = function (string $c) use (&$inner, $nextId): void {
        $inner[] = ['type' => 10, 'id' => $nextId(), 'content' => $c];
    };
    $sep     = function () use (&$inner, $nextId): void {
        $inner[] = ['type' => 14, 'id' => $nextId(), 'divider' => true, 'spacing' => 1];
    };
    $gallery = function (string $url) use (&$inner, $nextId): void {
        $inner[] = ['type' => 12, 'id' => $nextId(), 'items' => [['media' => ['url' => $url]]]];
    };

    $text("# Honored One\n## The feds have discovered a new 0-day!");
    $sep();

    $infoText = sprintf(
        "### **[%s](https://www.roblox.com/games/%s)**\n\n"
        . "**Creator**\n%s\n\n"
        . "**Players**\n<:icons_text2:1177613266214719623> Active: `0/%d`\n"
        . "<:icons_text1:1177613250171514940> Total: `%d`\n\n"
        . "**Game Info**\n<:icons_text1:1177613250171514940> Character: `%s`\n\n"
        . "**Visits**\n<:icons_text1:1177613250171514940> `%s`\n\n"
        . "**Campaign:**\n<:icons_text1:1177613250171514940> **`%s`**",
        $d['title'], $d['placeId'],
        $creatorLine,
        $d['maxPlayers'], $d['playerCount'],
        $d['rigType'],
        number_format($d['visits'] ?? 0),
        $d['campaign']
    );

    if ($d['icon']) {
        $inner[] = [
            'type'       => 9,
            'id'         => $nextId(),
            'components' => [['type' => 10, 'id' => $nextId(), 'content' => $infoText]],
            'accessory'  => ['type' => 11, 'id' => $nextId(), 'media' => ['url' => $d['icon']], 'description' => 'Game Icon'],
        ];
    } else {
        $text($infoText);
    }

    $sep();
    if ($d['bannerThumb']) { $gallery($d['bannerThumb']); $sep(); }
    $text("```js\n{$joinScript}\n```");
    $sep();
    $text('-# Made By **Jordi** & **Mico** & **Honored Log Systems** | <t:' . time() . ':f>');

    $payload = json_encode([
        'flags'      => 32768,
        'components' => [['type' => 17, 'id' => $nextId(), 'components' => $inner]],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ch = curl_init(WEBHOOK_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT      => 'Null Trace-Bridge/1.0',
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response   = curl_exec($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $statusCode < 200 || $statusCode >= 300) {
        error_log("[LOG] Webhook fail {$statusCode}: {$response}");
        http_response_code(502);
        echo json_encode(['error' => "Webhook {$statusCode}", 'detail' => substr((string)$response, 0, 300)]);
        exit;
    }
}

// ============================================================
// Entry point
// ============================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST only']);
    exit;
}

$raw  = file_get_contents('php://input');
$body = json_decode($raw, true) ?? [];

$placeId    = positiveId($body['placeid']  ?? $body['placeId']    ?? null);
$universeId = positiveId($body['gameid']   ?? $body['universeId'] ?? null);
$jobId      = trim((string)($body['jobid'] ?? $body['jobId']      ?? ''));

if (!$placeId || !$universeId || !preg_match('/^[a-zA-Z0-9\-_]{1,80}$/i', $jobId)) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing: placeid, gameid, jobid']);
    exit;
}

$ip = getClientIP();
if (!loggerRL("{$placeId}:{$jobId}", 'gameLog') || !loggerRL($ip, 'logIp')) {
    http_response_code(429);
    echo json_encode(['error' => 'Rate limit exceeded']);
    exit;
}

$d = normalizeInput($body);

error_log("[LOG] title={$d['title']} creator={$d['creator']} creatorType={$d['creatorType']} placeId={$d['placeId']} universeId={$d['universeId']}");

logGameOpen($d['title'], 'unknown', [
    'placeId'        => $d['placeId'],
    'universeId'     => $d['universeId'],
    'jobId'          => $d['jobId'],
    'creatorName'    => $d['creator'],
    'creatorId'      => $d['creatorId'],
    'creatorType'    => $d['creatorType'],
    'rigType'        => $d['rigType'],
    'maxPlayers'     => $d['maxPlayers'],
    'playerCount'    => $d['playerCount'],
    'version'        => $d['version'],
    'groupOwnerId'   => $d['groupOwnerId'],
    'groupOwnerName' => $d['groupOwnerName'],
    'campaign'       => $d['campaign'],
    'players'        => null,
]);

sendDiscordLog($d);

echo json_encode(['ok' => true, 'title' => $d['title'], 'creator' => $d['creator']]);
