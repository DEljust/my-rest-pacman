# My REST Pacman

[![test](https://github.com/DEljust/my-rest-pacman/actions/workflows/test.yml/badge.svg)](https://github.com/DEljust/my-rest-pacman/actions/workflows/test.yml)

An 8-bit maze-chase game in PHP with a live **API Inspector** that shows every REST request the game makes while you play. It's a fun way to see how a REST API works.

Eat every chip, dodge the bugs, and grab a battery to zap them.

## Run it

You need PHP 8.1 or newer.

```bash
php -S localhost:8000
```

Then open http://localhost:8000 and press **Enter**.

**Controls:** arrows or WASD to move, P or Esc to pause, M to mute, swipe on mobile and tap to pause. Gamepads work too: d-pad or left stick to move, A or Start to play and pause, Select to mute.

### How to play

- Every chip is 10 points and every battery is 50. A battery turns the bugs blue for a few seconds, and each one you catch is worth double the last: 200, 400, 800, 1600.
- A floppy disk shows up under the bug pen after 70 and 170 chips. Grab it before it blinks out for 100 to 2000 points, more on later levels.
- The side tunnels wrap around to the other side of the maze.
- The bar at the bottom of the maze shows how much battery time is left.
- You start with 3 lives and get one more at 10,000 points.
- Bugs get faster and leave their pen sooner on every level.
- The game pauses by itself when you switch tabs. Mute and your initials are remembered between visits.

## The REST API

The game talks to `api.php` while you play:

| Method | Path | What it does | Success |
|---|---|---|---|
| `GET` | `/api.php/scores` | List the high scores. Add `?limit=3` to get fewer, `?name=ABC` for one player. Sends an `ETag`, `Last-Modified` and the number of matching scores in `X-Total-Count` | 200 |
| `POST` | `/api.php/scores` | Add a high score: `{"name":"ABC","score":1200,"level":2}`. `level` is optional. The reply has its `rank` (1-5, or `null` if it did not make the top 5), `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` | 201 |
| `GET` | `/api.php/games` | List running games. Page with `?limit=2&offset=2`, the total is in the `X-Total-Count` header and the next and previous pages in `Link`. Sends an `ETag` | 200 |
| `POST` | `/api.php/games` | Start a game, returns `Location`, `ETag` and `Last-Modified` headers. Body is optional: `{"lives":3}` | 201 |
| `GET` | `/api.php/games/{id}` | Read one game | 200 |
| `PUT` | `/api.php/games/{id}` | Replace the whole game: `{"score":500,"lives":2,"level":3}` | 200 |
| `PATCH` | `/api.php/games/{id}` | Update some fields: `{"score":500}`. Send it as `application/json` or `application/merge-patch+json` | 200 |
| `DELETE` | `/api.php/games/{id}` | End a game | 204 |
| `HEAD` | any `GET` above | Same status and headers as `GET`, but no body | 200 |
| `OPTIONS` | any of the above | List the allowed methods in the `Allow` header, the POST format in `Accept-Post` and the PATCH formats in `Accept-Patch` | 204 |

Bodies must be a JSON object, at most 1 KB, and sent with `Content-Type: application/json`. `GET`, `HEAD` and `DELETE` take no body and give 400 if you send one.

Send `Prefer: return=minimal` with `POST /games`, `PUT` or `PATCH` to skip the response body: you get the same headers and `Preference-Applied: return=minimal`, with 201 for `POST` and 204 for the others.

Every response sends `Cache-Control: no-cache`, so the browser always checks with the server first, `Vary: Accept, Prefer`, because those headers can change the answer, and `X-Content-Type-Options: nosniff`, so browsers never guess the type.

`GET /scores`, `/games` and `/games/{id}` also send an `ETag` header, a short fingerprint of the data. Send it back to make a request conditional:

| Header | On | What happens |
|---|---|---|
| `If-None-Match: "<etag>"` | `GET` | `304 Not Modified` with no body if nothing has changed. Also takes `*` or a comma-separated list |
| `If-Modified-Since: <date>` | `GET /scores`, `GET /games/{id}` | `304` if nothing has changed since that date. Copy it from `Last-Modified` |
| `If-Match: "<etag>"` | `PUT`, `PATCH`, `DELETE` | `412 Precondition Failed` if someone changed the game since you read it. Also takes `*` (any version) or a list. Weak `W/` tags never match here |
| `If-Unmodified-Since: <date>` | `PUT`, `PATCH`, `DELETE` | `412` if the game changed after that date. Ignored when `If-Match` is sent |

Games that have not changed for a day are dropped and give 404.

Errors always come back as JSON, like `{"error": "...", "status": 404}`:

| Status | When |
|---|---|
| `400` | The body is not valid JSON, a `GET`, `HEAD` or `DELETE` has a body, or a query value is wrong (`?limit=99`) or unknown (`?limt=3`) |
| `404` | Nothing lives at that URL, or the game id does not exist |
| `405` | The URL does not support that method. The `Allow` header lists the ones it does |
| `406` | Your `Accept` header does not allow JSON, for example `Accept: text/html` or `application/json;q=0` |
| `412` | Your `If-Match` ETag or `If-Unmodified-Since` date is out of date |
| `413` | The body is bigger than 1 KB |
| `415` | You sent a body without `Content-Type: application/json` (PATCH also takes `application/merge-patch+json`) |
| `422` | The JSON is valid, but the data breaks a rule (a negative score, level 0, a number too big: score up to 9999999, lives up to 99, level up to 999, PUT with a missing field, a misspelled field, a JSON list instead of an object) |
| `429` | You saved more than 5 high scores in a minute. Only scores that pass validation count. Wait for the seconds in `Retry-After` |
| `500` | Something failed on the server, for example it cannot write the data files |

### When the game calls it

- Page load: `GET /scores`
- New game: `POST /games`, sending the starting score, lives and level
- Every 10 seconds and on losing a life: `PATCH /games/{id}` with only the fields that changed
- Clearing a level: `PUT /games/{id}` with the whole game
- Game over: `DELETE /games/{id}`
- Saving a high score: `POST /scores`, then `GET /scores`

After `POST /games`, the game reads the `Location` header to find the URL of the new game, the same way a real client would.

## Learn by experimenting

Click any request in the API Inspector to see the full request and response, a short explanation of the method and status code, and the same request as a `curl` command you can paste into a terminal.

At the bottom of the inspector, **Pick an experiment** fills in a ready-made request and tells you what to look for. Start a game first so the experiments that use `{id}` have a game to work on. Try them in this order:

1. **GET vs POST.** Read the scores, then create one. GET never changes anything. POST creates something new each time.
2. **Query strings.** `GET /scores?limit=3` shortens the list and `?name=YOU` filters it. `?limit=99` gives 400.
3. **Validation.** Send a 7-letter name or a negative score and get 422. Send half a JSON object and get 400. Can you tell the difference?
4. **Methods a URL allows.** `DELETE /scores` gives 405. `OPTIONS /games/{id}` tells you what is allowed, and `OPTIONS /games` names the body format in `Accept-Post`.
5. **PUT vs PATCH.** PATCH with only `{"lives":9}` keeps everything else. PUT with only `{"score":10}` is refused, because PUT replaces the whole game.
6. **Idempotency.** Send the same PUT twice: same result. Send the same DELETE twice: 204, then 404. Send the same POST twice: two new things.
7. **ETags.** Read your game and note the `ETag`. Ask again with `If-None-Match` and get 304. PATCH with `If-Match` twice: 200, then 412, because the first one changed the game. DELETE with an old `If-Match` is refused the same way. `If-Unmodified-Since` does the same with a date instead of an ETag.
8. **Headers that matter.** `HEAD /scores` gives the headers without the body. Send JSON as `text/plain` and get 415. Send more than 1 KB and get 413. Ask for `Accept: text/html` and get 406. Save 6 scores in a minute and watch `X-RateLimit-Remaining` count down to 0, then get 429 with `Retry-After`. `X-RateLimit-Reset` says when a save frees up. PATCH with `Prefer: return=minimal` and get 204 with no body.
9. **Paging.** `GET /games?limit=1&offset=0`, then raise `offset`. `X-Total-Count` tells you when to stop, and the `Link` header gives the URL of the next and previous pages.

The inspector shows when each request was sent, how long it took and how big the answer was. It has a method filter at the top that is remembered between visits, a **RESEND** button on every request and a **COPY** button under every curl command. Press Ctrl+Enter (Cmd+Enter on Mac) in the body box to send.

Then try it outside the browser with curl:

```bash
curl -i localhost:8000/api.php/scores
curl -i -X POST localhost:8000/api.php/games -H 'Content-Type: application/json' -d '{"lives":5}'
curl -i -X OPTIONS localhost:8000/api.php/games
```

The `-i` flag shows the status line and headers, which is where most of the REST lessons are.

## Files

- `index.php`: the game page and the API Inspector
- `api.php`: the REST API
- `tests/api_test.php`: the API tests
- `scores.json`, `games.json` and `ratelimit.json`: created automatically to store data

## Tests

```bash
php tests/api_test.php
```

It starts its own PHP server on a free port picked by the OS with an empty data folder, so it never touches your scores. GitHub Actions runs it on every push and pull request, on PHP 8.1 to 8.5, and you can start it by hand from the Actions tab.

## License

[MIT](LICENSE)
