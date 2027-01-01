# Runbook: the volunteer robots on staging

For whoever runs staging. Three things can be done, one at a time, and after
each one everything is deleted:

- **a whole season** (step 7): from the sign-up to who works where during the
  event, played by the robots alone, with a report at the end;
- **300 made-up volunteers for you to try HR's pages** (step 5);
- **opening day** (step 8), to see whether staging keeps up.

Never in production: there the robots refuse to run.

The outputs below come from real runs on the test stack, which has the same
proxy mode as staging. On staging, `teste` reads `staging`, and the numbers
under "dos outros" are staging's own.

Everything is run on the staging VPS, from the repository's folder. **Don't
pass `-f` to `docker compose` there.**

## Before you start

- The volunteers' tables, texts and forms are already on staging, with at least
  one BAJA event that has a sign-up form. The robots copy the newest one.
- **What you want to try is turned on there.** The robots use HR's own
  configuration. If the photo is not required on staging, or there are no rules
  to agree with, or the sign-up form has no question about food, nothing fails:
  those rules only come under "Regras que ninguém chegou a testar".
- Nobody else is testing the volunteer system at that moment. For the
  duration, people who open the site see two more open events, "Teste com
  robôs (não se inscreva)" and "Teste com robôs, só para quem não é formado
  (não se inscreva)".
- Do it all in one day. The backup of the night would copy the robots and their
  photos, and the cleaning does not touch backups.
- You have a username in the judge area that may give the role
  `volunteer_hr` for the program BAJA. The HR robots get it in your name, for
  12 hours at most, and lose it when the run ends.
- 300 photos take about 80 MB of the server's disk until you clean.
- Mailpit keeps 500 messages. 300 robots receive about 650 when they sign up, and
  about 1100 in a whole season, so older messages in it will disappear.

## 1. Let the robots receive e-mail

From `baja-infra/`, see who may receive e-mail from staging today:

```bash
grep VOLUNTARIO_EMAIL_PERMITIDOS .env
```

**Write down what it says**: step 9 puts it back. An empty list means nobody, on
every server. Then change the line in `baja-infra/.env`:

| What is there | What to write |
| --- | --- |
| the team's addresses | the same, and `,@robos.invalid` at the end |
| nothing after the `=` | `VOLUNTARIO_EMAIL_PERMITIDOS=@robos.invalid` |
| `*` | the team's addresses and `@robos.invalid`. `*` is everybody, and is for production only |

The site and the service that sends the e-mails both read the list:

```bash
docker compose up -d --no-deps baja-app email-worker
docker compose logs --tail 20 email-worker
```

Expected, among other lines, the list without anybody's address:

```
email-worker: who may receive: only @robos.invalid, 3 other address(es)
```

Give it a minute, and look at the queue:

```bash
docker compose exec baja-app php scripts/voluntarios-emails.php --situacao
```

Expected: `Serviço de e-mails: funcionando.`, and `0` in the line
`pendente`. While the list was empty, messages for real people may have waited there.
Now the service gives them up (`bloqueado`): on staging that is what we want, and
they are not sent later. The robots do not start while one is waiting.

Now look at the marks of the server:

```bash
docker compose exec baja-app printenv ROBOS_PERMITIDOS ENV LISTEN_MODE SMTP_HOST
```

Expected, in this order:

```
staging
prod
listen-proxied
mailpit
```

- Without `staging`, the code with the robots is not on staging yet, or
  `COMPOSE_FILE` in `.env` lacks the staging file.
- `ENV=prod` is right on staging: with any other value the pages show PHP's
  errors to visitors. **Don't change it for the robots.** They tell staging from
  production by the domain, the forum, the nginx mode and Mailpit.

With `ENV=prod`, a plain `docker compose up -d` does not start Mailpit. See if
it is there, and start it by name if it is not:

```bash
docker compose ps mailpit
docker compose up -d mailpit
```

The robots deliver their own e-mails, without the pauses of a real mail server.
Only one can send at a time, so stop the service while they are here:

```bash
docker compose stop email-worker
```

If you forget, they stop at the first e-mail and say so. **After the last
cleaning**, step 9 starts it again.

## 2. May they run here?

Changes nothing.

```bash
baja-infra/tests/robos/robos.sh staging conferir
```

Expected:

```
Pode: marca "staging", domínio bajasaebrasil.com.br, e-mails só para o Mailpit.
```

Anything else is a refusal, with the reasons in Portuguese. **Fix the cause.
Never work around a refusal.** The ones to expect on a first try:

| Reason | What to do |
| --- | --- |
| `Quem responde no endereço do Mailpit não é o Mailpit, ou ele está desligado.` | Start Mailpit (step 1) |
| `Os e-mails do sistema não vão para o Mailpit (SMTP_HOST).` | `SMTP_HOST=mailpit` and `SMTP_PORT=1025` in `.env`, then `docker compose up -d --no-deps baja-app` |
| `Os e-mails do fórum não vão para o Mailpit.` | The forum's administration, "Email settings": SMTP server `mailpit`, port 1025 |
| `VOLUNTARIO_EMAIL_PERMITIDOS não tem @robos.invalid…` | It is empty, or has only the team. Step 1 again, `up -d` included |
| `VOLUNTARIO_EMAIL_PERMITIDOS tem "*"…` | That is for production only. Put the team's addresses there instead, and step 1 again |
| `ENV está vazio ou não é prod…` | `ENV=prod` in `.env`, then `docker compose up -d --no-deps baja-app` |

## 3. See that nothing is there

```bash
baja-infra/tests/robos/robos.sh staging limpar
```

Expected: `0 linha(s) de robôs em 0 tabela(s)` twice, for the system and for
the forum, between them

```
Arquivos de fotos: 0 dos robôs, 4 dos outros
```

and at the end `Nada foi apagado.` **Write down the number of "dos outros"**:
after the last cleaning it must be the same.

If there is also a line saying that some "não são de ninguém", they are left
from photos that were replaced. The system's daily command deletes them. That
is not the robots' doing.

## 4. A small run first

```bash
baja-infra/tests/robos/robos.sh staging popular --ate=inscritos --quantos=20 --autor=<your username>
```

It takes about half a minute here, and may take longer on staging. Expected: a
report that begins with

```
# Robôs voluntários: staging

✅ Todas as regras testadas valeram.

- 20 robôs, modo "popular", semente 1
...
- cadastros enviados: 11
- fotos trocadas pela própria pessoa: 3
- inscrições enviadas: 18
- inscrições no segundo evento de quem já estava em um: 4
```

With ❌, stop. The report says which rule, which robot and at which step. Keep
the file (its name is printed at the end), clean (step 6), and send the
report on: it has no personal data.

Then clean, as in step 6.

## 5. The 300

```bash
baja-infra/tests/robos/robos.sh staging popular --ate=inscritos --quantos=300 --autor=<your username>
```

3 to 4 minutes here. Expected, besides the ✅:

```
- cadastros enviados: 165
- fotos trocadas pela própria pessoa: 40
- inscrições enviadas: 276
- inscrições no segundo evento de quem já estava em um: 51
```

(only newcomers send a registration; the others are already on file)
and this, about what `popular` does not do on staging:

```
## Regras que ninguém chegou a testar

- Quem criou a conta na página do fórum recebeu o e-mail de confirmação e conseguiu usá-la
- Duas fichas da mesma pessoa só foram juntadas depois de ela abrir o link mandado à ficha antiga e dizer "Sou eu"
- Quem teve o cadastro devolvido ou recusado viu o recado do RH
- Quem teve a foto retirada pelo RH leu o motivo e conseguiu mandar outra
- Duas fichas só viraram uma depois de a pessoa abrir o link mandado à ficha antiga
- Cada e-mail que o RH corrigiu tem autor e motivo, e um aviso só para o endereço antigo
- As 67 sobre a seleção e a alocação, a que o modo "popular" não chega
```

With 20 robots there are three more, about two people with the same CPF. **If a rule about the photo, the
rules or food is there, HR has not turned it on on staging.** That is worth
finding out before 8 January.

Now try HR's pages with your own account. Search for `@robos.invalid` to see
only robots. There are people waiting for approval, answers about teams to
evaluate, photos to look at and to remove, and a few duplicates.

If you decide something about a robot, that is fine, and it is deleted with the
rest. The e-mail about it waits until you start the service again (step 1); then it is
in Mailpit. **Do not join a robot with a real person:** the cleaning would then
refuse to delete anything.

## 6. Clean

First only look:

```bash
baja-infra/tests/robos/robos.sh staging limpar
```

Expected: a table like this one, shortened here. "dos outros" is what is not
the robots'.

```
No sistema                           dos robôs  dos outros
  pessoa                                   315           0
  pessoa_foto                              290           0
  voluntario_cadastro                      315           0
  voluntario_campanha                        2           2
  ...
Arquivos de fotos: 580 dos robôs, 4 dos outros
  ...
Nada foi apagado. Para apagar: robos.sh staging limpar --apagar
```

Each photo is two files, a large and a small one, so there are twice as many
as in `pessoa_foto`.

If it says `ATENÇÃO: há coisas de robôs misturadas com as de outras pessoas`,
stop: somebody real signed up for one of the robots' events, or was joined with a
robot. Nothing can be deleted until that is undone.

Then delete:

```bash
baja-infra/tests/robos/robos.sh staging limpar --apagar
```

Expected: the same table with one more column, "ficaram", **equal to "dos
outros" on every line**, also of the photos, and at the end:

```
Arquivos de fotos: 580 dos robôs, 4 dos outros; ficaram 4
...
No Mailpit: 500 mensagem(ns) para robôs, todas apagadas.
Limpo. As linhas de role_audit sobre os robôs do RH ficam: essa tabela não aceita apagar.
```

The command compares the counts of every table by itself. If one does not
match, it undoes everything, says which, and ends with an error. The usual
cause is somebody using the site at that moment: run it again.

Step 3 again must now find zero, and the number of photos "dos outros" that you
wrote down. To count them without the robots' help:

```bash
docker exec baja-app sh -c 'find /var/lib/baja-arquivos/fotos -type f | wc -l'
```

If somebody real sent or changed a photo in the meantime, that number is
different, and rightly so.

## 7. The whole season

The robots do everything here, HR's work included. Do it with nothing of the
robots there (step 3), and not together with step 5: **a season needs the
robots' event for itself.** Don't open the robots' event with your own account to
change something in the meantime: the robots would report it as a mistake.

**What HR must have loaded before,** for the newest event with a sign-up form:

- the texts of the e-mails `resultado_selecionado`, `resultado_publicado`,
  `inclusao`, `email_corrigido`, `mudancas_alocacao` and `alocacao`, the last one
  with `{mensagem}` on a line of its own;
- in the part of the event that people come to, something to do of the kind
  `confirmacao`.

Without one of them the robots stop before anybody signs up, change nothing, and say
which:

```
Para a temporada inteira, o RH precisa cadastrar antes:
- o texto do e-mail "alocacao"
```

What else to know:

- **`--autor` must be a platform admin.** One of the two HR robots also gets the
  role "Inclusão de última hora" (`volunteer_late_includer`), which only they may
  give. Like the other one, it is taken back at the end, and ends by itself after
  12 hours. With it HR can look anybody up by CPF. The robots only type the CPFs
  they invented, and stop if the answer is not a robot.
- **The real HR gets no e-mail about it.** A robot leads two of the event's activities and
  moves people, and the system tells HR of that by e-mail. For everybody who has the HR
  role when the robots begin, this e-mail is turned off, in the robots' event only. It
  goes away with the event. If somebody gets the role while the robots run, they get the
  e-mail, and the robots stop: they don't send messages to people. Give no roles meanwhile.
- One more robot, `robo-904`, plays the caterer. It gets the role "Lista da
  cozinha" (`volunteer_kitchen_reader`) **only on the competition "Teste com
  robôs"**, so it cannot read a number about anybody else's event. This one, too,
  only a platform admin may give.
- The robots' event begins on the day of the run, so that HR can also change
  places in the middle of it. **Start in the morning or the afternoon.** If
  midnight comes during the run, that step is left out and some rules may fail
  for that reason only.
- HR's list of competitions shows one more, "Teste com robôs", until you clean.
  It is not active, so it is not on the public pages.
- The robots select, publish and send e-mails only while everybody in their
  event is a robot. If somebody real signs up for it, they stop with `há alguém
  que não é robô, e ninguém mexeu em mais nada`. Nothing was sent to that
  person. Ask them to cancel, clean, and start again.

Start small:

```bash
baja-infra/tests/robos/robos.sh staging temporada --quantos=20 --autor=<your username>
```

It took 2 to 3 minutes on our computer. It says what is happening:

```
  20 voluntários se inscrevendo, até 8 ao mesmo tempo...
  O RH olhando os cadastros...
  Quem teve o cadastro devolvido voltando para corrigir...
  O RH retirando algumas fotos, e tentando ler as respostas sobre comida...
  O RH escolhendo quem vem...
  Todos olhando a própria página, sem o resultado...
  O RH publicando o resultado, e todos lendo o seu...
  Quem tem vaga confirmando, respondendo o que falta, ou desistindo...
  O RH chamando a lista de espera...
  O RH dizendo quem trabalha onde, em cada dia...
  O RH incluindo quem não se inscreveu...
  A cozinha lendo quantas pessoas não podem comer o quê, em cada dia...
  Mudanças no meio do evento...
  Todos lendo os próprios e-mails...
  Todos olhando a própria página...
Conferindo as regras...
```

Expected: a report that begins with ✅ and has, among other lines, these. On
staging the numbers will be a little different, because they depend on the days and
the activities of HR's event.

```
- aprovados: 8
- selecionados: 3
- na lista de espera: 6
- não elegíveis: 4
- seleções rodadas: 2
- confirmaram que vão: 2
- desistiram depois do resultado: 2
- chamados da lista de espera: 1
- avisados das atividades no primeiro envio: 3
- trocas de duas pessoas: 1
- mudaram de lugar no meio do dia: 1
- tirados de um lugar: 2
- incluídos que nunca se inscreveram: 1
- e-mails de cadastro corrigidos pelo RH: 3
- cadastros completados por quem o RH incluiu: 1
- vezes em que a lista da cozinha foi conferida: 4
- listas da cozinha com uma restrição de uma pessoa só: 4
```

"Regras que ninguém chegou a testar" should have only what depends on
staging's configuration (see step 5), and:

```
- Quem criou a conta na página do fórum recebeu o e-mail de confirmação e conseguiu usá-la
- O RH de um regional viu as pessoas ligadas a ele, e mais ninguém
- O RH de um regional não abriu nem mudou nada de quem não é dele, nem o que só o RH de todos decide
- O que o RH de um regional avaliou valeu para todos
```

The last three because on staging the people of a regional are real, so no robot gets
a role there. They are tried on the test stack.

With so few people another rule may be there by chance, for example because
nobody was free on the right day. Try `--semente=2`, after cleaning.

Not more than ten runs in one hour: after that, the site refuses the robots who ask for
their link again (`pedir o link: resposta 429`), as it should.

Clean (step 6), and then the big one:

```bash
baja-infra/tests/robos/robos.sh staging temporada --quantos=300 --autor=<your username>
```

It took 10 minutes on our computer, and may take longer on staging. HR's two robots
do the work of many people, so they reach the limit of requests per minute and wait
(4 times here): that is normal, and the report says how many times. Leave it running,
and don't close the connection.

With 300, Mailpit does not hold every message of the season (it keeps the
newest 500). So "Ninguém recebeu dados de outra pessoa" and the rule about
HR's own notes only looked at the e-mails that were still there. What was
sent is also checked in the database, for everybody.

Then clean (step 6). The table has more lines than in step 6, among them:

```
  evento                                     1          18          18
  voluntario_alocacao                       42           0           0
  voluntario_demanda                        24           0           0
  voluntario_inclusao                        1           0           0
  voluntario_selecao                         2           0           0
```

### The roles are gone too

A season gives roles to robots, "Inclusão de última hora" among them. They are taken
back when the run ends, and `limpar --apagar` deletes them from the table. **Look
for these two lines in its output:**

```
No sistema                           dos robôs  dos outros     ficaram
  ...
  user                                       4           7           7
  user_role                                  5          14          14
```

`user_role` is who has which role. "dos robôs" is how many the robots had, all of
them deleted. "ficaram" must be equal to "dos outros": nobody real lost or got one.
The other two numbers are staging's own.

The 5 are: HR for `robo-901` and `robo-902`, "Inclusão de última hora" for
`robo-901`, "Lista da cozinha" for `robo-904`, and the activity that one volunteer
leads.

To be sure, look once more:

```bash
baja-infra/tests/robos/robos.sh staging limpar
```

Expected: no line `user_role`, and `0 linha(s) de robôs em 0 tabela(s)`, twice.

This also works after a run that was cut in the middle, when nobody took the roles
back. We tried it: we killed a season during the selection, the robots still had their
roles, and after `limpar --apagar` they had none. What stays, on purpose,
are the lines of `role_audit`, which say that the roles were given and taken.
They give no permission to anybody.

## 8. Opening day

Do this apart from step 5, with nothing of the robots there (step 3). **It is
meant to make staging busy**, so choose a time when nobody needs it, and
remember what else runs on that server. HR does nothing here, so `--autor` is
not needed.

The robots only send a photo if HR made it required on staging. If
the report says "fotos recebidas: 0", the day was tried without photos, and was
lighter than the real one will be.

Start small, and go on only while the result is good. Clean (step 6) after each
one:

```bash
baja-infra/tests/robos/robos.sh staging abertura --quantos=50 --minutos=5
baja-infra/tests/robos/robos.sh staging abertura --quantos=300 --minutos=30
baja-infra/tests/robos/robos.sh staging abertura --quantos=300 --minutos=10
```

Each takes the minutes you asked for, and one or two more. Every 30 seconds it
says how it is going:

```
  Abriram as inscrições: 300 pessoas chegando em 5 minuto(s)...
  169 chegaram, 1 ainda no site, 0 surpresa(s)
```

If "ainda no site" only grows, staging is not keeping up. You can stop at any
time with Ctrl-C, and clean. If most people start to fail, the robots stop
arriving by themselves.

Expected: ✅, and a new part at the top, "Como o site aguentou":

```
## Como o site aguentou

🟡 Ficou lento (2,0 s ou mais para 1 de cada 20):
- entrar pelo fórum: típico 0,4 s, 19 de cada 20 até 2,2 s, pior 2,6 s

- no máximo 72 pessoas ao mesmo tempo
- do começo à inscrição enviada, só esperando o site: típico 3,0 s, 19 de cada 20 até 19,4 s, pior 24,5 s
- fotos recebidas: 330, 67 MB ao todo
- processadores do servidor (22): 27% antes, típico 27%, pior 70%
- esperando o disco: 3% do tempo antes, típico 3%, pior 5%
- memória livre: 5632 MB antes, 4139 MB no pior momento, de 15743
- banco: até 17 de 151 conexões, 12 trabalhando ao mesmo tempo; 173 vezes um pedido esperou outro; 0 consultas lentas
- PHP do site: até 8 pedidos ao mesmo tempo, até 61 na fila; bateu no limite 1 vez(es)

**Minuto a minuto**, sem contar os arquivos das páginas

- 1º: 143 chegaram, 4348 pedidos, típico 0,3 s, 19 de cada 20 até 1,0 s, pior 2,6 s
...
- 5º: 24 chegaram, 814 pedidos, típico 0,0 s, 19 de cada 20 até 0,3 s, pior 0,4 s
```

The times on staging will be others: that is what this is for. 🟡 is a warning
and not a broken rule. Under "Regras que ninguém chegou a testar" come all the
rules about HR.

Send the report on. What to look at first:

| Line | What it means |
| --- | --- |
| `entrar pelo fórum` is the slowest | The forum's PHP answers 5 requests at a time, and each login takes a while. See `docker compose logs phpbb-baja \| grep max_children` |
| `PHP do site: … na fila` | The same, for the site: it answers 8 at a time, and a photo keeps one of them busy for about 0.4 s |
| `mandar a foto`, in "Tempos" | How long one photo takes. Most of it is the processor, making the two sizes |
| `esperando o disco` rises | Every write in the database waits for the disk, and one login writes about seven times. On our computer each write took 0.02 to 0.1 s, and that was most of the database's time. With few processors a small number here already matters: with 4 of them, 25% is one that does nothing but wait |
| `banco: até … de 151 conexões` | Near 151, new requests would start to fail |
| `memória livre` | Near zero, the server starts to stop programs |
| `os próprios robôs` | What the robots themselves used. With real people this is not there |

## 9. Afterwards

If no other run is planned, put the line `VOLUNTARIO_EMAIL_PERMITIDOS` back as you
wrote it down in step 1. **If it was empty, staging sends nothing to anybody**, not
even to the team: messages wait in the queue, and HR reads that in "Avisos". For
the team to receive, write their addresses there. Never `*`.

Then start the service again, with the list it now has:

```bash
docker compose up -d --no-deps baja-app email-worker
docker compose logs --tail 20 email-worker
```

Expected: `email-worker: started`, and `who may receive: only` with the team, or
`NOBODY, because VOLUNTARIO_EMAIL_PERMITIDOS is empty`. Without `@robos.invalid`,
`conferir` refuses, as it should.

If another run is planned, leave the list, and only start the service:
`docker compose up -d --no-deps email-worker`. Stop it again before that run.

## When something goes wrong

| What happened | What to do |
| --- | --- |
| You pressed Ctrl-C | The robots stop and lose the HR role. Clean (step 6) |
| `N arquivo(s) de fotos dos robôs não saíram do disco` | Nothing was deleted from the database. See who owns `/srv/baja/arquivos/fotos` and if the disk is full, and clean again |
| `CUIDADO: os robôs foram apagados, mas N arquivo(s) de fotos que não são de robô sumiram` | It should never happen. The robots are gone, but photos of real people were lost while it ran: look at the backup, and report the whole output |
| The connection to the server dropped, or the command was killed | The robots may still be working. `limpar --apagar` stops them first, and then cleans |
| `Já há robôs aqui, de uma execução anterior` | Clean (step 6) |
| `Para a temporada inteira, o RH precisa cadastrar antes` | HR has to load what the list says (step 7). Nothing was changed |
| `Já existe uma competição com o código ROBO, e não é dos robôs` | Somebody made a competition with that code. The robots will not touch it: tell João |
| `CPF(s) inventado(s) já são de alguém daqui` | Add `--semente=2`, or any other number |
| `Não há nenhum evento com formulário de inscrição para copiar` | HR's form was not loaded on staging yet |
| `O usuário de --autor não existe na área de juízes` | Check the username you typed. Nothing was changed |
| It stops saying `O serviço de e-mails está ligado` | `docker compose stop email-worker`, and run it again |
| It stops saying that e-mails to other people are waiting | The queue has messages for real people, and the robots will not send them. They wait when the list was empty, or the service stopped: start it for a minute, as in step 1, and see the queue empty |
