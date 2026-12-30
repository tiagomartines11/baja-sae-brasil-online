# Formula engine

Every prova and resultado config is full of formulas: `ROUND($PONTOS, 2)`,
`$T1 < $T2 ? $T1 : $T2`, `'<b>' . $Total . '</b>'`. The site works them out
with `SafeEngine` (BAJAAPP-35), which reads the formula itself and allows only
the small part of PHP the configs use. **It is the default.** The engine before
it, PHP's `eval()`, is still here to compare the two, and runs only where `.env`
asks for it.

The code is under `baja-php/src/Baja/Formula/`; the tests under
`baja-php/tests/Unit/Formula/` (read them first: each construct and each
function is compared with `eval()` on the same input).

## The setting

`FORMULA_ENGINE` in `baja-infra/.env` (passed to `baja-app` and
`results-archive` by `docker-compose.yml`):

| Value | Engine | What the pages get |
|---|---|---|
| blank or `safe` (default) | `SafeEngine` | the safe engine only |
| `eval` | `EvalEngine` | `eval()`: a formula can do anything PHP can |
| `shadow` | `ShadowEngine` | `eval()`'s answer; the safe engine runs beside it and every difference is logged |

`eval` and `shadow` are for comparing, not for an open site. With either, the
log has a warning (`FORMULA_ENGINE is eval…`), once an hour. Anything else is
logged as a warning too, and `safe` is used. A change takes effect when `baja-app` is recreated (`docker compose up -d baja-app`).

All formulas go through `Input::solveFormula()`, which asks the configured
engine and turns any error into `null` (an empty cell), as before. The config
check's error listener (`Input::setFormulaErrorListener`) hears the errors with
all three: in `shadow` mode it hears `eval()`'s.

In `shadow` mode, each difference is logged once per request as a warning
`Formula engines differ`, with the formula, the variables it reads, and both
engines' value and error; at most 100 per request, then one note. Read them
with `docker compose logs baja-app | grep 'Formula engines differ'`. On the
biggest seed resultado a page takes about 1.7 ms longer (see
[Speed](#speed)).

## How the new engine works

`SafeEngine` reads a formula with `Syntax\Parser` (a `FormulaSyntaxError`,
which is a `ParseError`, for anything it does not accept: nothing of a refused
formula ever runs), turns it into PHP closures (`Interpreter`), and keeps
them for the rest of the request.

It does not reimplement PHP. Each operator is PHP's own operator applied to
the formula's values, and each function is PHP's own function. So PHP 8's
rules come with it, quirks included: loose `==` (`"2 - Até 10 min" == 2` is
false in PHP 8), text in arithmetic (`"5 pts" + 1` is 6, `'<b>' + 1.5` a
TypeError), `round()`/`max()`/`min()` edge cases, `max([])` throwing,
division by zero throwing. A formula that fails under `eval()` fails under
`SafeEngine` too, with the same error and message (but for syntax errors,
whose messages are SafeEngine's own).

Two details make that true:

- `Interpreter.php` (and `PinnedClock.php`) must **not** declare
  `strict_types`. PHP checks a call's arguments by the rules of the file the
  call is written in, and `eval()`'d code never was strict: `round("2.5")` is
  3 there, a TypeError in a strict file. A test guards this.
- `SafeEngine` does what `eval()` did around the formula: the variables are
  `extract()`ed (a variable called `this` makes every formula fail; one called
  `formula` replaces the formula; `$vars` and `$formula` can be read), the
  formula is made text as `"...$formula..."` made it (the number `2.0` is the
  formula `2`), and PHP's warnings are silenced as `@eval()` silenced them.

### What a formula may use

- variables `$NAME` (letters, digits, `_`, accented letters; not starting with
  a digit), `$A[0]`, `$A['x']`;
- numbers, `'text'`, `"text"` (with `\n`… escapes and plain `$NAME` inside),
  `null`/`true`/`false`, `[1, 2]`, `array(1, 2)`, keys with `=>`;
- `+ - * / % **`, `.` (joins text), `== != === !== <> < <= > >=`,
  `&& || !`, `? :`, `?:`, `??`, `isset()`; PHP 8's precedence and
  associativity, so `1 + 2 . 3` is `"33"` and `-2 ** 2` is -4;
- the functions found in production's configs (design survey of 2026-10-18):
  `round`, `max`, `min`, `array_diff`, `date`, `ceil`, `floor`, `count`,
  `array_sum`, `abs`, `substr`, `time`, `str_pad`, `implode`, and
  `array_filter` with one argument; names in any case;
- the site's own list helpers `MENOR(list)`, `MAIOR(list)` and
  `CONTAR(list)` (BAJAAPP-103, `ListFunctions`): smallest, largest, count,
  skipping empty values, and null (never an error) for an empty list. They
  are plain global PHP functions too (`list-functions.php`, loaded by
  `EvalEngine.php` and `Interpreter.php`), so `eval()` runs them and both
  engines give the same value and the same error;
- the constants `STR_PAD_LEFT`/`RIGHT`/`BOTH`, `Pos`, `EquipeNum`, `Equipe`
  (defined in `src/bootstrap.php`), and a few harmless ones (`PHP_EOL`,
  `PHP_INT_MAX`, `M_PI`, `PHP_ROUND_HALF_UP`…; `Allowlist::CONSTANTS`). Any
  other name is "Undefined constant" when it is reached, as in PHP: so
  `SPOILERS` without quotes still gives null;
- the one object pattern of the configs (32 enduro formulas):
  `(new \DateTime(<a>, new \DateTimeZone(<z>)))->setTimestamp(<t>)->format(<f>)`,
  with or without the time zone, the `setTimestamp()` or the backslashes. It
  runs exactly those PHP calls.

The parser also lists each formula's variables and functions
(`SafeEngine::read($formula)->variables`). The config check uses that to
report unknown variables ([`results-config-check.md`](results-config-check.md),
check 4); the future validator and editor will use it too.

### What a config may be saved with

The app's editors and the pages `juiz/prova.php` and `juiz/resultado.php` ask
the same rules before they save (`Baja\Configuracao\FormulaRules`):

- **every formula can be read by `SafeEngine`**, wherever it is: `vars`,
  `min_max`, `pontos`, `posicoes.*.valor`, `posicoes.*.desempate`,
  `seeding.able.formula`, each `seeding.classification[].formula` (`random` is
  a draw, not a formula), and a resultado's `val`, `val_spoilers`, `val_api`,
  `highlight` and `tiebreak`;
- **no field, variable or column is called `formula`, `this` or `vars`**: the
  engine keeps the formula and its variables under those names.

The message says where the mistake is. One that was stored already is shown in
the app's editors, and does not stop a save.

## The order of a prova's formulas

`vars`, `min_max`, Totais, `posicoes`, `pontos`: the stages always run in this
order. Inside `vars`, inside `min_max` and inside `pontos`, a formula that uses
another one is calculated after it (BAJAAPP-128, `FormulaOrder`), whatever
their names and wherever they are written:

```json
{"vars": {"TOTAL": "$SOMA - $PENA", "SOMA": "$NOTA_1 + $NOTA_2"}}
```

Before, `pontos` ran in alphabetical order, `min_max` in the order MySQL stores
them (shortest name first, then alphabetical), and one var never saw another. A
formula that used a later one got an empty value, with no error. Those old
orders are still the starting point: a formula only moves to come before one
that uses it.

These keep the old order, so that no config stops a calculation:

| Config | What happens |
|---|---|
| Its own name: `"PEN": "$PEN * 2"` | It reads what it always read: the input field, or the value of an earlier stage, called `PEN`; else empty |
| A circle: A uses B, B uses A | Between the formulas of the circle, the old order. In `vars` they do not see each other, as before |
| A formula that cannot be read | It stays after all those that came before it, since nobody knows what it uses |

When an input field and a var have the same name, another var that reads the
name now gets the var, as `min_max` and `pontos` always did.

The order in which the values are stored did not change, nor did the value in
the notification "Pontuação Publicada" (the first of the `pontos` in
alphabetical order).

### Which formulas change: `scripts/formula-order-compare.php`

It calculates every prova whose order changes twice, with the old order and
with the new one, and lists each formula whose value would be different.
It only reads.

```
php scripts/formula-order-compare.php [--events 19SU,26BR]
```

On the dev seed no order changes:

```
13SE: 4 provas, nothing changes
...
26BR: 31 provas, nothing changes
18 events, 362 provas. 0 provas calculated in another order.
Result: no formula changes its value.
```

When something changes, it says what moves, which formulas give another value,
for how many teams, and one example:

```
97FO_ORD (Ordem), 3 teams
  vars: TOTAL now sees $SOMA
  min_max: now M after N
  pontos: now A_PTS after B_PTS
  CHANGES vars.TOTAL: 3 of 3 teams, e.g. car 1: -2 -> 8
  CHANGES min_max.M: 2 of 3 teams, e.g. car 1: 0 -> 8
  CHANGES pontos.A_PTS: 2 of 3 teams, e.g. car 1: 0 -> 80
  CHANGES pontos.B_PTS: 2 of 3 teams, e.g. car 1: 0 -> 8
97FO: 3 provas, 4 formulas change
```

Exit code 0: no value changes. 1: some do. 2: it could not run. A stored score
only changes the next time its prova is calculated: a judge's save, or
"Refresh Pontos".

## Deliberate differences

Everything else must give exactly what `eval()` gives. These are the
exceptions, on purpose:

1. **Formulas on which `eval()` kills PHP give null instead.** PHP refuses to
   compile some formulas with a fatal error that no code can catch: the whole
   results page dies (or the judge's save). `SafeEngine` refuses them with a
   normal error: one empty cell, and the page goes on. Found so far:
   - two `? :` side by side without brackets, `$A ? 1 : $B ? 2 : 3`, and the
     same with `?:` on one side (18SU's APR, in the test data). The error is
     PHP's own text: ``Unparenthesized `a ? b : c ? d : e` is not
     supported…``;
   - `isset(<not a variable>)`, `[1, , 2]`, `[[] => 1]` (an array as a key
     written in the formula), `$X[]` read;
   - `exit`/`die` (they stop PHP too: the page ends there).

   The comparison lists these as DELIBERATE, not as differences.
2. **Anything outside the list above is refused** (null), even where `eval()`
   would give a value: other functions (`strtoupper()`, `number_format()`, and
   of course `system()`), other constants (`PHP_VERSION`), objects and `new`
   but the DateTime pattern, `::`, calling a variable or a text as a
   function, `array_filter()` with a callback (it names a function to call),
   superglobals (`$_SERVER`, `$GLOBALS`…), assignments, `++`/`--`, the
   keywords `and`/`or`/`xor`, casts, bitwise operators, `@`, `empty()`,
   `match`, closures, `{$…}` and `$X[…]` inside `"…"`, more than one statement,
   and `?>` (with which `eval()` would print the rest of the formula into the
   page), magic constants (`__LINE__`, `__DIR__`, which would give the
   server's path), `<=>`, `<<`, heredoc and named arguments; also `"$A->"`
   and `"\{$A}"` inside `"…"`, which PHP reads as plain text but which look
   too much like what is refused, and variants of the DateTime pattern
   (`->format(…)[0]`, `null` as its time zone, `setTimestamp()` twice). That is
   the point of the engine. None of it appears in the design
   survey of production; if the staging run finds a formula that uses one of
   them, it shows as a DIFFERENT VALUE and must be decided: allowed (added to
   `Allowlist`, if harmless) or kept refused (added here, and the config fixed).

3. **Limits, so that one formula costs one empty cell at worst.** Under
   `eval()`, `str_pad('', 2000000000)` in a column ran out of memory, a fatal
   error: the whole page died. Now these give null:
   - `str_pad()` to more than 10,000 characters (`Interpreter::MOST_PADDING`;
     the configs pad lap numbers to 2 or 5);
   - a formula longer than 10,000 bytes (`Lexer::MOST_BYTES`; the longest in
     the seed is 2.1 KB; reading one takes about 2.5 KB of memory per byte);
   - more than 200 levels of brackets, signs in front or `? :`
     (`Parser::MOST_DEPTH`; real formulas stay under 10).

   Read formulas are kept for the request up to 200 KB of formula text, then
   the store starts again.

Not a difference in results, but in wording: a formula that is not valid PHP
gets SafeEngine's message (`expected "," or ")" but found end of the formula,
at character 12`) instead of PHP's (`syntax error, unexpected token ";"`). The
config check prints whichever engine is configured.

## The comparison: `scripts/formula-engine-compare.php`

For every prova and resultado of the database (or of `--events`), for every
team, it works every formula out with both engines and lists where they
differ, grouped by formula. It runs the site's own code, so each formula gets
the variables it really gets on the site:

- each prova: `Input::updateVars()` and `updatePontos()` for every team, with
  the totals as stored (as the results snapshots do), and, for a tournament
  prova, its seeding formulas as `juiz/torneio.php` runs them;
- each resultado: the results builder, as the public sees a finished event,
  and again with spoilers on when a column has a `val_spoilers`;
- formulas no team runs: once each, with no variables.

`eval()`'s answer is what flows on (into later columns, into the points), as
on the site. Both engines see the same fixed "now" in `time()` and `date()`
(`--now <unix time>`, default the start of the run), so the clock-driven
19SU "Status?" columns compare too. (`new DateTime('now')` without a
`setTimestamp()` still reads the real clock, in both.)

It only reads: every connection is switched to read-only, as in the results
snapshots. Formulas on which `eval()` kills PHP are found first, in throw-away
processes, so that they cannot end the run; each prova and resultado is then
compared in a process of its own, four at a time (`--jobs <n>`).

```
php scripts/formula-engine-compare.php [--events 19SU,26BR] [--jobs 8] [--now 1760000000]
```

The report:

```
Formula engine comparison (eval() and SafeEngine)
  17 events, 358 provas, 387 resultados; fixed now 2026-10-25 01:45:04 (1792903504); 9.1 s
  1,073 distinct formulas in 3,345 places, 79,223 evaluations (formula x team); 3 formulas no team runs were compared once, with no variables

DIFFERENT VALUES (a page would change; each must be fixed or listed as deliberate): 0 formulas

DELIBERATE: eval() kills PHP on these, SafeEngine gives null and the page goes on: 0 formulas

SAME VALUE, OTHER ERROR (no page changes; only the config check's wording would): 0 formulas

Result: no difference but the deliberate ones.
```

That is the dev seed. Each listed formula comes with where it is written, how
many of its evaluations differ, and up to three examples with the variables
it reads and both answers:

```
  formula: "strtoupper($NOME)"
    where:   98FE_OFF prova pontos.OFFPTS
    2 of 2 evaluations
    with {"NOME":"abc"}
      eval: "ABC"
      safe: Baja\Formula\Syntax\FormulaSyntaxError: function strtoupper() is not allowed in a formula: ...
```

Exit code 0: nothing differs but the deliberate ones. 1: something else
differs, or a process died (listed under PROCESSES THAT DIED). 2: it could
not run.

**The bar is zero DIFFERENT VALUES.** For each one: if SafeEngine is wrong,
fix it (and add a test to `tests/Unit/Formula/` comparing with `eval()`); if
it is a deliberate refusal, add it to the list above with the reason. SAME
VALUE, OTHER ERROR changes no page; read it anyway.

## On staging, against the copy of production

Production has 87 events (61 with results configs in the design survey), many
more than the seed, pre-2022 ones included. Run this before a site
that ran `eval()` gets this version. Paths assume the repository at `~/baja-sae-brasil-online`,
as in `server-migration.md`.

On the staging server, from the repository's `baja-infra/` folder, with a
fresh copy of production loaded:

```
# 0. Once: a read-only MySQL account for the tools (pick your own password).
docker compose exec mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE USER IF NOT EXISTS snapshot@\"%\" IDENTIFIED BY \"change-me\"; GRANT SELECT ON baja_resultados.* TO snapshot@\"%\";"'

# 1. The code with the engine (this branch, or develop once it is merged).
git fetch origin
git checkout feature/formula-engine
git pull
docker compose exec --user "$(id -u):$(id -g)" baja-app composer install --no-dev --no-interaction

# 2. The comparison, on every event. Exit code 0 = only deliberate differences.
docker compose exec --user "$(id -u):$(id -g)" -e PHPBB_DB_USER=snapshot -e PHPBB_DB_PASS=change-me \
    baja-app php scripts/formula-engine-compare.php --jobs 4 > ~/formula-engine-compare.txt
echo "exit code: $?"

# 3. Every results page, premiação and prova of every event, built with eval()...
EVENTS=$(docker compose exec -T mysql sh -c 'mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" baja_resultados -e "SELECT GROUP_CONCAT(evento_id ORDER BY evento_id) FROM evento"' 2>/dev/null)
docker compose exec --user "$(id -u):$(id -g)" -e PHPBB_DB_USER=snapshot -e PHPBB_DB_PASS=change-me -e FORMULA_ENGINE=eval \
    baja-app php scripts/results-snapshot.php --update --dir /tmp/formula-eval --events "$EVENTS"

# 4. ...and checked with the new engine. Exit code 0 = not one cell differs.
docker compose exec --user "$(id -u):$(id -g)" -e PHPBB_DB_USER=snapshot -e PHPBB_DB_PASS=change-me -e FORMULA_ENGINE=safe \
    baja-app php scripts/results-snapshot.php --check --dir /tmp/formula-eval --events "$EVENTS" > ~/formula-engine-snapshots.txt
echo "exit code: $?"

# 5. The unknown variables (and the rest of the config check), for the list of configs to fix.
docker compose exec --user "$(id -u):$(id -g)" -e PHPBB_DB_USER=snapshot -e PHPBB_DB_PASS=change-me \
    baja-app php scripts/check-results-configs.php > ~/results-config-report.txt
```

Things to keep in mind:

- Step 2 takes about a minute (the seed's 745 provas and resultados take 9 s
  with `--jobs 4`). It prints progress every 100.
- Steps 3 and 4 compare the two engines on the same code and the same data,
  so any difference is the engine's. `--events "$EVENTS"` names every event,
  finished or not (without it the snapshots only take finished ones; on the
  seed that is 636 snapshots, with every event named 765). That includes the
  events of every competition, AR, FA, FO, EQ and H2 as well as BR, SE, SU and
  NE: the tools take any code of two digits and two capitals or digits
  (BAJAAPP-74), so the list needs no filtering. The data must not
  change between them: on a static copy it does not.
- `/tmp/formula-eval` lives inside the `baja-app` container: do not recreate
  the container between steps 3 and 4.
- The reports and `/tmp/formula-eval` hold real team names and scores; treat
  them like the data they come from. They are not for committing.
- The formulas run with `eval()` here exactly as on the production site
  (every visit to a results page runs them), so nothing new runs on staging.

Send `~/formula-engine-compare.txt` and `~/formula-engine-snapshots.txt` back
to the ticket. Both must be clean, or every difference listed above with its
reason.

## Tests

```
docker compose exec baja-app vendor/bin/phpunit tests/Unit/Formula
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite formula-compare-db
docker compose exec --user "$(id -u):$(id -g)" -e FORMULA_ENGINE=eval baja-app php scripts/results-snapshot.php --check
```

- `tests/Unit/Formula/` (part of the `unit` suite): `GrammarTest` (each piece
  of syntax), `FunctionsTest` (each allowed function, the DateTime pattern,
  the clock), `LegacyFormulasTest` (production's broken formulas still give
  null; what `extract()` did; the fatal ones), `SecurityTest` (59 attacks,
  each refused before anything runs), `LimitsTest`, `ShadowEngineTest`,
  `EngineSettingTest`, `ParserTest`. All but the last three compare with
  `eval()` on the same input.
- `formula-compare-db`: the comparison on the seed finds nothing and writes
  nothing (`SeedComparisonTest`); on a made-up event, 98FE, it finds the two
  differences and the two fatal formulas it was given (`CompareFixtureTest`,
  which writes the event, so needs `BAJA_TEST_DB=1`).
- CI runs both, and `results-snapshot.php --check` a second time with
  `FORMULA_ENGINE=eval`: both engines publish the same results.

## Speed

`scripts/formula-engine-benchmark.php <resultado>` builds one resultado in
fresh processes, per engine: once cold, as a page does (no formula read
yet), then 20 times warm, and checks that every engine built the same table.
The engine's classes are loaded before timing, as php-fpm's opcache has them
ready on the site. Median of 9 runs, in ms, in the dev container:

| Resultado | eval cold | safe cold | shadow cold | eval warm | safe warm |
|---|---:|---:|---:|---:|---:|
| 26BR_GER (51 rows) | 4.1 | 3.6 | 5.8 | 2.9 | 1.6 |
| 24BR_DML (56 rows, the most formula runs) | 2.0 | 1.6 | 2.6 | 1.2 | 0.7 |

Reading a formula takes about 15 µs; `eval()` compiles one in about 2 µs but
compiles it again for every team, where SafeEngine reads it once per page.
