# The app's API (`/api/app/`)

The logged-in API behind `app.<domain>`. A new screen needs one endpoint here;
[How to add an endpoint](#how-to-add-an-endpoint) is a complete example.

- Code: `baja-php/src/Baja/Api/App/`. nginx sends every address to
  `baja-php/app-api/index.php`, which runs the `Dispatcher` over the list in
  `Endpoints.php`.
- Contract: [app-api.yaml](app-api.yaml), written by hand.
- Tests: `baja-php/tests/Unit/Api/App/` (rules, no database) and
  `baja-php/tests/Api/App/` (real forum, database and web server).

The public results API is another thing: [results-api.md](results-api.md).
Why this one is shaped as it is: [adr/0002-app-api.md](adr/0002-app-api.md).

## What every endpoint gets

The `Dispatcher` checks each request in this order and stops at the first
failure. The handler runs last, so it never repeats any of this.

| | Check | Refusal |
|---|---|---|
| 1 | the address and the method exist | 404 `not_found`, 405 `method_not_allowed` |
| 2 | 3000 requests a minute per internet address | 429 `rate_limited` |
| 3 | the forum session, when login is needed | 401 `not_logged_in` |
| | when it loads: `X-CSRF-Token`, if sent, is of this login | 403 `csrf` |
| 4 | the limit per person | 429 `rate_limited` |
| 5 | the parameters in the address have the right shape | 400 |
| 6 | the permission at that place | 403 `forbidden` |
| 7 | when it saves: the rules below | 403 `foreign_origin`, 403 `csrf`, 415 `json_required` |
| 8 | when it saves: the body is a JSON object | 400 `invalid_json` |

- A place that does not exist and one the person may not see get the same
  answer, word for word.
- Every answer is JSON with `Cache-Control: private, no-store`. If a handler
  calls older code that prints a page, redirects or dies, the app gets a 500 in
  JSON. That is a safety net: do not call `Authorization::require()` or
  `Session::getCurrentUser()` here.
- Errors are `{"success": false, "error": "<Portuguese>", "code": "<stable word>"}`,
  plus `"fields": {"<field>": "<what is wrong>"}` with `invalid_fields` (422).
- JSON keys are in English. **No personal data in an address**, not even as a
  parameter: addresses end up in logs. Send it in a body.

### Who may call it

Every endpoint says one of three. There is no default.

| `Access::` | In the contract | The handler gets |
|---|---|---|
| `anyone()` | `anyone` | `$request->caller`, null for a visitor |
| `forumAccount()` | `forum_account` | `$request->caller()` |
| `permission(Permission::X)` | `permission:x` | `$request->caller()` and `$request->place` |

A `Caller` has `forumUserId`, `username` and `user`. **`user` is null for
whoever has no row in our `user` table**, which is most volunteers and is not an
error. Never create that row to make something work: it lets the person into the
judge area. `forumUserId` is the forum's id, not `user.user_id`.

### Rules for saving

`POST`, `PUT`, `PATCH` and `DELETE` need all of these (`SavingRules`):

- `Origin`, when sent, is exactly the app's address;
- `Sec-Fetch-Site`, when sent, is `same-origin`;
- `X-CSRF-Token` holds `csrf_token` from `GET /api/app/session`. It changes at
  each login, so after logging in again ask for a new one;
- the body is a JSON object sent as `application/json` (`{}` when there is
  nothing to say), up to 1 MB.

A visitor has no token, so nothing can be saved without logging in, not even on
an `anyone()` endpoint. The exception is an endpoint made with `usesLogin: false`:
it never knows who is calling and asks for no token; the other rules stay. Only
the notifications of a device use it, which prove whose they are in another way
([notificacoes.md](notificacoes.md#security)).

### Loading, on a shared browser

A page that is already open also sends `X-CSRF-Token` when it **loads**. If
somebody else logged in meanwhile, the browser sends that person's cookie, and
the token is what gives it away: the answer is 403 `csrf`, never the other
person's data. It is optional, because a page that is just opening has no token
yet. In the app, `session.get()` does all this.

### Limits

Per minute, all in `Limits.php`: 300 reads and 120 saves per forum account,
wherever the person is; 1200 per internet address for visitors, all together. A
venue shares one internet address, so people are never counted by it, except
for the ceiling of 3000, which exists to stop made-up sessions before each one
costs a database lookup. While Redis is down nothing is limited.

## The endpoints of the login

**`GET /api/app/session`** answers everybody: who is logged in, hints for the
menus and the token for saving, or what the login form needs. The fields are in
the contract. Three things it does not say:

- `?resume=1` means "this page is just opening and may leave". Only then is
  `login.resume_url` offered, once every two minutes at most. A page with
  something typed in it must not send it.
- `keep_alive_url`, when not null, is to be requested in the background
  (`mode: 'no-cors', credentials: 'include'`), or the forum ends the session
  after an hour without a visit to the forum itself.
- `permissions` are what the person may do *somewhere*. They are for drawing
  menus. The endpoint decides.

**`POST /api/app/logout`** drops our copy of the session. Then the browser goes
to `logout_url`, the forum's logout, also when this call failed.

## Início

**`GET /api/app/home`** gives the links the person's roles open in one event, and
the events to choose from. The list comes from `Baja\Juiz\Inicio`, which
`juiz/index.php` shows too: a new page of the judge area is added there, once.

An item with `scores_prova` is a prova whose scores the person may type in the
app: `/notas?evt=...&p=...`.

`teams_program` is the program whose permanent teams the person may manage, or
null.

## Permanent teams

**`/api/app/teams`, `/team`, `/school` and `/campus`** are the registry, always
with `?prog=BAJA`. A refused save is a normal answer (200, `outcome`) when
somebody else saved first or a rule says no, and 422 with `fields` when what was
typed is wrong. [equipes.md](equipes.md) has the rules.

**`/api/app/cars` and `/car`** are the cars of one event, always with `?evt=26BR`,
and answer a save in the same way. `POST cars` adds one or many, all or none; the
problem of the fourth comes in `fields` as `3.number`. `can_manage_cars`, in
`home`, says whether to show the way there.

## Scores

**`GET` and `POST /api/app/scores`** are the score screens' two calls. A refused
save is a normal answer (200, `result`), because the server did judge it. Any
error means it was not judged, and the app sends it again with the same `id`,
which counts once. [notas.md](notas.md) explains the whole way of a save.

An endpoint may leave work for after the answer (`Request::afterAnswer()`):
here, the points.

## Configs

**`GET /api/app/configs`** lists what the person may configure in an event;
**`/api/app/config/prova`, `/resultado` and `/menu`** open one config (`GET`)
and check it, save it or change its named backups (`POST`, with `action`).
**`.../history`** gives one line of the history, before and after, and
**`.../new`** checks and creates a prova or a resultado, also as a copy.

A refused save is a normal answer (200): `result` says `refused`, `conflict` or
`reason_needed`. The rules are in [configuracao.md](configuracao.md).

**`/api/app/event/links`** gives and stores the links of an event's page, as one
list. Its results are `saved`, `unchanged`, `conflict` and `refused`. The rules
are in [evento.md](evento.md).

## How to add an endpoint

The example shows a prova's name to whoever may enter its scores.

**1. The class**, in `baja-php/src/Baja/Api/App/`:

```php
<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Model\ProvaQuery;
use Baja\Rbac\Permission\Permission;

/** GET /api/app/prova?evt=26BR&p=END: what the score entry screen shows on top. */
final class ProvaEndpoint
{
    public static function endpoint(): Endpoint
    {
        return new Endpoint(
            method: 'GET',
            path: '/api/app/prova',
            access: Access::permission(Permission::PROVA_ENTER_SCORES),
            place: Place::prova(),
            handler: self::answer(...),
        );
    }

    /** @return array<string, mixed> */
    public static function answer(Request $request): array
    {
        // The place exists and the person may enter scores there.
        $prova = ProvaQuery::create()
            ->filterByEventoId($request->query['evt'])
            ->findOneByProvaId($request->query['p']);
        return ['name' => $prova->getNome()];
    }
}
```

One endpoint loads a whole screen; do not make the app chain calls. Other
parameters of the address go in `query:`, as in `SessionEndpoint`.

When it saves, use `method: 'POST'` and read `$request->body`. It is only known
to be an object, so check every value, and report all the wrong ones together:

```php
$wrong = [];
if (!is_int($request->body['score'] ?? null)) {
    $wrong['score'] = 'Informe um número inteiro.';
}
if ($wrong !== []) {
    throw ApiError::invalidFields($wrong);
}
```

Slow work nobody needs to wait for goes in `$request->afterAnswer(fn() => ...)`:
it runs once the app has its answer, and only if the handler did not throw.
`SaveScoreEndpoint` works the points out there.

**2. The list:** add `ProvaEndpoint::endpoint(),` to `Endpoints.php`.

**3. The contract**, under `paths:` in [app-api.yaml](app-api.yaml):

```yaml
  /api/app/prova:
    get:
      summary: What the score entry screen shows on top
      operationId: getProva
      x-access: permission:prova.enter_scores
      parameters:
        - { name: evt, in: query, required: true, schema: { type: string, pattern: '^[0-9A-Za-z]{4}$' } }
        - { name: p, in: query, required: true, schema: { type: string, pattern: '^[0-9A-Za-z]{1,3}$' } }
      responses:
        '200':
          description: The prova
          content:
            application/json:
              schema:
                type: object
                additionalProperties: false
                required: [name]
                properties:
                  name: { type: string }
        default: { $ref: '#/components/responses/Error' }
```

Keep `additionalProperties: false`: it is what makes a forgotten field fail a
test. One that saves also has the `CsrfToken` parameter, as `logout` does.

**4. The app's types:** `npm run api-types` in `baja-web/`, and commit the
result.

**5. The test**, in `baja-php/tests/Api/App/`. `api()` already checks that the
answer is JSON, is not cached and matches the contract, so test what is yours:
who gets in, who does not, and the content.

```php
final class ProvaTest extends AppHttpTestCase
{
    /** juiz1 is a judge of the Enduro of 26BR, so its screen opens. */
    public function testAJudgeOfTheProvaSeesItsName(): void
    {
        $this->logInToTheApp($this->browser, 'juiz1');
        $answer = $this->api($this->browser, 'GET', '/api/app/prova?evt=26BR&p=END');
        $this->assertSame(200, $answer['status']);
        $this->assertNotSame('', $answer['json']['name']);
    }

    /** A volunteer is logged in too, but has no role there. */
    public function testAVolunteerIsRefused(): void
    {
        $this->logInToTheApp($this->browser, self::VOLUNTEER);
        $this->assertSame(403, $this->api($this->browser, 'GET', '/api/app/prova?evt=26BR&p=END')['status']);
    }
}
```

## Running the tests

```
cd baja-php && vendor/bin/phpunit --testsuite unit      # the rules, a few seconds
baja-infra/tests/app-stack/stack.sh up                  # from the repository root
baja-infra/tests/app-stack/stack.sh php                 # the real stack
baja-infra/tests/app-host/run-tests.sh                  # nginx, in the three listen modes
```

`stack.sh` runs a copy of its own beside any development stack, and logs the
seed's users out in that copy only.

They fail when the code and the contract differ in endpoints, access,
parameters, error codes or any answer. To try saving without a real endpoint,
the tests have their own (`tests/Support/AppTestEndpoints.php`), which
production does not know.
