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
[apart](#relations-with-teams).

- **Rank** (`cargo`) belongs to a program: Comissário, Assessor Técnico, Juiz.
  Each program has its own list. Two of them may be marked as the first rank
  of a student and of a graduate. The system suggests it, HR decides.
- **Standing** is one of `probatorio`, `regular`, `observacao`, `suspenso`,
  per program, always with a reason. Somebody nobody ever wrote about is
  regular. Nothing is overwritten: the one that counts on a day is the newest
  that had started and not expired.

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

`alocado` is written from [the allocation](#the-allocation-who-does-what), when
HR asks for it after the round.

## Who may see what

| Permission | Allows | Who has it |
|---|---|---|
| `voluntario.manage` | the volunteers of a program or event, imports | platform_admin, program_manager, volunteer_manager, volunteer_hr |
| `voluntario.demand` | how many people an activity needs, and who is counted there | platform_admin, program_manager, volunteer_manager, volunteer_hr, and activity_leader on one activity and those below it |
| `voluntario.approve` | the decisions: registrations, relations with teams, candidates, two records of one person, which forum account is whose, publishing a result | platform_admin, volunteer_hr |
| `voluntario.read_cpf` | one person's full CPF | platform_admin, volunteer_cpf_reader |
| `voluntario.read_sensitive` | why a standing changed, dietary restrictions | platform_admin, volunteer_sensitive_reader |

The two readers are system roles: only a platform admin can give them. A
program manager who has one cannot pass it on.

People are shared by all programs, so a permission reaches a person through a
**tie**: a sign-up, history, a rank, a standing, a seat or a credential in that
program or in one below it. Whoever manages AERO does not see a person who
only has a tie to BAJA. History also ties the person to the event where they
worked. A rank, a seat or a credential is a tie to the program that owns the
list it comes from: Juiz from BAJA's list is a tie to BAJA, not to BAJA_SU.
A person with no tie at all is seen only by who holds
the permission in every program.

**E-mails and phones for a spreadsheet** need only `voluntario.manage`, but who
took them is written down in `pessoa_acesso_restrito`, one line for each person.

## CPFs

Optional, in a table apart, encrypted. `Baja\Pessoa\CofreCpf` is the only code
that touches it. Reading a full CPF needs the permission and a purpose, and
is written down in `pessoa_acesso_restrito`. Searching by CPF shows nobody's.

The keys come from `STORAGE_ENCRYPTION_KEY`. Without it, or with a different
one, CPFs are unavailable and everything else works. **If that key is lost,
the CPFs are lost**: people have to give them again.

## Deploying

1. Check that `STORAGE_ENCRYPTION_KEY` is set in the `.env`. This prints
   `ok`, never the key:

   ```
   docker compose exec -T baja-app php -r 'echo strlen(base64_decode((string) getenv("STORAGE_ENCRYPTION_KEY"), true)) === 32 ? "ok\n" : "MISSING\n";'
   ```

2. The history table has two triggers, and MySQL refuses to let the
   application's account create a trigger (error 1419) unless this is on. As
   the MySQL root user:

   ```sql
   SET GLOBAL log_bin_trust_function_creators = 1;
   ```

3. Run the migrations as usual. `17985000` is the one for sign-up, and
   `17986000` to `17986002` the ones for registration and approval, and

4. As root again: `SET GLOBAL log_bin_trust_function_creators = 0;`

If step 2 was forgotten, `17984000` is there and `17984001` and `17984002` are
not. Every command then says the author has no permission, because the
permissions come with the last one. Do step 2 and migrate again.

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

## Setting up a program

Until the screens exist, a program's lists, campaigns and rounds come from a
JSON file. Copy
[`cadastro-base.json`](../baja-php/scripts/voluntarios-exemplos/cadastro-base.json),
change it, and put it in the container as above.

```
docker compose exec baja-app php scripts/voluntarios-cadastro-base.php \
    --arquivo=/tmp/vol/cadastro.json --autor=<your username>
```

This only simulates. Add `--gravar` to write. Loading a file again changes
nothing. Changing a name in it and loading again changes the name. The `codigo` of
each item never changes, and nothing is ever deleted: use `"ativo": false`.

To link a round to its event once it exists, add `"evento": "27BR"` to the
round and load the file again.

Forms, texts, e-mails and items go in the same way, in the same file or in
another one: copy
[`inscricao.json`](../baja-php/scripts/voluntarios-exemplos/inscricao.json).
A campaign receives sign-ups when its `estado` is `aberta` **and** the time is
between `abre_em` and `fecha_em`. So it can be set to `aberta` days before.
If something is still missing (an e-mail text, an open round, the program's
registration form), loading the file is refused, with the list of what is missing.

`cadastro` says how the program registers its volunteers, for all its
campaigns and for the programs under it:

| Key | What it says |
|---|---|
| `formulario` | the registration form. It needs a required `pessoa.nome` and a required `pessoa.cpf`, and no sensitive question or question about a round |
| `privacidade` | the privacy notice shown with it |
| `contas_confirmadas_desde` | forum accounts made before this day use the link: see [below](#sign-up) |

A file that opens a campaign is checked as a whole: if one part is refused,
nothing in it is written.

## Registration and approval

Two separate steps, with a form each:

1. **Registering** (`cadastro`) as a volunteer of a program: who they are.
   Once for all years. HR approves it, and the approval lasts.
2. **Signing up** (`inscrição`) to one campaign: rounds, days, preferences.

Approved does not mean selected. Somebody new does both in one visit: signing
up needs a registration that was **sent**, not one that was approved.

| State | What it means |
|---|---|
| `rascunho` | being filled in. HR does not see it |
| `em_analise` | waiting for HR |
| `falta_informacao` | HR asked for something. The person reads the message, sends the form again, and it is back in `em_analise` |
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
has to confirm it when approving. A CPF that is on **another record** stops the
approval, and only HR sees it. Either it is
[the same person twice](#two-records-of-one-person), or one of the numbers is
wrong: ask the person for it, with `falta_informacao`.

**People from the old spreadsheets** get a registration from the import:
approved if they have worked or have a rank, `em_analise` if they only applied.
They still fill in the form once before signing up, to confirm what is on file.

**What we already know** is filled in for them to confirm: their record, and
the form they sent last. Never a sensitive answer, never "I agree", and of the
CPF only the last digits.

### Relations with teams

The registration form asks everybody one question, required, answered in their
own words: "Você tem algum vínculo com alguma equipe de baja". **The system
never interprets the answer, not even a "Não".** Every one waits until somebody
with `voluntario.approve` reads it and decides:

| Result | What it means | What it needs |
|---|---|---|
| `sem_impedimento` | nothing to worry about | may be marked for many answers at once |
| `restrito` | the person stays away from some teams or activities. An activity includes everything under it | a reason, and which |
| `nao_elegivel` | cannot be selected while the relation lasts | a reason |

Who decided, when and why stay written down. The person never sees the result.
A waiting answer does not stop the approval of the registration.

- **A changed answer waits again**, whatever changed in it. HR still sees what
  was decided about the earlier one.
- **The same answer keeps its result**, also when the form is sent again.
- Marking many at once skips two kinds, and says which: an answer that changed
  while HR was reading, and one that already has another result. To lift a
  restriction, give a reason.
- Two records that were joined may have an answer each. One that waits comes
  first, then the stricter result. It settles when the person sends the form
  again.

What the result does in a selection is in
[What a run does](#what-a-run-does).

Whether somebody **was** in a team in the past is only a record (the facts
`vinculo.*`, and imports). Nobody evaluates it, and it changes nothing.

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
| HR, by hand | with a reason, and `voluntario.approve`. Connecting and disconnecting delete the diet the person had kept for the next event, so that a mistake shows it to nobody |

Never by a name or a CPF they typed. When the system cannot tell, the page
says the same thing whatever the reason, so nobody learns who is on file.

**The forum setting that matters.** An address only counts as confirmed when
the forum has *ACP → General → User registration settings → Account activation:
By user (email verification)*, and sends e-mail. With any other setting nobody
is connected by itself, and everybody uses the link. phpBB does not write down
who confirmed, so an account made **before** that setting was switched on may
never have. That is what `contas_confirmadas_desde` is for: accounts made before
that day use the link. For Baja it is 2017-03-17. Without it, everybody does.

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
open demand line, and rules (they may be empty). `selecoes->falta` says what is
missing.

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
several activities in order: Finanças, then Dinâmico. It may ask for a rank ("at
least Assessor", or exactly that one) and for a credential. An end before the
start is on the next day. In a round of reports, a line has no day.

Who leads an activity (`lideres->nomear`) edits the lines that are only theirs,
and sees those shared with another activity. Appointing somebody creates their
login in the judge area, if they have none, from the forum account they
connected. A volunteer gets a login only here, and with
[a role that their activity needs](#roles-of-the-judge-area). The access ends by
itself with the round.

Once people are counted on a line, only its note and a bigger quantity may
change. After the result is published HR may do
[a little more](#changing-the-plan-with-people-in-it).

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
date, as a rank, is what it will be on the first day of the round. A fact we do
not know never counts as "no": the person needs a decision.

A draft can be tried as often as HR likes. Only a published version can be
approved, and it never changes again.

### What a run does

Everybody gets one of four results, with the reason in words:

| Result | Who |
|---|---|
| `selecionado` | has a place, and a line on each day they can fill one |
| `lista_de_espera` | in order |
| `nao_elegivel` | a rule with a public text keeps them out, or HR said so about their answer on teams |
| `decidir` | **needs a decision** from a person. Nothing can be approved while there is one |

These need a decision: a registration not approved yet, a fact that is missing, a
rule without a public text, a year on the edge, and **a CPF that is also on
another record**. The last one also happens to somebody already approved, who
typed the CPF later: they stay approved, and HR compares the two records before
they get a place.

What HR decided about their answer on [teams](#relations-with-teams) counts too:

| The answer | In a selection |
|---|---|
| waits for HR | **needs a decision**. The decision is evaluating the answer: until then nobody can give them a place, only put them on the waitlist |
| `sem_impedimento` | takes part like anybody else |
| `restrito` | gets no line with one of those activities, or one under it |
| `nao_elegivel` | not eligible, whatever was decided about them in this or an earlier run. The page tells them that it is because of the answer about teams, never HR's reason |
| was never asked (an import) | takes part like anybody else |

**The system cannot check restricted teams.** A line of the demand says which
activity it is, not which team is judged there. The names go along with the
person (`equipes_vedadas` in `selecoes->candidatos`, `avisos` in
`candidatos->quemCabe`), and whoever hands out the work must look at them.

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
- has a CPF that is on another record.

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

**Volunteers see nothing of it until HR sends it to them.** So HR can move
people around freely. One person has at most one line a day.

| | |
|---|---|
| **Always refused** | the line is full or closed; the person already has a line that day; HR keeps them away from that activity because of a team |
| **Refused until HR says why** | outside the days they gave; hours that overlap; without the rank or the credential; an answer about teams that nobody evaluated; a registration not approved; they answered that they cannot on that day |

The board (`quadro`) goes on showing what is not right about each person, also
when it became so later. `sugerir` proposes people for the empty places, only
who fits with nothing to confirm. It moves nobody.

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
- **What counts as a change is what they read.** Moving somebody from "Tenda 1" to
  "Tenda 2", which volunteers read as "Segurança", changes nothing for them.
- Somebody who loses their place and gets one again starts afresh: the old
  versions stay on record and no longer count.

### Changing the plan with people in it

| Change | What happens |
|---|---|
| hours of a normal day | HR is told how many people would have to confirm again, and says yes |
| hours or activities of a line | the same checks for everybody on it. HR sees who no longer fits, and says why they stay |
| to an activity that somebody on the line is kept away from | refused, until they are moved |
| day, rank or credential of a line | never. Make another line |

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

### After the event

`historicoAlocacao->gravar` writes one fact in each person's history for each
activity and day, as `alocado`: our records say so, and nobody checked. Somebody
recorded as absent is left out. Doing it again only adds what is missing. A
fact that a person corrected or cancelled does not come back.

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
count for something (a rule, the profile, the certificate), give the question a
`fato`: `pessoa.nome`, `pessoa.apelido`, `pessoa.telefone`, `pessoa.empresa`,
`pessoa.empresa_cidade`, `pessoa.tem_cpf`, `pessoa.cpf`, `pessoa.sae_associado`, `pessoa.areas`,
`pessoa.participacoes`, `formacao.nivel|curso|escola|ano|concluida`,
`vinculo.tipo|escola|equipe|inicio|fim`, `relacao_equipes`,
`disponibilidade`, `preferencia`, `rodadas`. `relacao_equipes` is the free text
of [Relations with teams](#relations-with-teams), and needs none of the
`vinculo.*`. For a second degree or a second team, `formacao2.nivel`,
`vinculo2.equipe`, up to 5. What somebody says about themselves replaces what
was there. The rules of the next stage will only read facts.

**Versions.** `"publicar": true` publishes the form. From then on it never
changes: different questions make a new version, and an old answer keeps the
question, and the options, that the person saw. A text (`textos`) never
changes either: another wording needs another `versao`.

**Sensitive questions** (diet) are encrypted in a table of their own. Only who
has `voluntario.read_sensitive` reads them, one person at a time, and each
reading is written down. The totals for the kitchen have no names, and an
answer given by fewer than 5 people is only counted under "outros". Do not ask
about health in a free text question: that is an ordinary answer.

## After selection: the items

They appear when the round's result is published.

Each round has a list of what a selected person still has to do, or to be
given (`itens`):

| `tipo` | Done when |
|---|---|
| `confirmacao` | the person confirms their place |
| `perguntas` | the person answers the `formulario`: diet, shirt, hotel, a missing CPF |
| `documento` | staff write down that the signed `texto` came back, and on which day |
| `alocacao` | the person confirms the activities and days they were last sent. It is on the list only after HR sends them. Whoever answered "não posso" is not late, and gets no reminder: it is HR's turn |
| `equipe` | staff tick it, as in "got the shirt" |

`prazo` is the deadline and `lembretes` the days before it, as in `"7,3,1"`.
**A deadline never cancels anybody.** Whoever is late goes on HR's list
(`itens->atrasados()`), and can still answer. One person can have a deadline of
their own. `dias_para_chamados` is how many days somebody called from the
waitlist gets. For the kind `alocacao`, whoever is sent another version gets them too.

## E-mails

There are nine, and their texts are in the JSON file: `convite`, `link_conta`,
`conta_ligada`, `cadastro_novidade`, `inscricao_recebida`, `lembrete`,
`resultado_selecionado`, `resultado_publicado` and `alocacao`. A campaign can open without
the last three, but **no result can be published without the two of the result**, and no
allocation can be sent without its own. A text with a field that does
not exist is refused when it is loaded. To see one as it arrives:

```
docker compose exec baja-app php scripts/voluntarios-emails.php --previa=convite --programa=EXEMPLO
```

The name of the sender and the address for replies (`remetente`) are the
program's. The sending address is the server's `SMTP_FROM_EMAIL`: another one
would be taken for spam.

**Who can receive** (`VOLUNTARIO_EMAIL_PERMITIDOS`, in the `.env`):

| Setting | `ENV=prod` | any other |
|---|---|---|
| empty | everybody | **nobody** |
| `@saebrasil.example, ana@example.org` | only these | only these |

**A test server that also says `ENV=prod` must have a list.** Otherwise it
writes to the real people in its copy of the database.

**Never twice.** Each message has a key, and a second one with the same key is
not queued. If the server stops in the middle of a sending, nobody can know
whether that one message went: it becomes `incerto` and does not go again.

Importing never sends anything. Whoever clicks "stop inviting me" gets no more
invitations, but still gets the messages about a place they hold.

## How long things are kept

`voluntarios-retencao.php` deletes what is past its period. **There is no
period until somebody sets it**, and then nothing of that kind is deleted. The
command says so. The days go in the JSON file, and are the same for every
program:

```json
"retencao": {"sigilosas": 0, "sigilosas_guardadas": 0, "logistica": 0, "inscricao": 0, "selecao": 0, "mensagens": 0, "pessoa": 0}
```

(The zeros are to be replaced: 0 is refused.)

| Kind | What it deletes | Counted from |
|---|---|---|
| `sigilosas` | dietary restrictions | the end of the round |
| `sigilosas_guardadas` | the diet a person asked to keep for the next event | their last answer |
| `logistica` | answers to the items: shirt, hotel; and what people wrote when they answered about their activities. The answer itself stays | the end of the round |
| `inscricao` | answers to the sign-up form, days, preferences | the end of the campaign's last round |
| | a registration that was begun and never sent | the last save |
| `selecao` | what each run copied and decided about each person, and the requests of head judges | the end of the campaign's last round |
| `mensagens` | the record of e-mails sent, and old links | when they were made |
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
is set, the choice is not offered and nothing is kept.** The text the person
consents to must say all this: see `consentimento-alimentar` in
`inscricao.json`.

**Neither is in the nightly backup.** After a restore they
are gone, and everybody shows as "not answered", so they are asked again. See
[`backup-restore.md`](backup-restore.md#8-volunteers-e-mails-and-dietary-restrictions--only-for-baja_resultados).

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
     formularios         4
     emails              8
     retencao            0
     campanhas           1
     rodadas             1
     itens               5
   ```

2. Look at each e-mail with `--previa`.
3. Check that the relay works. Sign up yourself, or ask for a link, and run
   the sending command by hand:

   ```
   $ docker compose exec baja-app php scripts/voluntarios-emails.php --enviar
   Nesta execução:
     enviado        1   enviado
   ```

4. Add the lines to the crontab of the server, with the folder of the stack:

   ```
   */5 * * * *  cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/voluntarios-emails.php --enviar --maximo=100 --por-minuto=20 >> /var/log/baja-voluntarios.log 2>&1
   0 9 * * *    cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/voluntarios-lembretes.php --gravar >> /var/log/baja-voluntarios.log 2>&1
   30 3 * * *   cd /srv/baja/baja-sae-brasil-online/baja-infra && docker compose -f docker-compose.yml -f docker-compose.prod.yml exec -T baja-app php scripts/voluntarios-retencao.php --gravar >> /var/log/baja-voluntarios.log 2>&1
   ```

   With the deploy user's crontab, create the log first, as
   [`backup-restore.md`](backup-restore.md#setting-up-a-new-server) shows.

   100 e-mails at 20 a minute take 5 minutes. A run that is still sending is
   left alone, and the next one does nothing. Ask whoever runs the relay how
   many a minute it accepts.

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
```

It invites whoever has worked in the program, or in one above or below it, or
signed up to an earlier campaign. If the numbers look right, add `--gravar`.
The first line becomes `NA FILA.`, and the e-mails go out with the next runs of
the sending command: 312 take about 16 minutes. Running it again invites
nobody twice.

### Each command, and what to do

| Command | Normal output | Exit code 1 means |
|---|---|---|
| `voluntarios-emails.php --enviar` | `Nada para enviar.` or `enviado` and a number | something failed, is uncertain, or the relay refused everything |
| `voluntarios-lembretes.php --gravar` | `GRAVADO.`, e-mails and items | nothing was queued; it runs again the next day |
| `voluntarios-retencao.php --gravar` | `APAGADO.` and one line for each kind | the kinds not listed were not treated |

`voluntarios-emails.php --situacao` counts the whole queue:

| State | What to do |
|---|---|
| `pendente` for hours | the relay is refusing. `docker compose logs baja-app` says why, after `Mailer:`. Each message is tried 5 times, over about 15 hours |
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
| `cargo`, `formacao`, `areas`, `vinculos`, `participacoes`, `comite` | as in the example. `comite` has the columns of the committee seats file: `comite`, `funcao`, `inicio`, `fim` |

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
     código desconhecido       0
   Seria gravado:
     CPFs                      2
     cadastros aprovados       2
     ...
   ```

3. **`código desconhecido`**: the codes are in the details file. Add them to
   `codigos`, or to the `valores` of their block. Nothing can be written until
   there are none.
4. **`pendente`**: the system cannot tell who the person is. In the details
   file, fill in the column `decisao` with `nova` (someone new), `ignorar`, or
   the code of the person, copied from the column `pessoas`. Then pass that
   file as `--decisoes`. Do not change the spreadsheet in between: a decision
   is about the row as it was.
5. **`erro`**: that row was left out, and the reason is in the details file.
   **`aviso`**: the row goes in, without the part that was not understood or
   that is different from what the system already has.
6. **Write**: the same command, with a new `--detalhes`, the same `--decisoes`
   if there was one, and `--gravar --autor=<your username>`.
7. Run step 6 once more, with another `--detalhes`. It must say `nada: tudo já
   estava no sistema`.
8. **Delete** the spreadsheet, the details and the decisions files.

### How it recognises people

By CPF, then e-mail, then forum username. Never by name. It stops and asks when
the CPF and the e-mail point at different people, when the e-mail belongs to
someone with another name or another CPF, when only the username and the name
agree and the e-mail does not, and when the row has only a name.
Someone new with the name of somebody already there is created, and the pair
goes to `pessoa_duplicata`, [to be decided by you](#two-records-of-one-person).

What is already in the system is never replaced. If the phone, the rank, a
result or the days are different, the ones in the system stay, and the row gets
an `aviso`. Everybody imported also gets a
[registration](#registration-and-approval). So when two spreadsheets cover the same round, import the one with
the final states first. Importing sends no e-mail.

## Two records of one person

Somebody who was imported may come back with another address and say "I am
new". The system notices the same name, e-mail, CPF or forum username, and
lists the pair. **It never joins them by itself.**

Seeing the list needs `voluntario.manage`, and deciding needs
`voluntario.approve`: joining somebody to an approved record approves them.

1. Make the list. The file has personal data, so it goes to the folder of
   [Files and the container](#files-and-the-container):

   ```
   docker compose exec baja-app php scripts/pessoa-duplicatas.php --autor=<your username> --detalhes=/tmp/vol/pares.csv
   ```

   Expected: `12 par(es) para decidir.`, or `Nenhum par para você decidir.`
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
   refused does not stop the others.
4. Delete the files.

What a person can have only one of is settled when joining:

- **CPF:** two CPFs mean two people, so it is refused.
- **Forum account:** if both have one, the account of the record that stays is
  kept. Tell the person which.
- **Round:** if both signed up to the same round, the one with a place counts,
  or else the last one sent. The other is withdrawn, and the reason is written
  down. If both have a place, it is refused: withdraw one first.

### Undoing

```
docker compose exec baja-app php scripts/pessoa-duplicatas.php --autor=<your username> --separar=<code> --gravar
```

The code is the one of the record that was joined to the other: step 3 printed
it. Joining moves nothing, so each record has again what was its own. What does
not come back by itself: a withdrawn sign-up, a deleted CPF, and a forum
account that was let go (the person asks for a link on the sign-up page).
Anything written after the join stays on the record that stayed.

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
answers. If one cannot be read, no file is left. Every one of these reads is
written down.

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
the person, every duplicate record of theirs, and everything tied to them.

**Then run the lines it prints.** They add the erasure to the erasure log
([`backup-restore.md`](backup-restore.md)), which repeats it after a backup is
restored. The log gets a random code, not the person's name.
`--pendentes` lists what was erased and is not in the log yet.

Not erased, so check them by hand: certificates, the forum account, and the
person's login in the judge area. Nothing connects people to logins yet, so
the command can only warn when a login has the same name as the person's forum
username. Once they are connected, it refuses while the login has roles, unless
you use `--manter-papeis`.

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
   "I volunteered before" (`contas->pedirLink`). When `conectada_agora` is true,
   tell them that the account was connected to an existing record.
   **An invitation somebody forwarded.** Before `usarLink`, show
   `contas->lerLink(secret, $conta)`: "Este convite foi enviado para Ana", with
   "Não sou eu". It changes nothing, and gives the first name, the campaign and
   `finalidade` (`convite` or `conta`). When `ja_conectada` is true there is
   nothing to ask. Null means that the link does not work: say the same thing
   whatever the reason, and offer the two ways above. It takes the account
   because **only somebody signed in may see that name**.
3. **The registration comes first**, once for all years.
   `cadastroVoluntario->ler($programa, $pessoaId)`: when it is null, or
   `enviado_em` is empty, show `cadastroVoluntario->formulario(...)`. It has the
   questions, the privacy notice, and what we already know (`valores`), for the
   person to confirm. When `cpf` is not null, show it and let that question stay
   blank. Then `salvarRascunho(...)` and `enviar(...)`. In `falta_informacao`,
   show `mensagem` above the form. **Somebody from the old spreadsheets may be
   `aprovado` with `enviado_em` empty**: they stay approved, and signing up
   starts by confirming the registration once, now with the CPF.
4. `campanhas->abertas($programa)` has the open campaigns with their rounds,
   dates and event names. It works without a login. Then the event's own form:
   `inscricoes->formulario($campanhaId, $pessoaId)`, `salvarRascunho(...)`,
   `enviar(...)`. It works while the registration waits for HR, and is refused
   (`ESTADO`) before it is sent or after it is refused.
5. For both forms: send `versao_id` and the notice's `texto_id` back with the
   answers. `RespostasInvalidas::$erros` has a message for each question.
   `Respostas` describes the format of each answer.

   **Drafts.** Both `formulario()` give `salvo` (the last save: `envio_id`,
   `estado`, `em`) and `guardadas` (the questions with a saved answer that never
   comes back to a page: a CPF, or a sensitive one). To save:

   - give `salvarRascunho` the `envio_id` the page started from, or null. Keep
     the one it returns for the next save. If something newer was saved on
     another device, it is refused with `DESATUALIZADO`, and nothing changes:
     tell the person, and load the page again.
   - it returns `em`, when it was saved, and `erros`, by question. Those were left
     out, and the others were saved.
   - for a question in `guardadas` that the person did not touch, send
     `{"manter": true}`, in a draft and also in `enviar()`. Leaving it out erases it.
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
   never for HR's. When `sigilosas_de` is `guardadas`, say that they come from
   the last time and ask them to check. They count only after the person sends
   them, and the consent box always starts unticked.
8. When `pode_guardar` is true, show "Guardar para o próximo evento". It must
   **start unticked every time**, and goes in the last argument of
   `itens->responder(...)`. Sent unticked, it deletes what was kept. Say that
   next to it when `guardadas->tem($pessoaId)` is true. A button to delete it at
   any time calls `guardadas->apagar($pessoaId)`.

9. **What they will do at the event:** `minhaAlocacao->ler($candidaturaId, $pessoaId)`
   has the days, hours and activities that HR last sent, and what changed since
   the version before; null while nothing was sent. An item of the kind
   `alocacao` in `itens->da()` means: show this, with two buttons. "Confirmar"
   is `minhaAlocacao->confirmar`, and also confirms the place at the event.
   "Não posso em alguns dias" is `naoPosso`, with the days: they keep their
   place, and HR decides. Leaving the event is another button, apart from
   these two: `inscricoes->desistir`. Send back the `numero` they had on
   screen. On `DESATUALIZADO`, tell them that it changed and load it again.

**The person's own page:** `meusDados->ler($pessoaId, $programa)` has contact,
e-mails, education, teams, what they answered about teams
(`relacao_equipes`), areas, the masked CPF, whether the identity was
checked, whether they get invitations, and the diet they asked to keep, with the
day it will be deleted. To change something: the registration form for the data,
`guardadas->apagar($pessoaId)` for the diet, `convites->pararDe($pessoaId)` and
`voltarAConvidar($pessoaId)` for invitations.

What to say to somebody whose CPF is already on another record: nothing.
`enviar()` does not report it, and they read "em análise" like everybody else.

`pedirLink` sends at most one e-mail to a person every 15 minutes. **Limiting
how often one visitor may ask is up to the endpoint.** Cross-site request
protection is too.

### For HR's pages (BAJAAPP-120)

All of these take the signed-in `User` and refuse with `SEM_PERMISSAO`. Seeing
needs `voluntario.manage`, deciding needs `voluntario.approve`. Lists come as a
`Pagina` (50 at a time).

| Page | Service |
|---|---|
| the programs this user manages, with their ranks and what the user may do | `analiseCadastros->programas($user)` |
| registrations: list and filters | `analiseCadastros->listar($programa, $filtros, $user, $pagina)` |
| one registration | `analiseCadastros->ler($cadastroId, $user)` |
| ask for something, approve, refuse, open again | `analiseCadastros->pedirInformacao`, `aprovar`, `recusar`, `reabrir` |
| answers about teams: waiting, or by result | the filter `relacao` of `analiseCadastros->listar`: `aguarda`, `sem_impedimento`, `restrito`, `nao_elegivel`, `nenhuma`. Each item has the text |
| decide about an answer | `relacoes->semImpedimento($programa, $ids, $user)` for many, `restringir`, `naoElegivel` for one. `relacoes->atividades($programa, $user)` has the activities to choose from |
| suggested promotions | `analiseCadastros->promocoesSugeridas`, `promover` |
| the standing in force today | `analiseCadastros->situacao($pessoaId, $programa, $user)`. The reason: `ficha->lerMotivoDaSituacao` |
| from the people of a list to their registrations | `analiseCadastros->cadastrosDe($pessoaIds, $programa, $user)` |
| connect a forum account by hand, or take it away | `contas->conectar`, `desconectar` |
| two records of one person | `duplicatas->pendentes`, `comparar`, `decidir`, `separar` |
| "is this CPF this person's?" | `mesmaPessoa->conferir($pessoaId, $cpf)`: `mesma`, `outra` or `nao_sei`. It checks no permission. Never show `outra` to a visitor |
| identity was checked | `cpf->conferirIdentidade($pessoaId, $meio, $userId)` |
| the campaigns of a program | `analiseInscricoes->campanhas($programa, $user)` |
| the campaign in numbers: invited, signed up, e-mails, the queue | `analiseInscricoes->resumo($campanhaId, $user)`. `fila.atrasado_desde` more than some minutes old means that the sending command stopped |
| who signed up: list and filters | `analiseInscricoes->listar($campanhaId, $filtros, $user, $pagina)` |
| their e-mails and phones, for a spreadsheet | `analiseInscricoes->contatos($campanhaId, $filtros, $user, $finalidade)`: the whole filtered list, not one page. Each person read is written down, so call it only when the file is made |
| where one person signed up | `analiseInscricoes->daPessoa($pessoaId, $programa, $user)` |
| how many people for each day and rank | `analiseInscricoes->totais($campanhaId, $user)` |
| publish the result of a round | `publicacao->publicar($rodadaId, $user)`; `quando($rodadaId)` says when and who |

**Demand, rules and selection (BAJAAPP-131).** The descriptions in the classes are
the contract. In the order HR uses them:

| Page | Service |
|---|---|
| settings of a round: hours of a normal day, limit of people, approvals | `ajustes->ler`, `mudarHoras`, `mudarLimite`, `mudarAprovacoes` |
| demand: the lines, one line, its changes | `demandas->listar`, `salvar`, `fechar`, `reabrir`, `mudancas` |
| who leads each activity | `lideres->daRodada`, `nomear`, `tirar` |
| rules: write, try, publish | `regras->fatos`, `ler`, `salvar`, `publicar`. `RegrasInvalidas::$erros` has a message for each block |
| the public rules, on the sign-up page | `regras->publicas($rodadaId)`, no login |
| requests of head judges | `pedidosChefe->listar`, `registrar`, `retirar` |
| run the selection | `selecoes->falta` (what is missing), then `rodar` |
| a proposal: its head, its people, one person | `selecoes->ler`, `candidatos`, `candidato` |
| disagree, go back, approve | `selecoes->mudar`, `desfazer`, `aprovar`. Both of the first two answer with everybody whose result changed: show it |
| before publishing | `publicacao->previa($rodadaId, $user)` |
| open places and who fits | `candidatos->vagas`, `quemCabe` |
| call from the waitlist, refuse, register a withdrawal | `candidatos->chamar`, `decidir`, `mudancas`. On `Recusado::CONFIRMAR`, show the message, ask, and send again with `mesmoAssim: true` |
| for who leads an activity | `demandas->listar`, `candidatos->daAtividade` |

What a definition of rules looks like is in [Rules](#rules).

**Allocation.** After the result is published, in the order HR uses them:

| Page | Service |
|---|---|
| the timetable: who is on each line, what is missing, what is not right | `alocacoes->quadro` |
| the people: their days, and who has a free one | `alocacoes->pessoas` |
| who could go on a line | `alocacoes->quemPode` |
| put, move, take off | `alocacoes->colocar`, `mover`, `tirar`, `mudancas`. On `Recusado::CONFIRMAR`, show the message, ask, and send again with `mesmoAssim: true` and a reason |
| suggestions for the empty places | `alocacoes->sugerir`, then `aceitar` with the ones HR ticked |
| before sending: who would read what, and what changed | `enviosAlocacao->resumo`, `previa` |
| send, and write down an answer that came by telephone | `enviosAlocacao->enviar`, `registrar`, `versoes` |
| roles of the judge area that an activity needs | `papeisAlocacao->daRodada`, `definir` |
| give them and take them away | `papeisAlocacao->pendentes`, `dar`, `tirar` |
| after the event, write it in people's history | `historicoAlocacao->previa`, `gravar` |
| change the hours or the activities of a line that has people | `demandas->previa` says who no longer fits, then `demandas->salvar` with `mesmoAssim: true` and a reason |
| change the hours of a normal day | `ajustes->previaHoras` says how many people would have to confirm again, then `ajustes->mudarHoras` with `mesmoAssim: true` |

In these, the states of a round are the internal ones: never send them to the
person's page.

`motivo` is what HR writes for itself, and `mensagem` is what the person reads.
Label the two fields so that nobody mixes them up.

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
migrations `17984000*`, `17985000*`, `17986000*`, `17987000*` and `17988000*`,
and `baja-infra/mysql/init/15-*.sql` to `19-*.sql`.
`EsquemaTest` compares the database with `schema.xml`. A new table about a
person must be deleted with the person, and the same test checks it.

Tests, from `baja-infra/`:

```
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group voluntarios
```
