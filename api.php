<?php
declare(strict_types=1);

// Chip Chase REST API
//
//   GET     /api.php/scores            list the top high scores   query: ?limit=3 (1-5), ?name=ABC
//   POST    /api.php/scores            add a high score           body: {"name":"ABC","score":1200,"level":2}
//   GET     /api.php/games             list running games         query: ?limit=10&offset=20, total in X-Total-Count, sends an ETag
//   POST    /api.php/games             start a game -> 201 + Location, ETag and Last-Modified headers
//                                      body (optional): {"score":0,"lives":3,"level":1}
//   GET     /api.php/games/{id}        read one game
//   PUT     /api.php/games/{id}        replace the whole game     body: {"score":500,"lives":2,"level":3}
//   PATCH   /api.php/games/{id}        update some fields         body: {"score":500}, also as application/merge-patch+json
//   DELETE  /api.php/games/{id}        end a game -> 204 No Content
//   HEAD    (any GET above)            same status and headers as GET, but no body
//   OPTIONS (any of the above)         list the allowed methods in the Allow header, plus Accept-Post and Accept-Patch
//
//   GET /scores, /games and /games/{id} send an ETag. GET with If-None-Match gives 304 if nothing changed,
//   /scores and /games/{id} also send Last-Modified, and GET with If-Modified-Since works like If-None-Match.
//   A query value a URL does not know gives 400, and so does a body on GET, HEAD or DELETE.
//   Prefer: return=minimal on POST /games, PUT or PATCH leaves out the response body.
//   PUT/PATCH/DELETE with If-Match or If-Unmodified-Since gives 412 if the game changed since you read it.
//
//   Every response sends Cache-Control: no-cache, so browsers always check with the server,
//   plus Vary: Accept, Prefer and X-Content-Type-Options: nosniff.

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('Vary: Accept, Prefer');
header('X-Content-Type-Options: nosniff');

const GAME_FIELDS = ['score', 'lives', 'level'];
const FIELD_RANGE = ['score' => [0, 9999999], 'lives' => [0, 99], 'level' => [1, 999]];
const NAME_RULE   = '/^[A-Z0-9]{1,3}$/';
const NAME_ERROR  = '"name" must be 1-3 capital letters or digits.';
const RATE_LIMIT  = 5;
const RATE_WINDOW = 60;
const MAX_BODY    = 1024;

function respond(int $status, mixed $data = null, array $headers = []): never
{
    http_response_code($status);
    // PHP's built-in server has no name for 422, so send the full status line ourselves.
    if ($status === 422) header(($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 422 Unprocessable Content');
    foreach ($headers as $name => $value) header("$name: $value");
    if ($data !== null && $_SERVER['REQUEST_METHOD'] !== 'HEAD') echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message, array $headers = []): never
{
    respond($status, ['error' => $message, 'status' => $status], $headers);
}

// Anything unexpected (a bug, a full disk, a folder we can't write to) becomes a JSON 500,
// so the client always gets the same error shape instead of a PHP error page.
set_exception_handler(function (Throwable $e) {
    error_log((string) $e);
    fail(500, 'Something went wrong on the server.');
});
set_error_handler(function (int $no, string $msg, string $file, int $line) {
    throw new ErrorException($msg, 0, $no, $file, $line);
});

// Read-modify-write a JSON file under a lock. $fn receives the data and returns [newData, result].
function with_store(string $file, callable $fn): mixed
{
    $fp = fopen(__DIR__ . "/$file", 'c+');
    flock($fp, LOCK_EX);
    try {
        $data = json_decode(stream_get_contents($fp) ?: '[]', true) ?: [];
        [$new, $result] = $fn($data);
        if ($new !== $data) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($new));
        }
        return $result;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function etag(array $game): string
{
    return '"' . substr(md5(json_encode($game)), 0, 12) . '"';
}

function http_date(string $iso): string
{
    return gmdate('D, d M Y H:i:s', strtotime($iso)) . ' GMT';
}

function live_games(array $games): array
{
    return array_filter($games, fn($x) => strtotime($x['updated_at']) > time() - 86400);
}

// If-None-Match can be "*" or a comma-separated list, and tags may carry a W/ (weak) prefix.
function etag_listed(?string $header, string $tag): bool
{
    if ($header === null) return false;
    if (trim($header) === '*') return true;
    $tags = array_map(fn($t) => preg_replace('/^W\//', '', trim($t)), explode(',', $header));
    return in_array($tag, $tags, true);
}

function accepts_json(string $accept): bool
{
    foreach (explode(',', $accept) as $part) {
        $bits  = array_map('trim', explode(';', $part));
        $media = strtolower(array_shift($bits));
        $q     = 1.0;
        foreach ($bits as $bit) {
            if (str_starts_with(strtolower($bit), 'q=')) $q = (float) substr($bit, 2);
        }
        if ($q > 0 && in_array($media, ['application/json', 'application/*', '*/*'], true)) return true;
    }
    return false;
}

function if_match_ok(?string $header, string $tag): bool
{
    if ($header === null || trim($header) === '*') return true;
    return in_array($tag, array_map('trim', explode(',', $header)), true);
}

function precondition_ok(?string $ifMatch, ?string $ifUnmodified, array $game): bool
{
    if ($ifMatch !== null) return if_match_ok($ifMatch, etag($game));
    $since = strtotime($ifUnmodified ?? '');
    return !$since || strtotime($game['updated_at']) <= $since;
}

function wants_minimal(): bool
{
    return in_array('return=minimal', array_map('trim', explode(',', strtolower($_SERVER['HTTP_PREFER'] ?? ''))), true);
}

// Pick the game fields out of a body, or fail with 422 if it has any other keys.
function game_fields(?array $body): array
{
    $extra = array_diff(array_keys($body ?? []), GAME_FIELDS);
    if ($extra) fail(422, 'Unknown field "' . reset($extra) . '". A game only has "score", "lives" and "level".');
    return $body ?? [];
}

// Check that every given field is a whole number inside its FIELD_RANGE, or fail with 422.
function check_counts(array $fields): void
{
    foreach ($fields as $field => $value) {
        [$min, $max] = FIELD_RANGE[$field];
        if (!is_int($value) || $value < $min || $value > $max) fail(422, "\"$field\" must be a whole number from $min to $max.");
    }
}

$method = $_SERVER['REQUEST_METHOD'];
$path   = trim($_SERVER['PATH_INFO'] ?? '', '/');
$parts  = $path === '' ? [] : explode('/', $path);
$raw    = (string) file_get_contents('php://input');
$body   = json_decode($raw, true);

$type   = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));

if (strlen($raw) > MAX_BODY) fail(413, 'The body is ' . strlen($raw) . ' bytes, which is too big. Keep it under ' . MAX_BODY . ' bytes.');
if ($raw !== '' && in_array($method, ['GET', 'HEAD', 'DELETE'], true)) fail(400, "$method does not take a body. Leave it empty.");
$types = $method === 'PATCH' ? ['application/json', 'application/merge-patch+json'] : ['application/json'];
if ($raw !== '' && !in_array($type, $types, true)) {
    fail(415, 'Send the body as JSON with the header "Content-Type: ' . implode('" or "', $types) . '".');
}
if ($raw !== '' && !is_array($body)) fail(400, 'The request body is not valid JSON.');
if ($raw !== '' && ltrim($raw)[0] !== '{') fail(422, 'Send a JSON object, like {"score":100}.');

[$resource, $id] = [$parts[0] ?? '', $parts[1] ?? null];
if (count($parts) > 2) fail(404, "Nothing lives at /$path.");

// Which methods each kind of URL supports. Used for OPTIONS and for 405 responses.
$allowed = match (true) {
    $resource === 'scores' && $id === null => ['GET', 'POST'],
    $resource === 'games' && $id === null  => ['GET', 'POST'],
    $resource === 'games'                  => ['GET', 'PUT', 'PATCH', 'DELETE'],
    default => fail(404, $path === '' ? 'Try /scores or /games.' : "Nothing lives at /$path."),
};
$allow = implode(', ', [...$allowed, 'HEAD', 'OPTIONS']);

if ($method === 'OPTIONS') {
    $head = ['Allow' => $allow];
    if (in_array('POST', $allowed, true)) $head['Accept-Post'] = 'application/json';
    if (in_array('PATCH', $allowed, true)) $head['Accept-Patch'] = 'application/json, application/merge-patch+json';
    respond(204, null, $head);
}
$accept = $_SERVER['HTTP_ACCEPT'] ?? '*/*';
if (!accepts_json($accept)) {
    fail(406, 'This API only answers in JSON. Send "Accept: application/json" or leave the header out.');
}
if ($method === 'HEAD') $method = 'GET';
if (!in_array($method, $allowed, true)) {
    $where = $id === null ? "/$resource" : "/$resource/{id}";
    fail(405, "$where does not support $method. Try $allow.", ['Allow' => $allow]);
}

$known = match (true) {
    $method !== 'GET' || $id !== null => [],
    $resource === 'scores'            => ['limit', 'name'],
    default                           => ['limit', 'offset'],
};
$unknown = array_diff(array_keys($_GET), $known);
if ($unknown) {
    fail(400, 'Unknown query value "' . reset($unknown) . '".' . ($known ? ' This URL takes "' . implode('" and "', $known) . '".' : ' This request takes none.'));
}

// ---------- /scores ----------
if ($resource === 'scores') {
    if ($method === 'GET') {
        $limit = $_GET['limit'] ?? '5';
        if (!is_string($limit) || !preg_match('/^[1-5]$/', $limit)) fail(400, '"limit" must be a number from 1 to 5.');
        $name  = $_GET['name'] ?? null;
        if ($name !== null && (!is_string($name) || !preg_match(NAME_RULE, $name))) fail(400, NAME_ERROR);
        $scores = with_store('scores.json', fn($s) => [$s, $s]);
        if ($name !== null) $scores = array_values(array_filter($scores, fn($x) => $x['name'] === $name));
        $total  = count($scores);
        $scores = array_slice($scores, 0, (int) $limit);
        $head = ['ETag' => etag($scores), 'X-Total-Count' => (string) $total];
        $newest = $scores ? max(array_map(fn($x) => strtotime($x['saved_at']), $scores)) : null;
        if ($newest) $head['Last-Modified'] = http_date(date('c', $newest));
        $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
        $ims = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
        if (etag_listed($inm, $head['ETag'])) respond(304, null, $head);
        if ($inm === null && $ims && $newest && $ims >= $newest) respond(304, null, $head);
        respond(200, $scores, $head);
    }
    $name  = $body['name'] ?? null;
    $score = $body['score'] ?? null;
    if (!is_string($name) || !preg_match(NAME_RULE, $name)) fail(422, NAME_ERROR);
    $level = $body['level'] ?? 1;
    check_counts(['score' => $score, 'level' => $level]);
    $ip   = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    [$wait, $left, $reset] = with_store('ratelimit.json', function ($r) use ($ip) {
        $r = array_filter(array_map(fn($ts) => array_values(array_filter($ts, fn($t) => $t > time() - RATE_WINDOW)), $r));
        $recent = $r[$ip] ?? [];
        if (count($recent) >= RATE_LIMIT) return [$r, [$recent[0] + RATE_WINDOW - time(), 0, $recent[0] + RATE_WINDOW - time()]];
        $r[$ip] = [...$recent, time()];
        return [$r, [0, RATE_LIMIT - count($r[$ip]), $r[$ip][0] + RATE_WINDOW - time()]];
    });
    if ($wait > 0) {
        fail(429, 'Too many high scores. You can save ' . RATE_LIMIT . ' per minute, try again in ' . $wait . 's.',
             ['Retry-After' => (string) $wait, 'X-RateLimit-Limit' => (string) RATE_LIMIT, 'X-RateLimit-Remaining' => '0',
              'X-RateLimit-Reset' => (string) $reset]);
    }
    $entry = ['name' => $name, 'score' => $score, 'level' => $level, 'saved_at' => date('c')];
    $rank = with_store('scores.json', function ($s) use ($entry) {
        $s[] = $entry;
        usort($s, fn($a, $b) => $b['score'] <=> $a['score']);
        $top = array_slice($s, 0, 5);
        $i = array_search($entry, $top, true);
        return [$top, $i === false ? null : $i + 1];
    });
    respond(201, [...$entry, 'rank' => $rank], ['X-RateLimit-Limit' => (string) RATE_LIMIT, 'X-RateLimit-Remaining' => (string) $left,
                                               'X-RateLimit-Reset' => (string) $reset]);
}

// ---------- /games ----------
if ($id === null) {
    if ($method === 'GET') {
        $limit  = $_GET['limit'] ?? '20';
        $offset = $_GET['offset'] ?? '0';
        if (!is_string($limit) || !preg_match('/^([1-9]|1\d|20)$/', $limit)) fail(400, '"limit" must be a number from 1 to 20.');
        if (!is_string($offset) || !preg_match('/^\d{1,6}$/', $offset)) fail(400, '"offset" must be a whole number of 0 or more.');
        $games = array_values(with_store('games.json', fn($g) => [live_games($g), live_games($g)]));
        [$l, $o, $total] = [(int) $limit, (int) $offset, count($games)];
        $base  = $_SERVER['SCRIPT_NAME'] . "/games?limit=$l&offset=";
        $links = [];
        if ($o + $l < $total) $links[] = '<' . $base . ($o + $l) . '>; rel="next"';
        if ($o > 0) $links[] = '<' . $base . max(0, $o - $l) . '>; rel="prev"';
        $page  = array_slice($games, $o, $l);
        $head  = ['X-Total-Count' => (string) $total, 'ETag' => etag([$page, $total])];
        if ($links) $head['Link'] = implode(', ', $links);
        if (etag_listed($_SERVER['HTTP_IF_NONE_MATCH'] ?? null, $head['ETag'])) respond(304, null, $head);
        respond(200, $page, $head);
    }
    // POST: the body is optional; any field left out gets its default.
    $start = game_fields($body);
    check_counts($start);
    $now  = date('c');
    $game = ['id' => bin2hex(random_bytes(4)), ...array_merge(['score' => 0, 'lives' => 3, 'level' => 1], $start),
             'started_at' => $now, 'updated_at' => $now];
    with_store('games.json', function ($g) use ($game) {
        $g = live_games($g);
        $g[$game['id']] = $game;
        return [$g, null];
    });
    $head = ['Location' => $_SERVER['SCRIPT_NAME'] . '/games/' . $game['id'],
             'ETag' => etag($game), 'Last-Modified' => http_date($game['updated_at'])];
    if (wants_minimal()) respond(201, null, [...$head, 'Preference-Applied' => 'return=minimal']);
    respond(201, $game, $head);
}

// ---------- /games/{id} ----------
$notFound = "There is no game with id \"$id\".";
$ifMatch      = $_SERVER['HTTP_IF_MATCH'] ?? null;
$ifUnmodified = $_SERVER['HTTP_IF_UNMODIFIED_SINCE'] ?? null;

if ($method === 'GET') {
    $game = with_store('games.json', fn($g) => [live_games($g), live_games($g)[$id] ?? null]);
    if (!$game) fail(404, $notFound);
    $tag  = etag($game);
    $head = ['ETag' => $tag, 'Last-Modified' => http_date($game['updated_at'])];
    $inm  = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
    $ims  = strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    if (etag_listed($inm, $tag)) respond(304, null, $head);
    if ($inm === null && $ims && $ims >= strtotime($game['updated_at'])) respond(304, null, $head);
    respond(200, $game, $head);
}

if ($method === 'PUT' || $method === 'PATCH') {
    $changes = game_fields($body);
    if ($method === 'PUT' && count($changes) < count(GAME_FIELDS)) {
        fail(422, 'PUT replaces the whole game, so send all of "score", "lives" and "level". To change only some, use PATCH.');
    }
    if (!$changes) fail(422, 'Send at least one of "score", "lives" or "level".');
    check_counts($changes);
    $game = with_store('games.json', function ($g) use ($id, $changes, $ifMatch, $ifUnmodified) {
        $g = live_games($g);
        if (!isset($g[$id])) return [$g, null];
        if (!precondition_ok($ifMatch, $ifUnmodified, $g[$id])) return [$g, false];
        $g[$id] = array_merge($g[$id], $changes, ['updated_at' => date('c')]);
        return [$g, $g[$id]];
    });
    if ($game === null) fail(404, $notFound);
    if ($game === false) fail(412, 'The game changed since you read it, so your If-Match or If-Unmodified-Since is out of date. GET it again for the new ETag.');
    $head = ['ETag' => etag($game), 'Last-Modified' => http_date($game['updated_at'])];
    if (wants_minimal()) respond(204, null, [...$head, 'Preference-Applied' => 'return=minimal']);
    respond(200, $game, $head);
}

// DELETE
$found = with_store('games.json', function ($g) use ($id, $ifMatch, $ifUnmodified) {
    $g = live_games($g);
    if (!isset($g[$id])) return [$g, false];
    if (!precondition_ok($ifMatch, $ifUnmodified, $g[$id])) return [$g, null];
    unset($g[$id]);
    return [$g, true];
});
if ($found === null) fail(412, 'The game changed since you read it, so it was not deleted. GET it again for the new ETag.');
$found ? respond(204) : fail(404, $notFound);
