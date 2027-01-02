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
| `temporada` | test stack, staging | The whole season: everybody signs up, HR decides about everybody, selects, publishes the result, and says who works where on each day. The volunteers come back at each step |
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
- **On file, and "é minha primeira vez".** A few are there twice, and HR says that
  the two are one person. The system must ask first, at the address of the old
  record: HR's robot looks that they are still two, the person opens the link
  and says "Sou eu", and only then they are one.
- **Course and school.** Some take a name from the suggestions, typed without
  accents; the others write their own. Some forget the school.
- **Food.** Those who answer write "comida do robo-NNN", so it is easy to find
  where it should not be. Of who has no place, nobody may read it.
- **Two events open at the same time.** `teste-robos` is for everybody, and
  `teste-robos-2`, 40 days later, only for who has not graduated. Some sign up
  for both and leave one. Some graduates try the one that is not for them.

On the test stack there is a third robot of HR, `robo-903`, who may read
sensitive answers, and finds none of who has no place. On staging, next to real
people's answers, it does not exist. There the rule is checked by the other two, who
must be refused, and by what the database says was read.

A fourth one, `robo-905`, is HR of a regional (BAJA_SU), and is also only on the test
stack. Half of the robots with something on record were at an event of that
regional. It must see exactly those, and is refused everything about the
others. What it says about somebody's answer about teams counts for all of BAJA
([robos/regional.ts](robos/regional.ts)).

What they do not try:

- a second event on the same days as the first, which the system refuses;
- the page itself: the browser makes the photo smaller and turns it into a
  JPEG before sending. The robots send a PNG of about the same weight.

## The selection, and who works where

Only in `temporada`. HR's two robots use the same pages as the real HR, never
the system's own code, so this part runs on staging too.

1. **HR chooses.** The demand of each day, a volunteer who leads one activity
   and writes its demand, the rules, two requests of head judges. They run the
   selection, disagree with some of it, and both approve. Then the demand
   changes, the approval no longer counts, and they do it again. Now everybody
   opens their own page, where nothing may have changed.
2. **The result.** It is published, and everybody reads their own.
3. **The volunteers answer.** Most of the selected confirm and answer what HR
   still asks (diet, shirt). Some give up. HR calls people from the waitlist,
   and for the last place the two of HR call different people at the same
   instant.
4. **Who works where.** The system's suggestions, the default activity for who
   is left, and the first sending. One person is not told, and must go on
   seeing nothing. Who has no place reads exactly the same as that person.
5. **The answers.** People press "Confirmar" or "Não posso em algum dia" on their
   own page, or tell HR by telephone, and then change their minds.
6. **Changes.** A swap, a move to an extra place (first without telling), a
   replacement, somebody taken out, somebody who gives up. One person confirms
   with a page that was open since before the change, and must be refused.
   HR also tries what must be refused, saves an old screen, and changes the same
   person twice at the same instant.
7. **Who leads an activity changes it too.** The volunteer of step 1 leads a second
   one now. Before the first sending they may move nobody. After it they move
   somebody and swap two people between their activities, while some of what HR
   changed was not sent yet. Then HR tells everybody, somebody confirms, and is moved:
   the answer must stay only when the day, the hours and the main activity are the
   same. They try what is somebody else's, and press at the same instant as HR. What they did must be on HR's list of
   changes and on theirs, and they get an e-mail about what HR changed there
   ([robos/lideranca.ts](robos/lideranca.ts)).
8. **Somebody who never signed up.** `robo-950` is in no list until HR looks for
   their CPF, finds nobody, and gives them a place, with a wrong address. HR
   corrects the address three times, all that a day allows, and the fourth must be
   refused. The wrong address is only told that it changed, and the link it got no
   longer works ([robos/endereco.ts](robos/endereco.ts)). At the right one they get
   a link and complete the registration themselves. HR also tries to include who is already
   there, who waits and whom it refused. Only one of the two HR robots has the
   role for this; the other must not even be able to search.
9. **The caterer.** `robo-904` has only the role "Lista da cozinha", and only on
   the robots' competition. HR's robots and a volunteer try to open the list,
   and the caterer tries what has people's names in it: all of them must be refused.
   In "Ver totais", HR's robots must read how many people answered about food, and
   not what; and the sizes of the shirts all the same.
10. **During the event.** The robots' event begins on the day of the run, so two
   people change places in the middle of the work.

Every change is tried first without saving, as the page does, and after each
one the robots compare the whole board: nobody in two places, only the people
of that change moved, and only they were told. Who was told opens their own
page, which must say the same as HR's list, and show the WhatsApp group of the
activities they have and of no other. The links are invented.

Everything HR writes for itself starts with `NOTA-INTERNA-DO-RH`. It is looked
for in everything a volunteer receives, e-mails included. What HR writes *to*
a person has that person's account in it, so it would be noticed anywhere else.

**The caterer's numbers** are compared four times: before the first sending,
with everybody in their places, after HR gave names to what people
wrote, and at the end. The robots count again by themselves
([robos/comida.ts](robos/comida.ts)), from what each one answered and the days on
which HR's board has them, and every number must be the same. One option of the form
is ticked by one person only, because a number 1 is the easiest to lose. The
list may not have anybody's name, or what they wrote.

To give a name to what somebody wrote, one has to read it. Only `robo-903` may,
so that part is only tried on the test stack. On staging these people stay
under "ainda sem nome", and must be counted there.

**Only robots.** A selection is about everybody who signed up, and publishing
sends each of them an e-mail. Before each step that reaches people, HR's robots
read who is there. If one name is not in their own list, they stop, without
saying whose it is.

What this part does not try:

- the draw between two equal people giving the same result twice: HR has no page
  for it;
- changes during the event in the last half hour of a day, or the first ten
  minutes: the hours would fall on another day, and the step is left out.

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
`robo-903`, the caterer is `robo-904`, and HR of the regional is `robo-905`. All have an address ending in
`@robos.invalid`, where no e-mail can arrive.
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
- `VOLUNTARIO_EMAIL_PERMITIDOS` contains `@robos.invalid`, and not `*`, which
  would be everybody. Empty is nobody, so not the robots either.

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

A few type the CPF of another robot, which is a valid number. HR checks it
with the one it belongs to, and the other is asked for their own.

## Where to start reading

Good places: [robos/pessoas.ts](robos/pessoas.ts) (who the
people are), [robos/voluntario.ts](robos/voluntario.ts) (what they do) and
[bastidores/Regras.php](bastidores/Regras.php) (the rules read from the
database; the others are at the top of [robos/diario.ts](robos/diario.ts)).
What comes after the sign-ups begins in [robos/temporada.ts](robos/temporada.ts),
which only says the order. The selection is in
[robos/selecao.ts](robos/selecao.ts), and who works where in
[robos/alocacao.ts](robos/alocacao.ts) (HR) and
[robos/lideranca.ts](robos/lideranca.ts) (who leads an activity).

## The robots' own tests

```bash
baja-infra/tests/robos/bastidores/testes/rodar.sh
```

They use an empty database and an empty forum made for the occasion. They
check above all that the robots refuse when they should, and that cleaning
deletes what is theirs and nothing else. While they run there is one more MySQL
on your computer; it is removed at the end.
