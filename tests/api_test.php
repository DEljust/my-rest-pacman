<?php
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/chipchase-test-' . bin2hex(random_bytes(4));
mkdir($dir);
copy(__DIR__ . '/../api.php', "$dir/api.php");

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port  = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($server, $dir) {
    proc_terminate($server);
    array_map('unlink', glob("$dir/*"));
    rmdir($dir);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

function call(string $method, string $path, ?string $body = null, array $headers = []): array
{
    global $port;
    if ($body !== null && !array_filter(array_keys($headers), fn($h) => strcasecmp($h, 'Content-Type') === 0)) {
        $headers['Content-Type'] = 'application/json';
    }
    $lines = [];
    foreach ($headers as $k => $v) $lines[] = "$k: $v";
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body ?? '',
        'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $res = file_get_contents("http://127.0.0.1:$port/api.php$path", false, $ctx);
    $status = (int) explode(' ', $http_response_header[0])[1];
    $head = [];
    foreach (array_slice($http_response_header, 1) as $h) {
        [$k, $v] = array_map('trim', explode(':', $h, 2)) + [1 => ''];
        $head[strtolower($k)] = $v;
    }
    return [$status, $head, json_decode((string) $res, true), (string) $res];
}

$failed = 0;
$passed = 0;
function check(string $name, bool $ok): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . PHP_EOL;
}

[$s, $h, $b] = call('GET', '/scores');
check('GET /scores starts empty', $s === 200 && $b === []);

[$s] = call('GET', '/scores?limit=99');
check('bad limit gives 400', $s === 400);

[$s, $h, $b] = call('POST', '/scores', '{"name":"ABC","score":500,"level":2}');
check('POST /scores gives 201', $s === 201 && $b['name'] === 'ABC' && $b['level'] === 2);
check('X-RateLimit-Remaining counts down from 5', ($h['x-ratelimit-remaining'] ?? '') === '4');
check('X-RateLimit-Limit says 5 per minute', ($h['x-ratelimit-limit'] ?? '') === '5');
check('the first score is rank 1', $b['rank'] === 1);
check('X-RateLimit-Reset gives the seconds until a save frees up', in_array($h['x-ratelimit-reset'] ?? '', ['59', '60'], true));

[$s, $h] = call('GET', '/scores');
[$s2] = call('GET', '/scores', null, ['If-None-Match' => $h['etag'] ?? '']);
check('GET /scores with its ETag gives 304', $s === 200 && $s2 === 304);
[$s] = call('GET', '/scores', null, ['If-Modified-Since' => $h['last-modified'] ?? '']);
check('GET /scores with its Last-Modified gives 304', isset($h['last-modified']) && $s === 304);

[, , $b] = call('POST', '/scores', '{"name":"XYZ","score":50}');
check('a lower score gets rank 2', $b['rank'] === 2);
[$s, , $b] = call('GET', '/scores?name=XYZ');
check('?name= keeps only that player', $s === 200 && count($b) === 1 && $b[0]['name'] === 'XYZ');
[$s, $h, $b] = call('GET', '/scores?limit=1');
check('GET /scores sends the total before the limit in X-Total-Count', count($b) === 1 && ($h['x-total-count'] ?? '') === '2');

[$s, , $b] = call('GET', '/scores?limt=3');
check('a misspelled query value gives 400 naming it', $s === 400 && str_contains($b['error'] ?? '', 'limt'));

[$s] = call('GET', '/scores?name=xyz');
check('lowercase ?name= gives 400', $s === 400);

[$s] = call('POST', '/scores', '{"name":"toolong","score":-5}');
check('invalid score gives 422', $s === 422);

[$s] = call('POST', '/scores', '{"name":"BIG","score":10000000}');
check('a score over 9999999 gives 422', $s === 422);

[$s] = call('POST', '/scores', '[1, 2, 3]');
check('a JSON list instead of an object gives 422', $s === 422);

[$s] = call('POST', '/scores', '{"name":');
check('broken JSON gives 400', $s === 400);

[$s] = call('POST', '/scores', '{"name":"ABC","score":1}', ['Content-Type' => 'text/plain']);
check('wrong content type gives 415', $s === 415);

[$s, , $b] = call('POST', '/scores', '{"name":"' . str_repeat('A', 2000) . '"}');
check('huge body gives 413', $s === 413);
check('the 413 error says how big the body was', str_contains($b['error'] ?? '', '2011 bytes'));

[, $h] = call('GET', '/scores');
check('responses send Cache-Control: no-cache', ($h['cache-control'] ?? '') === 'no-cache');
check('responses send Vary: Accept, Prefer', ($h['vary'] ?? '') === 'Accept, Prefer');
check('responses send X-Content-Type-Options: nosniff', ($h['x-content-type-options'] ?? '') === 'nosniff');

[$s, $h, $b] = call('DELETE', '/scores');
check('DELETE /scores gives 405 with Allow', $s === 405 && str_contains($h['allow'] ?? '', 'GET'));
check('the 405 error lists the methods that work', str_contains($b['error'] ?? '', 'GET, POST'));

[$s, $h, , $raw] = call('OPTIONS', '/scores');
check('OPTIONS /scores lists GET and POST with no body', $s === 204 && ($h['allow'] ?? '') === 'GET, POST, HEAD, OPTIONS' && $raw === '');

[$s, $h] = call('OPTIONS', '/games');
check('OPTIONS lists methods', $s === 204 && ($h['allow'] ?? '') === 'GET, POST, HEAD, OPTIONS');
check('OPTIONS on a URL that takes POST sends Accept-Post', ($h['accept-post'] ?? '') === 'application/json');

[$s, , , $raw] = call('HEAD', '/scores');
check('HEAD has no body', $s === 200 && $raw === '');

[$s] = call('GET', '/scores', null, ['Accept' => 'text/html']);
check('Accept: text/html gives 406', $s === 406);

[$s] = call('GET', '/scores', null, ['Accept' => 'text/html, application/json;q=0.9']);
check('Accept that includes JSON gives 200', $s === 200);

[$s] = call('GET', '/scores', null, ['Accept' => 'application/json;q=0']);
check('JSON with q=0 gives 406', $s === 406);

[$s, , $b] = call('GET', '/scores', '{"limit":3}');
check('GET with a body gives 400', $s === 400 && str_contains($b['error'] ?? '', 'does not take a body'));

[$s, , $b] = call('GET', '/nope');
check('unknown URL gives 404', $s === 404);
check('an error body repeats its status code', ($b['status'] ?? null) === 404);

[, $h] = call('GET', '/nope');
check('errors are sent as JSON too', str_starts_with($h['content-type'] ?? '', 'application/json'));

[$s] = call('GET', '/scores/');
check('a trailing slash still finds /scores', $s === 200);

[$s, , $b] = call('GET', '');
check('the bare API URL points to /scores and /games', $s === 404 && str_contains($b['error'] ?? '', '/scores'));

$old = date('c', time() - 2 * 86400);
file_put_contents("$dir/games.json", json_encode(['old1' => ['id' => 'old1', 'score' => 0, 'lives' => 3, 'level' => 1, 'started_at' => $old, 'updated_at' => $old]]));
[$s] = call('GET', '/games/old1');
[$s2, $h2] = call('GET', '/games');
check('a day-old game is gone from every request', $s === 404 && ($h2['x-total-count'] ?? '') === '0');

[$s, $h, $game] = call('POST', '/games', '{"lives":5}');
check('POST /games gives 201 and Location', $s === 201 && str_ends_with($h['location'] ?? '', '/games/' . $game['id']));
check('POST /games keeps defaults', $game['lives'] === 5 && $game['score'] === 0 && $game['level'] === 1);
$path = '/games/' . $game['id'];
$createdTag = $h['etag'] ?? '';
[, $h] = call('GET', $path);
check('POST /games sends the same ETag as GET', $createdTag !== '' && $createdTag === ($h['etag'] ?? ''));

[$s, , $b] = call('GET', $path);
check('the Location of a new game can be read with GET', $s === 200 && $b === $game);

[$s, $h, , $raw] = call('POST', '/games', null, ['Prefer' => 'return=minimal']);
check('POST /games with Prefer: return=minimal gives 201 with no body', $s === 201 && $raw === '' && isset($h['location'])
      && ($h['preference-applied'] ?? '') === 'return=minimal');
call('DELETE', substr($h['location'] ?? '', strlen('/api.php')));

[$s, $h, $b] = call('GET', '/games?limit=1');
check('GET /games pages with X-Total-Count', $s === 200 && count($b) === 1 && ($h['x-total-count'] ?? '') === '1');
check('one page of one game has no Link header', !isset($h['link']));
[$s] = call('GET', '/games?limit=1', null, ['If-None-Match' => $h['etag'] ?? '']);
check('GET /games with its ETag gives 304', $s === 304);

[, $before] = call('GET', '/games?limit=1');
call('POST', '/games');
[$s, $h] = call('GET', '/games?limit=1');
check('a new game changes the ETag of GET /games', ($before['etag'] ?? '') !== ($h['etag'] ?? ''));
check('Link points to the next page', str_contains($h['link'] ?? '', '/games?limit=1&offset=1>; rel="next"'));

[$s, $h] = call('GET', '/games?limit=1&offset=1');
check('Link on the last page points back only', str_contains($h['link'] ?? '', 'offset=0>; rel="prev"') && !str_contains($h['link'] ?? '', 'next'));

[$s, $h, $b] = call('GET', '/games?offset=5');
check('an offset past the end gives an empty page', $s === 200 && $b === [] && ($h['x-total-count'] ?? '') === '2');

[$s, $h, , $raw] = call('HEAD', '/games?limit=1');
check('HEAD /games keeps X-Total-Count and Link with no body', $s === 200 && ($h['x-total-count'] ?? '') === '2' && isset($h['link']) && $raw === '');

[$s, $h] = call('GET', '/games?limit=5&offset=1');
check('the prev Link never goes below offset 0', str_contains($h['link'] ?? '', 'limit=5&offset=0>; rel="prev"'));

[$s] = call('GET', '/games?limit=21');
check('a limit over 20 gives 400', $s === 400);

[$s] = call('GET', '/games?limit=0');
[$s2] = call('GET', '/games?offset=-1');
check('limit=0 and a negative offset give 400', $s === 400 && $s2 === 400);

[$s] = call('POST', '/games', '{"lives":-1}');
check('POST /games with negative lives gives 422', $s === 422);

[$s, , $b] = call('POST', '/games', '{"lives":100}');
check('POST /games with 100 lives gives 422 with the range', $s === 422 && str_contains($b['error'] ?? '', 'from 0 to 99'));

[$s] = call('POST', '/games', '{"score":"lots"}');
check('POST /games with a text score gives 422', $s === 422);

[$s, $h] = call('GET', $path);
$etag = $h['etag'] ?? '';
check('GET game sends an ETag', $s === 200 && $etag !== '');

[$s, $h, , $raw] = call('HEAD', $path);
check('HEAD game sends the ETag without a body', $s === 200 && ($h['etag'] ?? '') === $etag && $raw === '');

[$s, $h] = call('OPTIONS', $path);
check('OPTIONS game lists its methods', $s === 204 && ($h['allow'] ?? '') === 'GET, PUT, PATCH, DELETE, HEAD, OPTIONS');
check('OPTIONS game lists the PATCH formats in Accept-Patch', str_contains($h['accept-patch'] ?? '', 'application/merge-patch+json'));

[$s] = call('POST', $path, '{"score":1}');
check('POST on one game gives 405', $s === 405);

[$s, , $b] = call('GET', $path . '?limit=1');
check('a query value on one game gives 400', $s === 400 && str_contains($b['error'] ?? '', 'takes none'));

[$s] = call('GET', '/games/nope');
check('unknown game id gives 404', $s === 404);

[$s, , , $raw] = call('HEAD', '/games/nope');
check('HEAD on a missing game gives 404 with no body', $s === 404 && $raw === '');

[$s] = call('GET', $path . '/extra');
check('a path that is too deep gives 404', $s === 404);

[$s] = call('GET', $path, null, ['If-None-Match' => $etag]);
check('matching If-None-Match gives 304', $s === 304);

[, $h] = call('GET', $path);
[$s] = call('GET', $path, null, ['If-Modified-Since' => $h['last-modified'] ?? '']);
check('If-Modified-Since with Last-Modified gives 304', $s === 304);

[$s] = call('GET', $path, null, ['If-Modified-Since' => 'Mon, 01 Jan 2001 00:00:00 GMT']);
check('an old If-Modified-Since gives 200', $s === 200);

[, $h] = call('GET', $path);
[$s] = call('GET', $path, null, ['If-None-Match' => '"other"', 'If-Modified-Since' => $h['last-modified'] ?? '']);
check('If-None-Match wins over If-Modified-Since', $s === 200);

[$s, $h, $b] = call('PATCH', $path, '{"score":900}', ['If-Match' => $etag]);
check('PATCH changes one field', $s === 200 && $b['score'] === 900 && $b['lives'] === 5);
check('PATCH sends the new Last-Modified', isset($h['last-modified']));

[$s] = call('PATCH', $path, '{"score":1}', ['If-Match' => $etag]);
check('stale If-Match gives 412', $s === 412);

[$s, $h, , $raw] = call('PATCH', $path, '{"score":900}', ['Prefer' => 'return=minimal']);
check('PATCH with Prefer: return=minimal gives 204 with the new ETag', $s === 204 && $raw === '' && isset($h['etag']));

[$s, , $b] = call('PATCH', $path, '{"lifes":9}');
check('a misspelled field gives 422 naming it', $s === 422 && str_contains($b['error'] ?? '', 'lifes'));

[$s] = call('PATCH', $path, '{"lives":6}', ['Content-Type' => 'application/json; charset=utf-8']);
check('Content-Type with a charset is accepted', $s === 200);

[$s] = call('PATCH', $path, '{"lives":6}', ['Content-Type' => 'application/merge-patch+json']);
check('PATCH takes application/merge-patch+json', $s === 200);

[$s] = call('PUT', $path, '{"score":1,"lives":1,"level":1}', ['Content-Type' => 'application/merge-patch+json']);
check('PUT with merge-patch+json gives 415', $s === 415);

[$s, , $b] = call('PATCH', $path, '{"lives":6}', ['Content-Type' => 'text/plain']);
check('a 415 on PATCH names merge-patch+json too', $s === 415 && str_contains($b['error'] ?? '', 'merge-patch+json'));

[$s] = call('PATCH', $path, '{"lives":5}', ['If-Match' => '*']);
check('If-Match * updates any existing game', $s === 200);

[, $h] = call('GET', $path);
[$s] = call('PATCH', $path, '{"lives":4}', ['If-Match' => '"old", ' . ($h['etag'] ?? '')]);
check('If-Match with a list that has the current ETag gives 200', $s === 200);

[, $h] = call('GET', $path);
[$s] = call('PATCH', $path, '{"lives":3}', ['If-Match' => 'W/' . ($h['etag'] ?? '')]);
check('a weak ETag in If-Match gives 412', $s === 412);

[$s] = call('PATCH', $path, '{"lives":3}', ['If-Unmodified-Since' => 'Mon, 01 Jan 2001 00:00:00 GMT']);
check('an old If-Unmodified-Since gives 412', $s === 412);

[, $h] = call('GET', $path);
[$s] = call('PATCH', $path, '{"lives":3}', ['If-Unmodified-Since' => $h['last-modified'] ?? '']);
check('If-Unmodified-Since with Last-Modified gives 200', $s === 200);

[$s] = call('DELETE', $path, null, ['If-Unmodified-Since' => 'Mon, 01 Jan 2001 00:00:00 GMT']);
check('DELETE with an old If-Unmodified-Since gives 412', $s === 412);

[$s] = call('PATCH', $path, '{}');
check('PATCH with an empty object gives 422', $s === 422);

[$s] = call('PATCH', $path, '{"level":0}');
check('level 0 gives 422', $s === 422);

[$s] = call('PUT', $path, '{"score":10}');
check('PUT with a missing field gives 422', $s === 422);

[$s, , $b] = call('PUT', $path, '{"score":10,"lives":1,"level":3}');
check('PUT replaces the game', $s === 200 && $b['level'] === 3 && $b['lives'] === 1);

[$s] = call('PATCH', $path, '{"lives":7,"score":-1}');
[, , $b] = call('GET', $path);
check('a rejected PATCH changes nothing', $s === 422 && $b['lives'] === 1 && $b['score'] === 10);

[, $h] = call('GET', $path);
$etag = $h['etag'] ?? '';
[$s] = call('GET', $path, null, ['If-None-Match' => 'W/"nope", W/' . $etag]);
check('If-None-Match list with a weak tag gives 304', $s === 304);

[$s] = call('GET', $path, null, ['If-None-Match' => '*']);
check('If-None-Match * gives 304', $s === 304);

[$s] = call('DELETE', $path, '{"id":"x"}');
[$s2] = call('GET', $path);
check('DELETE with a body gives 400 and keeps the game', $s === 400 && $s2 === 200);

[$s] = call('DELETE', $path, null, ['If-Match' => '"stale"']);
check('DELETE with a stale If-Match gives 412', $s === 412);

[, $h] = call('GET', $path);
[$s] = call('DELETE', $path, null, ['If-Match' => $h['etag'] ?? '']);
check('DELETE with a fresh If-Match gives 204', $s === 204);

[$s, $h, $game] = call('POST', '/games');
$path = '/games/' . $game['id'];

[$s] = call('DELETE', $path);
check('DELETE gives 204', $s === 204);

[$s] = call('DELETE', $path);
check('second DELETE gives 404', $s === 404);

for ($i = 0; $i < 3; $i++) call('POST', '/scores', '{"name":"bad","score":1}');
for ($i = 0; $i < 2; $i++) call('POST', '/scores', '{"name":"RL","score":1}');
[$s] = call('POST', '/scores', '{"name":"RL","score":1}');
check('rejected scores do not count toward the limit', $s === 201);
[$s, $h] = call('POST', '/scores', '{"name":"RL","score":1}');
check('sixth score in a minute gives 429 with Retry-After', $s === 429 && (int) ($h['retry-after'] ?? 0) > 0);
check('429 says no saves are left', ($h['x-ratelimit-remaining'] ?? '') === '0');

file_put_contents("$dir/ratelimit.json", '{}');
foreach ([300, 900, 100, 700] as $points) call('POST', '/scores', '{"name":"TOP","score":' . $points . '}');
[, , $b] = call('GET', '/scores');
$points = array_column($b, 'score');
$sorted = $points;
rsort($sorted);
check('only the top 5 scores are kept, highest first', count($b) === 5 && $points === $sorted && $points[0] === 900);

[$s, , $b] = call('POST', '/scores', '{"name":"LOW","score":0}');
[, , $list] = call('GET', '/scores?name=LOW');
check('a score too low for the top 5 gets rank null and is not kept', $s === 201 && $b['rank'] === null && $list === []);

[, , $b] = call('GET', '/scores?name=TOP&limit=1');
check('a score saved without a level gets level 1', ($b[0]['level'] ?? null) === 1);

echo PHP_EOL . "$passed passed, $failed failed" . PHP_EOL;
exit($failed ? 1 : 0);
