# Runbook: the volunteer robots on staging

For whoever runs staging. It fills staging with 300 made-up volunteers, for
you to try HR's pages, and then deletes them. It can also try opening day, to
see whether staging keeps up. Never in production: there the
robots refuse to run.

The outputs below come from real runs on the test stack, which has the same
proxy mode as staging. On staging, `teste` reads `staging`, and the numbers
under "dos outros" are staging's own.

Everything is run on the staging VPS, from the repository's folder. **Don't
pass `-f` to `docker compose` there.**

## Before you start

- The volunteers' tables, texts and forms are already on staging, with at least
  one BAJA event that has a sign-up form. The robots copy the newest one.
- Nobody else is testing the volunteer system at that moment. For the
  duration, people who open the site see one more open event, "Teste com
  robôs (não se inscreva)".
- You have a username in the judge area that may give the role
  `volunteer_hr` for the program BAJA. The HR robots get it in your name, for
  12 hours at most, and lose it when the run ends.
- Mailpit keeps 500 messages and 300 robots receive about 650, so older
  messages in it will disappear.

## 1. Let the robots receive e-mail

In `baja-infra/.env`, add `@robos.invalid` to the list, and keep what is there:

```
VOLUNTARIO_EMAIL_PERMITIDOS=<what is already there>,@robos.invalid
```

Then, from `baja-infra/`:

```bash
docker compose up -d baja-app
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
| `Os e-mails do sistema não vão para o Mailpit (SMTP_HOST).` | `SMTP_HOST=mailpit` and `SMTP_PORT=1025` in `.env`, then `docker compose up -d baja-app` |
| `Os e-mails do fórum não vão para o Mailpit.` | The forum's administration, "Email settings": SMTP server `mailpit`, port 1025 |
| `VOLUNTARIO_EMAIL_PERMITIDOS não tem @robos.invalid…` | Step 1 again, `up -d` included |
| `ENV está vazio ou não é prod…` | `ENV=prod` in `.env`, then `docker compose up -d baja-app` |

## 3. See that nothing is there

```bash
baja-infra/tests/robos/robos.sh staging limpar
```

Expected: `0 linha(s) de robôs em 0 tabela(s)` twice, for the system and for
the forum, and at the end `Nada foi apagado.`

## 4. A small run first

```bash
baja-infra/tests/robos/robos.sh staging popular --ate=inscritos --quantos=20 --autor=<your username>
```

It takes about half a minute here, and may take longer on staging. Expected: a
report that begins with

```
# Robôs voluntários: staging

✅ Todas as regras testadas valeram.
```

With ❌, stop. The report says which rule, which robot and at which step. Keep
the file (its name is printed at the end), clean (step 6), and send the
report on: it has no personal data.

Then clean, as in step 6.

## 5. The 300

```bash
baja-infra/tests/robos/robos.sh staging popular --ate=inscritos --quantos=300 --autor=<your username>
```

About 4 minutes here. Expected, besides the ✅:

```
- cadastros enviados: 165
- inscrições enviadas: 276
```

(only newcomers send a registration; the others are already on file)
and this, about steps that `popular` does not do:

```
## Regras que ninguém chegou a testar

- Quem teve o cadastro devolvido ou recusado viu o recado do RH
- As 25 sobre a seleção, a que o modo "popular" não chega
```

With 20 robots there may be one or two more.

**The selection does not run on staging**, and the robots refuse to try it
there: `temporada` is only for the test stack. If you select robots yourself, on
their event, the cleaning deletes that too.

Now try HR's pages with your own account. Search for `@robos.invalid` to see
only robots. There are people waiting for approval, answers about teams to
evaluate, and a few duplicates.

If you decide something about a robot, that is fine, and it is deleted with the
rest. **Do not join a robot with a real person:** the cleaning would then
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
  voluntario_cadastro                      315           0
  voluntario_campanha                        1           2
  ...
Nada foi apagado. Para apagar: robos.sh staging limpar --apagar
```

If it says `ATENÇÃO: há coisas de robôs misturadas com as de outras pessoas`,
stop: somebody real signed up for the robots' event, or was joined with a
robot. Nothing can be deleted until that is undone.

Then delete:

```bash
baja-infra/tests/robos/robos.sh staging limpar --apagar
```

Expected: the same table with one more column, "ficaram", **equal to "dos
outros" on every line**, and at the end:

```
No Mailpit: 500 mensagem(ns) para robôs, todas apagadas.
Limpo. As linhas de role_audit sobre os robôs do RH ficam: essa tabela não aceita apagar.
```

The command compares the counts of every table by itself. If one does not
match, it undoes everything, says which, and ends with an error. The usual
cause is somebody using the site at that moment: run it again.

Step 3 again must now find zero.

## 7. Opening day

Do this apart from step 5, with nothing of the robots there (step 3). **It is
meant to make staging busy**, so choose a time when nobody needs it, and
remember what else runs on that server. HR does nothing here, so `--autor` is
not needed.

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
- entrar pelo fórum: típico 0,4 s, 19 de cada 20 até 2,8 s, pior 3,2 s

- no máximo 52 pessoas ao mesmo tempo
- do começo à inscrição enviada, só esperando o site: típico 1,7 s, 19 de cada 20 até 9,2 s, pior 13,1 s
- processadores do servidor (22): 12% antes, típico 17%, pior 61%
- esperando o disco: 4% do tempo antes, típico 4%, pior 10%
- memória livre: 3821 MB antes, 3381 MB no pior momento, de 15743
- banco: até 17 de 151 conexões, 10 trabalhando ao mesmo tempo; 156 vezes um pedido esperou outro; 0 consultas lentas
- PHP do site: até 8 pedidos ao mesmo tempo, até 34 na fila; bateu no limite 1 vez(es)

**Minuto a minuto**, sem contar os arquivos das páginas

- 1º: 143 chegaram, 3110 pedidos, típico 0,1 s, 19 de cada 20 até 0,5 s, pior 3,2 s
...
- 5º: 24 chegaram, 563 pedidos, típico 0,0 s, 19 de cada 20 até 0,3 s, pior 0,5 s
```

The times on staging will be others: that is what this is for. 🟡 is a warning
and not a broken rule. Under "Regras que ninguém chegou a testar" come all the
rules about HR.

Send the report on. What to look at first:

| Line | What it means |
| --- | --- |
| `entrar pelo fórum` is the slowest | The forum's PHP answers 5 requests at a time, and each login takes a while. See `docker compose logs phpbb-baja \| grep max_children` |
| `PHP do site: … na fila` | The same, for the site: it answers 8 at a time |
| `esperando o disco` rises | Every write in the database waits for the disk, and one login writes about seven times. On our computer each write took about 0.1 s, and that was most of the database's time. With few processors a small number here already matters: with 4 of them, 25% is one that does nothing but wait |
| `banco: até … de 151 conexões` | Near 151, new requests would start to fail |
| `memória livre` | Near zero, the server starts to stop programs |
| `os próprios robôs` | What the robots themselves used. With real people this is not there |

## 8. Afterwards

Take `@robos.invalid` out of `VOLUNTARIO_EMAIL_PERMITIDOS`, if no other run is
planned, and `docker compose up -d baja-app`. `conferir` then refuses, as it
should.

## When something goes wrong

| What happened | What to do |
| --- | --- |
| You pressed Ctrl-C | The robots stop and lose the HR role. Clean (step 6) |
| The connection to the server dropped, or the command was killed | The robots may still be working. `limpar --apagar` stops them first, and then cleans |
| `Já há robôs aqui, de uma execução anterior` | Clean (step 6) |
| `CPF(s) inventado(s) já são de alguém daqui` | Add `--semente=2`, or any other number |
| `Não há nenhum evento com formulário de inscrição para copiar` | HR's form was not loaded on staging yet |
| `O usuário de --autor não existe na área de juízes` | Check the username you typed. Nothing was changed |
| It stops saying that e-mails to other people are waiting | The queue has messages for real people, and the robots will not send them. Find out why they are waiting |
