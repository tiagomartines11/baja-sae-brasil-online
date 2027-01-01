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
| 2 | 3000 requests a minute per internet address, of those with a session cookie | 429 `rate_limited` |
| | `Sec-Fetch-Site`, if sent, is `same-origin` or `none` | 403 `foreign_origin` |
| 3 | the forum session, when login is needed | 401 `not_logged_in` |
| | when it loads: `X-CSRF-Token`, if sent, is of this login | 403 `csrf` |
| 4 | the limit per person | 429 `rate_limited` |
| 5 | the parameters in the address have the right shape | 400 |
| 6 | the permission at that place | 403 `forbidden` |
| 7 | when it saves: the rules below | 403 `foreign_origin`, 403 `csrf`, 415 `json_required` |
| 8 | when it saves: the body is not too big, and is a JSON object | 413 `too_large`, 400 `invalid_json` |

- A place that does not exist and one the person may not see get the same
  answer, word for word.
- Every answer is JSON with `Cache-Control: private, no-store`. If a handler
  calls older code that prints a page, redirects or dies, the app gets a 500 in
  JSON. That is a safety net: do not call `Authorization::require()` or
  `Session::getCurrentUser()` here.
- Errors are `{"success": false, "error": "<Portuguese>", "code": "<stable word>"}`,
  plus `"fields": {"<field>": "<what is wrong>"}` with `invalid_fields` (422).
- An event in an answer has `test`: true for a
  [test event](evento.md#evento-de-teste), which every screen has to say.
- JSON keys are in English. **No personal data in an address**, not even as a
  parameter: addresses end up in logs. Send it in a body.

### Who may call it

Every endpoint says one of three. There is no default.

| `Access::` | In the contract | The handler gets |
|---|---|---|
| `anyone()` | `anyone` | `$request->caller`, null for a visitor |
| `forumAccount()` | `forum_account` | `$request->caller()` |
| `permission(Permission::X)` | `permission:x` | `$request->caller()` and `$request->place` |
| `permission(Permission::X, Permission::Y)`: either one is enough | `permission:x\|y` | the same |

A `Caller` has `forumUserId`, `username` and `user`. **`user` is null for
whoever has no row in our `user` table**, which is most volunteers and is not an
error. Never create that row to make something work: it lets the person into the
judge area. `forumUserId` is the forum's id, not `user.user_id`.

**Whoever only reads never saves.** An endpoint that is not a `GET` can't ask for
`voluntario.read`: creating it fails. If it is a search, and saves nothing, add
it to `Baja\Api\App\ReadingPosts` ([volunteers](voluntarios.md#who-only-reads)).

### Rules for saving

`POST`, `PUT`, `PATCH` and `DELETE` need all of these (`SavingRules`):

- `Origin`, when sent, is exactly the app's address;
- `Sec-Fetch-Site`, when sent, is `same-origin`;
- `X-CSRF-Token` holds `csrf_token` from `GET /api/app/session`. It changes at
  each login, so after logging in again ask for a new one;
- the body is a JSON object sent as `application/json` (`{}` when there is
  nothing to say), up to 64 KB. The few endpoints that need more are in
  `Baja\Api\App\BodySize`, by address: add yours there if it takes a long text
  or a list of people. The most is nginx's 1 MB, with at most 10,000 names of
  fields.

A visitor has no token, so nothing can be saved without logging in, not even on
an `anyone()` endpoint. The one exception is an endpoint marked
`withoutLogin: true`: it never looks at who is logged in and asks for no token.
What it may do is proved by a secret in the body: that of a link in an e-mail,
which must work for who has no account ("stop inviting me"), or the address of a
phone for its notifications ([notificacoes.md](notificacoes.md#security)).
`Origin` must be present and ours, and a limit of its own is required. A `GET`
may be marked too: it gives everybody the same answer. A test lists these
endpoints by name, so a new one is a decision, not an accident.

### Loading, on a shared browser

A page that is already open also sends `X-CSRF-Token` when it **loads**. If
somebody else logged in meanwhile, the browser sends that person's cookie, and
the token is what gives it away: the answer is 403 `csrf`, never the other
person's data. It is optional, because a page that is just opening has no token
yet. In the app, `session.get()` does all this.

### Limits

Per minute, all in `Limits.php`: 300 reads and 120 saves per forum account,
wherever the person is, and 1000 photos apart from them (`isPicture`: one page of
a list has 50); 1200 per internet address for visitors, all together. A
venue shares one internet address, so people are never counted by it, except
for the ceiling of 3000, which exists to stop made-up sessions before each one
costs a database lookup. A request without a session cookie counts only as a
visitor's, so visitors cannot use up that ceiling. An IPv6 address counts by its
/64, the block that one line gets (`ClientAddress`). While Redis is down nothing is limited.

An endpoint that is worth abusing, such as one that sends an e-mail, has a
stricter limit of its own, per hour: `limit: new StricterLimit('name',
perAccount: 5, perAddress: 20)`.

### An event that has ended

Every save in it is answered 409 `event_finished`, whatever the endpoint, with a
message for the person. The `Dispatcher` does it for whatever throws
`Baja\Evento\EventLocked`; an endpoint needs nothing of its own. A `reason` from
an older app is accepted and not looked at.

## The endpoints of the login

**`GET /api/app/session`** answers everybody: who is logged in, hints for the
menus and the token for saving, or what the login form needs. The fields are in
the contract. Four things it does not say:

- `?resume=1` means "this page is just opening and may leave". Only then is
  `login.resume_url` offered, once every two minutes at most. A page with
  something typed in it must not send it.
- `login.background_resume_url` is for that page, and needs no `?resume=1`. The
  page requests it in the background, as it does `keep_alive_url`, and asks for
  the session again. **One tab at a time, and never cancelled half way:** the
  forum changes the "Lembrar-me" key each time it is used. A second request with
  the old key, or an answer that never arrives, logs the person out for good.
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

A refused save is a normal answer (200): `result` says `refused` or
`conflict`. The rules are in [configuracao.md](configuracao.md).

**`/api/app/event/links`** gives and stores the links of an event's page, as one
list. Its results are `saved`, `unchanged`, `conflict` and `refused`. The rules
are in [evento.md](evento.md).

## Meu perfil

`Profile/`, for every forum account, volunteer or not. The rules are in
`Baja\Perfil` ([voluntarios.md](voluntarios.md)).

| Address, after `/api/app` | What for |
|---|---|
| `GET profile` | the page `/perfil`: who they are, and the cards they have |
| `GET`, `PUT profile/card?card=` | one card; saves that card, and nothing else |
| `GET profile/history/options`; `POST`, `PUT`, `DELETE profile/history` | what they did at Baja, one event at a time |
| `POST profile/history/mistake`, `PUT profile/history/never` | "this is wrong", about one of ours; "Nunca participei" |
| `POST`, `DELETE profile/email`, `POST profile/email/confirm` | another address: asks for its link, removes it, and what the link's page calls |
| `DELETE profile/kept-answers` | the diet kept for the next event |

- **The server says which cards and fields somebody has,** and why each is asked
  (`fields`). Somebody who is not a volunteer has two cards, and nothing in the
  answer says that there are others.
- **Send only what changed,** with the `version` of the card that was read. When
  that card changed meanwhile, the answer is 409 `out_of_date` and nothing is
  saved. Other cards are never in the way.
- `problems` is what is wrong or missing on file, by field. It is shown, and only
  a required field stops its own card from being saved.
- The errors of a save are by field too; inside a list, `items.1.year`.
- `CardView.php` is the one place that knows the names on both sides: English
  here, Portuguese in the services.

## Volunteers

`Volunteer/`, on the services of [voluntarios.md](voluntarios.md). Any forum
account may call them; none needs a permission.

| Address, after `/api/app` | What for |
|---|---|
| `GET volunteer` | the page `/voluntarios`: what is open, where the person stands |
| `POST volunteer/arrive`, `start`, `ask-link`, `read-link`, `use-link` | which person this account is |
| `GET volunteer/registration` | becoming a volunteer: where they stand, what is missing from the profile, the cards |
| `POST volunteer/registration` | saves these cards and asks HR, all of it or nothing. Its errors have the card first: `contact.phone` |
| `volunteer/signup?event=` | the sign-up: `GET`, `PUT …/draft`, `POST`. `missing` and `cards` are what the profile needs first; save them with `profile/card` |
| `POST volunteer/signup/withdraw` | leaves one part of an event, or all |
| `POST volunteer/stop` | "stop inviting me", without a login |

- **The person is worked out from who is logged in.** No endpoint takes the
  number of a person or of a sign-up, so nobody can ask for somebody else's.
- **Only what the person may know is in an answer.** Before HR publishes a
  result, the state is `inscrito`, and nothing hints at another one.
- 409 `unknown_person` means we do not know yet who the account is: the app goes
  to `/voluntarios`, which asks.
- **Before the program is ready nobody may register.** `GET volunteer` has
  `registration_open: false`, and `POST volunteer/start`, `GET volunteer/registration`
  and `GET profile` answer 409 `registration_closed`. The pages say that
  registration has not opened, with nothing to press or fill in.
- **An event may have two sign-ups**, one for people with a finished degree and
  one for people without. `GET volunteer` gives each person only theirs. When we
  do not know their education, `me.education` has the card to ask it with. By its
  address, a sign-up for others answers with `not_for_them`, in words, and no
  `form`.
- **`teams` in `POST volunteer/signup`** is `null` for "Continua igual". Leaving it
  out is an error: nobody may assume that nothing changed.
- **Drafts:** each save sends the `revision` it started from. When another device
  saved meanwhile, the answer is 409 `out_of_date` and nothing changes. An answer
  that never goes back to the page (a CPF, a diet) is listed in `kept`; send
  `{"manter": true}` to keep it, because leaving it out erases it.
- The program comes from the site (`SitePrograma::doPedido()`), never from the
  address's parameters.

### HR's

`Hr/`, all under `/api/app/manage/volunteers`. All but `programs` need
`?prog=BAJA`, the program in which the permission is checked.

| Address | Permission `voluntario.…` | What for |
|---|---|---|
| `GET programs` | none | which programs, and what this user may do in each |
| `POST registrations`, `GET registration?id=` | `manage` | the list, and one with its person |
| `POST registration/ask`, `approve`, `refuse`, `reopen`; `POST registrations/approve` | `approve` | the decision |
| `POST registration/check-identity` | `manage` | a document was compared with the record. `others_asked_again`: how many had typed the same number, and lost it |
| `POST registration/check-name` | `approve` | the name changed after the identity check: does the check still hold? |
| `POST registration/mistake-is-right` | `manage` | the person says a line of the history is wrong, and it is right |
| `POST registration/correct-email` | `approve` | the address on file is old: the new one gets the link that connects the person's forum account. HR itself connects no account |
| `POST registration/read-cpf` | `read_cpf` | the full CPF |
| `POST registration/read-answers`, `read-standing-reason` | `read_sensitive` | a diet; why a standing changed |
| `POST relations/clear`, `registration/evaluate-relation`; `GET relations/activities` | `approve` | what HR decides about a relation with a team |
| `GET events`, `event?event=`, `event/totals?event=` | `manage` | the events with a sign-up; how one is going; people per day and rank |
| `POST event/signups`, `event/signups/export` | `manage` | who signed up, and the same list as a spreadsheet |
| `POST event/audience`; `GET event/exceptions?event=`, `POST event/exceptions/add`, `remove` | `manage` | who the event is for; who HR let in from another audience |
| `GET duplicates`, `duplicate?pair=` | `manage` | records that may be one person, and two of them side by side |
| `POST duplicate/decide` | `approve` | the same person, or two people. With `waits_for_person` in the answer, a link went to the person, and nothing is joined yet |
| `POST duplicate/send-again`, `correct-email`, `give-up` | `approve` | a pair that waits: the link again, another address, or back to the list |

- **The permission is not enough.** `HrArea::registration()` checks that the
  registration is of that program, or of the one above a regional, and
  `acesso->exigir()` that this user may see the person. No, and "does not exist",
  are the same answer: 403 `forbidden`.
- **With a regional in the address** (`?prog=BAJA_SU`), a page is about the
  people it reaches, whoever is asking: `HrArea::reach()`. `registrations_of`, in
  `GET programs`, is the program above. What HR of a regional may decide is in
  [voluntarios.md](voluntarios.md#hr-of-a-regional).
- **A list is a `POST`,** because a name or an e-mail typed in the search would
  stay in the server's log if it were in the address.
- **A decision sends what was on the screen** (`seen`). When a colleague, or the
  volunteer, changed it meanwhile, the answer is 409 `out_of_date` and nothing
  happens.
- **What is missing or wrong in a profile** comes with each registration
  (`missing`, `wrong`), and `attention` in the list's filter finds them: `phone`,
  `email`, `name` (changed after the identity check), `history` (a mistake
  pointed out), `rank` (a regional waits for it: `waits_for_rank`). HR sees it; only the person corrects their profile.
- **Reading something restricted needs a `purpose`,** which is written down with
  who read it and when, and has a stricter limit.
- **The spreadsheet has what the list shows,** and never a CPF or a diet. E-mail
  and telephone come only when asked for (`with_contacts`). Before the file is
  sent, `pessoa_acesso_restrito` gets a row for each person in it: who
  downloaded, when and of which event. A text that a spreadsheet program would run as a formula gets a `'` before it.
- **Relations with teams:** people answer in their own words, and every answer
  waits for HR, a "Não" too: nothing reads the text by itself. A decision names
  the answer that was read (`relation`), so a newer one is never decided about
  unread. "Approve several" skips whoever waits (`to_check`), and the volunteer's
  endpoints never mention the evaluation.
- **A pair of records has no program:** the user must be allowed to see both
  people, and to decide about both. Of other pairs only the number is given.
- `WhoMayTest` tries every one of these as somebody without the permission, with
  it in another program, and about a person of another program. A new endpoint
  makes it fail until its request is added there.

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
