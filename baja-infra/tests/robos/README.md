# Volunteer robots

Made-up volunteers, and two made-up people from HR, who use the volunteer
system as real people do: they log in through the forum and send the same
requests the app's pages send. At the end a one-page report, in Portuguese,
says which of the system's rules held and which did not.

They run in two places only: a test stack on your own computer, and staging.
They refuse to run in production.

## On your computer

You need Docker and nothing else.

```bash
cd baja-infra/tests/robos
./robos.sh teste pilha up                  # once: builds and starts the test stack
./robos.sh teste conferir                  # may they run here? changes nothing
./robos.sh teste temporada --quantos=20    # a small season
./robos.sh teste limpar                    # shows what the robots left
./robos.sh teste limpar --apagar           # deletes it
./robos.sh teste pilha down                # deletes the test stack and its data
```

`./robos.sh` alone shows every option. Reports are kept in `relatorios/`,
which git ignores.

Only one such stack fits on a computer, because it uses staging's own network
numbers.

## The four things they do

| Command | Where | What happens |
| --- | --- | --- |
| `temporada` | test stack | Everybody signs up, HR decides about everybody, and those HR sent back return to correct. Then the selection, its result and the waiting list |
| `popular --ate=inscritos` | test stack, staging | Everybody signs up and HR does half of its work. The rest is left for you to try |
| `abertura` | test stack, staging | Opening day: everybody arrives in a few minutes. The report also says how long each step took and how the server was |
| `limpar` | test stack, staging | Shows, and with `--apagar` deletes, everything the robots made. Also after a run that was interrupted |

On the test stack, three robots also create their forum account on the forum's
own page. On staging that page asks for a picture to be read, to keep robots
out, so there all accounts are made by phpBB's own function.

## The selection

After HR has looked at everybody, a season goes on:

1. HR writes how many people each day needs and the rules, and the leader of
   an activity writes that activity's part. Chiefs ask for people by name.
2. The selection runs, and two people of HR approve it. Before that, the robots
   try what must be refused: approving with somebody undecided, approving
   twice alone, publishing after the demand changed.
3. **Everybody reads their own page, and nobody may notice anything.**
4. HR publishes, and everybody reads their own result.
5. One in five of the selected gives up. HR calls people from the waiting
   list, also two people of HR for the last place at the same instant.

**HR's side of this does not go through the site.** The site has no addresses
for it yet (BAJAAPP-131), so [bastidores/Selecao.php](bastidores/Selecao.php)
calls the system's services directly. It is the only file that does so, and the
one to replace when BAJAAPP-131 is ready. What volunteers do and read goes
through the site as always.

What to know:

- Only on the test stack. On staging, `selecao` refuses to run.
- **The same seed does not select the same people twice.** The system draws lots
  with a random code that each person gets when they are created. That the draw
  repeats itself with the same data is checked inside each run.
- Nobody confirms their place, because the site has no address for that yet.
- With 20 robots the event may not fill up. The two rules about the last place
  and the full event are then listed as not tested. From about 100 they are.

## Opening day

```bash
./robos.sh teste abertura --quantos=300 --minutos=5
```

`--minutos` is the time in which they all arrive, from 1 to 60. Most come at
the start, as when the news goes out: half of them in the first quarter of the
time. Unlike in the other modes, **nobody waits for anybody**, so a site that
cannot keep up gets fuller and fuller, as it would with real people.

Each one also loads the pages and their files, as a browser does. The limits
of requests per address and per person stay on. HR does nothing that day.

If more than half of the last twenty to finish had to give up, nobody else
arrives: the site is already down, and the report says so.

What to know when reading the times:

- The robots don't stop to read or type, so each one asks for more per minute
  than a person would. It is a harder day than the real one with as many people.
- They run on the server that they test, and weigh on it. The report says how
  much.
- On your own computer the times say little about staging: only a run there
  tells how staging would do.
- Two seconds or more for one in twenty is called slow. That is a warning, not
  a broken rule.

## Who the robots are

Volunteers are `robo-001` to `robo-900`; HR is `robo-901` and `robo-902`. All
have an address ending in `@robos.invalid`, where no e-mail can arrive. Their
event is `teste-robos`. The robots change nothing outside these names.

`--semente` (seed) chooses the people. The same number gives the same people,
who take the same decisions, so that a problem can be repeated. What can still
change from one run to the next is the order in which they arrive, and who is
selected.

## When they refuse

On staging, follow [RUNBOOK.md](RUNBOOK.md).

Before every command, `robos.sh` checks the server. Everything below must be
right; what it cannot find out counts as wrong.

- The mark `ROBOS_PERMITIDOS`, which only staging and the test stack have, and
  which must be the place you typed.
- The site's domain, the forum's domain, `ENV` and the way nginx listens
  (`LISTEN_MODE`) are the ones of that place. `ENV` is `prod` on staging too,
  so it is the other ones that tell staging from production.
- E-mails, the site's and the forum's, go to Mailpit; Mailpit answers, and
  does not pass them on to another server.
- `VOLUNTARIO_EMAIL_PERMITIDOS` is filled in and contains `@robos.invalid`.

On staging it also refuses if no sign-up form was ever loaded, because it
copies the newest one. On the test stack it uses the repository's example.

## Reading the report

It starts with ✅ (every rule that was tested held) or ❌. The number after a
rule is how many times it was tested. A rule that nobody got to test is listed
apart, and is not a success. "Surpresas" are things the robots did not expect:
a defect of the system, or of the robots.

Robots appear by account only. The report has no name, address or CPF, not
even an invented one, so it can be forwarded.

`robos.sh` ends with an error when a rule broke or something was a surprise;
that is what CI looks at.

## How it is organised

| Folder | What it is |
| --- | --- |
| [robos.sh](robos.sh) | The only command you type |
| [robos/](robos/) | The robots, in TypeScript. They reach the site only from outside, and have no database password |
| [bastidores/](bastidores/) | "Backstage", in PHP: the refusals, the event, HR's role, the rules read from the database, the cleaning. Lent to the site's container during a run and removed afterwards |
| [forum/](forum/) | Makes and deletes the forum accounts, with phpBB's own functions |

## The profile

The registration is "Meu perfil" (BAJAAPP-135). Everything a volunteer does
with it is in [robos/cadastro.ts](robos/cadastro.ts), and what they write in
[robos/perfil.ts](robos/perfil.ts), so those are the files to change when it
changes. On HR's side, look at [robos/rh.ts](robos/rh.ts),
[bastidores/Preparo.php](bastidores/Preparo.php) and
[bastidores/Regras.php](bastidores/Regras.php).

The profile refuses names with digits, so the robots' have the number in
words: `robo-012` is "… Zero Um Dois".

## What they type wrong

Some robots type a wrong CPF, phone or e-mail before the right one, and some
have a wrong phone on file from an "old spreadsheet". The right ones are also
written in different ways, with and without dots, dashes, spaces and +55. The list is
in [robos/errados.ts](robos/errados.ts). None of the wrong e-mails has a domain
that could exist, so `gmial.com` is not there.

## Where to start reading

Good places: [robos/pessoas.ts](robos/pessoas.ts) (who the
people are), [robos/voluntario.ts](robos/voluntario.ts) (what they do) and
[bastidores/Regras.php](bastidores/Regras.php) (the rules; those about places
are in [bastidores/RegrasDaSelecao.php](bastidores/RegrasDaSelecao.php)).

## The robots' own tests

```bash
baja-infra/tests/robos/bastidores/testes/rodar.sh
```

They use an empty database and an empty forum made for the occasion. They
check above all that the robots refuse when they should, and that cleaning
deletes what is theirs and nothing else. While they run there is one more MySQL
on your computer; it is removed at the end.
