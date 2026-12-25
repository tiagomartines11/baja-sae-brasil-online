# Volunteers

Who the volunteers are, what they did, and how last seasons' spreadsheets get
into the system (BAJAAPP-119). There are no screens yet: this is the data,
the rules and the command-line tools. Sign-up, selection and allocation come
in later stages.

- [The model](#the-model)
- [Who may see what](#who-may-see-what)
- [CPFs](#cpfs)
- [Deploying](#deploying)
- [Files and the container](#files-and-the-container)
- [Setting up a program](#setting-up-a-program)
- [Imports](#imports)
- [Erasing a person](#erasing-a-person)
- [For developers](#for-developers)

## The model

**A person** (`pessoa`) is one permanent record, shared by every program. A
person does not need a login, and creating one never creates a login. From a
person hang, each with its dates: rank, standing, credentials, committee
seats, ties to teams, education and areas of expertise.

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

## Who may see what

| Permission | Allows | Who has it |
|---|---|---|
| `voluntario.manage` | the volunteers of a program or event, imports | platform_admin, program_manager, volunteer_manager |
| `voluntario.read_cpf` | one person's full CPF | platform_admin, volunteer_cpf_reader |
| `voluntario.read_sensitive` | why a standing changed (later, diet) | platform_admin, volunteer_sensitive_reader |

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

3. Run the migrations as usual.
4. As root again: `SET GLOBAL log_bin_trust_function_creators = 0;`

If step 2 was forgotten, `17984000` is there and `17984001` and `17984002` are
not. Every command then says the author has no permission, because the
permissions come with the last one. Do step 2 and migrate again.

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
goes to `pessoa_duplicata`, to be decided later.

What is already in the system is never replaced. If the phone, the rank, a
result or the days are different, the ones in the system stay, and the row gets
an `aviso`. So when two spreadsheets cover the same round, import the one with
the final states first. Importing sends no e-mail.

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
ready: `pessoas`, `cpf`, `ficha`, `acesso`, `cadastros`, `historico`,
`rodadas`, `candidaturas`, `exclusao`. The services do not check who is asking,
except where they hand over a CPF or a sensitive text. **A page must first
ask** `Authorization::can(...)`, and `acesso->exigir(...)` for one person.

Refusals are `Baja\Pessoa\Recusado`, whose message is in Portuguese, can be
shown as it is, and never has personal data.

The tables are written in three places that must agree: `schema.xml`, the
migrations `17984000*`, and `baja-infra/mysql/init/15-voluntarios.sql`.
`EsquemaTest` compares the database with `schema.xml`. A new table about a
person must be deleted with the person, and the same test checks it.

Tests, from `baja-infra/`:

```
docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group voluntarios
```
