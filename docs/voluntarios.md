# Volunteers

Who the volunteers are, what they did, and how last seasons' spreadsheets get
into the system, and how they sign up for the next one (BAJAAPP-119). There
are no screens here: this is the data, the rules and the command-line tools.
The volunteers' pages are BAJAAPP-120, and HR's pages for the selection
BAJAAPP-131. Moving people between places during the event comes in stage 4.

- [The model](#the-model)
- [Who may see what](#who-may-see-what)
- [CPFs](#cpfs)
- [Deploying](#deploying)
- [Files and the container](#files-and-the-container)
- [Setting up a program](#setting-up-a-program)
- [Registration and approval](#registration-and-approval)
- [Sign-up](#sign-up)
- [Choosing who comes](#choosing-who-comes)
- [The result of a round](#the-result-of-a-round)
- [Writing a form](#writing-a-form)
- [After selection: the items](#after-selection-the-items)
- [E-mails](#e-mails)
- [How long things are kept](#how-long-things-are-kept)
- [The record of every change](#the-record-of-every-change)
- [Runbook: the e-mail service](#runbook-the-e-mail-service)
- [Runbook: the scheduled commands](#runbook-the-scheduled-commands)
- [Imports](#imports)
- [Two records of one person](#two-records-of-one-person)
- [Erasing a person](#erasing-a-person)
- [For developers](#for-developers)

## The model

**A person** (`pessoa`) is one permanent record, shared by every program. A
person does not need a login, and creating one never creates a login. From a
person hang, each with its dates: rank, standing, credentials, committee
seats, ties to teams, education and areas of expertise. What they answered
about teams, and what HR decided about it, is
[apart](#relations-with-teams). An area that is not in our list (`area_atuacao`)
is a text on the person, `outras_areas`, in their own words. It never goes into
the list.

- **Rank** (`cargo`) belongs to a program: Comissário, Assessor Técnico, Juiz.
  Each program has its own list. Two of them may be marked as the first rank
  of a student and of a graduate. The system suggests it, HR decides.
- **Committee** (`comite`) is not a rank: it is an appointment, a seat with a
  first and a last day. Somebody may have a rank and a seat.
- **Standing** is one of `probatorio`, `regular`, `observacao`, `suspenso`,
  per program, always with a reason. Somebody nobody ever wrote about is
  regular. Nothing is overwritten: the one that counts on a day is the newest
  that had started and not expired.

**"Comitê" at an event.** Whoever has a seat, on the first day of the round, in
a committee of the event's own program is shown and counted as "Comitê" in the
place of their rank. A seat in the national committee counts at the national
event only, and a seat in a regional one only at that regional's events. For
example, a Juiz of the national committee is "Comitê" at the national event
and "Juiz" at a regional one. A round with no event yet goes by the program of
its campaign. The rule is in one class, `Papel`. It never counts as a rank: a
line of the demand asks for Comitê, or for a rank ("Demand", below). The list of
ranks refuses one called "Comitê".

**Activities** come in two layers:

- the **catalogue** of a program is permanent, so experience carries over from
  one year to the next;
- the **activities of a round** are picked from the catalogue, or copied from
  an earlier round. Each may point at a prova or a queue.

Both are trees of any depth: Projeto, then Dinâmico, then Suspensão. Worked
on Suspensão? That is experience in Dinâmico and in Projeto too. It never
counts the other way.

A list also serves the programs under it: BAJA's catalogue is BAJA_SU's too.

**A campaign** ("Nacional 2027") has **rounds**: each report round, and the
event itself. A round can exist, with its dates and activities, before its
event is created in the system. The event is linked later. Until then, its
activities cannot point at a prova or a queue.

**History** (`voluntario_historico`) says who did what, at which event and on
which day, and how sure we are:

| Certainty | Meaning |
|---|---|
| `declarado` | the volunteer said so |
| `alocado` | our records say they were assigned, but nobody checked |
| `confirmado` | it was recorded at the event |

Whoever uses history must say which of these they accept. History is **never
edited**, and MySQL itself refuses it. A correction is a new row that replaces
the wrong one, with a reason, and both stay.

Experience is counted in events: three jobs at one event are one event.
Someone recorded as absent, or who did not deliver the report, gets no
experience for it, even if our records say they were assigned.

`alocado` and `confirmado` are written from [the allocation](#the-allocation-who-does-what)
and [who came](#who-came-day-by-day), when HR asks for it after the round.

## Who may see what

| Permission | Allows | Who has it |
|---|---|---|
| `voluntario.manage` | seeing and preparing the volunteers of a program or event, imports. It includes `voluntario.read` | platform_admin, program_manager, volunteer_manager, volunteer_hr |
| `voluntario.read` | [seeing HR's pages, and changing nothing](#who-only-reads) | volunteer_reader, and everybody with `voluntario.manage` |
| `voluntario.demand` | how many people an activity needs, and who is counted there | platform_admin, program_manager, volunteer_manager, volunteer_hr, and activity_leader on one activity and those below it |
| `voluntario.approve` | the decisions: registrations, relations with teams, candidates, two records of one person, the e-mail of somebody with no forum account, publishing a result | platform_admin, volunteer_hr |
| `voluntario.include_late` | [give a place to somebody who never signed up](#somebody-who-never-signed-up), together with `voluntario.manage` | platform_admin, volunteer_late_includer |
| `voluntario.read_cpf` | one person's full CPF | platform_admin, volunteer_cpf_reader |
| `voluntario.read_kitchen` | [the caterer's list](#the-kitchen): every food restriction with its number for each day, without people's names | platform_admin, volunteer_kitchen_reader |
| `voluntario.read_sensitive` | why a standing changed, dietary restrictions with people's names, and giving them names for the kitchen | platform_admin, volunteer_sensitive_reader |

The three readers are system roles: only a platform admin can give them. A
program manager who has one cannot pass it on.

`volunteer_late_includer` ("Inclusão de última hora") is not one, and no HR role
has its permission. A platform admin gives it first. After that the normal rule
counts: whoever has it, and may give roles in that program, may pass it on.

People are shared by all programs, so a permission reaches a person through a
**tie**: a sign-up, history, a rank, a standing, a seat or a credential in that
program or in one below it. Whoever manages AERO does not see a person who
only has a tie to BAJA. History also ties the person to the event where they
worked. A rank, a seat or a credential is a tie to the program that owns the
list it comes from: Juiz from BAJA's list is a tie to BAJA, not to BAJA_SU.
A person with no tie at all is seen only by who holds
the permission in every program. One class answers this for every list, page and
action, `AcessoPessoa`.

A sign-up is a tie from the moment it is sent until it is withdrawn. A line of
the history is one while it stands: not after it was annulled, or corrected to
another event.

### HR of a regional

BAJA keeps one registration for each person, for the national event and the
regionals. HR of a regional, for example of BAJA_SU, has the pages "Cadastros"
and "Repetidos" too, about the people with a tie to that regional: they sent a
sign-up to one of its events, or worked at one. When the tie ends, the regional
no longer sees the person. What it decided stays in the record of changes.

| HR of a regional | Only HR of BAJA |
|---|---|
| asks for information, approves and refuses a registration that waits. **It counts for all of Baja**, and the page says so before confirming | opens a decided registration again |
| approves with the rank the education suggests, or the one the person already has | chooses a rank |
| asks the person for the education when there is none on file ("Pedir a formação", with the text ready) | decides about whoever an [old spreadsheet](#registration-and-approval) suggests a rank for |
| evaluates an answer about [teams](#relations-with-teams) | changes a standing, and reads why it was changed |
| corrects the history of its own events, and reads the rest | corrects any line |
| checks an identity or a new name, changes a photo or takes it away, corrects an old e-mail | |
| sees two records that may be one person, and decides, when it reaches both | decides about the other pairs |

Whoever an old spreadsheet suggests a rank for cannot be approved by a regional.
HR of BAJA finds them in "Precisa de atenção", as "Espera o cargo, e um regional
não pode decidir", once they sent their registration.

Whoever only reads the volunteers of a regional sees the same people, and
decides nothing.

**E-mails and phones for a spreadsheet** need `voluntario.manage`, and who
took them is written down in `pessoa_acesso_restrito`, one line for each person.

### Who only reads

SAE's staff have the role `volunteer_reader`, "Consulta de voluntários", on a
program. They open HR's pages, and the line "Você está só consultando" is at the
top of each.

| They see | They don't |
|---|---|
| the registrations, each person's page, photos, phones and e-mails, with the WhatsApp button | CPFs, not even that there is one |
| who signed up, the dates of an event and its counts | what people answered about food, not even in totals: only how many answered and how many are missing |
| the demand, who leads each activity (name, phone and e-mail), the selection, the result, the waitlist | the reasons and notes HR writes for itself, and head judges' requests |
| who does what, and who came | links that let somebody in: WhatsApp groups, and the ones to complete a registration |
| what each person still has to do, and the totals | "Preparar", "Repetidos", the settings and the rules of a selection, "Avisos", "Depois do evento", the spreadsheet |

- **The server doesn't send what is not for them.** The page only follows. In
  the API, `Baja\Api\App\Hr\Shown` says what each answer may have. A field that
  is not for them is null.
- When somebody was refused or is waiting, they read what the person reads, not
  HR's reason.
- **They see a result before it is published, as HR does.** From the moment HR
  approves the selection, "Selecionado" is in the lists, beside a phone. So
  every page that shows such a result tells them "Este resultado ainda não foi
  publicado. Não avise ninguém.": the selection, "Publicação", "Pessoas da
  rodada", "Inscrições" and the person's page. In the API it is
  `is_unpublished`, from `Publicacao::falta()`. A page that starts to show
  somebody's result needs the same line: `Unpublished.svelte`.
- The kitchen's list is apart, with its own role.
- HR may give this role itself: it is not a system role. It is given on a
  program, never on a single event.
- It goes together with others. Somebody who also leads an activity marks who
  came to it, and has "Atividades que lidero" as any leader.

**To change something in HR's pages:** a service that only shows asks for
`Permission::VOLUNTARIO_READ`, and one that changes asks for
`VOLUNTARIO_MANAGE`. The same goes for the endpoint. One that saves can't be
opened to `voluntario.read`: `Endpoint` refuses to be created. The exceptions
are the searches that are a POST because a name must not be in an address, and
they are listed in `Baja\Api\App\ReadingPosts`. `ReaderTest` goes through every
endpoint of HR. **A new one fails there until you write in which of its three
lists it belongs**: what the reader sees, what is empty for them, what refuses
them.

## CPFs

Optional, in a table apart, encrypted. `Baja\Pessoa\CofreCpf` is the only code
that touches it. Reading a full CPF needs the permission and a purpose, and
is written down in `pessoa_acesso_restrito`. Searching by CPF shows nobody's.

**A number that somebody typed proves nothing until HR checks it** with a
document ("Conferir identidade", on the person's page). One wrong digit can be
somebody else's number. So:

| The number | Who has it | What it stops |
|---|---|---|
| nobody checked it | everybody who typed it. HR sees them together in "Repetidos", with "ninguém conferiu" | nothing: each of them can be approved, chosen and given a place |
| HR checked it with one person | only that person. Everybody else who had it loses it, and their profile asks: "Confira o número no documento e escreva o seu CPF de novo." | whoever types it **after** that is not approved until they give their own |

- The person is never told that somebody else has the number, before or after.
- **Typing another number undoes the check**, whatever that number is, and
  typing the first one again does not bring it back. Only HR checks it again.
- A person can write their CPF 5 times in an hour. What HR or an import writes
  does not count.
- Whoever is asked again gets the e-mail `cadastro_novidade`, one for each time.
  It says only that there is news, and its link opens "Voluntários", which says
  "Falta o seu CPF" and leads to the profile. HR sees them in the list of
  registrations as "Pedimos para escrever de novo".
- No e-mail goes to somebody who never sent a registration or has no address on
  file, nor to the people that the migration `1798775200` marks. Without that
  text on the server, the check goes on and no e-mail goes.

The keys come from `STORAGE_ENCRYPTION_KEY`. Without it, or with a different
one, CPFs are unavailable and everything else works. **If that key is lost,
the CPFs are lost**: people have to give them again.

## Deploying

1. Check that `STORAGE_ENCRYPTION_KEY` is set in the `.env`. This prints
   `ok`, never the key:

   ```
   docker compose exec -T baja-app php -r 'echo strlen(base64_decode((string) getenv("STORAGE_ENCRYPTION_KEY"), true)) === 32 ? "ok\n" : "MISSING\n";'
   ```

2. **An administrator step, before migrating.** Two tables have triggers, which
   stop anybody from changing the past. MySQL refuses to let the application's
   account create one (error 1419) unless this is on. In the folder with
   `docker-compose.yml`:

   ```
   docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SET GLOBAL log_bin_trust_function_creators = 1; SELECT @@GLOBAL.log_bin_trust_function_creators AS ligado"'
   ```

   Expected (a warning about the password on the command line is normal):

   ```
   ligado
   1
   ```

   **Also on a server that already has the volunteers' tables, such as
   staging**: `1798770200` has a trigger too.

3. Run the migrations as usual, `./propel migration:migrate`. Expected, at the
   end: `Migration complete. No further migration to execute.`

   **With the app's own, in one release.** The app's migrations (`1798800000` to
   `1799600100`) run in the same command, after these. So everything their
   runbooks ask for comes before step 2, above all that no queue is open and
   its two questions ([filas.md](filas.md#runbook)). The new code goes right
   after step 5. Where those runbooks expect only their own migration in the
   list, all of them are there. On a server that already has the app's,
   such as staging, only these run. The final tables are the same.

   | Migrations | For | Trigger |
   |---|---|---|
   | `1798400000` to `1798400200` | people and history | yes |
   | `1798500000` | sign-up | |
   | `1798600000` to `1798600200` | registration and approval | |
   | `1798650000` to `1798650200` | the profile | |
   | `1798700000` to `1798700300` | the selection | |
   | `1798750000` and `1798750100` | the allocation | |
   | `1798770000` and `1798770100` | the fixes after the first test | |
   | `1798770200` | the record of every change | yes |
   | `1798770300` | the default activity of a day | |
   | `1798770400` | a place somebody leaves in the middle of a day | |
   | `1798770450` | the message to a person, with their activities | |
   | `1798770500` | including somebody who never signed up | |
   | `1798770600` | the names for the kitchen | |
   | `1798771000` | setting up an event on screen | |
   | `1798772000` | who came to work, day by day | |
   | `1798772100` | the role that only reads | |
   | `1798773000` | which one, for "Outra atividade" | |
   | `1798773001` | which e-mail goes first, and whether the service runs | |
   | `1798773002` | the limit of e-mails in a day | |
   | `1798775000` | the address on a record: who brought it, and its corrections | |
   | `1798775100` | two records that wait for the person to say they are one | |
   | `1798775200` | which CPFs HR checked | |
   | `1799710000` | areas of expertise in the person's own words. Only adds an empty column: the code from before it goes on working | |
   | `1799720000` | HR may put another photo in the place of a person's. Only adds an empty column: the code from before it goes on working | |

4. Turn it off again. The same command with `0`:

   ```
   docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "SET GLOBAL log_bin_trust_function_creators = 0; SELECT @@GLOBAL.log_bin_trust_function_creators AS ligado"'
   ```

   Expected: `ligado`, then `0`.

5. Check that the last trigger is there:

   ```
   docker compose exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" baja_resultados -e "SHOW TRIGGERS LIKE \"voluntario_registro\"\G"'
   ```

   Expected: `Trigger: voluntario_registro_no_update`, and other lines. Nothing
   printed: it is missing.

**If step 2 was forgotten**, the migration stops with `Failed to execute SQL
"CREATE TRIGGER ...` and `General error: 1419 You do not have the SUPER
privilege`. Nothing is lost: do step 2 and migrate again. It goes on from where
it stopped. Do not leave it there:

- stopped at `1798400100`: every command says that the author has no permission,
  because the permissions come with a later migration;
- stopped at `1798770200`: everything works, but a row of the record could be
  changed.

**On a test server with real data**, set `VOLUNTARIO_EMAIL_PERMITIDOS` in the
`.env` before anything else: see [E-mails](#e-mails).

## Files and the container

The commands run inside the `baja-app` container, which does not see the
server's folders. The files have personal data, so they go into a folder that
only root reads, and are deleted at the end. On the server, from `baja-infra/`:

```
docker compose exec baja-app mkdir -m 700 /tmp/vol
docker compose cp ./mapa.json     baja-app:/tmp/vol/
docker compose cp ./planilha.csv  baja-app:/tmp/vol/

# to read the details, and to give the decisions back:
docker compose cp baja-app:/tmp/vol/detalhes-1.csv ./
docker compose cp ./decisoes.csv  baja-app:/tmp/vol/

# at the end, and delete your own copies too:
docker compose exec baja-app rm -rf /tmp/vol
```

## Setting up an event on screen

Next year's event is made from this year's, on the page **Preparar** of HR's
pages (`/gestao/voluntarios/preparar`), without a file.

**An event is what HR calls one**, "Nacional 2028": all its sign-ups (campaigns)
and all the parts of each (rounds), together. Campaigns are one event when they
have the same `evento_nome`. Without that name, when their rounds are linked to
the same event of the site.

### Copying an event

"Novo evento a partir deste" fills in everything from last time, and HR corrects
it. All the dates move by the same number of days as the first day of the
competition, 364 days at first, so that a Thursday stays a Thursday.

| Comes along | Does not |
|---|---|
| who each campaign is for, the privacy notice, the e-mails of the campaign | anybody who signed up, or was let in by HR |
| a copy of each form | what people answered |
| the activities: names, notes, and the role each one asks for in the judge area | the leaders, and the WhatsApp groups |
| the items asked after the selection, with new deadlines | who did them |
| the hours of a normal day, the limit, how many approve, the default activity of each day | the requests of head judges |
| the rules of the selection, **as a draft**: HR has to read and publish them | the selection and the allocation |
| the open lines of the demand, if HR leaves "Trazer também a demanda" ticked | the closed ones |

- **All of it is created, or nothing is.** It starts as a draft, which only HR sees.
- **The forms are copied, not shared.** A new text for next year is a new version of
  a form, and must not change the form of an event whose sign-up is open.
- **What was on the second day is on the second day again.** When the new event is
  shorter, what was on the missing days stays behind, and HR is told how much.
- The page does not make the first event of a program. That still comes from a file,
  as do the program's lists and the questions of a form.

### The event of the site, with its provas and queues

HR links a round to its event once it exists on the site. The activities are then
connected **by themselves** to the prova or queue with the same code as last time,
and HR reads which ones were not found. That matters for the judge area: a role
given for an activity without a prova is valid in the whole event. When a prova is
created later, linking the same event again finds it.

### Changing it, and who may

| | in draft | once sign-up was opened |
|---|---|---|
| dates, deadlines, names, activities, items, the e-mails of the event | who manages volunteers | who decides (`voluntario.approve`) |
| opening and closing; a text people accept; an e-mail every event uses | who decides | who decides |

- **HR reads what a change does before saving it**, and what was read is what is saved.
  When something changed meanwhile, nothing is saved and HR reads it again.
- **A day may always be added**, also after the result is out. One is taken away only
  when nobody works on it and no open line of the demand asks for people there.
  People who only said they could come that day do not hold it: HR reads how many.
- **While nobody signed up, the demand moves with the event**: what was on the second
  day stays on the second day. After that, people said which days they can work, and
  it stays where it is.
- **An activity leaves** only when nobody chose, leads or worked in it, and the demand
  asks for nobody there.
- **An item may be added after the result is out**, a hotel for example. Its kind, its
  form and its document never change: HR switches it off and adds another.

### The texts and the e-mails

An e-mail is the event's own or, without one, the program's. The preview fills it in
with an invented person, and a field that does not exist (`{nmoe}`) is refused there.

**A text somebody accepted never changes.** Correcting it makes a new version, and HR
says where it starts to apply. Whoever accepted the old one stays with it.

### Opening the sign-up

"Preparar" shows two lists for each sign-up. **"Falta para abrir"** has the same checks
as the file, and stops the opening. **"Vale conferir"** does not: no "Confirmar presença"
or no event of the site (the selection will not run), or a text that still says last
year. Before `abre_em`, an open campaign waits, and starts by itself on that day. One
that closed by its date opens again with a later date. After the result is published
it does not open again.

### Still only in the file

The questions of a form, the lists of the program, connecting an activity to a prova
with another code, and removing an event made by mistake. The file goes on working for
everything else too.

## Setting up a program

A program's lists, and its first event, come from a JSON file. Copy
[`cadastro-base.json`](../baja-php/scripts/voluntarios-exemplos/cadastro-base.json),
change it, and put it in the container as above.

```
docker compose exec baja-app php scripts/voluntarios-cadastro-base.php \
    --arquivo=/tmp/vol/cadastro.json --autor=<your username>
```

This only simulates. Add `--gravar` to write. Loading a file again changes
nothing. Changing a name in it and loading again changes the name. People who were
already told their activities go on reading the old name of an activity, so the
command says how many HR has to tell, and where. The `codigo` of
each item never changes, and nothing is ever deleted: use `"ativo": false`.

To link a round to its event once it exists, HR [chooses it on
screen](#the-event-of-the-site-with-its-provas-and-queues). It can also be in the file: add `"evento": "27BR"` to the round and
load it again. Once the result is published, only the file can change it.

An activity with `"pede_qual": true`, such as "Outra atividade", asks "Qual?" when
somebody puts it in their experience: a text of up to 100 letters, which they
have to write and HR reads. Take the key out and it asks no more; what was
written stays.

`cursos` are the courses suggested to whoever writes their education. Each has
`codigo` and `nome`, and may have `siglas`, short names nobody could guess from the
name: `["ADS"]`. The initials and the beginnings of the words are found without
them. A course that is not in the list is accepted. There is no list of schools to
write: the schools of the teams of every event are suggested, as they were
written there, with the short name (`Escola Curto`) of the team's page.

Forms, texts, e-mails and items go in the same way, in the same file or in
another one: copy
[`inscricao.json`](../baja-php/scripts/voluntarios-exemplos/inscricao.json).
A campaign receives sign-ups when its `estado` is `aberta` **and** the time is
between `abre_em` and `fecha_em`. So it can be set to `aberta` days before.
If something is still missing (an e-mail text, an open round, the program's
privacy notice), loading the file is refused, with the list of what is missing.

Three keys of a campaign are optional:

| Key | What it says |
|---|---|
| `publico` | who it is for: `todos` (everybody, and the default), `nao_formados` or `formados`. See [Who a campaign is for](#who-a-campaign-is-for) |
| `evento_nome` | which event it is part of, for HR: "Nacional 2027". Campaigns with the same one are shown together |
| `emails` | texts for this campaign only: `convite`, `inscricao_recebida` or `lembrete`. One that is not here is the program's |

`cadastro` says how the program registers its volunteers, for all its
campaigns and for the programs under it:

| Key | What it says |
|---|---|
| `privacidade` | the text with the address and version of SAE's policy, shown before somebody saves for the first time |
| `contas_confirmadas_desde` | forum accounts made before this day use the link: see [below](#sign-up) |
| `regras` | optional: the rules for volunteers, which people must accept to send their registration. It is the code of one of the `textos`, which needs a `corpo` and an `endereco` |
| `foto` | optional: `obrigatoria` (nobody sends their registration without a photo) or `opcional`. Without this key no photo is asked for. See [Photos](#photos) |

A file that opens a campaign is checked as a whole: if one part is refused,
nothing in it is written.

## Photos

A volunteer sends one photo, in the profile. We keep it square, in two sizes: up
to 1200 px, about 250 KB, and 256 px for lists, about 20 KB. The file they sent
is not kept, and neither is what the phone had written in it, such as the place.
The page makes the photo smaller before sending it: 700 KB at most, because a
whole request has up to 1 MB. The server takes up to 4 megapixels. At most two are opened at the same moment, and the
others wait for some seconds.

**Who sees it:** the person; HR; and, once the result is published and until the
event's last day, whoever has a place in the same event now. The browser always
asks the API, which checks this every time. nginx does not see the folder.

**When it is required.** Nobody sends their registration without one. It does not
stop a sign-up, and whoever was approved before stays approved.

**HR may remove one,** with a reason that the person reads. The page then asks for
another. No e-mail is sent, and nothing else changes.

**HR may change one,** or put one where there is none, on the person's page:
"Trocar a foto". It is a file, a picture taken with the phone, or the photo that
is there, cut again. The rules are the same as when the person sends it, and it
needs `voluntario.approve`. HR gives a reason. The person reads it in the profile
and on `/voluntarios`, beside the new photo, and gets the e-mail
`cadastro_novidade`, which says only that there is news. They may send another
one, and then the reason is not shown any more. Their registration, sign-ups and
place stay as they are. The old picture is deleted. If the photo changed since HR
opened the page, nothing is done, and the page shows the new one.

Who changed it, when and why stays in `pessoa_foto_remocao`.

### Where the files are

In a **store**. The `.env` names the stores and says which one new photos go to:

```
ARMAZENS=local
ARMAZEM_LOCAL_TIPO=pasta
ARMAZEM_LOCAL_PASTA=/var/lib/baja-arquivos
ARMAZEM_DE_FOTO_VOLUNTARIO=local
```

These are the defaults, so nothing has to be written. In production the folder is
the server's `/srv/baja/arquivos`, and it is in the
[nightly backup](backup-restore.md). A folder is the only type there is for now.

To change the store, add the new one and keep the old one in `ARMAZENS`. New photos
go to the new one. The old ones are still read from theirs, because the row of
each photo says which store it is in. A store may leave `ARMAZENS` when this
does not list it any more:

```sql
SELECT armazem, COUNT(*) FROM pessoa_foto GROUP BY armazem;
```

### When the retention command warns

`voluntarios-retencao.php` also compares the files with the database, every
night. A few files that are nobody's are normal, and it deletes them.

| Message | What happened | What to do |
|---|---|---|
| `são muitas, e nenhuma foi apagada` | more than 20 photos, and more than one in ten, are in the folder and not in the database | the database is probably older than the folder. **Restore the two from the same run.** |
| `N foto(s) sem o arquivo` | they are in the database and not in the folder | restore the folder from the newest backup that has them |
| `não deu para conferir os arquivos` | the folder is not there, or cannot be read | check the volume of `baja-app`: `docker compose exec baja-app ls -la /var/lib/baja-arquivos` |

Only when there is nothing to restore:

```
docker compose exec baja-app php scripts/voluntarios-retencao.php --conferi-as-fotos
```

It counts. With `--gravar` too, it deletes the files that are nobody's, however
many, and forgets the photos whose files are lost, so that those people are
asked for another. **With the wrong folder this forgets every photo**: read the
numbers first.

## Registration and approval

Two separate steps:

1. **Registering** (`cadastro`) as a volunteer of a program: the person fills in
   their profile and asks. Once for all years. HR approves it, and the approval
   lasts.
2. **Signing up** (`inscrição`) to one campaign: rounds, days, preferences, in a
   form.

The profile belongs to the person, not to volunteering, and is saved card by
card. They may correct it on any day, and nothing in it needs a new approval,
except the answer about [teams](#relations-with-teams).

**What HR is warned about**, as filters of the list of registrations:

| Warning | What to do |
|---|---|
| the name changed after the identity was checked | compare the name before and after. The check stays until HR decides if it still holds |
| a phone or an e-mail that does not work: none, one that cannot be right, or an address that refused our last message | ask the person for another one |
| "this is wrong", about something in our history | correct it, or answer that it is right |
| an old spreadsheet suggests a rank, and [a regional](#hr-of-a-regional) waits | choose the rank, and approve |

**Never worked with us.** Before the first sign-up, a person adds an event they
worked at, or ticks "Nunca participei". It is asked once.

Approved does not mean selected. Somebody new does both in one visit: signing
up needs a registration that was **sent**, not one that was approved.

| State | What it means |
|---|---|
| `rascunho` | being filled in. HR does not see it |
| `em_analise` | waiting for HR |
| `falta_informacao` | HR asked for something. The person reads the message, corrects it and asks again, and it is back in `em_analise` |
| `aprovado` | the person can still correct their data, and stays approved |
| `recusado` | the person can neither send it again nor sign up. HR can open it again |

Every change is in `voluntario_cadastro_mudanca`, with who, when and why. When
HR approves, refuses or asks for something, the person gets an e-mail that only
says there is news.

**Approving gives the rank.** The system suggests one from the education on
file (`inicial_para` in the ranks), and HR confirms it. When a student says
later that they graduated, they go on the list of suggested promotions. Nobody
is promoted by the system.

**The CPF** is required. Somebody who has none (a foreigner) says so, and HR
has to confirm it when approving. A CPF that **HR checked with somebody else**
stops the approval, and only HR sees it. Either it is
[the same person twice](#two-records-of-one-person), or the number is
wrong: ask the person for it, with `falta_informacao`. A number that two people
typed and [nobody checked](#cpfs) stops neither.

**People from the old spreadsheets** get a registration from the import:
approved if they have worked or have a rank, `em_analise` if they only applied.
Whoever the spreadsheet calls "Comitê", and who has no rank, is `em_analise`
even if they worked: HR chooses the rank, and the import suggests one.
They ask once before signing up, and complete what is missing. Education that
came from a spreadsheet, or a graduation year that has passed, needs one tap on
"Continua igual".

**What we already know** is already in their profile. Of the CPF, only the last
digits are shown.

### Relations with teams

The profile asks every volunteer one question, and it is required: "Você tem
algum vínculo com alguma equipe de baja". They choose "não", or "sim" and write
which. **A "não" needs nobody.** A "sim" waits until somebody with
`voluntario.approve` reads it and decides. The system never interprets the text.

| Result | What it means | What it needs |
|---|---|---|
| `sem_impedimento` | nothing to worry about | may be marked for many answers at once |
| `restrito` | the person stays away from some teams or activities. An activity includes everything under it | a reason, and which |
| `nao_elegivel` | cannot be selected while the relation lasts | a reason |

Who decided, when and why stay written down. The person never sees the result.
A waiting answer does not stop the approval of the registration.

- **A changed answer waits again**, whatever changed in it. HR still sees what
  was decided about the earlier one.
- **From "sim" to "não" it waits too.** Otherwise people could get rid of a
  restriction by themselves. HR sees what the person had written before, also when
  nobody had read it yet.
- **Answers from before there was a choice** have only a text. They stay as they
  are and wait like a "sim", also when the text is "Não". Whoever changes one to
  "não" waits for HR.
- **The same answer keeps its result**, also when it is saved again. Each
  sign-up asks if it is still the same.
- Marking many at once skips two kinds, and says which: an answer that changed
  while HR was reading, and one that already has another result. To lift a
  restriction, give a reason.
- Two records that were joined may have an answer each. One that waits comes
  first, then the stricter result. It settles when the person saves their
  answer again.

What the result does in a selection is in
[What a run does](#what-a-run-does).

Whether somebody **was** in a team in the past is only a record (it
comes from imports). Nobody evaluates it, and it changes nothing.

## Sign-up

A volunteer needs a **forum account**, and signing up never creates a login in
the judge area.

**Which person is this account?** Somebody from the old spreadsheets is
already in the system. They are found in one of these ways, and each one is
written down in `pessoa_conta_mudanca`:

| How | When |
|---|---|
| by itself | the forum made the account confirm its address, the account is not from before `contas_confirmadas_desde`, and exactly one person without an account has the same address, letter by letter |
| a one-time link | they ask for it. It goes to the address on file, never to a new one |
| "I am new" | a new person. If the name or the address looks like somebody's, HR gets the pair in `pessoa_duplicata` |

**HR connects no account, and takes none away.** Whoever has the account reads
and changes that person's data, so the person does it, with a link sent to an
address on file. For somebody the link does not reach, there are two ways:

- **The address on file is old.** "Corrigir o e-mail", on the person's page,
  puts another one in its place and sends it the link. It is for whoever has
  `voluntario.approve`, asks for a reason, and works only while the person has no
  account, at most 3 times in 24 hours. The old address gets the message
  `email_corrigido`, which does not say the new one. Each correction is a row of
  `pessoa_email_correcao`. Including somebody without a sign-up corrects a wrong
  address with the same rules.
- **The account is on the wrong person's record.** A platform administrator
  [takes it off](#an-account-on-the-wrong-record), on the server.

**At most 3 links in 24 hours** for one person, when somebody asks for them on the
page. A new link cancels the ones before. The page always gives the same answer.

**Nobody new before the program is ready.** While it has no `"cadastro"` in its
JSON file, "I am new" is refused, and the pages say that registration has not
opened yet. So **import the old spreadsheets first, and load `"cadastro"`
last:** somebody who registered before the import would be there twice.

Never by a name or a CPF they typed. When the system cannot tell, the page
says the same thing whatever the reason, so nobody learns who is on file.

**The forum setting that matters.** An address only counts as confirmed when
the forum has *ACP → General → User registration settings → Account activation:
By user (email verification)*, and sends e-mail. With any other setting nobody
is connected by itself, and everybody uses the link. phpBB does not write down
who confirmed, so an account made **before** that setting was switched on may
never have. That is what `contas_confirmadas_desde` is for: accounts made before
that day use the link. For Baja it is 2017-03-17. Without it, everybody does.

### Who a campaign is for

An event may have two campaigns, one for people without a finished degree and
one for people with one. SAE calls the first group "Comissários". `publico`
says which, from the education in the person's profile:

| `publico` | Who |
|---|---|
| `todos` | everybody |
| `nao_formados` | no finished degree: students, and also who neither graduated nor studies |
| `formados` | a finished degree, also when they study for another one |

- **Somebody it is not for** does not see it, is not invited and cannot sign up.
  HR can open an exception for one person, with a reason.
- **When we don't know their education,** the page asks for it, and then shows
  the right one. They are not invited unless HR says so: see
  [Inviting](#inviting).
- **If their education changes after they signed up,** nothing happens by
  itself. HR sees who is no longer in the audience, and decides.
- **Two campaigns have separate demand, leaders and allocation.** HR splits the
  people it needs between them.

**Two events on the same days.** Nobody can sign up to two in-person rounds with
a day in common, not even with an exception. The message says which one to leave
first. Only days in person count.

**The states** of a person in a round are in `EstadoCandidatura`, the only
place that says which may follow which. Every change is written down with who,
when and why. A person may leave at any moment, also after being selected.

## Choosing who comes

From the open sign-up to the published result, for each round:

1. **Settings** (`ajustes`): the hours of a normal day, and the limit of people.
2. **Demand** (`demandas`): how many people, where and when.
3. **Rules** (`regras`): who may come, and who goes first.
4. **Run** (`selecoes->rodar`): a proposal. Nobody's state changes.
5. **Look and correct** (`mudar`), with a written reason.
6. **Approve** (`aprovar`). People still read "Inscrito".
7. **Publish** (`publicacao->publicar`). This one sends the e-mails.

A run needs the round linked to its event, a limit of people, at least one
open demand line, rules (they may be empty), and an active item of type
`confirmacao`, where the selected confirm. `selecoes->falta` says what is missing.
Without the event, `Selecoes::FALTA_EVENTO` is in it, and `rodar` refuses with
`$codigo === Recusado::SEM_EVENTO`.

### The hours of a normal day

HR types them for each round, and until then the round has none. A demand line
without hours of its own uses them, whatever they are at the moment. So one
change moves all of those lines, and no line that has its own hours.

- While the round has none, a line without hours is refused.
- They cannot be cleared while a line uses them.
- Changing them undoes an approval of the selection.
- `voluntario.manage` is enough, until the result is published. After that it
  takes `voluntario.approve`. The same goes for the limit of people.

### Demand

A line is one person's job on one day, times how many people. The job may be
several activities in order: Finanças, then Dinâmico. It may ask for Comitê or
for a rank, and for a credential. An end before the start is on the next day. In
a round of reports, a line has no day.

HR plans each rank separately, and Comitê as if it were one more:

| The line asks for | Takes |
| --- | --- |
| Comitê | whoever is Comitê at that event (`Papel`), whatever their rank |
| exactly one rank (the default) | who has that rank and is **not** Comitê there |
| a rank or above | who has that rank or a higher one, Comitê or not |
| nothing | anybody |

So a member of the committee never takes, without HR noticing, one of the places
planned for a Juiz. `demandas->doEvento` adds up what a whole event needs and
has, from all of its rounds that people go to, by activity and day. A place
counts under what its line asks for, whoever is on it.

Who leads an activity (`lideres->nomear`) edits the lines that are only theirs,
and sees those shared with another activity. Appointing somebody creates their
login in the judge area, if they have none, from the forum account they
connected. A volunteer gets a login only here, and with
[a role that their activity needs](#roles-of-the-judge-area). The access ends by
itself with the round.

Before the result is published, a line may always change or be closed, also when
an approved selection already put people on it. The approval then stops counting,
and the next run places everybody again. After publishing, a line with people on
it only takes another note and a bigger quantity, and HR may do
[a little more](#changing-the-plan-with-people-in-it).

### The default activity of a day

For each day HR may choose one activity for whoever has nothing specific, such as
Enduro on Sunday (`lugaresPadrao->definir`). It is optional, and so is its
maximum. It takes anybody who can come all day, whatever their rank, unless HR
keeps them away from it because of a team.

- **It is not demand.** Its places are never needed or missing, so they are
  counted apart: `lugaresPadrao->ler`, and `padrao` in `selecoes->ler`.
- **The priorities decide who comes.** A day with a default activity counts as a
  day the person can help. Somebody with a higher priority who only fits there
  goes before somebody with a lower one who fits a place of the demand.
- **Where each one goes is another matter:** to a place of the demand if there is
  one for them on that day, and only then to the default. Newcomers may use the
  places kept for them there too.
- **Changing it moves nobody.** The activity of before takes nobody new, and keeps
  its people until HR moves them (`anteriores`). Before publishing, a change undoes
  the approval of the selection, like a change of the demand.

So the limit may leave a place of the demand empty while somebody on the waitlist
fits it. `faltas` in `selecoes->ler` has these people: `cabem`, the first 20 in
order, and `cabem_total`. HR may select one of them by hand, or raise the limit.

### Rules

[`regras.json`](../baja-php/scripts/voluntarios-exemplos/regras.json) has one of
each block. All of them are optional.

| Block | What it does |
|---|---|
| `elegibilidade` | who may take part. All must hold. `formado_ha` compares years, and a person who may be some months short **needs a decision** |
| `reserva_novatos` | percentage of the limit kept for newcomers, rounded up. 10% of 45 people is 5. Places no newcomer takes go to the others |
| `prioridades` | groups, in order. Each person goes with the first that fits them |
| `desempates` | in order, inside a group. After the last one, a draw |
| `ajustes` | what the facts below need: the round before, the report rounds, the days hard to fill, the least days a person must cover, and which levels of the history count |

The tie-breakers:

| `tipo` | Who goes first |
|---|---|
| `encaixe` | who fills more days that are still open; then who has done it before; then who asked for it |
| `pedido_do_chefe` | somebody a head judge asked for. Only the first `limite` requests count |
| `ficou_de_fora` | who signed up to `rodada_anterior` and got no place |
| `formula` | the bigger number |

**A rule only keeps somebody out if it has a public text** (`texto_publico`), in
plain words. That is what the person reads next to "Não elegível". A rule without
one sends them to "needs a decision".

**Formulas** are the same as in the scores: `$eventos >= 1 || $comite_nacional`.
`regras->fatos` lists what they may use, with an explanation of each. What has a
date, as a rank, is what it will be on the first day of the round. Two of them
say the same as the person's own page:

- `$eventos` is the larger of the number they declared in earlier years and the
  events of their history, at the levels the rules accept. The old number always
  counts, because no event stands behind it. To count only what was recorded at
  the event, use `$eventos_confirmados`.
- `$novato` is somebody with nothing on record, no number declared before, and
  "Nunca participei" ticked. Without the tick we do not know.

A fact we do
not know never counts as "no": the person needs a decision.

A draft can be tried as often as HR likes, and every run uses it while it
exists. Discarding it (`regras->descartar`) brings the published version back.
Only a published version can be approved, and it never changes again.

### What a run does

Everybody gets one of four results, with the reason in words. For who waits, it
says what did not fit: "As linhas da demanda pedem só Juiz, e a pessoa é Novato".

| Result | Who |
|---|---|
| `selecionado` | has a place, and a line on each day they can fill one |
| `lista_de_espera` | in order |
| `nao_elegivel` | a rule with a public text keeps them out, or HR said so about their answer on teams |
| `decidir` | **needs a decision** from a person. Nothing can be approved while there is one |

These need a decision: a registration not approved yet, a fact that is missing, a
rule without a public text, a year on the edge, and **a CPF that HR checked
with somebody else**. The last one also happens to somebody already approved, who
typed the CPF later: they stay approved, and HR compares the two records before
they get a place.

What HR decided about their answer on [teams](#relations-with-teams) counts too:

| The answer | In a selection |
|---|---|
| a "não" that needs nobody (`sem_vinculo`) | takes part like anybody else |
| waits for HR | **needs a decision**. The decision is evaluating the answer: until then nobody can give them a place, only put them on the waitlist |
| `sem_impedimento` | takes part like anybody else |
| `restrito` | gets no line with one of those activities, or one under it |
| `nao_elegivel` | not eligible, whatever was decided about them in this or an earlier run. The page tells them that it is because of the answer about teams, never HR's reason |
| was never asked (an import) | takes part like anybody else |

**The system cannot check restricted teams.** A line of the demand says which
activity it is, not which team is judged there. The names go along with the
person (`equipes_vedadas` in `selecoes->candidatos`, `avisos` in
`candidatos->quemCabe`), and whoever hands out the work must look at them.

**Where each thing is solved.** `selecoes->candidatos` and `candidato` have
`bloqueios`, a list of codes, so that a page can link to the right place without
reading the sentence in `motivo`. It has all of them; `motivo` may say only the
first.

| Code | What is in the way | Where it is solved |
|---|---|---|
| `relacao` | the answer about teams: nobody read it, or it keeps them out | HR evaluates the answer |
| `cadastro` | the registration was not approved | the person's registration |
| `cpf` | HR checked that CPF with somebody else | the two records are compared |
| `formatura` | the rule about years since graduating is not met or not certain, or their education does not say enough | the education in their profile, or a decision |
| `regra` | they do not meet another rule | a decision |
| `dados` | another fact is missing, for a rule, a priority or a tie-break | the person's record, or a decision |

After somebody of HR decided about the person, only `relacao` and `cadastro` can
still be there: no decision gets past those two.

What HR can do about somebody (`selecoes->mudar`):

| `decisao` | |
|---|---|
| `selecionar` | has a place, before everybody else |
| `concorrer` | takes part like the others, whatever the rules of eligibility or a missing fact say |
| `espera` | the end of the waitlist |
| `nao_elegivel` | out, by one of the rules with a public text |

The proposal is worked out again at once, with the same draw, so the limit still
holds. The answer lists everybody whose result changed. These decisions come
along to the next run.

**A run can be repeated.** It keeps a copy of everything it read, without names,
and the seed of the draw. The same copy and seed always give the same result,
and `selecoes->reproduz` checks it.

**An approval is for one exact result.** It stops counting when the hours, the
limit, the demand or the rules change, even after everybody approved: the round
cannot be published until a new run is approved. The page says what changed
(`desatualizada`). Before the approval, new sign-ups, new answers and new
evaluations of an answer about teams count as a change too.

**Between the approval and publishing**, the answers about teams are looked at
once more, for the people with a place. One that waits must be evaluated first.
If somebody may no longer have the place they were given, a new run is needed.

### After publishing: the waitlist

It is used until the event ends. `candidatos->vagas` has the open places,
`quemCabe` who on the waitlist fits one, and `chamar` gives it to somebody. They
read "Selecionado" and get the e-mail at once. Nothing is published again.

A registration not approved, or an answer about teams that waits or is
`nao_elegivel`, stops the call. Restricted activities are not offered. If an
evaluation changes about somebody who **already has** a place, nothing happens
by itself: HR decides with `candidatos->decidir`.

Whoever signed up after the selection was never checked against the rules of
eligibility, and a year or a rule may have changed since for anybody. So
`quemCabe` checks everybody against the published rules as they are now, and
warns in `avisos` when somebody:

- does not meet a rule, whether it has a public text or not;
- has a fact missing, so we cannot tell;
- typed a CPF that HR checked with somebody else.

These people come with `confirmar => true`. `chamar` refuses them with the
reason `Recusado::CONFIRMAR`, and the message says what is wrong. To call them
all the same, HR sends `mesmoAssim: true` with a reason. What was confirmed is
written next to the reason in `mudancas`. This holds too for somebody HR already
let through in the selection: calling is a new decision.

Deadlines may be long gone by then. An item with `dias_para_chamados` gives that
many days to whoever is called.

## The allocation: who does what

The selection says who comes, and on which days. After the result is published,
HR decides the rest: who works where, on each day. It starts from the places
the selection gave (`alocacoes`).

**It is never finished.** HR changes it until the last hour of the event, and a
small change stays small: nothing moves anybody by itself, and a change to one
person never changes another.

**Volunteers see nothing of it until HR sends it to them.** One person has at
most one line a day.

| | |
|---|---|
| **Always refused** | the line is full or closed (but HR can make [an extra place](#an-extra-place)); the person already has a line that day; HR keeps them away from that activity because of a team |
| **Refused until HR says why** | outside the days they gave; hours that overlap; not what the line asks for (Comitê, a rank, a credential); an answer about teams that nobody evaluated; a registration not approved; they answered that they cannot on that day |

The board (`quadro`) goes on showing what is not right about each person, also
when it became so later. `sugerir` proposes people for the empty places, only
who fits with nothing to confirm. It moves nobody.

### How many people are there

Every page that says how many people an activity has reads it from
`Alocacao\Contagem`, so that HR and who leads the activity read the same:

| It reads | When |
|---|---|
| "4 de 5" | 5 were asked for, and 4 are there |
| "4 de 4" | 4 were asked for, 3 are there, and one more on [an extra place](#an-extra-place). An extra person fills an empty place |
| "5 de 4" | everybody the demand asked for, and one more |
| "4 de 4, falta 1 juiz" | enough people, and nobody there has the rank that was asked for. The same for Comitê and for a credential |
| "4 de 4, falta 1 das 13:00 às 18:00" | enough people, but too many of them in the morning. Only where not all have the same hours |
| "1 pessoa, nenhuma pedida" | the demand asked for nobody there |

It goes by who is there, not by the line each one is on: a judge on a place that
did not ask for one is still the judge. Who is on
[the default activity](#the-default-activity-of-a-day) is another number
(`no_padrao`), because nobody asked for a number of them. `Contagem::de()` takes
a `Retrato` and answers for each activity and day, with the numbers and the
sentence (`texto`).

### The changes HR can make

| | |
|---|---|
| `colocar` | gives a place to somebody who has none that day |
| `mover` | from one place to another |
| `tirar` | off a place: to the default activity of the day, or to nothing. Always ask which |
| `trocar` | two people take each other's place, on the same day |
| `substituir` | somebody takes the place of somebody else, who did not show up for example |

Each one happens whole or not at all. HR first sees what would change, for each
person, and then says yes. If anything changed in between, it is refused and HR
looks again.

**HR may tell the people in the same step** (`avisar`). Only those it touched
get a new version, and only if what they read is different. A change they were not
told about before goes along, and HR sees it first. When somebody cannot be told,
nothing is saved, and HR reads who and why: they can save it without telling that
person. The answer has each person's telephone, because during the event an e-mail
is too slow. Without `avisar`, `por_avisar` lists who still has to be told.

### Who leads an activity moves their people

Leo leads Segurança, and so also Tenda 1 and Tenda 2 below it. During the event
he moves Ana from Tenda 1 to Tenda 2, or swaps Bia and Caio, on his own page
("Atividades que lidero", "Quem vai trabalhar"). It counts at once, and HR can
undo it. `AlocacaoLider` is the service for that page, `Alocacao\AlcadaLider` has
the limits, and the change itself is the one of HR (`Alocacoes::mover` and
`trocar`), with the same checks.

| | |
|---|---|
| **When** | from HR's first sending in the round until its last day |
| **Who** | whoever already works in an activity Leo leads |
| **Where to** | another activity he leads, on the same day and at the same hours. If nobody is missing there, [an extra place](#an-extra-place) opens. The demand informs, and never stops him |
| **Not his** | a line shared with an activity of somebody else, other days, other hours, people of other areas, the waitlist, and taking somebody off the event. These are HR's |
| **Always refused** | HR keeps the person away from that activity because of a team, or the person already works somewhere else at that time. He reads that HR has to do it, and not why |
| **He reads it and says yes** | the rank, the credential or Comitê that was asked for, and hours the person did not offer |
| **Only HR reads it** | a registration not approved, and an answer about teams that nobody evaluated. The change is saved, and HR's board shows it |

He gives no reason. What he confirmed, and what he was not told, is written in
the reason of the place, for HR.

**The person is told at once.** Another activity is always something new to read,
also from Tenda 1 to Tenda 2: they get a new version and the e-mail. It is the
same day, the same hours and still Segurança, so what they had answered stays. If
the place had started, or it is under another activity at the top, they are asked
again.

Somebody is not told when HR never sent them anything, or changed something else
for them and did not send it yet: a new version says all of their days, and it is
for HR to say when. The change is saved all the same, Leo reads that the person was
not told, and HR finds them in `por_avisar`. A new name of an activity that HR did
not send yet stops nobody: it goes with the same version.

### The list of changes

"Mudanças" says who changed the allocation, whom, when, from where and to where.
HR has it as a page of the allocation, and who leads an activity as a tab of
"Atividades que lidero". Newest first, and every column sorts it.

Nothing is stored for it. Each place of a person already says when and by whom it
was given and ended, and `MudancasAlocacao` reads that: a place that ended and one
that began in the same second, by the same author, are one change. The places the
selection gave are not in it, because they are where it starts.

| | HR | Who leads an activity |
|---|---|---|
| **Which** | all, since the result was published | the ones that touch their activities, after HR's first sending |
| **The other place** | its name | its name, also when it is of another area, and nothing else |
| **Why** | the reason, what a leader confirmed, and what the leader was not told | never |

Somebody who gives up their place is there too, and so is a call from the
waitlist.

**An e-mail says that there is something new in the list** (`AvisosMudanca`). It
has how many changes, in which activities, and the link. Never the name of a
volunteer.

| Who changed it | HR | Who leads that activity, or one above it |
|---|---|---|
| somebody who leads | yes | yes |
| HR, also from the waitlist | no | yes |
| the person, who gave up | no | yes |

- **Nobody is told of their own change.** Somebody who is HR and also leads gets
  one message, with both.
- **HR is who has the role `volunteer_hr`** in the program or above it. An admin
  without that role gets nothing.
- **Many changes, one message.** The first change waits 5 minutes, and takes with
  it all that came meanwhile. The next message goes 30 minutes after that one at
  the earliest. What happened in between is in it.
- **No change is lost.** If the mail server refuses a message for good, the next
  one counts from where that one did.
- **Only from HR's first sending to the last day of the round**, as the list.
- **The address is of the volunteer record** connected to the login. Somebody of
  HR who has no record gets nothing, and "Mudanças" says so, with the link to
  create one.
- **Each person may turn it off** on that page, for one campaign.
- Without the text `mudancas_alocacao` no message goes, and everything else
  works.

### An extra place

HR can put somebody in any activity of the round, also when the demand asked for
nobody there, or for fewer, and with other hours. HR may say why, and does not
have to. What is not right about the person still needs a reason. **It is not
demand**, so the plan can still be read: "10 pedidas, mais 1 à mão" (`totais` in
`quadro`). It is for that person, and is gone when they leave it. If the demand
has a free place there that fits them, they get that one instead.

### Whoever is left

On a day with [a default activity](#the-default-activity-of-a-day), HR can put
there everybody who has nothing to do. `quemSobrou` shows the names first, and
who can come but does not go there, with the reason: they come only part of the
day, or are kept away from it. `colocarQuemSobrou` places the ones HR chose.

It also serves who was called from the waitlist. These places are stored like any
other, and changing the default later moves nobody.

### In the middle of a day

Ana works in Segurança in the morning, and at noon HR moves her to Enduro. When a
place has already begun, HR says until when she was there. The answer comes filled
in with the time now (`ate_sugerido`), so it is one touch.

| HR says | Her page | Her history |
|---|---|---|
| "até 12:00" | Segurança 08:00–12:00, already done, and Enduro from 12:00 | both |
| "não esteve lá" | Enduro | only Enduro |

Nothing is asked about a place that has not begun. If she goes home, her page
keeps what she did, and there is nothing to answer about that day.

### Somebody who never signed up

The day before the event a judge is missing, and Duda, who never signed up, can
come. HR gives Duda a place in one step (`inclusoes`), with a reason. It needs
`voluntario.include_late` and `voluntario.manage`, and works from the day the
result is published until the round's last day. Before that, the way is an
exception, and the person signs up.

1. **Look for them** by CPF, e-mail or phone, so that nobody gets two records.
2. **Include them.** Somebody we do not have needs a name, a phone, an e-mail, a
   CPF (or "não tem CPF") and the answer about teams. HR first sees what would
   happen, and what there is to confirm: "a rodada passa de 60 para 61", for
   example, or that the person did not say on which days they can come.
3. **They finish it.** An e-mail with a link, which works for 30 days, asks them
   to connect a forum account, read the privacy notice, accept the rules and send
   what is missing. HR cannot do any of that for them, and never sees the link.

| | |
|---|---|
| **Never, with any reason** | the registration or this sign-up was refused; suspended; `nao_elegivel` because of a team; an activity they are kept away from; signed up to another event on the same days |
| **Only a warning** | the same e-mail or phone as another record, because families share both. Whoever approves the registration sees the pair in [Two records of one person](#two-records-of-one-person) |

The rules of eligibility of the round are not looked at: HR is choosing this
person by name.

**Including is not approving.** The registration stays "em análise", and HR
approves or refuses it as any other.

**Until they finish**, every list of HR says "incluída pelo RH, falta completar",
with who did it and why. `inclusoes->daRodada` has all of them, and `doEvento`
the numbers of an event. What they did goes to their history as for everybody.

**Leave them out of the certificates until they finish.** The system cannot do
it: certificates are made from a spreadsheet, which knows nothing of this. Look
at `inclusoes->daRodada` before making it.

**What the search does not tell.** People are shared by all programs, and HR of
one may not see a person of another. That person reads "não encontrada". If HR
then types their CPF:

- with the same name, their record is the one that enters. Before saving, HR
  reads what they would read about somebody new;
- with another name, and nobody [checked](#cpfs) the number, a new person is
  made. The two are in "Repetidos";
- with another name, and HR checked it, or when that person cannot be included, HR reads one
  sentence that does not say why.

That sentence still says that something is there. So each search is written in
the record, without what was typed, and there are 10 a minute for each user.

### Sending it, and the answers

HR sends to the people it chooses (`enviosAlocacao`). Each gets an e-mail that
says "look at your page", and a new version there. Every version is kept
exactly as they read it.

| Where a person is | Meaning |
|---|---|
| `sem_atividade` | nothing to do for now |
| `nunca_enviada` | has something to do, and was not told |
| `sem_resposta` | was told, and did not answer |
| `confirmada` | will be there |
| `nao_pode` | cannot on some of the days |
| `mudou` | it is different now from what they last read |

- **Confirming the work confirms the place in the event** too, if they had not
  done it. Confirming the place first, before any work, is still possible.
- **"Não posso" is about days, not about leaving.** They keep their place and
  their lines, with a flag, until HR decides. Leaving the event is another button.
- They may change their mind. The last answer counts, and all are kept.
- When somebody answers by telephone, HR writes down what they said and to whom.
  The person's page shows the answer, and not that note.
- **Whatever somebody is allocated to, they read,** by its own name, with the
  activity at the top above it when that is another one: "Tenda 1" and, smaller,
  "Segurança". "Aparece na inscrição" (`mostrar_ao_voluntario`) only decides what
  the sign-up form offers.
- **What counts as a change is what they read.** Moving somebody from "Tenda 1" to
  "Tenda 2" is one: they get a new version and the e-mail. The day, the hours and
  the activity at the top (Segurança) are the same, so **what they had answered
  stays**, and they do not confirm again. If one of the three is different, they do.
- **Another name for an activity is a change too**, also of the one at the top above
  it. Whoever reads the old name has to be told, and what they answered stays.
- **How many people HR still has to tell** is on every page of the allocation, and
  in the window after each change, with the link to "Avisos". Names change with
  [the command](#setting-up-a-program), which says it at the end.
- The page shows what was last sent, and not the plan of now. Versions from before
  v7 may say "Segurança" for Tenda 1, or "Atividade a combinar com o RH". They go
  on reading so, and those people are in `mudou` until HR sends again.
- Somebody who loses their place and gets one again starts afresh: the old
  versions stay on record and no longer count.

**A message to the person.** HR may write up to 500 letters that go with a
version: "Leve sapato fechado".

- It is on the person's page and in the e-mail of that sending, and is kept with
  that version. In a change that touches two people, each may get their own. When
  HR sends to a list, everybody gets the same one.
- **It is not the reason of the change.** The reason is for HR, and the person
  never reads it, on the page, in the e-mail or in the copy of their data (which
  only says that notes exist, unless whoever makes the copy asks for them).
- It only goes with a new version. Whoever has nothing new to read gets no
  message, and a message for them is refused, so that it is never lost in silence.
- A later version does not take it away: the page still has the earlier messages.
- The text of the e-mail `alocacao` must have `{mensagem}`, on a line of its own.
  With no message, the line disappears.
- It is deleted together with what people wrote in their answers (`logistica`).

### The WhatsApp group and the "recado"

Each activity of a round may have the link of its WhatsApp group and a short
note, such as "Organizar com o chefe de prova" (`orientacoes`). On screen the note
is "Recado": "nota" sounds like a score.

- **Whoever has the link can enter the group** and see everybody's phone. So only
  the people who work there, or below, read it, on their own page, and only after
  HR sent them their allocation. It is not in the e-mails.
- **An activity without its own uses the one above.** The link and the note do
  so each by itself. HR's page says from where: "usa o de Segurança" (`vem_de`).
- **HR and who leads the activity write them,** the leader also for the activities
  below. Only a link that starts with `https://chat.whatsapp.com/` is accepted.
- **They are read as they are now.** A corrected link reaches everybody at once,
  with no new version to send, and nobody has to confirm again.
- **Copying a round copies the notes and not the links:** the people in those
  groups are the ones of last time.

[The record of every change](#the-record-of-every-change) has who changed them and
when. Of the note, also what it said; of the link, only that it was added, changed
or removed.

### Changing the plan with people in it

| Change | What happens |
|---|---|
| hours of a normal day | HR is told how many people would have to confirm again, and says yes |
| hours or activities of a line | the same checks for everybody on it. HR sees who no longer fits, and says why they stay |
| to an activity that somebody on the line is kept away from | refused, until they are moved |
| day of a line, or what it asks for (Comitê, rank, credential) | never. Make another line |

Who leads an activity sees the people on it, and from which teams each must be
kept away (`longe_de`): only the names of the teams, not why.

### Roles of the judge area

An activity may say which role it needs, such as "Juiz" on its prova
(`papeisAlocacao->definir`). From that comes a list of roles to give, and of
roles to take away from who was moved. **Nothing is given or taken by itself:**
somebody presses a button, and must be allowed to give that role there. "RH de
voluntários" is not, for the roles of judges: that takes a "Gestor de evento" who
also manages volunteers.

A role given here **ends with the last day of the event** (`evento.data_fim`),
and cannot be given while that is empty. If that date changes later, the roles
already given keep the old one. Roles given in any other way are never touched.

On the site: "Acesso à área dos juízes", in the allocation. It shows both lists, and gives
or takes away only for the people somebody marked.

### Who came, day by day

From the first day of the event, whoever leads an activity marks each person who
works there on that day: "Veio", "Parte do dia" or "Não veio" (`presencas`, table
`voluntario_presenca`). There is one mark for each person, activity and day.

- **No mark is "não conferido".** It never means that somebody did not come.
- A day can be marked when it comes, and not before.
- **Who marks.** Who leads an activity marks it and the ones below it, until **two
  days after the event**. Only this: the phones and everything else of theirs end
  on the last day. HR marks and corrects any activity, with no end.
- **Nobody writes over somebody else in silence.** Each mark is sent with the one
  the person saw. If there is another by then, nothing is written, and they choose.
- "Marcar os que faltam como Veio" is only for who has no mark.
- A mark stays when HR later moves the person or puts somebody else there.
- Marking somebody absent changes nothing else: no e-mail, no change in the
  allocation, no penalty.
- Somebody who worked there without being on the list: the leader tells HR, who
  puts them there with the allocation's own pages.

On the site: "Presença", in "Atividades que lidero" and in HR's allocation. HR's
page says for each day which activities are not done, who did not come, and who
came for part of the day, with the hours the allocation has for them.

**With a bad signal.** A mark that could not be sent stays in the browser of that
phone until the server has it. It has codes only, and no names. It belongs to
the account that made it: somebody else who logs in there neither sees nor sends
it. Logging out with marks that were not sent warns first.

### After the event

`historicoAlocacao->gravar` writes one fact in each person's history for each
activity and day, from the marks:

| Marked | In the history |
|---|---|
| "Veio" or "Parte do dia" | `confirmado`, and present |
| "Não veio" | nothing. If a fact was written before, it is cancelled |
| nobody marked it | `alocado`: our records say so, and nobody checked |

Who changed places during a day has a fact for each one. Doing it again adds what
is missing, and corrects what a mark changed since. It never touches a fact that
a person corrected or cancelled, or that came from a spreadsheet.

On the site: "Depois do evento", in the allocation. Before writing it says how many
of each there are, and it refuses when something changed since the page was
opened. While leaders may still mark, it says until when.

## The result of a round

**Until HR publishes the result, everybody reads "Inscrito"**, whatever the
selection did inside. HR can prepare, change its mind and correct, and nobody
finds out by accident. Items, deadlines and reminders also start only then.

| The person reads | When |
|---|---|
| Inscrito | they signed up, and the result is not published |
| Selecionado | they have a place. They still have to confirm it |
| Confirmado | they confirmed |
| Lista de espera | everybody who was neither selected nor refused |
| Não elegível | a published rule of the round keeps them out. They read which one (`explicacao`) |
| Recusado | HR refused them, with the address to write to. The reason stays inside |
| Desistiu | they left |

- Publishing is done **once** for each round, by who has `voluntario.approve`,
  and cannot be taken back. It is refused while nobody has a place, and while
  a selection was run and its approval does not count.
- It sends two e-mails: "you were selected", and to everybody else still in the
  round only "the result is out". **No e-mail says that somebody was not chosen**,
  not even to who was refused.
- **The waitlist is used until the event ends.** Nobody is told "not selected".
  Somebody called from it reads "Selecionado" at once.
- **Only a person of HR refuses somebody**, one at a time, with a reason. The
  selection never does. If the person leaves and signs up again, or signs up
  with a second record that is later joined, the refusal still holds.

## Writing a form

A form has sections (`secoes`), and a section has questions (`perguntas`).
`inscricao.json` uses nearly everything below.

| Key of a question | What it does |
|---|---|
| `codigo`, `tipo`, `enunciado` | required: its name for the system, its type, its text |
| `ajuda` | a line of help under it |
| `obrigatoria` | must be answered, if it is shown |
| `so_se` | show it only if. A whole section may have it too |
| `limites` | `max` of a text; `min` and `max` of a number, a date, or how many options. `"inteiro": false` accepts decimals |
| `opcoes` | a list of `codigo` and `rotulo` |
| `opcoes_de` | instead of `opcoes`: `rodadas` (the open rounds) or `atividades` (of `rodada`) |
| `rodada` | the code of the round whose days or activities it uses |
| `fato` | what it fills in: see below |
| `sensivel`, `texto` | a sensitive answer, and the text the person consents to |

Types: `texto_curto`, `texto_longo`, `escolha` (one), `varias`, `ordem`
(favourite first), `sim_nao`, `numero`, `data`, `dias` (whole days),
`disponibilidade` (periods with notes, "Friday, except from 14:00 to 15:00"),
`aceite` ("I agree" to a `texto`).

`so_se` looks at a question that comes **before**:

```json
{"pergunta": "formado", "igual": true}
{"pergunta": "rodadas", "um_de": ["presencial"]}
{"pergunta": "equipe", "respondida": true}
{"pergunta": "vezes", "maior_que": 2}
{"todas": [{...}, {...}]}      {"qualquer": [{...}, {...}]}
```

**Facts.** The system does not understand a free question. If an answer has to
count for something (the round, the days, the allocation), give the question a
`fato`: `rodadas`, `disponibilidade`, `preferencia` or `pessoa.camiseta`. The
rules only read facts and the profile.

What is about the person and not about the event (name, phone, CPF, education,
teams, work) belongs to [the profile](#the-profile-for-every-person-bajaapp-135).
A form that asks for it with a `fato` is refused, with a message that says to
take the question out.

**The shirt size is the exception**, because it has to be right for each event.
A question of type `escolha` with the fact `pessoa.camiseta` comes filled in
from the profile, and another answer changes the profile. No answer changes
nothing. Its options may only have the codes of the profile: PP, P, M, G, GG and
XGG. It does not have to offer all of them.

**Versions.** `"publicar": true` publishes the form. From then on it never
changes: different questions make a new version, and an old answer keeps the
question, and the options, that the person saw. A text (`textos`) never
changes either: another wording needs another `versao`.

**Sensitive questions** (diet) are encrypted in a table of their own. Only who
has `voluntario.read_sensitive` reads them, one person at a time, and each
reading is written down. The totals of an item with such a question need
`voluntario.read_kitchen` or `voluntario.read_sensitive`, on the program or on
the event, and are written down too. HR and SAE's staff, without those, see only
how many answered and how many are missing. The totals have no names, and an
answer given by fewer than 5 people is only counted under "outros". The totals
of the other items (shirts) are for whoever sees the round.
[The kitchen](#the-kitchen) has a list of its own.
Do not ask about health in a free text question that is not `sensivel`: that is
an ordinary answer.

**Asking the diet already at the sign-up.** Put the question in the sign-up form
too, with the same `codigo`, `tipo`, `opcoes` and `texto` as in the item's form,
and without `obrigatoria`. The item then comes filled in, and the person only
confirms it. The code is what connects the two.

- **HR and the kitchen can read it only for people with a place**, in a round
  that asks this question in an item, and after its result is published. No
  permission opens the others. A place in the round of reports, where nobody
  eats, does not count. If no round asks it in an item, all of them count.
- **For everybody else it is deleted**: at once when they leave or are refused,
  and for all the others on the day after the round's last day, by the daily
  command. A refusal from before the result is published deletes it only at the
  publishing. Otherwise the person would see their answer disappear, and know.
- It does not need the period of `sigilosas_guardadas`.
- The `texto` must say all this: that it is read only if they get a place, and
  deleted if they do not.

## After selection: the items

They appear when the round's result is published.

Each round has a list of what a selected person still has to do, or to be
given (`itens`):

| `tipo` | Done when |
|---|---|
| `confirmacao` | the person confirms their place |
| `perguntas` | the person answers the `formulario`: diet, shirt, hotel |
| `documento` | staff write down that the signed `texto` came back, and on which day |
| `alocacao` | the person confirms the activities and days they were last sent. It is on the list only after HR sends them. Whoever answered "não posso" is not late, and gets no reminder: it is HR's turn |
| `equipe` | staff tick it, as in "got the shirt" |

`prazo` is the deadline and `lembretes` the days before it, as in `"7,3,1"`.
**A deadline never cancels anybody.** Whoever is late goes on HR's list
(`itensRh->pendentes()`), and can still answer. One person can have a deadline of
their own. `dias_para_chamados` is how many days somebody called from the
waitlist gets. For the kind `alocacao`, whoever is sent another version gets them too.

## The kitchen

The caterer needs to know how many people cannot eat what, on each day. That is
`cozinha`, for people with a place, after the result is published.

**Each restriction by name, with its number for each day**, also when it is one
person, and never whose it is. A person counts on the days they have work,
including the one on which they left at noon. Whoever has a place and no work
yet is under "ainda sem dia".

**Three numbers beside the list**, for people the caterer does not know about:

| | |
|---|---|
| ainda sem nome | they wrote something, and HR gave it no name yet |
| marcou "Outra" e não escreveu | somebody has to ask them |
| não respondeu | the same |

**The caterer does not log in.** HR or SAE's staff open the list and send it, so no
account is made for them. On the site: `/gestao/cozinha`, for whoever has the role
below. "Copiar para o WhatsApp" makes a text with the event, the time it was
copied, and for each day how many people eat and how many have each restriction,
also those whose answer has no name yet or is missing. It also prints as one table. "Ver totais" of an item is not this list: it hides what few people
answered, and leads here when the item is about food. Who may not open this list
gets no answers there either.

### The kitchen's names

People write the same thing in many ways: "amendoim", "alergia a amendoim". HR
gives each free text one name or more, and the list counts by these. "Camarão e
amendoim" is two. A name is one already in use, an option of the form, or a new
one.

- **What the person wrote never changes.** The list with people's names shows
  both.
- **Nothing is joined by itself.** "Não gosto de amendoim" and "alergia a
  amendoim" are not the same to a cook. A text equal to another, except for
  capitals and spaces, gets its names as a suggestion, and HR confirms.
- **When the person changes the text, its name is gone**, and it waits for HR
  again. When they only confirm the same words, it stays.
- "Outra" is refused as a name: it would hide what the person cannot eat.

On the site: `/gestao/cozinha/nomes`. It asks what for before it shows anything,
and opens with only the texts that wait for a name.

### Who may see it

| | Permission |
|---|---|
| the caterer's list | `voluntario.read_kitchen`, or the next one. In a role of its own, "Lista da cozinha", for the program or for the event |
| the list with people's names, and giving names to the texts | `voluntario.read_sensitive` |

Not HR by itself: "camarão: 1" may be enough to know who it is. Each reading is
written down: of the caterer's list in
[the record](#the-record-of-every-change), and of the other one line for each
person in `pessoa_acesso_restrito`.

A name says what somebody cannot eat, so it is treated as the answer: encrypted,
not in the nightly backup, and deleted together with it. The record says who gave
one and when, and never which.

## E-mails

There are thirteen, and their texts are in the JSON file:

| Text | When it goes |
|---|---|
| `convite` | HR invites. The link works [until the sign-up closes](#inviting), and for 30 days at least |
| `link_conta` | somebody asks for the link that finds their old record, or HR says that [two records are one person](#the-person-confirms) |
| `conta_ligada` | an account was connected to a record |
| `cadastro_novidade` | HR answered a registration, the person [is asked for their CPF again](#cpfs), or HR [changed their photo](#photos). It says only that there is news |
| `inscricao_recebida` | they signed up |
| `lembrete` | an item is due soon |
| `confirmar_email` | they want to add another address to their profile. It may reach a stranger, so it cannot have a name. Without this text that one thing is not possible, and everything else works |
| `email_corrigido` | to the address that was on a record, when HR corrected it. It may be a stranger's, so it has no name and does not say the new address. Without this text no address can be corrected, and everything else works |
| `resultado_selecionado` | the person has a place |
| `resultado_publicado` | the result is out, for everybody else in the round |
| `alocacao` | HR sent them their activities, or sent them again |
| `inclusao` | HR included them without a sign-up, and they have to finish their registration. The link works for 30 days, and a new one cancels it. Without this text nobody can be included, and everything else works |
| `mudancas_alocacao` | to HR and to who leads an activity: somebody else [changed the allocation](#the-list-of-changes). Without this text only this e-mail is missing |

A campaign can open without the last five, but **no result can be published
without the two of the result**, and no allocation can be sent without `alocacao`. A text with a field that does not exist is refused when it is loaded. To see one
as it arrives (add `--campanha=<code>` for the texts of one campaign):

```
docker compose exec baja-app php scripts/voluntarios-emails.php --previa=convite --programa=EXEMPLO
```

**A link stands alone.** Before `{link}` and `{link_parar}` there is a space or
the start of the line, and after them a space or the end of the line. With
`{link}.` some e-mail programs take the full stop as part of the address, and it
doesn't open. Such a text is refused, on the page and in the JSON file. One that
was saved before this rule stays, and the sign-up does not open until it is
corrected: "Falta" says which e-mail it is.

The name of the sender and the address for replies (`remetente`) are the
program's. The sending address is the server's `SMTP_FROM_EMAIL`: another one
would be taken for spam.

**Who can receive** (`VOLUNTARIO_EMAIL_PERMITIDOS`, in the `.env`):

| Setting | Who, on any server |
|---|---|
| `*` | everybody. **Only in production** |
| `@saebrasil.example, ana@example.org` | only these. A message for somebody else is given up: `bloqueado` |
| empty | **nobody**. The messages wait in the queue, and HR reads it in "Avisos" and in "Evento" |

A test server has real people in its copy of the database, so its list has only
the team. The service writes in its log, when it starts, who may receive.

**Within seconds.** Pages and commands only put messages in a queue. A service
that is always running, `email-worker`, looks at it every two seconds and sends
one at a time, as many a minute as `VOLUNTARIO_EMAIL_POR_MINUTO` says. The mail
server decides that number. **Without it nothing is sent.** How to run the
service is [below](#runbook-the-e-mail-service).

**In 24 hours**, no more than `VOLUNTARIO_EMAIL_POR_DIA` leave; empty means 1500.
The mail server is Google Workspace's, which accepts 2000 from one account in any
24 hours, and then refuses everything for up to 24 more. The forums and the
certificates may use the same account, and this queue only counts its own.
**The last 300 are only for urgent ones** (1 and 2 in the table below), so that
2000 invitations never use up what a change of activity needs:

| Left in the last 24 hours, of 1500 | Who goes |
|---|---|
| up to 1199 | everybody |
| 1200 to 1499 | urgent ones. The others wait |
| 1500 | nobody |

With less than 600 a day, half of them are for urgent ones.

`confirmar_email` goes to whatever address somebody typed on their profile, so
it has a small share of its own: 100 in 24 hours (a tenth of the day's number,
when that is less), and never one of the last 300. The others wait, and what is
behind them in the queue goes. One address gets at most three of these messages
while it waits, and one person can ask for five in 24 hours.

**Who goes first.** Before each message the service chooses again, so an urgent
one waits for one other at most, even with 300 invitations in the queue:

| | What | When the mail server refuses, again after |
|---|---|---|
| 1 | links that somebody is waiting for: `link_conta`, `confirmar_email` | 1, 3, 10, 30 minutes, 2, 12 and 12 hours |
| 2 | what cannot wait: `alocacao`, `inclusao`, a call from the waitlist | the same |
| 3 | results, confirmations and the rest | 5 and 30 minutes, 2, 12 and 12 hours |
| 4 | `convite` and `lembrete` | the same |

After the last of these, about 27 hours after the first, the message is given up
(`falhou`). When three in a row are refused, the problem is the mail server and
not the messages: the service then tries one a minute until one goes.

**Whose fault is a refusal?** The mail server says it with a second code, such as
`5.1.1`. Only the last kind in this table costs a message one of its attempts:

| It says | It means | The message |
|---|---|---|
| `5.4.5`, at any step | our account sent all it may in 24 hours | waits, up to 24 hours or more. One is tried every 15 minutes, and when one is accepted everything goes on by itself |
| `5.7.x`, `4.7.x`, `5.1.7`, `5.1.8`, any refusal before it hears the recipient's address, or no connection | it does not accept us: password, sender, too fast | waits as long as it takes. Tried again after 2 minutes if urgent, 5 if not |
| the other `5.1.x`, at the recipient | that address does not exist | is given up at once: `falhou`, "o endereço não existe" |
| anything else | we do not know | is tried again at the times above |

**A notice of an activity waits 30 seconds.** HR often sees a mistake right
after telling somebody. Whoever is told again in that time gets one e-mail. The
exception: a notice with words of HR in it always goes, because the page shows
those words too.

**Never twice.** Each message has a key, and a second one with the same key is
not queued. If the server stops while a message is with the mail server, nobody
can know whether it went: it becomes `incerto` and does not go again. If it
stops earlier, while the text is being written, the message waits again.

**HR sees what happened.** "Avisos" says for each person whether the e-mail is
in the queue, went (and when) or did not go (and why). There and in "Evento", a
notice says when the service has stopped for two minutes, the mail server
refuses everything, or the limit of the day was reached.

Importing never sends anything. Whoever clicks "stop inviting me" gets no more
invitations, but still gets the messages about a place they hold.

## How long things are kept

`voluntarios-retencao.php` deletes what is past its period. **There is no
period until somebody sets it**, and then nothing of that kind is deleted. The
command says so. The days go in the JSON file, and are the same for every
program:

```json
"retencao": {"sigilosas": 0, "sigilosas_guardadas": 0, "logistica": 0, "inscricao": 0, "selecao": 0, "mensagens": 0, "fotos": 0, "registro": 0, "pessoa": 0}
```

(The zeros are to be replaced: 0 is refused.)

| Kind | What it deletes | Counted from |
|---|---|---|
| `sem_lugar` | dietary restrictions of people without a place | the day after the round's last day. **It has no period to set, and always runs** |
| `sigilosas` | dietary restrictions | the end of the round |
| `sigilosas_guardadas` | the diet a person asked to keep for the next event | their last answer |
| `logistica` | answers to the items: shirt, hotel; what people wrote when they answered about their activities, and what HR wrote to them with these. The answer itself stays | the end of the round |
| `inscricao` | answers to the sign-up form, days, preferences | the end of the campaign's last round |
| | a registration that was begun and never sent | the last save |
| `selecao` | what each run copied and decided about each person, and the requests of head judges | the end of the campaign's last round |
| `mensagens` | the record of e-mails sent, and old links. The link of an invitation stays while the sign-up is open | when they were made |
| `fotos` | the photo | the last of these: it was sent, they sent their registration, a round they signed up to ended |
| `registro` | rows of [the record of every change](#the-record-of-every-change) that are about a person. Those about settings stay | the change |
| `pessoa` | **the whole record** of somebody inactive, with their history | the last thing they or HR did: a sign-up, a round, an answer, a correction |

Only `pessoa` deletes that somebody signed up and how it ended, their history,
and what they accepted and when. It never touches who has a login of the judge
area or a seat on a committee. Each record it deletes must then go into the
erasure log, as in [Erasing a person](#erasing-a-person): the command says so.
The runs of a selection stay, with the rules and who approved, but without the
people. SAE has not set these two periods yet.

**"Guardar para o próximo evento".** With the diet question, a person may tick
that we keep a copy of the answer for next time. It is a separate choice, never
ticked beforehand. The copy is encrypted, apart from the event's answers, and
only the person's own page shows it. It is replaced when they answer again,
and deleted when they answer without ticking, when they delete it or take the
consent back, or after the period of `sigilosas_guardadas`. **Until that period
is set, the choice is not offered and nothing is kept.** What ticking it means is
said beside it (`ItemForm.svelte`), and not in the text the person consents to:
the sign-up shows the same text, and has no such choice. Whoever changes how the
copy is kept changes those words too.

**Neither is in the nightly backup.** After a restore they
are gone, and everybody shows as "not answered", so they are asked again. See
[`backup-restore.md`](backup-restore.md#8-volunteers-e-mails-and-dietary-restrictions--only-for-baja_resultados).

## The record of every change

Every change leaves who, when and what. Where, depends on what changed.

**Some things have a history of their own**, a row for each change, as before:

| What | Where |
|---|---|
| rank, standing, credential, committee seat | `pessoa_cargo`, `pessoa_situacao`, `pessoa_credencial`, `pessoa_comite` |
| registration, and its approval | `voluntario_cadastro_mudanca` |
| the state of a candidacy | `voluntario_candidatura_mudanca` |
| what they did at each event | `voluntario_historico` |
| the forum account, an address HR corrected, the name, a photo HR removed or changed | `pessoa_conta_mudanca`, `pessoa_email_correcao`, `pessoa_nome_mudanca`, `pessoa_foto_remocao` |
| ties to teams, and what HR decided | `pessoa_relacao_equipe`, `pessoa_relacao_avaliacao` |
| who read a CPF or a sensitive answer | `pessoa_acesso_restrito` |
| texts, and who accepted them | `voluntario_texto`, `voluntario_aceite` |
| a round's normal hours, its limit, how many approve | `voluntario_rodada_mudanca` |
| the demand | `voluntario_demanda_mudanca` |
| rules, head judges' requests, runs of the selection, changes by hand, approvals | `voluntario_regra_versao`, `voluntario_pedido_chefe`, `voluntario_selecao` and its tables |
| who was included without a sign-up, by whom and why | `voluntario_inclusao` |
| the allocation: each place, each version sent, each answer, each role given | `voluntario_alocacao`, `voluntario_alocacao_envio`, `voluntario_alocacao_resposta`, `user_role` |

**Everything else is in one table**, `voluntario_registro`:

- campaigns (dates, audience, form, state) and the exceptions to the audience,
  also when one is taken back;
- rounds, their event, their activities and their items;
- who became a leader, and who is not one any more;
- each mark of who came to work, made, changed or taken away: who did it and when,
  and not which mark it was. `voluntario_presenca` has the one that counts now;
- forms, e-mail texts, the sender, retention periods and the lists (ranks,
  committees, courses, the catalogue of activities);
- what a person, or HR for them, changes on the profile, their days and
  preferences, and each time a form is sent. The answers sent before stay in
  `voluntario_envio`;
- two records joined, or told apart, a pair that waits for the person
  (`pessoa.pedir_uniao`) and one that HR gave up on (`pessoa.desistir_uniao`), and what
  the retention deleted;
- each search for somebody to include, and each link sent again;
- each time somebody sees the caterer's list, or gives a food answer a name for
  the kitchen. Never the name.

| Column | What it says |
|---|---|
| `criado_em` | when |
| `quem`, `autor_id` | `usuario`: somebody of the staff, and which login. `pessoa`: the person themselves, on their page. `sistema`: nobody, a command that runs by itself or was run without `--autor`. `desconhecido`: the code forgot to say who, see below |
| `comando` | the command it was done with. Empty: a page |
| `acao`, `alvo` | what happened, and to which one, by its codes: `rodada.mudar`, `nacional-2027/presencial` |
| `pessoa_id` | the person it is about, if any |
| `campos` | each field that is different: `entrou` (it was empty), `mudou` or `saiu` |
| `antes`, `depois` | the values, **only of settings** |
| `dentro_de_id` | the load of a file that made this change |

**`desconhecido` is a mistake in the code**, and never somebody's name being
hidden: a page changed something and did not tell the service who was logged in.
The tests of the API fail when a request leaves such a row. To look for them,
which should give nothing:

```sql
SELECT criado_em, acao, alvo FROM voluntario_registro WHERE quem = 'desconhecido';
```

**A file that is loaded** has a row of its own, `arquivo.carregar`, with its
SHA-256, even when it changes nothing. What it changed points at that row. To
know if a file is the one that was loaded: `sha256sum <file>`.

**What is never there:** a CPF, a food answer, a photo, a token, a secret link.
Of a person, only WHICH fields changed: "telefone: mudou", and not the phone.

**Nobody changes it.** A row is written in the same transaction as the change: if
one fails, neither happened. MySQL refuses to change a row. Rows go only with the
person they are about, or after the period of `registro`, above.

There is no page for it yet (BAJAAPP-142). Until then, the last 20 changes:

```sql
SELECT r.criado_em, r.quem, u.username, r.comando, r.acao, r.alvo, r.campos, r.antes, r.depois
  FROM voluntario_registro r LEFT JOIN user u ON u.user_id = r.autor_id
 ORDER BY r.registro_id DESC LIMIT 20;
```

## Runbook: the e-mail service

`email-worker` is a container that is always running, like `push-worker`: the
image and the code of `baja-app`, with a quarter of a core and 128 MB at most.
It starts again by itself after an error, a restart of MySQL or of the server.
Every 15 minutes its process ends and another begins, which reads new code.

In production and on staging, from `baja-infra/`. `dc` stands for the whole
command, so define it once in the terminal. On staging, where `COMPOSE_FILE` is
in the `.env`, use `dc() { docker compose "$@"; }`:

```
cd /srv/baja/baja-sae-brasil-online/baja-infra
dc() { docker compose -f docker-compose.yml -f docker-compose.prod.yml "$@"; }
```

### Starting it for the first time

The old line stays in the crontab until step 6. That does no harm: only one can
send at a time, and the other one does nothing.

**1. How many?** For **production**, with Google Workspace, put this in the
`.env`:

```
VOLUNTARIO_EMAIL_POR_MINUTO=60
VOLUNTARIO_EMAIL_POR_DIA=1500
VOLUNTARIO_EMAIL_PERMITIDOS=*
KUMA_PUSH_URL_EMAIL=
```

**`VOLUNTARIO_EMAIL_PERMITIDOS=*` means everybody. Without it production sends
nothing.** If production is already sending with this line empty, see [Saying who
may receive](#saying-who-may-receive).

Google accepts 2000 in 24 hours from each account. If the forums or the
certificates use the same account (the same `SMTP_USER`) and send more than 500 a
day, lower the 1500. On staging, where Mailpit receives everything, use 60 and
10000. Then, in **production**, create a check for the service
where the other ones are (period 1 minute, grace 5 minutes) and put its address
in `KUMA_PUSH_URL_EMAIL`. **On staging**, look at the list first. It must have
only addresses of the team:

```
grep VOLUNTARIO_EMAIL_PERMITIDOS .env
```

**2. The migrations**, right after the new code arrives: until they run, nothing
can enter the queue, and a sign-up fails. As in [Deploying](#deploying), step 3;
these have no trigger, so steps 2 and 4 are not needed for them. Expected:

```
Executing migration PropelMigration_1798773001 up
Volunteer e-mails: urgent ones first (BAJAAPP-158)
...
Executing migration PropelMigration_1798773002 up
Volunteer e-mails: the limit of a day (BAJAAPP-158)
```

**3. The image.** The service needs `pcntl`, which the old image does not have:

```
docker image tag baja-app:latest baja-app:previous
dc build baja-app
docker run --rm --entrypoint php baja-app:latest -m | grep pcntl
```

Expected: `pcntl`.

**4. Start.**

```
dc up -d --no-deps baja-app email-worker
dc logs --tail 20 email-worker
```

Expected: `email-worker: started`, `email-worker: who may receive: everybody` (on
staging, `only` and the list), and **no** line with `NO HEARTBEAT WHILE THIS
LASTS`. If the old line is sending at that moment, there is one that says
`another program is sending the e-mails`, and then `all is well again`.

**5. Check it.**

```
dc exec baja-app php scripts/voluntarios-emails.php --situacao
```

Expected: `Serviço de e-mails: funcionando.`, and then the queue. Now ask for a
link with an address of your own, on the page of the volunteers. It arrives in
seconds.

**6. Take the old line out of the crontab.** It is in the crontab of root or of
the deploy user. Look at both, and keep a copy:

```
sudo crontab -l | grep -n voluntarios
crontab -l | grep -n voluntarios
sudo crontab -l > ~/crontab-before-158.txt      # or without sudo, for the deploy user's
sudo crontab -e
```

Delete **only** the line with `voluntarios-emails.php --enviar`. The lines of
`voluntarios-lembretes.php` and `voluntarios-retencao.php` stay. Then:

```
sudo crontab -l | grep -c 'voluntarios-emails.php'
sudo crontab -l | grep -c 'voluntarios-'
```

Expected: `0`, then `2`.

### When something is wrong

**Silence is the alarm**: the service opens the address in `KUMA_PUSH_URL_EMAIL`
once a minute only while all is well. HR sees the same as a notice in "Avisos".
The limit of the day is told in the same way, although there is nothing to repair:
Healthchecks.io takes any visit, also one that says "down", for "all is well".

```
dc ps email-worker
dc logs --since 30m email-worker
```

The reason is after `NO HEARTBEAT WHILE THIS LASTS:`.

| It says | Do |
|---|---|
| nothing, and `ps` does not say `Up` | `dc up -d --no-deps email-worker` |
| `the mail server says that the limit of the day was reached` | nothing: it tries by itself every 15 minutes, and goes on when one is accepted. **Do not restart it to hurry.** Something else used the same account, or it was used by hand: find out what, and lower `VOLUNTARIO_EMAIL_POR_DIA` by as much as that sends in a day |
| `VOLUNTARIO_EMAIL_POR_DIA was reached` | nothing: the messages go by themselves as the older ones turn 24 hours. Raise it only if you know that nothing else uses the account, and never above 1900 |
| `VOLUNTARIO_EMAIL_PERMITIDOS is empty` | say who may receive in the `.env`: `*` in production, the team on staging. Then `dc up -d --no-deps baja-app email-worker` |
| `VOLUNTARIO_EMAIL_POR_... is` or `SMTP_...` | fix it in the `.env`, then `dc up -d --no-deps email-worker` |
| `the mail server refuses every message` | the line above it that begins with `Mailer:` ends with the step and the code, such as `[AUTH LOGIN: 535 5.7.8]`, which is a wrong `SMTP_USER` or `SMTP_PASS`. [Google explains each code](https://support.google.com/a/answer/3726730). No message is lost, and it goes on by itself when the server accepts again. If the code is `4.7.28` or it says that there were too many, lower `VOLUNTARIO_EMAIL_POR_MINUTO` |
| `another program is sending the e-mails` for more than some minutes | the old line is still in the crontab, or somebody is sending by hand |
| `ended with an error` again and again | the line above it says why. MySQL down: the whole site has that problem |
| `Call to undefined function pcntl_...` | the image is the old one: step 3 |
| `Unknown column` or `SQLSTATE 42S22` | a migration did not run: step 2 |
| `message(s) were on their way when the last one died` | they are `incerto`: [what to do](#each-command-and-what-to-do) |

**Another number a minute, or another list**: change the `.env`, then
`dc up -d --no-deps baja-app email-worker`. The site also reads the list, to tell
HR when nobody may receive.

**To stop sending**, for as long as you want: `dc stop email-worker`. Messages
wait in the queue, and go when it starts again. Those that no longer make sense
by then do not go.

**New code** is read within 15 minutes. At once: `dc restart email-worker`.

### Saying who may receive

Until December 2026 an empty `VOLUNTARIO_EMAIL_PERMITIDOS` meant everybody on a
server with `ENV=prod`. Now it means nobody, and everybody is `*`. The order
matters, because **the old code does not know `*`**: it would give up every
message (`bloqueado`), and those do not go later.

1. Bring the new code. In up to 15 minutes the service reads it and stops sending.
   Messages wait, and none is lost.
2. In the `.env` of production: `VOLUNTARIO_EMAIL_PERMITIDOS=*`. Then:

   ```
   grep VOLUNTARIO_EMAIL_PERMITIDOS .env
   dc up -d --no-deps baja-app email-worker
   dc logs --tail 20 email-worker
   ```

   Expected: `who may receive: everybody`, and what was waiting goes at once.
3. Staging already has a list, and nothing changes there.

To go back to the old code: `dc stop email-worker`, empty the line in the `.env`,
bring the old code, and only then `dc up -d --no-deps baja-app email-worker`.

### Going back

```
dc rm -sf email-worker
```

Put the old line back in the crontab, from the copy of step 6. The old code works
with the new columns, so **leave the migrations as they are**. With the new code and
the old line, e-mails also go, every 5 minutes, but HR reads that they are
stopped: only the service says that it is there.

### Trying it on your computer

```
baja-infra/tests/app-stack/stack.sh up
baja-infra/tests/app-stack/stack.sh email-worker test
baja-infra/tests/app-stack/stack.sh down
```

The second takes about two minutes. It restarts MySQL and kills the service while
e-mails are leaving, and counts what arrived. Otherwise the service is off in the
test stack, and `stack.sh emails` sends what is waiting.

## Runbook: the scheduled commands

**Do not invite anybody before the pages of BAJAAPP-120 are live.** The links in
the e-mails open them, and until then they lead nowhere.

### Once

1. Load the file of the campaign ([above](#setting-up-a-program)), first
   without `--gravar`. Expected, with your own numbers:

   ```
   SIMULAÇÃO: nada foi gravado.
     ...
     textos              4
     formularios         3
     emails             10
     retencao            0
     campanhas           1
     rodadas             1
     itens               5
   ```

2. Look at each e-mail with `--previa`.
3. Start the [e-mail service](#runbook-the-e-mail-service) and check it.
4. Add the lines to the crontab of the server, with the folder of the stack:

   ```
   0 9 * * *    cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/voluntarios-lembretes.php --gravar >> /var/log/baja-voluntarios.log 2>&1
   30 3 * * *   cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/voluntarios-retencao.php --gravar >> /var/log/baja-voluntarios.log 2>&1
   ```

   With the deploy user's crontab, create the log first, as
   [`backup-restore.md`](backup-restore.md#setting-up-a-new-server) shows.

### Inviting

```
$ docker compose exec baja-app php scripts/voluntarios-convidar.php --campanha=exemplo-2027 --autor=<your username>
SIMULAÇÃO: ninguém foi convidado.
    312  a convidar
      0  já convidadas antes
     14  já inscritas
      2  pediram para parar
      9  sem e-mail
      1  suspensas
     40  de outro público
     23  sem formação cadastrada
```

It invites:

- whoever has worked in the program, or in one above or below it;
- whoever signed up to an earlier campaign of these;
- whoever has a registration in the program that is not a draft and was not
  refused. An import creates one for everybody in the spreadsheet, also for who
  could not come that year. A regional uses the registrations of BAJA, so its
  campaign invites those people too.

If the numbers look right, add `--gravar`.
The first line becomes `NA FILA.`, and the service sends the e-mails: at 20 a
minute, 312 take about 16 minutes, and nothing urgent waits for them. Running it again invites
nobody twice, only who is new since then. So run it again after an import.

**The link of an invitation works until the sign-ups of that campaign close**, and
for 30 days at least. The system looks at the closing date when somebody opens
the link. So when you move the date, the links already sent follow it. If you
close the campaign by hand, only the 30 days count.

`de outro público` are the people this campaign is not for.
`sem formação cadastrada` are those whose education we don't know: when the
campaign is for `nao_formados` or `formados`, they are not invited. To include them, add
`--com-formacao-desconhecida`. The page then asks for their education and shows
the right sign-up.

### Each command, and what to do

| Command | Normal output | Exit code 1 means |
|---|---|---|
| `voluntarios-lembretes.php --gravar` | `GRAVADO.`, e-mails and items | nothing was queued; it runs again the next day |
| `voluntarios-retencao.php --gravar` | `APAGADO.` and one line for each kind | the kinds not listed were not treated, or there is a line with `ATENÇÃO`: see [Photos](#when-the-retention-command-warns) |

`voluntarios-emails.php --situacao` says whether the service is running, and
counts the whole queue:

| State | What to do |
|---|---|
| `pendente` for hours | the relay is refusing. `docker compose logs email-worker` says why, after `Mailer:`. Each message is tried for about 15 hours |
| `incerto` | it may have gone. Ask one of them. To send again: `UPDATE voluntario_email SET estado = 'pendente' WHERE email_fila_id = ...` |
| `falhou` | `erro` says why. `endereco_recusado`: that address does not exist |
| `bloqueado` | the address is not on this server's list. Right on a test server, wrong in production |
| `cancelado` | it no longer made sense: they had signed up, or answered, or asked to stop |

If a reminder is missed because the server was down, it goes on the next day.

## Imports

`scripts/voluntarios-importar.php` reads one spreadsheet, saved as CSV, with
a **mapping file** that says what each column is. Neither belongs in the
repository, which is public.

### The mapping file

[`mapa.json`](../baja-php/scripts/voluntarios-exemplos/mapa.json) is a complete
example. `tipo`, `programa` and `pessoa` are required. The rest is only for
what the spreadsheet has.

| Key | What it says |
|---|---|
| `tipo` | a name for this import, up to 30 characters. Keep the same one when importing again |
| `cabecalhos` | 1 or 2 header rows |
| `pessoa` | columns of `nome`, `apelido`, `telefone`, `empresa`, `empresa_cidade`, `usuario_forum`, `sae_associado`, `cpf`, and `emails` (a list) |
| `ignorar_se` | rows to leave out: a column and the values that mean "out of scope" |
| `codigos` | the table of codes: what `SEG(1)` is in the catalogue. `null` means "ignore" (`ND`, `-`, `TBD`) |
| `historico` | one block per event: the certainty, the year **of the event**, `evento` (code) or `evento_texto`, and `dias` (column: date). Use `colunas` when the day is not known |
| `resultados` | a report round already done: the column, the round, the activity, and what each value means. `ano` and `evento_texto` are those of the event the reports are for, so that it counts as one event |
| `candidatura` | the state of each person in a round, and their availability and order of preference |
| `cargo` | the column, since when, and what each value means. "Comitê" is not a rank: say which one to suggest to HR, `"Comitê": {"sugerir": "juiz"}`. Whoever already has a rank keeps it |
| `areas` | the column, what separates one from the next, and which of our areas each value is; `null` means "ignore". Any other value is what the person wrote themselves ("Outro"): it goes to `pessoa.outras_areas`, separated by commas, and does not count as an unknown code. The list of areas does not grow. What is already there stays, and what passes 200 characters is left out with an `aviso` |
| `formacao`, `vinculos`, `participacoes`, `comite` | as in the example. `comite` has the columns of the committee seats file: `comite`, `funcao`, `inicio`, `fim` |

A column is written by its name, or as `"Alocação 2026 > 5ª"` when there are
two header rows. Capitals and accents do not matter.

A cell with several activities, `FIN/PROJ(Sus)`, becomes one history row for
each.

An empty cell means nothing: in `resultados`, that the person was not assigned
to that round. If empty has a meaning in your spreadsheet, say so in `valores`:
`"": "nao_selecionado"`.

### Running it

1. Put the files in the container ([above](#files-and-the-container)).
2. **Simulate.** This writes nothing:

   ```
   docker compose exec baja-app php scripts/voluntarios-importar.php --mapa=/tmp/vol/mapa.json \
       --arquivo=/tmp/vol/planilha.csv --detalhes=/tmp/vol/detalhes-1.csv
   ```

   Every run writes a new details file, so give each one a new name:
   `detalhes-2.csv`, `detalhes-3.csv`.

   It prints counts and row numbers, never names:

   ```
   SIMULAÇÃO: nada foi gravado.
   5 linhas lidas.
     pessoa nova               2
     pessoa já cadastrada      0
     pendente                  1   linhas 7
     ignorada                  1   linhas 6
     erro                      0
     aviso                     0
     e-mail a conferir         0
     código desconhecido       0
   Seria gravado:
     CPFs                      2
     cadastros aprovados       2
     ...
   ```

3. **`código desconhecido`**: the codes are in the details file. Add them to
   `codigos`, or to the `valores` of their block. Nothing can be written until
   there are none. An area of expertise is never here: look at how many
   `outras áreas` there are, and if one of ours was only written in another
   way, add it to `valores`.
4. **`pendente`**: the system cannot tell who the person is. In the details
   file, fill in the column `decisao` with `nova` (someone new), `ignorar`, or
   the code of the person, copied from the column `pessoas`. Then pass that
   file as `--decisoes`. Do not change the spreadsheet in between: a decision
   is about the row as it was. The code of a person accepts the whole row, its
   e-mails too.
5. **`erro`**: that row was left out, and the reason is in the details file.
   **`aviso`**: the row goes in, without the part that was not understood or
   that is different from what the system already has.
   **`e-mail a conferir`**: the person was already here and does not have that
   address. The row goes in without it. If the address is theirs, the code of
   the person in `decisao`, as in step 4, adds it. An address is how people log
   in, so look at who the row is about first.
6. **Write**: the same command, with a new `--detalhes`, the same `--decisoes`
   if there was one, and `--gravar --autor=<your username>`.
7. Run step 6 once more, with another `--detalhes`. It must say `nada: tudo já
   estava no sistema`.
8. **Delete** the spreadsheet, the details and the decisions files.

### How it recognises people

By CPF, then e-mail, then forum username. Never by name. It stops and asks when
the CPF and the e-mail point at different people, when the CPF belongs to
someone with another name, when more than one person typed that CPF, when the e-mail belongs to
someone with another name or another CPF, when only the username and the name
agree and the e-mail does not, and when the row has only a name.
Someone new with the name of somebody already there is created, and the pair
goes to `pessoa_duplicata`, [to be decided by you](#two-records-of-one-person).

Somebody who is already here gets no new e-mail address without a decision:
the row goes in, and the address is listed in `e-mail a conferir`.

What is already in the system is never replaced. If the phone, the rank, a
result or the days are different, the ones in the system stay, and the row gets
an `aviso`. Everybody imported also gets a
[registration](#registration-and-approval). So when two spreadsheets cover the same round, import the one with
the final states first. Importing sends no e-mail.

## Two records of one person

Somebody who was imported may come back with another address and say "I am
new". The system notices the same name, e-mail, CPF or forum username, and
lists the pair. **It never joins them by itself.** HR decides in "Repetidos" or
with the command below, which has the same rules. Seeing the list needs
`voluntario.manage`, and deciding needs `voluntario.approve`: joining somebody to
an approved record approves them.

A CPF counts as a sign also when the person only typed it. Then the page says,
beside the sign, that nobody checked it.

### The person confirms

After a join, whoever has the account reads both records. So when the account
would get to a record that it did not have, **the person confirms first**, with a
link sent to an address of that record:

| | What happens when HR says "same person" |
|---|---|
| neither record has an account | joined at once |
| that account already proved an address of the other record | joined at once |
| anything else | the link goes, and the pair waits |

- **Proved** means that the account opened a link sent to that record, or that
  it confirmed, since it was connected, the same address on its own record. It stops
  counting when the account is taken off, or when the other record gets another
  address.
- The link is the e-mail `link_conta`, and only goes to an address that was
  already on the other record, never to one that the account brought.
- **While the pair waits** it stays on the list, with "Esperando a pessoa confirmar" and
  the date. The records are still two: neither HR nor the person sees more than before.
- **The person** opens the link, signed in with the account of the record that
  stays, and presses "Sou eu". The two are joined then, as HR decided.
- **HR may** send the link again, correct the address with "Corrigir o e-mail"
  ([the same rules](#sign-up)), or give up: the link stops working, and
  the pair goes back to the list. A record with no address gets one the same way.
  At most 3 links in 24 hours for one address.
- **The link has a term.** When it is over, the pair says so.
- **If the person confirms before HR decides,** nothing is joined, and the page
  tells them that HR will look. HR's decision then joins at once.
- If something that stops a join appeared while the pair waited, such as a second
  CPF, or whoever decided may not decide any more, the pair goes back to HR.

Everything that stops a join is checked before the link goes, so nobody is asked
to confirm what would be refused.

### With the command

1. Make the list. The file has personal data, so it goes to the folder of
   [Files and the container](#files-and-the-container):

   ```
   docker compose exec baja-app php scripts/pessoa-duplicatas.php --autor=<your username> --detalhes=/tmp/vol/pares.csv
   ```

   Expected: `12 par(es) para decidir.`, or `Nenhum par para você decidir.` In
   the file, `espera desde` has a date when the pair waits for the person.
2. Each pair has two rows, one for each record. Compare them and fill in
   `decisao` on **one** of the two:

   | Write | When |
   |---|---|
   | `mesma` | the same person. Write it on the record that **stays**: its name and its forum account are the ones that count. What is empty there is taken from the other |
   | `mesma-cpf-errado` | the same person, and the CPF of the **other** row is wrong. It is deleted. Ask the person first |
   | `diferente` | two people. They are not listed again |

   A pair left empty stays on the list. **A pair is decided once**: a second
   decision is refused, here and on the page. To undo a join, see
   [Undoing](#undoing). A pair said to be two people comes back only if both
   turn out to have the same CPF.
3. Simulate, and then add `--gravar`:

   ```
   docker compose exec baja-app php scripts/pessoa-duplicatas.php --autor=<your username> --decisoes=/tmp/vol/pares.csv
   ```

   It prints one line for each pair, with codes and no names. One that is
   refused does not stop the others. When some of them wait for the person, the
   last line says how many: `Dos feitos, 2 espera(m) a pessoa confirmar pelo link: só então os cadastros se juntam.`
4. Delete the files.

What a person can have only one of is settled when joining:

- **CPF:** two different CPFs mean two people, so it is refused.
- **Forum account:** if both have one, the account of the record that stays is
  kept. Tell the person which.
- **Round:** if both signed up to the same round, the one with a place counts,
  or else the last one sent. The other is withdrawn, and the reason is written
  down. If both have a place, it is refused: withdraw one first.
- **Answers kept for the next event** ("guardar para o próximo evento"), such as
  the diet: the ones of both are deleted, and the result says so. The
  person answers again at the next event.

### Undoing

```
docker compose exec baja-app php scripts/pessoa-duplicatas.php --autor=<your username> --separar=<code> --gravar
```

The code is the one of the record that was joined to the other: step 3 printed
it. Joining moves nothing, so each record has again what was its own. What does
not come back by itself: a withdrawn sign-up, a deleted CPF, and a forum
account that was let go (the person asks for a link on the sign-up page), and
the kept answers. To join the two again, the person confirms again.
Anything written after the join stays on the record that stayed.

## An account on the wrong record

Somebody else's forum account is connected to a person's record. A platform
administrator takes it off:

```
docker compose exec baja-app php scripts/pessoa-soltar-conta.php --autor=<your username>
```

It asks who on the terminal (CPF, e-mail or code of the **record**), and why. It
only shows what would change. `--gravar` does it, all or nothing:

- the account is off, and neither an equal address nor a link connects it to this
  record again;
- the addresses it brought are gone, and the one from before it is the main one
  again;
- the roles its login got through this person end, as leader of an activity or
  for a place, and the command lists them. A role from anywhere else stays;
- food and other sensitive answers are deleted, also what was kept for the next
  event.

**Then check the record with the right person:** name, phone, CPF, photo,
education, teams, history and sign-ups. The other account may have changed them,
and nobody can tell from here. They connect their own account with the link of
"Já fui voluntário". If the command says that no address is left, HR writes one in
"Corrigir o e-mail".

An address saved before migration `PropelMigration_1798775000` counts as brought
by the account when it was saved after the account connected.

## Giving a person a copy of their data

The law (LGPD) lets a person ask what we hold about them.

```
docker compose exec baja-app php scripts/pessoa-exportar.php \
    --pedido=LGPD-2027-003 --autor=<your username> --arquivo=/tmp/vol/copia.html
```

It asks who on the terminal, as erasing does, and makes a page that opens in any
browser. Your user needs `voluntario.manage`, `voluntario.read_cpf` and
`voluntario.read_sensitive` in every program. Expected: the person's initials,
then `PRONTO: o arquivo tem N partes.`

1. Copy the file out of the container and **read it**: an answer may name
   somebody else.
2. Give it to the person, and to nobody else.
3. Delete it, on your computer and in the container.

**The copy is complete, or there is none.** It has the CPF and the sensitive
answers, the photo inside the page itself, and every change to their record. If one cannot be read, no file is
left. Every read of a CPF or a sensitive answer is written down.

Two things are not handed over by accident. The copy says that they exist:

- **What HR wrote for itself,** such as the reason of a refusal. The command says
  how many of these notes were left out. `--com-anotacoes` puts them in.
- **A result that was not published.** The person can ask for another copy later.

Not in it, so check them by hand: certificates, the login in the judge area and
the forum account. Also left out: who in the staff did something, and that another
record looks like this one, because both are about somebody else.

A new table or column about a person must go into
`Baja\Pessoa\ExportacaoPessoa`. `ExportacaoPessoaTest` fails until it does, or
until the test says why not.

## Erasing a person

```
docker compose exec baja-app php scripts/pessoa-excluir.php \
    --pedido=LGPD-2027-003 --autor=<your username>
```

It asks who on the terminal (CPF, e-mail or code), so that nothing personal
stays in the shell's history. It shows what would be erased. `--gravar` erases
the person, every duplicate record of theirs, and everything tied to them, the
photo's files too.

**Then run the lines it prints.** They add the erasure to the erasure log
([`backup-restore.md`](backup-restore.md)), which repeats it after a backup is
restored. The log gets a random code, not the person's name.
`--pendentes` lists what was erased and is not in the log yet.

**In the backups** the person stays for 35 days, only in the daily ones, and about 30
more in Drive's trash: about **65 days**. They are never in the monthly and yearly ones
([the periods](backup-restore.md#how-long-an-erased-person-stays-in-the-backups)).

Not erased, so check them by hand: certificates, the forum account, and the
person's login in the judge area. When the person connected their forum account,
the login is known by the account's number, and the command refuses while it has
roles, unless you use `--manter-papeis`. For the others it can only warn when a
login has the same name as the forum username they wrote.

Importing an old spreadsheet again brings the person back. Take their row out
first.

## For developers

Start at `Baja\Voluntario\Servicos::daAplicacao()`, which has every service
ready. A service that takes a `User` checks what that user may do. The others
do not, except where they hand over a CPF or a sensitive answer: **a page must
first ask** `Authorization::can(...)`, and `acesso->exigir(...)` for one person.

### For the volunteers' pages (BAJAAPP-120)

The e-mails already point at these addresses, on the `app` subdomain:

| Address | What the page does |
|---|---|
| `/voluntarios` | the sign-up, and later the items |
| `/voluntarios/entrar#<secret>` | asks the person to sign in to the forum, then `contas->usarLink(secret, account, program)` |
| `/voluntarios/parar#<secret>` | after a click, `convites->parar(secret)`. Works without signing in |

The secret is after the `#` so that it never reaches a log. JavaScript reads it
and sends it **in the body** of a POST. Do not put it in an address.

1. `$conta = $s->forum->buscar($forumUserId)`, with the id from the forum's
   session. Null: no active account.
2. `$s->contas->entrar($conta, $programa)` says who it is, or null. On null,
   offer both ways, always with the same words: "I am new" (`contas->criar`) and
   "I volunteered before" (`contas->pedirLink`). `criar` is refused (`ESTADO`)
   while `programas->cadastroAberto($programa)` is false: say so before they type. When `conectada_agora` is true,
   tell them that the account was connected to an existing record.
   **An invitation somebody forwarded.** Before `usarLink`, show
   `contas->lerLink(secret, $conta)`: "Este convite foi enviado para Ana", with
   "Não sou eu". It changes nothing, and gives the first name, the campaign and
   `finalidade` (`convite` or `conta`). When `ja_conectada` is true there is
   nothing to ask. Null means that the link does not work: say the same thing
   whatever the reason, and offer the two ways above. It takes the account
   because **only somebody signed in may see that name**.
3. **Asking to be a volunteer comes first**, once for all years:
   `voluntariado->situacao($pessoaId, $programa)` and `pedir(...)`, in
   [the profile](#the-profile-for-every-person-bajaapp-135). **Somebody from the
   old spreadsheets may already be `aprovado`**: they stay approved.
4. `campanhas->abertas($programa)` has the open campaigns with their rounds,
   dates and event names. It works without a login. Then the event's own form:
   `inscricoes->formulario($campanhaId, $pessoaId)`, `salvarRascunho(...)`,
   `inscrever(...)`. It works while the registration waits for HR, and is
   refused (`ESTADO`) before it is sent or after it is refused.
5. Send the form's `versao_id` and the notice's `texto_id` back with the
   answers. `RespostasInvalidas::$erros` has a message for each question.
   `Respostas` describes the format of each answer.

   **Drafts.** `formulario()` gives `salvo` (the last save: `envio_id`,
   `estado`, `em`) and `guardadas` (the questions with a saved answer that never
   comes back to a page, because it is sensitive). To save:

   - give `salvarRascunho` the `envio_id` the page started from, or null. Keep
     the one it returns for the next save. If something newer was saved on
     another device, it is refused with `DESATUALIZADO`, and nothing changes:
     tell the person, and load the page again.
   - it returns `em`, when it was saved, and `erros`, by question. Those were left
     out, and the others were saved.
   - for a question in `guardadas` that the person did not touch, send
     `{"manter": true}`, in a draft and also in `inscrever()`. Leaving it out erases it.
6. `inscricoes->ler($campanhaId, $pessoaId)` has the state of each round **as
   the person may know it** (`EstadoPublico`), ready to show in `rotulo`. For
   somebody refused, `contato` is the address to write to. Never read
   `voluntario_candidatura.estado` for the person's page: before the result is
   published it says what they must not see yet.
   **Everything they signed up to:** `inscricoes->minhas($pessoaId)`, for the
   first page. It has every event that is not over, of any program, **also after
   sign-up closed**, which `campanhas->abertas()` does not. `recebendo` says
   whether the answers can still be changed. The states are the public ones.
7. For an item, **always** `inscricoes->exigirDona($candidaturaId, $pessoaId)`
   before `itens->...`: those functions trust the number they are given.
   `itens->preenchimento($itemId, $candidaturaId)` has what to fill in
   beforehand. Its `sigilosas` are the person's diet: only for their own page,
   never for HR's. When `sigilosas_de` is `inscricao`, say that they come from
   their sign-up; when it is `guardadas`, from the last time. In both cases ask
   them to check. They are confirmed only after the person sends them, and the
   consent box always starts unticked. Sensitive questions in a row with the same
   `texto` have one text and one box, after the last of them. Each answer is still
   sent with its own `consentimento`, and taking it back removes them all.
8. When `pode_guardar` is true, show "Guardar para o próximo evento". It must
   **start unticked every time**, and goes in the last argument of
   `itens->responder(...)`. Sent unticked, it deletes what was kept. Say that
   next to it when `guardadas->tem($pessoaId)` is true. A button to delete it at
   any time calls `guardadas->apagar($pessoaId)`.

9. **What they will do at the event:** `minhaAlocacao->ler($candidaturaId, $pessoaId)`
   has the days, hours and activities that HR last sent, and what changed since
   the version before; null while nothing was sent. `mensagem` is what HR wrote to
   them with it, or null: show it at the top. `mensagens_anteriores` came with
   the versions before. Each day has `orientacoes`:
   under the name of the activity, the link of its WhatsApp group (`whatsapp`)
   and a short text (`nota`). Either may be null, and the list may be empty. An
   item of the kind `alocacao` in `itens->da()` means: show this, with two buttons. "Confirmar"
   is `minhaAlocacao->confirmar`, and also confirms the place at the event.
   "Não posso em alguns dias" is `naoPosso`, with the days: they keep their
   place, and HR decides. Leaving the event is another button, apart from
   these two: `inscricoes->desistir`. Send back the `numero` they had on
   screen. On `DESATUALIZADO`, tell them that it changed and load it again.
   `minhaAlocacao->resumo` says the same in short, for a list of their sign-ups: is
   there something to read, something to answer, and did it change.
   The page is `/voluntarios/atividades` (BAJAAPP-152), over `GET
   /api/app/volunteer/signup/activities` and its two answers, `confirm` and
   `cannot`. While nothing was sent, the answer is the same 404 as for a sign-up
   that does not exist, so trying the address tells nobody what HR is preparing.

**The person's own page** is [the profile](#the-profile-for-every-person-bajaapp-135).
What to say to somebody whose CPF is already on another record: nothing. The
page shows it like any other CPF, and only HR sees that it is on two records.
When HR [checks it](#cpfs) with the other person, the profile asks for the
number again, and does not say why.

`pedirLink` reads the address as the profile does, so a space in the middle does
not matter. **Do not check it before**: what is not an address is refused with
`RespostasInvalidas` (`email`), which says nothing about who is on file.

`pedirLink` sends at most one e-mail to a person every 15 minutes. **Limiting
how often one visitor may ask is up to the endpoint.** Cross-site request
protection is too.

### The profile, for every person (BAJAAPP-135)

One profile, "Meu perfil", in cards that are saved one by one. It takes the
place of the old registration form. See [what went away](#what-went-away).

**Why we ask.** Each field has one line for the person (`porque`), in
`ParteVoluntarios` and `Perfil`. It is a promise about what SAE does with the
data, so it only says what SAE confirmed. Where nothing uses a field yet
(company, city, areas, other areas), it only says that it is optional and who sees it.

**Who to write to.** A message that tells the person to write to somebody has the
address: `responder_a` of the program (`remetente` in the JSON file). Without
one, that sentence is left out.

`$pessoaId` is always the person who is signed in, worked out from the forum
account (`contas->entrar`). Never take it from the page.

#### Errors, the same everywhere

| What is thrown | When | What the page does |
|---|---|---|
| `RespostasInvalidas`, `->erros` | a field is wrong. Key: the field, or `formacoes.1.ano` in a list. Value: the message | shows it at the field |
| `Recusado::DESATUALIZADO` | the card was changed after the page read it | reads the card again, keeps what was typed |
| `Recusado::ESTADO` | not possible now. The message says why | shows the message |
| `Recusado::NAO_EXISTE` | it does not exist, or it is somebody else's. The same words | shows the message |

#### The cards: `perfil`

```php
ler($pessoaId, $programa): array
cartao($pessoaId, $programa, $cartao): array
salvar($pessoaId, $programa, $cartao, $versao, $privacidadeId, $dados): array
```

`ler()` returns:

```
topo         nome, chamar (nickname or first name), iniciais, papeis (list of words)
privacidade  texto_id, titulo, endereco, corpo, vista      vista false: show it before the first save
cartoes      only the ones this person should see, in order. Each one:
    codigo     contato | identificacao | foto | formacao | trabalho | historico | equipes | preferencias
    versao     give it back to salvar(). It changes when the content does
    vazio      bool
    dados      see below
    campos     field => { obrigatorio, porque }     porque: one line, why we ask
    corrigir   field => message                     on file, but wrong or missing
```

`salvar()` saves that card and nothing else, and returns it as it is now, plus
`sugestoes`: field => a version that looks more right (`ANA SILVA` => `Ana
Silva`). It never changes what was typed. A field that is not in `$dados` stays
as it is. An old wrong value that was not touched only stops the save when the
field is required.

| Card | `dados` when read | `$dados` to save |
|---|---|---|
| contato | `telefone` (+5519999999999), `telefone_mostrado`, `emails`: list of `email`, `principal`, `confirmado`, `esperando` (its link was not opened yet) | `telefone`. E-mails: `emailsPessoa` |
| identificacao | `nome`, `apelido`, `cpf` (masked, or null), `sem_cpf`, `identidade_conferida` | `nome`, `apelido`, and `cpf` or `sem_cpf: true`. Leave `cpf` out to keep the one on file |
| foto | `codigo` (null: no photo), `enviada_em`, `removida`, `trocada` | never with `salvar()`: see [The photo](#the-photo) |
| formacao | `formacoes`: list of `nivel`, `curso`, `escola`, `concluida`, `ano`; `confirmada`; `niveis`: the options; `niveis_antigos`: names of levels nobody can choose any more | `formacoes`, whole. The same list again means "Continua igual" |
| trabalho | `empresa`, `cidade`, `areas`, `opcoes_areas`, `outras_areas` (what is not in the list, in their own words) | `empresa`, `cidade`, `areas`, `outras_areas` |
| historico | what `historicoProprio->ler()` gives | never with `salvar()` |
| equipes | `tem_vinculo`, `texto`, `respondida_em` | `tem_vinculo`, and `texto` for a "sim" |
| preferencias | `camiseta`, `tamanhos`, `recebe_convites`, `guardadas` (the diet they asked to keep) | `camiseta`, `recebe_convites`. The diet: `guardadas->apagar()` |

- `ano` is the year of graduation, or the one they expect when the course is
  not finished. It is required, with `nivel`, `escola` and `concluida`. `curso`
  is not.
- `medio` (Ensino médio) is a `nivel` only for whoever already has it.
- A CPF that is on another record is saved like any other. Nothing in the
  answer tells the difference: not the mask, not a warning.
- The 6th CPF in an hour is refused with `ESTADO`.
- `guardadas` is empty until SAE sets how long the diet may be kept.

Which cards and fields somebody sees comes from the parts of the platform they
belong to. Each part says it in one class, a `Baja\Perfil\ParteDaPlataforma`.
Everybody sees `contato` and `identificacao`, without the CPF. Volunteering is
the only part for now.

**Somebody with no record yet** goes through "Is this you?" as before
(`contas->entrar`, `criar`, `pedirLink`, `usarLink`). `ler()` needs a `$pessoaId`.

**Privacy.** There is one text, SAE's own policy. It is the text `privacidade`
of the program, with its address and version. `salvar()` writes down which
version the person saw.

#### More e-mail addresses: `emailsPessoa`

```php
pedir($pessoaId, $programa, $email): void      // sends a link. The same answer when somebody else has that address
confirmar($secret, ContaForum $conta): int     // page /perfil/email, with the secret after the "#"
cancelar($pessoaId, $email): void              // one that still waits
remover($pessoaId, $email): void               // any but the main one, which is the forum's
```

One that waits is in `emails` with `esperando: true`, and counts for nothing.
The link works only for the account that asked for it, for two days. One person
may ask for five messages a day, and one address gets three at most, and what nobody proved is deleted after a
week. The text of this e-mail is `confirmar_email`. It cannot have the person's
name, because it may reach a stranger. Until HR writes it, `pedir()` refuses
(`ESTADO`), and nothing else is affected.

#### What they did at Baja: `historicoProprio`

```php
ler($pessoaId, $programa): array               // fatos, eventos, novato, nunca_participou
opcoes($programa): array                       // eventos (codigo, nome, ano), atividades (a tree in order, with nivel)
adicionar($pessoaId, $programa, $fato): int[]  // evento, or evento_texto and ano; and atividades (a list), or atividade (one)
corrigir($pessoaId, $programa, $historicoId, $fato): int
remover($pessoaId, $historicoId): void
nuncaParticipei($pessoaId, $programa, $nunca): void
apontarErro($pessoaId, $historicoId, $texto): void
responder($apontamentoId, $corrigido, $user): void     // HR
```

With `atividades`, everything they did at one event is saved at once, or
nothing is: when one of them is already there, the message under `atividades`
says which. For each activity with `pede_qual` (in `opcoes`), `quais` has what it
was: `[12 => 'Montagem das tendas']`. What is wrong with it comes under `qual_12`.

The name of an event is its `titulo` ("Baja SAE BRASIL - 2026"), with no HTML in
it (`NomeEvento`). Somebody who types that name, or the long one, gets the event
of the list.

Each fact has `historico_id`, `evento`, `evento_codigo`, `atividade_catalogo_id`, `ano`, `dia`, `atividade`,
`atividade_texto` (what they answered to "Qual?", or null: show it beside the activity), `certeza`,
`certeza_rotulo`, `resultado`, `minha` (they wrote it, so they may correct or
remove it), `apontada` (they said it is wrong, and HR did not answer yet) and
`conferida` (HR answered that it is right).

`eventos` is in how many events they took part: the larger of the number they
declared in earlier years and the events here. `novato` is somebody with
nothing on record, no number declared before, and "Nunca participei" ticked.

#### Becoming a volunteer: `voluntariado`

```php
situacao($pessoaId, $programa): array
pedir($pessoaId, $programa, $privacidadeId, $cartoes = [], $motivacao = null): array
```

`situacao()` gives `estado` (null: never asked), `rotulo`, `mensagem` (from HR),
`pedido_em`, `pede_motivacao` (they have no history, so the page may ask why
they want to take part) and what is still missing:

```
faltas: list of { cartao, campo, motivo: falta | corrigir | confirmar, mensagem, porque }
```

It also has `privacidade` and `cartoes`, as in `perfil->ler()`, with every card
of a volunteer: before they ask, `ler()` shows only the two of everybody.

`confirmar` needs one tap, "Continua igual": save that card again as it is.

`pedir()` saves the cards it gets and asks HR, all of it or nothing.
`$cartoes` is `card => { versao, dados }`, and may be empty. The keys of its
errors have the card first: `contato.telefone`. It returns `estado` and
`avisos`. When HR asked for more information, it sends the request again. There
are no drafts in this part: the page keeps what was typed until it is sent.

After HR approves, nothing in the profile needs another approval. Only a
changed answer about teams waits for HR again.

#### Signing up: `campanhas`, `inscricoes`

```php
campanhas->abertas($programa)                  // as before, + publico (todos | nao_formados | formados), publico_rotulo
campanhas->paraPessoa($programa, $pessoaId)    // campanhas: only the ones for them; falta_formacao: bool
inscricoes->formulario($campanhaId, $pessoaId) // as before, + faltas, regras, equipes { tem_vinculo, texto, respondida_em }
inscricoes->inscrever($campanhaId, $pessoaId, $versaoId, $privacidadeId, $entrada, $equipes): array
```

- In `inscrever()`, `$equipes` null means "Continua
  igual". `['tem_vinculo' => ..., 'texto' => ...]` means "Mudou".
- Whoever never asked to be a volunteer cannot sign up (`ESTADO`): take them to
  `voluntariado` first. HR does not have to have approved it.
- With something in `faltas` it refuses (`ESTADO`). Here `faltas` also asks for
  the history once: an event, or "Nunca participei".
- `falta_formacao: true`: there are sign-ups we cannot offer, because we don't
  know their education. Ask for that card, and then read the list again.
- **Two events on the same days** are refused, also with HR's exception. The
  message says which one to leave, and where: it calls the page "Minhas
  inscrições".
- Drafts, `ler`, `minhas`, `desistir` and `cancelar` stay as they are.
- A sign-up already sent stays theirs when their education changes. HR sees it
  in `fora_do_publico`, and decides.

#### For HR setting up an event (BAJAAPP-134)

They are in `Baja\Voluntario\Preparo`. All take the campaign (any one of the event)
or the round, and the user, and ask what that user may do.

| | |
|---|---|
| `copiaEvento->previa()`, `criar()` | a new event from another |
| `situacao->ler()`, `abrir()`, `encerrar()` | what is missing (`falta`) and worth a look (`conferir`) in each sign-up; opening; closing |
| `datasEvento->previa()`, `gravar($campanhaId, $pedido, $marca, $user)` | names, dates and deadlines, all at once. `$marca` comes from `previa`: `DESATUALIZADO` when the effects are no longer the ones that were read |
| `atividadesRodada->ler()`, `mudar()` | the activities of a round, all at once. `EM_USO` says who counts on one |
| `itensRodada->ler()`, `opcoes()`, `adicionar()`, `previa()`, `mudar()` | what is asked after the selection |
| `textosEvento->emails()`, `previaEmail()`, `salvarEmail()`, `textos()`, `novaVersao()` | the e-mails, and new versions of the texts |

#### For HR

| | |
|---|---|
| `campanhas->definirPublico($campanhaId, Publico, $user)` | who a campaign is for |
| `campanhas->abrirExcecao($campanhaId, $pessoaId, $motivo, $user)`, `tirarExcecao($campanhaId, $pessoaId, $user)`, `excecoes($campanhaId, $user)` | one person who is not in it; the list of them |
| `analiseCadastros->ler(...)` | + `faltas` (as in `situacao()`), `corrigir` (`card.field` => what is wrong on file, also in fields that are not required), `motivacao`, `nome_mudou` (`antes`, `depois`, `quando`; or null), and in `historico`: `historico_id`, `da_pessoa`, `apontamento` (`apontamento_id`, `texto`, `quando`; or null) |
| `analiseCadastros->conferirNome($pessoaId, $manterConferida, $user)` | a name changed after the identity was checked: the check stays or falls |
| `analiseCadastros->listar(...)` | + `nome_mudou` and `apontamentos` (a number) in each item; + filters `contato`: `telefone_errado` (none, or one that cannot be right) or `email_errado` (none, or our last message to it was refused); `nome`: `mudou`; `historico`: `apontado` |
| `analiseInscricoes->listar(...)` | + `fora_do_publico` in each item, and as a filter (`sim`). `resumo()` has how many, and `campanhas()` has `publico` and `publico_rotulo` |
| `historicoProprio->responder(...)` | answers "this is wrong". For "it is right as it is": correcting the line answers by itself |
| `historicoRh->opcoes($programa, $user)` | what to choose from: `eventos`, `outro_evento` (one that is not in the list may be typed), `atividades`, `certezas`, `resultados` |
| `historicoRh->corrigir($historicoId, $dados, $motivo, $user): int` | corrects a line of ours. [HR of a regional](#hr-of-a-regional): only of its own events. `$dados` has only what changes: `evento`, or `evento_texto` and `ano`; `atividade`; `dia`; `certeza`; `resultado`. `RespostasInvalidas` by field, or `motivo` |
| `historicoRh->anular($historicoId, $motivo, $user)` | it did not happen |

A line the person wrote (`da_pessoa`) is refused with `ESTADO`: it is theirs. One
that somebody corrected meanwhile is `DESATUALIZADO`: load the page again.

**Rank and "Comitê"** ([what each one is](#the-model)):

| Where | What there is |
|---|---|
| `analiseInscricoes->listar()` | each item has `papel` (what they are at the event: `codigo` and `nome`, or null) and `cargo` (the rank). Each of its `rodadas` has its own `papel`. Filters: `papel` (`comite`, the code of a rank, or `sem`) and `cargo` (the rank) |
| `analiseInscricoes->totais()` | `por_papel` beside `por_cargo`, for the round and for each day. In `por_papel` everybody counts once, as they are at the event |
| `analiseCadastros->ler()` | `cargo`, and `comites`: the seats they have today (`comite`, `funcao`, `programa_id`, `abrangencia`, `inicio`, `fim`) |
| `analiseCadastros->listar()` and `ler()` | `cargo_sugerido`: `cargo_id`, `codigo`, `nome`, or null. Offer it when approving. Do not work it out from the education: it may come from an import |
| the profile, `topo.papeis` | the rank and the seats, as text: `["Juiz", "Comitê nacional (Coordenador)"]` |

On pages about an event, and in its spreadsheets, show `papel`.

In the selection, `selecoes->candidatos`, `candidatos->quemCabe` and
`candidatos->daAtividade` also have `papel` (`codigo` and `nome`) beside `cargo`,
which there is only the name of the rank. So do `alocacoes->pessoas` and
`quemPode` in the allocation. The facts of the rules did not change:
`cargo` is the rank, and `comite_nacional` and `comite_regional` are about seats.

Reading needs `voluntario.read`, changing `voluntario.manage`, and `conferirNome`
`voluntario.approve`. The
e-mail texts of one campaign are in the JSON file, as `"emails"` inside the
campaign: `convite`, `inscricao_recebida` and `lembrete`. One that is not there
is the program's. `"publico"`, also there, says who the campaign is for.

**Without a finished degree** (`nao_formados`, the "Comissários") are students,
and also who neither graduated nor studies. **With one** (`formados`) includes
who studies for another one. A technical course is not a degree. When what
is on file does not say, we ask, and `voluntarios-convidar.php` does not invite
them: it shows how many they are, and `--com-formacao-desconhecida` includes them.

**Two campaigns for one event** have separate demand, leaders and allocation:
HR splits the people it needs between them. BAJAAPP-131 will show both totals
side by side.

#### Checking what is typed: `Baja\Validacao`

`Cpf`, `Telefone`, `Email`, `NomePessoa` and `Ano` have no database. Each
answers with `guardado`, `mostrado`, `erro` and `sugestao`.
`docs/validation-cases.json` has every rule as an example, and **both test
suites read it**: a rule changes there first.

Phones: in Brazil, one of the 67 area codes, the 9, and 8 more digits. From
another country, "+", and 8 to 15 digits. There is no library for it: the usual
ones accept landlines, and the server's and the browser's could disagree.

The tests need that file. The dev container does not have `docs/`, so there
they are skipped, unless you copy it:
`docker cp docs/validation-cases.json <container>:/var/www/docs/`.

#### In the database

`PropelMigration_1798650000` only adds. `PropelMigration_1798650100` removes
what is [no longer used](#what-went-away). `PropelMigration_1798650200` adds one
column, for the rank an import suggests, `PropelMigration_1799710000` the
other areas, `PropelMigration_1799720000` the photo that HR
chose, and `PropelMigration_1799900000` who turned off an e-mail.

| Table | Change |
|---|---|
| `pessoa` | + `camiseta`; + `cpf_situacao`, copied from `voluntario_cadastro`; + `cpf_final`, the last digits of a CPF that is on another record, so that it is shown like any other; + `outras_areas`, up to 200 characters |
| `pessoa_formacao` | + `confirmada_em`: when the person last said that it is right |
| `pessoa_email_pendente` | new: addresses that wait for their link. Apart from `pessoa_email`, because an address there connects an account |
| `pessoa_nome_mudanca` | new: a name changed after the identity was checked, for HR |
| `voluntario_historico` | + `da_pessoa`: the person wrote it |
| `voluntario_historico_apontamento` | new: "this is wrong", and what HR did |
| `voluntario_cadastro` | + `motivacao`, `nunca_participou_em`; + `cargo_sugerido_id`, the rank an import suggests to HR |
| `voluntario_campanha` | + `publico` |
| `voluntario_campanha_excecao` | new: campaign, person, who, why |
| `voluntario_aviso_desligado` | new: who does not want the e-mail about [changes](#the-list-of-changes), in which campaign, since when |
| `voluntario_email_modelo` | + `campanha_id`, empty for the program's |
| `voluntario_email` | + `pendente_id`, for the link that proves an address |
| `voluntario_inscricao` | + `equipes_confirmada_em` |

#### What went away

- The registration form: its functions, its question in the program's settings
  (`"cadastro"` in the JSON file keeps `privacidade` and
  `contas_confirmadas_desde`), and the forms people had sent. What they said is
  in the profile, where it was written at the same time. An answer that filled
  in nothing is deleted.
- Questions of a form that fill in name, phone, CPF, education, work or teams.
  The days, the preferences and the rounds stay, and so does any question
  without a `fato`.
- The columns `voluntario_programa.formulario_id`,
  `voluntario_envio.cadastro_id` and `voluntario_cadastro.cpf_situacao`.

**A form that was already published** with such a question goes on without it:
the question is no longer shown, and an answer to it is refused. To take it out
for good, load the file again without it. The new `inscricao.json` has it out.
The migration's `down` brings the columns back, but not the forms.

### Fixes after the first test of the pages (BAJAAPP-141)

What changed in the services. The rest of this document says why, where each
thing is explained.

#### Relations with teams

The answer is "não", or "sim" with a text.

```php
perfil->salvar(..., 'equipes', ..., ['tem_vinculo' => false])
perfil->salvar(..., 'equipes', ..., ['tem_vinculo' => true, 'texto' => '...'])
inscricoes->inscrever(..., $equipes)   // null: "Continua igual"; or the same array
```

- The card, and `equipes` of `inscricoes->formulario()`, have `tem_vinculo`,
  `texto` and `respondida_em`. `tem_vinculo` is null when nobody answered
  (`texto` is null too), and for an answer from before this change, which only
  has words. An old answer is not asked again.
- Errors: `tem_vinculo` when neither was chosen, `texto` when "sim" has no text.
  In `inscrever()` they are `equipes.tem_vinculo` and `equipes.texto`. In `campos`
  and `faltas` the field is still `texto`.
- A text without `tem_vinculo` is taken as before, in words only, and waits.
  This is only for the pages that do not have the choice yet.

For HR, `relacao` (in `analiseCadastros->listar()`, `item()` and `ler()`) has
`tem_vinculo` too, and:

| `tem_vinculo` | `aguarda` | What it is |
|---|---|---|
| false | false | "não". Nothing to do, and `resultado` is null |
| false | true | they said "sim" (or wrote something) before, and now say "não". `ler()` has what they said before in `trocada`: `texto`, `quando`. What HR last decided is in `anterior`, as always |
| true, or null | true | HR has to read `texto` |
| any | false | with a `resultado`: HR decided |

**`texto` is null for a "não"**. Use `aguarda`, and never "there is no
`resultado`", to know whether it waits. `listar()` has one more value for the
filter `relacao`: `sem_vinculo`, a "não" that needs nobody.

#### Education

```php
formacao->cursos($programa, $texto): array    // list of { codigo, nome }, the best first, at most 10
formacao->escolas($texto): array              // the same
```

- Call them as the person types, from two letters on (with fewer, the list is
  empty). They ignore accents, dots and capitals, and know short forms: `eng mec`
  finds Engenharia Mecânica, and `ufsc` or `u.f.s.c.` finds Universidade Federal
  de Santa Catarina.
- Save the card with the `nome` in `curso` or `escola`, as before. A text that
  is in no list is accepted. The codes are not sent back: the service finds them.
- `escola` is required: `formacoes.0.escola`, in the errors and in `corrigir`.
- `niveis` no longer has `medio`. A row that already has it can be kept, and
  corrected; its name is in `niveis_antigos`, a list like `niveis`. It does not
  need a school.
- The courses are `"cursos"` in the program's JSON file: `codigo`, `nome`,
  and optional `siglas` (`["ADS"]`), `ordem` and `ativo`.

#### The event of a round

```php
rodadas->eventosPossiveis($rodadaId, $user): array   // list of { evento_id, nome, ano, atual }
rodadas->vincularEvento($rodadaId, $eventoId, $user): array   // { ligadas, sem }: activities connected to a prova or queue, and not
```

- Both need `voluntario.manage` on the campaign's program (`SEM_PERMISSAO`).
- The list has the events of the campaign's program and of those under it: first
  the one that is linked now (`atual`), then those of the year of the round, then
  the others, the newest first.
- `vincularEvento()` lets go of the provas and queues of another event, and connects
  each activity to the one with the same code in the new event. The code is what the
  activity has now or, in a copied round, what it had there. The same event again
  looks once more for what was missing.
- It refuses with `ESTADO` when the result was published with another event. Who
  did it, and when, is on record.
- `rodadas->gravarEvento()` is the one without a user, for the JSON file.

When something is refused because the round has no event, the `Recusado` has
`$codigo === Recusado::SEM_EVENTO`. The `motivo` and the message are the same as
before.

#### The order of the registrations

```php
analiseCadastros->listar($programa, $filtros, $user, $pagina, $ordem = '')
```

`$ordem` is one of `AnaliseCadastros::ORDENS`, with a `-` before it for the
other way round: `nome`, `enviado`, `estado`, `cargo`, `a_conferir`. Empty: the
order of always. Another word is refused (`VALOR_INVALIDO`).

- `estado`: waiting for HR, waiting for the person, approved, refused.
- `cargo`: the lowest rank first. Without a rank: at the end, both ways.
- `enviado`: those only imported are at the end, both ways.
- `a_conferir`: how many things HR has to look at before approving. The number is
  in each item, as `a_conferir`, and is always the length of `to_check` in the API.

#### The rules for volunteers

`"regras"` in the `"cadastro"` of the program's JSON file has the code of a text
of `"textos"`, like `"privacidade"`: a title, `corpo` and `endereco` (https
only), all three required. `voluntariado->situacao()` and
`inscricoes->formulario()` give it in `regras`: `texto_id`, `codigo`, `versao`,
`titulo`, `endereco`, `corpo`, `aceita`, `mudaram`; or null.

```php
voluntariado->pedir(..., $motivacao, $regrasId)   // the texto_id of the rules they ticked, or null
inscricoes->inscrever(..., $equipes, $regrasId)   // the same
```

- The tick is required to send the registration, once for each version. `aceita`:
  this person accepted this version, so show only the link, and send null.
- Whoever sent their registration before these rules existed is asked at the next
  thing they send: the registration again, or a sign-up. Nobody loses an
  approval, a sign-up or a place because of new rules.
- `mudaram`: they accepted an earlier version, and not this one.
- Without the tick, when it is needed: `RespostasInvalidas`, with the key
  `regras`. With the id of a version that is no longer the current one: `ESTADO`,
  as with the privacy notice. A program without rules asks nothing, and ignores
  the id.
- What they accepted, and when, is in the copy of their data.

#### The diet, already at the sign-up

It is a question of the sign-up form like the others: see
[Writing a form](#writing-a-form). Saving, drafts and `guardadas` work as before.

```php
itens->preenchimento(...)['sigilosas_de']      // new value: 'inscricao'
itensRh->totais($rodadaId, $itemId, $user): ?array   // for a page: it asks who may read the answers
itens->totais($itemId): array                  // + nao_confirmadas. It does not ask
envios->lerSigilosasDaInscricao($inscricaoId, $user, $finalidade): array   // new, for HR
```

- `totais()`: `responderam` (confirmed in the item), `nao_confirmadas` (said it
  at the sign-up, and did not confirm yet) and `sem_resposta` (said nothing in
  either place). The three together are everybody with a place. In the one for a
  page, `nao_confirmadas` and `perguntas` are null for who may not read answers
  about food, and `sem_resposta` is everybody who has not answered the item.
- In `perguntas`, the answers not confirmed yet are already counted, so that no
  allergy is missed. Each question has its own `nao_confirmadas`: show it as
  "ainda não confirmada". It is not given for each answer, because one
  unconfirmed "sem glúten" could point at somebody.
- `lerSigilosasDaInscricao()` gives a list of `codigo`, `enunciado`, `valor` and
  `confirmada`, from wherever the answer is now. **Use it on the person's page
  instead of `ultimo()` and `lerSigilosas()`**: once the person confirms, the
  answer is in the item and no longer in the sign-up. First check that the
  sign-up is of the person on the page.
- `tem_sigilosas`, in `analiseInscricoes->daPessoa()`, is true only when there is
  something that may be read. Without a place, reading is refused
  (`SEM_PERMISSAO`), also with `lerSigilosas()`. Tell it only to whoever has
  `voluntario.read_sensitive`: it says that somebody has something to declare.

#### The photo

A card of the profile, `foto`, after `identificacao`. It is there only when the
program asks for a photo, and `campos.foto.obrigatorio` says whether it must be
sent. When it is missing, it is in `faltas` like any other field, with the card and
the field `foto`, and `pedir()` refuses with the key `foto.foto`.

```php
fotos->salvar($pessoaId, $bytes): array                       // the person sends one. Returns the card's dados
fotos->apagar($pessoaId): void                                // the person deletes theirs
fotos->remover($pessoaId, $motivo, $user): void               // HR, with voluntario.approve
fotos->trocar($pessoaId, $bytes, $motivo, $vista, $user, $programaId): void   // the same: HR chooses another
fotos->ler($pessoaId): array                                  // the card's dados
fotos->codigos($pessoaIds): array                             // for a list: person => code. Without a photo, not there
fotos->abrir($codigo, $tamanho, $leitorPessoaId, $user): array   // { tipo, conteudo }
```

```
dados    codigo      null: no photo
         enviada_em
         removida    null, or { em, motivo }: HR removed it, and they have not sent another
         trocada     null, or { em, motivo }: HR chose the photo they have now
```

- `salvar()` takes the content of the file, not its name or type. JPEG, PNG or WebP,
  up to 2 MB and 4 million pixels, and at least 256 px on each side. In the app the whole
  request has up to 1 MB (`BodySize`), so about 750 KB for the file. Phones make larger ones, so
  **the page should make it smaller, and cut the square, before sending it**: 1200 px is
  enough. The server cuts the middle of what is not square, and turns a photo that
  the phone kept on its side. What is refused: `RespostasInvalidas`, key `foto`.
- `$tamanho` is `grande` or `pequena`.
- `abrir()` is the only way to a photo. `$leitorPessoaId` is the person who is signed
  in, and `$user` their login in the judge area. Either may be null. It refuses with
  `NAO_EXISTE` and the same words when there is no such photo and when this person may not
  see it: answer 404 to both.
- **Send `Cache-Control: private, max-age=300`**, `X-Content-Type-Options: nosniff` and
  the `tipo` it gives. Another photo has another code, so the page never shows the old one.
  Never put the photo at an address that works without signing in.
- `codigos()` checks nothing: call it for people whom the page already shows.
  `abrir()` still decides, so a photo of the list may answer 404: show the initials.
- `remover()`: the key of a missing reason is `motivo`. It is what the person reads. When there is no photo
  any more: `ESTADO`.
- `trocar()`: the same key `motivo`, and `foto` for the picture, with the rules of
  `salvar()`. `$vista` is the `codigo` HR had on the screen, null when there was no
  photo. When it is another one by now: `DESATUALIZADO`, and nothing is done.

#### The e-mail about a sign-up

Somebody who left all the rounds before the e-mail went does not get it. If they
come back, they do.

#### In the database

`PropelMigration_1798770000`, `1798770100` and `1798770200` only add.

| Table | Change |
|---|---|
| `pessoa_relacao_equipe` | + `tem_vinculo` (empty for an answer from before) and `precisa_avaliar`; `texto` is empty for a "não" |
| `curso` | new: the courses to suggest |
| `pessoa_formacao` | + `curso_codigo` and `escola_codigo`: the code of the list next to the text, empty for a text that is in no list. When there is a registry of schools, its codes go here |
| `voluntario_rodada` | + `evento_vinculado_em` and `evento_vinculado_por` |
| `voluntario_programa` | + `regras_texto_id` and `foto` |
| `pessoa_foto` | new: which photo a person has, and in which store. The picture itself is not in the database |
| `pessoa_foto_remocao` | new: the photos HR removed or changed: who, when and the reason. `codigo_novo` is the photo HR put in its place, and empty when it only removed one. `trocada_em` is when another photo came after that |
| `voluntario_texto` | may have `corpo` and `endereco` at the same time |
| `voluntario_registro` | new: [the record of every change](#the-record-of-every-change). Has a trigger that refuses to change a row |

### The record, when you write a service (BAJAAPP-141)

Do the work inside one of these. They look at how things were before and after,
and write only what is different:

```php
$this->registro->mudanca(Assunto::CAMPANHA, $campanhaId, Quem::usuario($autorId), function () { /* ... */ });
$this->registro->pessoa($pessoaId, Quem::pessoa(), function () { /* ... */ });
```

- One inside another, about the same thing, is one row, by whoever is outside.
- `mudanca(..., null, ...)` creates: the function gives back the new id.
- `feito()` is for what is not "before and after", such as joining two records.
- `Assunto` has what is compared of each kind of thing. A field in `semValor()`
  has no value written: use it for anything secret.

**A test fails when you forget.** Two checks, because each sees what the other
cannot:

- `RegistroCompletoTest` reads the code, and names the method that reaches a write
  with no record. It also fails for a new table or column that nobody
  classified. It needs no database.
- `ComandoVigiado` watches every write of the database tests, and the test that
  called the service fails.

What is recorded, what is not, and why, is in the lists of `OQueRegistrar`, in the
tests.

These now ask who is doing it, `?int $autorId` (null: nobody knows):
`rodadas->salvarRodada`, `salvarAtividade`, `clonarAtividades`, `definirLideres`;
`campanhas->configurar`, `gravarPublico`, `mudarEstado`, `mudarEstadoDaRodada`;
`cadastros->salvar` (before `$acima`); `modelos->salvarRemetente`;
`formularios->publicar`; `itens->salvar`.

### For HR's pages (BAJAAPP-120)

All of these take the signed-in `User` and refuse with `SEM_PERMISSAO`. Seeing
needs `voluntario.read` ([who only reads](#who-only-reads)), preparing needs
`voluntario.manage`, and deciding needs `voluntario.approve`. Lists come as a
`Pagina` (50 at a time).

| Page | Service |
|---|---|
| the programs this user manages, with their ranks and what the user may do | `analiseCadastros->programas($user)` |
| registrations: list and filters | `analiseCadastros->listar($programa, $filtros, $user, $pagina)` |
| one registration | `analiseCadastros->ler($cadastroId, $user)` |
| one registration again, as in the list: for approving many in one request | `analiseCadastros->item($cadastroId, $user)`, then `aprovar`. Not `ler`, which asks the database for much more |
| ask for something, approve, refuse, open again | `analiseCadastros->pedirInformacao`, `aprovar`, `recusar`, `reabrir` |
| answers about teams: waiting, or by result | the filter `relacao` of `analiseCadastros->listar`: `aguarda`, `sem_impedimento`, `restrito`, `nao_elegivel`, `nenhuma`. Each item has the text |
| decide about an answer | `relacoes->semImpedimento($programa, $ids, $user)` for many, `restringir`, `naoElegivel` for one. `relacoes->atividades($programa, $user)` has the activities to choose from |
| suggested promotions | `analiseCadastros->promocoesSugeridas`, `promover` |
| the standing in force today | `analiseCadastros->situacao($pessoaId, $programa, $user)`. The reason: `ficha->lerMotivoDaSituacao` |
| from the people of a list to their registrations | `analiseCadastros->cadastrosDe($pessoaIds, $programa, $user)` |
| the address on file is old, and there is no account | `correcaoEmail->corrigir($pessoaId, $email, $motivo, $user, $programa)`. No service connects an account for HR |
| two records of one person | `duplicatas->pendentes`, `comparar`, `decidir`, `separar`. When `decidir` gives `espera`, nothing was joined yet: `confirmacao($par)` says how it is going, and there are `reenviar`, `corrigirEmail` and `desistir` |
| "is this CPF this person's?" | `mesmaPessoa->conferir($pessoaId, $cpf)`: `mesma`, `outra` or `nao_sei`. It checks no permission. Never show `outra` to a visitor |
| identity was checked | `cpf->conferirIdentidade($pessoaId, $meio, $userId)`. It answers how many others had typed the number and are asked for theirs |
| the campaigns of a program | `analiseInscricoes->campanhas($programa, $user)` |
| the campaign in numbers: invited, signed up, e-mails, the queue | `analiseInscricoes->resumo($campanhaId, $user)`. `fila.servico` says whether the e-mails are leaving |
| who signed up: list and filters | `analiseInscricoes->listar($campanhaId, $filtros, $user, $pagina)` |
| their e-mails and phones, for a spreadsheet | `analiseInscricoes->contatos($campanhaId, $filtros, $user, $finalidade)`: the whole filtered list, not one page. Each person read is written down, so call it only when the file is made |
| where one person signed up | `analiseInscricoes->daPessoa($pessoaId, $programa, $user)` |
| how many people for each day, and what they are | `analiseInscricoes->totais($campanhaId, $user)` |
| publish the result of a round | `publicacao->publicar($rodadaId, $user)`; `quando($rodadaId)` says when and who |

**Demand, rules and selection (BAJAAPP-131).** The descriptions in the classes are
the contract. In the order HR uses them:

| Page | Service |
|---|---|
| settings of a round: hours of a normal day, limit of people, approvals | `ajustes->ler`, `mudarHoras`, `mudarLimite`, `mudarAprovacoes` |
| the rounds where this user may write the demand | `demandas->minhas($user)`: HR, or who leads an activity |
| what a line may have: days, activities, ranks, credentials | `demandas->opcoes($rodadaId, $user)`: HR, or who leads an activity of the round |
| demand: the lines, one line, its changes | `demandas->listar`, `salvar`, `fechar`, `reabrir`, `mudancas`. Before publishing, a line may change or be closed also when an approved selection put people on it: the approval stops counting. After that it is `EM_USO` |
| who leads each activity | `lideres->daRodada` (with their phone and main e-mail), `nomear`, `tirar`. `motivo` says why somebody has no access: `sem_conta` (they must sign in with a forum account first), `sem_papel` (they connected one later: appoint them again), `tirado` (taken away on the users' page) or `terminou` (the round is over) |
| rules: write, try, publish | `regras->fatos`, `ler`, `salvar`, `publicar`, `descartar` (a draft). `RegrasInvalidas::$erros` has a message for each block |
| the public rules, on the sign-up page | `regras->publicas($rodadaId)`, no login |
| requests of head judges | `pedidosChefe->listar`, `registrar`, `retirar` |
| run the selection | `selecoes->falta` (what is missing), then `rodar` |
| the default activity of each day | `lugaresPadrao->ler`, `definir`. The activities to choose from: `demandas->opcoes` |
| a proposal: its head, its people, one person | `selecoes->ler`, `candidatos`, `candidato`. In `ler`, `faltas` has who on the waitlist fits each empty place (`cabem`, `cabem_total`): show it as a warning |
| disagree, go back, approve | `selecoes->mudar`, `desfazer`, `aprovar`. Both of the first two answer with everybody whose result changed: show it. `aprovar` takes the `impressao` that `ler` gave to the page. `Recusado::DESATUALIZADO`: a colleague changed the result meanwhile, so show it again |
| before publishing | `publicacao->previa($rodadaId, $user)`. `impede` says why it cannot be published, and `publicar` refuses for the same reason. One of them: the round has no active item of type `confirmacao`, so the selected would have no button to confirm. Not asked of a round that is already over |
| after publishing: everybody, in any state | `candidatos->daRodada($rodadaId, $filtros, $user, $pagina)`. Filters `estado` and `texto`. With `estado` `lista_de_espera`, in the order of the waitlist |
| open places and who fits | `candidatos->vagas`, `quemCabe` |
| call from the waitlist, refuse, register a withdrawal | `candidatos->chamar`, `decidir`, `mudancas`. On `Recusado::CONFIRMAR`, show the message, ask, and send again with `mesmoAssim: true` |
| what is still to do: how each item is going, how many gave each answer, who is missing what | `itensRh->daRodada`, `totais`, `pendentes` (filters `item` and `atrasado`), `dePessoa` |
| a signed document, a shirt handed over, a deadline for one person | `itensRh->documento`, `marcar`, `mudarPrazo`. Do not call `itens->...` from HR's pages: it does not ask who is asking |
| for who leads an activity | `demandas->listar`, `candidatos->daAtividade`. `telefone` is null while the person has not confirmed their place; whoever has `voluntario.read` or `voluntario.manage` always gets it |

What a definition of rules looks like is in [Rules](#rules).

**Allocation.** After the result is published, in the order HR uses them:

| Page | Service |
|---|---|
| the timetable: who is on each line, what is missing, what is not right, and the totals | `alocacoes->quadro`. `tipo` of a line: `pedida`, `mao` (an extra place) or `padrao`, whose `quantidade` may be null |
| the people: their days, and who has a free one | `alocacoes->pessoas` |
| who could go on a line | `alocacoes->quemPode` |
| any change | `alocacoes->colocar`, `mover`, `tirar`, `trocar`, `substituir`: see [below](#changing-the-allocation) |
| somebody who never signed up | `inclusoes->procurar`, `incluir`, `reenviarLink`: see [below](#including-somebody-who-never-signed-up) |
| who was included, and who did not finish | `inclusoes->daRodada`, `doEvento`; the filter `incluida` (`sim`, `falta_completar`) of `candidatos->daRodada`; and `incluida` of each person in `quadro`, `pessoas`, `quemPode` and `quemSobrou` |
| who is left on a day, for the default activity | `alocacoes->quemSobrou($rodadaId, $dia, $user)`, then `colocarQuemSobrou` with the ids HR ticked |
| every place a person had | `alocacoes->mudancas` |
| the WhatsApp group and the note of each activity, for HR and who leads it | `orientacoes->listar($rodadaId, $user)`: only the activities they may write in, with their own `whatsapp` and `nota`, and in `vale` what the people there read. `orientacoes->salvar($atividadeId, $whatsapp, $nota, $user)` writes both; null: none of its own |
| suggestions for the empty places | `alocacoes->sugerir`, then `aceitar` with the ones HR ticked |
| the caterer's list | `cozinha->totais`: `linhas`, each with its `conta` (`pessoas`, `dias`, `sem_dia`), and beside them `sem_nome`, `sem_texto` and `sem_resposta`. **Not** `itens->totais`, which puts the rare ones together |
| who cannot eat what, and the names for the kitchen | `cozinha->lista($rodadaId, $user, $finalidade)`; with `true` at the end, only who waits for a name. `nomes` is what to choose from. Show `sugestao` as something to confirm, never as done. Then `cozinha->nomear($rodadaId, $envioId, $perguntaId, $nomes, $user)`. `Recusado::DESATUALIZADO`: the person changed it meanwhile |
| before sending: who would read what, and what changed | `enviosAlocacao->resumo`, `previa` |
| send, and write down an answer that came by telephone | `enviosAlocacao->enviar`, `registrar`, `versoes` |
| roles of the judge area that an activity needs | `papeisAlocacao->daRodada`, `definir` |
| give them and take them away | `papeisAlocacao->pendentes`, `dar`, `tirar` |
| who came, on one day | `presencas->rodadas($user)` for the rounds they may mark, `quadro($rodadaId, $dia, $user)`, then `marcar`: each mark is saved, or not, by itself, and says which |
| after the event, write it in people's history | `historicoAlocacao->previa`, `gravar` with the `impressao` of what was shown |
| change the hours or the activities of a line that has people | `demandas->previa` says who no longer fits, then `demandas->salvar` with `mesmoAssim: true` and a reason |
| change the hours of a normal day | `ajustes->previaHoras` says how many people would have to confirm again, then `ajustes->mudarHoras` with `mesmoAssim: true` |

In these, the states of a round are the internal ones: never send them to the
person's page.

#### Changing the allocation

The five changes, and `colocarQuemSobrou`, take where to go (`Lugar`) and how
(`Mudanca`), and answer the same.

```php
Lugar::linha($demandaId)                              // a place of the demand
Lugar::atividade($atividadeId, $dia, '08:00', '12:00') // any activity; without hours, the normal day
Lugar::padrao($dia)                                   // the default activity of that day
Lugar::nenhum()                                       // only to take somebody off

$previa = $s->alocacoes->mover($ana, $deDemandaId, $para, new Mudanca($user, ensaio: true));
$feito = $s->alocacoes->mover($ana, $deDemandaId, $para, new Mudanca($user, $motivo, mesmoAssim: true,
    avisar: true, trabalhouAte: [$ana => '12:00'], impressao: $previa['impressao'], mensagens: [$ana => 'Leve sapato fechado.']));
```

1. **Ask first** with `ensaio: true`. Nothing is saved.
2. **Show it.** For each one in `pessoas`: `mudancas`, what this step changes, and
   `outras_mudancas`, what they were never told. A day has `feito`, what is already
   done, beside `atividades`.
3. **Ask only what is needed:**

   | In the answer | Ask |
   |---|---|
   | `confirmar` is not empty (of each person, also in `pessoas`) | if HR does it all the same: `mesmoAssim`, and a reason |
   | `a_mao` is true | nothing. The page may offer a few ready reasons, and free text |
   | `ate_sugerido` of a person is not null | until when they worked there, with this hour filled in: `trabalhouAte: [$id => 'HH:MM']`, or `false` when they did not |

4. **Send it again**, with `impressao`. `Recusado::DESATUALIZADO`: something
   changed, so begin again.
5. **Look at `salvou`.** With `avisar`, it is false when somebody cannot be told:
   nothing was saved, and `nao_avisa` of each person says why. To save without telling
   them, send again with their ids in `semAvisar`.
6. **`avisada`** says who was told. Offer their WhatsApp button, with `telefone`.
7. **A message to the person** goes in `mensagens`, by candidacy, and is optional.
   Offer it only where `a_avisar` is true: telling them would send something new.
   With "Salvar sem avisar", send no `mensagens`: a message for somebody who is
   sent nothing is refused (`VALOR_INVALIDO`), and nothing is saved.

Changing needs `voluntario.manage`, and `avisar` needs `voluntario.approve` too.

`motivo` is what HR writes for itself, and `mensagens` is what each person reads.
Label the two fields so that nobody mixes them up.

`enviosAlocacao->enviar($rodadaId, $quem, $user, $mensagem)` takes one message,
the same for everybody it is sent to. `versoes()` has the message of each version.

#### Including somebody who never signed up

1. **`procurar($rodadaId, 'cpf' | 'email' | 'telefone', $typed, $user)`**, always
   first. For each person, `estado` says what to do:

   | `estado` | The page |
   |---|---|
   | `pode_incluir` | goes on with their `pessoa_id`. `pede_equipes`: ask about teams |
   | `com_lugar` | goes to their line (`candidatura_id`) |
   | `inscrita` | goes to the waitlist |
   | `nao_pode` | shows `motivo` |

   An empty list: "não encontrada". Open the form.
2. **`incluir($rodadaId, $quem, $lugar, $mudanca, $equipes)`**, with a `pessoa_id` or
   with what was typed: `nome`, `telefone`, `email`, and `cpf` or `sem_cpf: true`. It
   takes a `Lugar` and a `Mudanca` and answers as [above](#changing-the-allocation):
   first with `ensaio: true`, then with the reason, `mesmoAssim` and `impressao`.
   What is new in the answer:
   - `parecidas`: people with the same e-mail or phone. Show them, because it may
     be one of these: then send their `pessoa_id`;
   - `sugestoes`: "did you mean", for each field, as on a card of the profile;
   - `avisos`: show them after it is saved.

   With `avisar: true` they are also told what they will do. A message to them goes in
   `mensagens: [0 => '...']`, because somebody new has no number yet.
3. **`reenviarLink($candidaturaId, $user, $email, $motivo)`** sends another link. The
   e-mail is only for one typed wrong. It corrects the record, with the rules of
   `correcaoEmail->corrigir`.

`RespostasInvalidas` has the wrong fields, all together: `nome`, `telefone`,
`email`, `cpf`, `tem_vinculo` and `texto`. Never put what was typed in an address.

#### Demand by rank, with Comitê

| Service | What it does with it |
| --- | --- |
| `demandas->salvar(...)` | `comite` (bool, false when left out): the line asks for whoever is Comitê at the event. With it, `cargo_id` must be null, or it is refused (`VALOR_INVALIDO`). As the whole line is sent every time, send `comite` back when saving a line that has it |
| the same | `cargo_exato` left out, with a `cargo_id`, means **true**: that rank only. For "this rank or above", send `false` |
| `demandas->listar(...)` | each line has `comite` (bool). When it is true, `cargo` is null, and that does **not** mean "any" |
| `demandas->opcoes(...)` | `comite`: `codigo` and `nome`, for the choice next to `cargos`. It is not in `cargos`, because it has no `cargo_id` |
| `demandas->mudancas(...)` | `antes` and `depois` have `comite` (bool), also in changes written before a line could ask for it |
| `demandas->doEvento($eventoId, $user)` | places needed and filled in one event, by activity and day, split by Comitê, each rank and "any". The exact shape is on the function |

#### Setting up an event (BAJAAPP-134)

| What for | Service |
|---|---|
| the events, each with its campaigns and rounds | `grupos->todos($programa, $user)`, `grupos->de($campanhaId, $user)` |
| what there is to copy, and copying it | `copiaEvento->previa($campanhaId, $user)`, `copiaEvento->criar($nome, $campanhas, $comDemanda, $user)` |

`voluntario_campanha.evento_nome` is the name of the event.
`voluntario_rodada.copiada_de_id` is the round it was copied from: that is how a
round without an event still knows which prova each activity had.

### For both

Refusals are `Baja\Pessoa\Recusado`, whose message is in Portuguese, can be
shown as it is, and never has personal data. In what a volunteer can read,
there are no internal words: a round is "parte do evento", a campaign is "evento"
and a candidacy is "inscrição". `PalavrasTest` checks the classes behind their
pages.

**What runs inside `Banco::transacao()` may run again.** When two transactions
wait for each other (a deadlock), MySQL cancels one, and it starts again by
itself, up to 3 times, from the outermost one. So nothing in it may act outside
the database: no e-mail (put it in the queue), no file, no adding to a variable
outside. What many people do at the same instant also says `concorrida: true`,
which keeps them from stopping each other. `BancoTest` and
`EnviosSimultaneosTest` show both.

The tables are written in three places that must agree: `schema.xml`, the
migrations `17984000*`, `17985000*`, `17986000*`, `17986500*`, `17987000*`,
`17987500*`, `17987700*`, `1798771000`, `1798772000`, `17987730*` and `17987750*`, and `baja-infra/mysql/init/15-*.sql` to `27-*.sql`.
(`1798772100` and `24-*.sql` only add a role, and no table.)
`EsquemaTest` compares the database with `schema.xml`. A new table about a
person must be deleted with the person, and the same test checks it.

Tests, from `baja-infra/`:

```
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group voluntarios
```
