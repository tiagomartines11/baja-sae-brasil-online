# Volunteer robots

Made-up volunteers, and made-up people from HR, who use the volunteer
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
| `temporada` | test stack | Everybody signs up, HR decides about everybody and removes some photos, and those people return to correct what HR asked for |
| `popular --ate=inscritos` | test stack, staging | Everybody signs up and HR does half of its work. The rest is left for you to try |
| `abertura` | test stack, staging | Opening day: everybody arrives in a few minutes. The report also says how long each step took and how the server was |
| `limpar` | test stack, staging | Shows, and with `--apagar` deletes, everything the robots made, with the files of their photos. Also after a run that was interrupted |

On the test stack, three robots also create their forum account on the forum's
own page. On staging that page asks for a picture to be read, to keep robots
out, so there all accounts are made by phpBB's own function.

## What they know about the sign-up

Everything is read from what HR set up in that place. Where HR did not turn
something on, its rules are listed as not tested.

- **The photo.** Each robot sends its own, made by the computer: a drawing of a
  robot, never a face ([robos/foto.ts](robos/foto.ts)). The ten squares in the
  bottom of it are the robot's number, so a photo that ends up with somebody
  else is noticed. Some send none, a file that is not a photo, or one that is
  too small or too heavy; some change it later; HR removes a few. The curious
  try to open the photo of somebody else.
- **The rules.** Some press "enviar" without the tick.
- **Teams.** "Não", or "sim" with a text. HR reads only the second. Who changes
  from "sim" to "não" does wait for HR.
- **Course and school.** Some take a name from the suggestions, typed without
  accents; the others write their own. Some forget the school.
- **Food.** Those who answer write "comida do robo-NNN", so it is easy to find
  where it should not be. Nobody has a place yet, so nobody may read it.
- **Two events open at the same time.** `teste-robos` is for everybody, and
  `teste-robos-2`, 40 days later, only for who has not graduated. Some sign up
  for both and leave one. Some graduates try the one that is not for them.

On the test stack there is a third robot of HR, `robo-903`, who may read
sensitive answers, and finds none. On staging, next to real people's
answers, it does not exist. There the rule is checked by the other two, who
must be refused, and by what the database says was read.

What they do not try:

- the selection, the places and what comes after. That is PR #182;
- a second event on the same days as the first, which the system refuses;
- the page itself: the browser makes the photo smaller and turns it into a
  JPEG before sending. The robots send a PNG of about the same weight.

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

- Each photo keeps one of the site's 8 PHP processes busy for about 0.4 s. With
  300 people in 5 minutes on our computer, the way from arriving to signed up
  took 3.0 s of waiting with photos and 1.9 s without.
- The robots don't stop to read or type, so each one asks for more per minute
  than a person would. It is a harder day than the real one with as many people.
- They run on the server that they test, and weigh on it. The report says how
  much.
- On your own computer the times say little about staging: only a run there
  tells how staging would do.
- Two seconds or more for one in twenty is called slow. That is a warning, not
  a broken rule.

## Who the robots are

Volunteers are `robo-001` to `robo-900`; HR is `robo-901` to
`robo-903`. All have an address ending in `@robos.invalid`, where no e-mail can arrive.
Their events are `teste-robos` and `teste-robos-2`. The robots change nothing
outside these names.

`--semente` (seed) chooses the people. The same number gives the same people,
who take the same decisions, so that a problem can be repeated. What can still
change from one run to the next is the order in which they arrive.

HR's robots work much faster than people, and may reach the limit of requests
per minute. Then they wait, as a person would, and the report says how many
times.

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

## Cleaning, and the photos

Two files are kept on the server for each photo, outside the database.
`limpar` counts them, deletes the robots', and checks that none of theirs is
left and that none of the others disappeared.

Only the database knows whose a file is. So the files are deleted before the
rows are gone for good: if it stops half way, the rows are still there, and
cleaning again finishes it.

A file that belongs to nobody is never deleted here. `limpar` says how many
there are, and the system's daily command takes them away.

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
| [bastidores/](bastidores/) | "Backstage", in PHP: the refusals, the two events, HR's roles, the photos' files, the rules read from the database, the cleaning. Lent to the site's container during a run and removed afterwards |
| [forum/](forum/) | Makes and deletes the forum accounts, with phpBB's own functions |

## The profile

The registration is "Meu perfil" (BAJAAPP-135). Everything a volunteer does
with it is in [robos/cadastro.ts](robos/cadastro.ts), what they write in
[robos/perfil.ts](robos/perfil.ts), and what they do with the photo in
[robos/minha-foto.ts](robos/minha-foto.ts), so those are the files to change when it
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
[bastidores/Regras.php](bastidores/Regras.php) (the rules read from the
database; the others are at the top of [robos/diario.ts](robos/diario.ts)).

## The robots' own tests

```bash
baja-infra/tests/robos/bastidores/testes/rodar.sh
```

They use an empty database and an empty forum made for the occasion. They
check above all that the robots refuse when they should, and that cleaning
deletes what is theirs and nothing else. While they run there is one more MySQL
on your computer; it is removed at the end.
