<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Api\App\Endpoints;

/**
 * Base of the tests of the allocation's endpoints: who works where, on each
 * day (BAJAAPP-131, part 5).
 *
 * WHAT IS THERE WHEN A TEST BEGINS, after withPlace(['Ana' => null, ...]):
 *
 *   - the event is from Wednesday 18 to Saturday 21 March 2099, and a normal
 *     day of work is from 08:00 to 18:00
 *   - these people were selected, and the result is published
 *   - nobody works anywhere yet, and nobody was told anything
 *   - the clock is stopped on 10 January 2099
 *
 * line() then asks for people somewhere, and put() puts them there.
 *
 * The rules are tested with the services (tests/Voluntario/Db/*Alocac*). Here:
 * what HR's page gets, who may do what, and what the volunteer can read.
 */
abstract class AllocationApiTestCase extends HrApiTestCase
{
    protected const WED = '2099-03-18';
    protected const THU = '2099-03-19';
    protected const FRI = '2099-03-20';
    protected const SAT = '2099-03-21';

    /** HR who decides, and who may tell people. */
    protected Caller $rh;
    /** @var array<string, Caller> first name => how they log in */
    protected array $callers = [];
    /** @var array<string, int> first name => the number HR's page uses, of their candidacy */
    protected array $people = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->hr();
    }

    /** @param array<string, string[]|null> $who first name => the days on which they can come; null: all four */
    protected function withPlace(array $who): void
    {
        $user = $this->rh->user;
        foreach ($who as $name => $days) {
            $caller = $this->registered("$name Teste");
            $periods = array_map(static fn(string $day): array => ['inicio' => "$day 00:00", 'fim' => date('Y-m-d 00:00', (int) strtotime("$day +1 day"))], $days ?? [self::WED, self::THU, self::FRI, self::SAT]);
            $sent = $this->sendForm($caller, 'signup?event=' . self::EVENT, self::respostas(['quando' => ['periodos' => $periods]]));
            $this->assertSame(200, $sent->status, (string) json_encode($sent->body));
            $registration = $this->registrationOf($caller);
            $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $user, semCpf: true);
            [$this->callers[$name], $this->people[$name]] = [$caller, $this->candidatura($this->personOf($registration))];
        }
        $this->s->ajustes->mudarHoras($this->rodada, '08:00', '18:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, 20, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => []], $user), $user);
        // The selection only takes people for some work. This work is for everybody, and is gone right after.
        foreach ([self::WED, self::THU, self::FRI, self::SAT] as $day) {
            $this->line('final', $day, count($who));
        }
        $run = $this->s->selecoes->rodar($this->rodada, $user);
        $this->s->selecoes->aprovar($run, $user, $this->s->selecoes->ler($run, $user)['impressao']);
        $this->publicar();
        $this->banco->executar('DELETE FROM voluntario_alocacao');
        $this->banco->executar('DELETE FROM voluntario_demanda WHERE rodada_id = ?', [$this->rodada]);
        $this->esvaziarFila();
    }

    /**
     * Many approved people, put straight into the database: through the pages
     * it would take minutes. They can come on all four days. Calling it again
     * adds people to those of before.
     *
     * @param string $state of their candidacy: "selecionado" has a place, and "inscrito" waits for the selection
     * @return int[] their candidacies
     */
    protected function crowd(int $how_many, string $state = 'selecionado'): array
    {
        $now = self::ABERTA;
        $rank = $this->rank('assessor');
        $first = 1 + (int) $this->banco->valor("SELECT COUNT(*) FROM pessoa_email WHERE email LIKE 'multidao%'");
        return $this->banco->transacao(fn(): array => array_map(function (int $i) use ($now, $rank, $state): int {
            $p = $this->pessoa("Multidao $i");
            $this->banco->inserir('pessoa_email', ['pessoa_id' => $p, 'email' => "multidao$i@exemplo.invalid", 'principal' => 1, 'criado_em' => $now]);
            $this->banco->inserir('pessoa_cargo', ['pessoa_id' => $p, 'cargo_id' => $rank, 'inicio' => '2099-01-01', 'motivo' => 'Teste', 'criado_em' => $now]);
            $this->banco->inserir('pessoa_formacao', ['pessoa_id' => $p, 'nivel' => 'graduacao', 'ano_conclusao' => 2090, 'concluida' => 1]);
            $this->banco->inserir('voluntario_cadastro', ['pessoa_id' => $p, 'programa_id' => self::PROGRAM, 'estado' => 'aprovado', 'origem' => 'pessoa', 'enviado_em' => $now, 'criado_em' => $now]);
            $signup = $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $this->campanha, 'pessoa_id' => $p, 'estado' => 'enviada', 'origem' => 'pessoa', 'enviada_em' => $now, 'criado_em' => $now]);
            $c = $this->banco->inserir('voluntario_candidatura', ['inscricao_id' => $signup, 'rodada_id' => $this->rodada, 'estado' => $state, 'criado_em' => $now]);
            $this->banco->inserir('voluntario_disponibilidade', ['candidatura_id' => $c, 'inicio' => self::WED . ' 00:00:00', 'fim' => '2099-03-22 00:00:00']);
            return $c;
        }, range($first, $first + $how_many - 1)));
    }

    protected function activity(string $code): int
    {
        return (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $code]);
    }

    /** The demand asks for people there. @param array<string, mixed> $more e.g. ['horas' => ...] @return int the number of the line */
    protected function line(string $activity, string $day, int $people = 1, array $more = []): int
    {
        return $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$this->activity($activity)], 'dia' => $day, 'quantidade' => $people] + $more, $this->rh->user);
    }

    // ---- What HR's page does -----------------------------------------------

    /** The board, as the page opens it. @return array<string, mixed> */
    protected function board(?Caller $who = null): array
    {
        $answer = $this->get($who ?? $this->rh, "manage/volunteers/round/allocation?prog=ZZEXEMPLO&round={$this->rodada}");
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return $answer->body;
    }

    /** Who is where, as short text: ["2099-03-18 Projeto" => ["Ana"]]. Places with nobody are there too, empty. @return array<string, string[]> */
    protected function whoIsWhere(): array
    {
        $board = $this->board();
        $names = array_map(static fn(array $p): string => explode(' ', $p['name'])[0], array_column($board['people'], null, 'id'));
        $where = [];
        foreach ($board['lines'] as $line) {
            $place = "{$line['day']} " . implode(', ', array_column($line['activities'], 'name'));
            $where[$place] = array_merge($where[$place] ?? [], array_map(static fn(array $p): string => $names[$p['person']], $line['placed']));
            sort($where[$place]);
        }
        return $where;
    }

    /** Only says what would happen. @param array<string, mixed> $change @param array<string, mixed> $how */
    protected function rehearse(array $change, array $how = [], ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->rh, 'round/allocation/change', ['round' => $this->rodada, 'change' => $change, 'rehearsal' => true] + $how);
    }

    /** Presses "Salvar", as the page does: with the mark of a rehearsal, unless $how brings an older one. */
    protected function save(array $change, array $how = [], ?Caller $who = null): Answer
    {
        $how += ['mark' => $this->rehearse($change, ['worked_until' => $how['worked_until'] ?? new \stdClass()], $who)->body['mark'] ?? ''];
        return $this->manage($who ?? $this->rh, 'round/allocation/change', ['round' => $this->rodada, 'change' => $change, 'rehearsal' => false] + $how);
    }

    /** Puts somebody on a line, and it must work. */
    protected function put(string $name, int $line): void
    {
        $answer = $this->save($this->placing($name, $line));
        $this->assertSame([200, true], [$answer->status, $answer->body['saved'] ?? null], (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, mixed> */
    protected function placing(string $name, int $line): array
    {
        return ['kind' => 'place', 'person' => $this->people[$name], 'to' => ['kind' => 'line', 'line' => $line]];
    }

    /** "Avisos", as the page opens it. @return array<string, array<string, mixed>> first name => their line */
    protected function messages(?Caller $who = null): array
    {
        $answer = $this->get($who ?? $this->rh, "manage/volunteers/round/allocation/messages?prog=ZZEXEMPLO&round={$this->rodada}");
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return self::byFirstName($answer->body['people']);
    }

    /** HR tells these people what they would read now. @param string[] $names */
    protected function tell(array $names, string $message = '', ?Caller $who = null): Answer
    {
        $marks = $this->messages();
        return $this->manage($who ?? $this->rh, 'round/allocation/tell', [
            'round' => $this->rodada, 'message' => $message, 'people' => array_map(static fn(string $n): array => ['id' => $marks[$n]['id'], 'mark' => $marks[$n]['mark']], $names),
        ]);
    }

    /** @param list<array<string, mixed>> $people @return array<string, array<string, mixed>> */
    protected static function byFirstName(array $people): array
    {
        return array_combine(array_map(static fn(array $p): string => explode(' ', $p['name'])[0], $people), $people);
    }

    // ---- What the volunteer has --------------------------------------------

    /** What this person reads about their activities, or null when nobody told them anything. */
    protected function theirs(string $name): ?array
    {
        return $this->s->minhaAlocacao->ler($this->people[$name], (int) $this->s->pessoas->porConta($this->callers[$name]->forumUserId));
    }

    /**
     * Everything this person can read, in one text: every address that a
     * volunteer can open, and the e-mails they got.
     *
     * The addresses come from the list of all endpoints, so a page made next
     * year is searched too. If it needs something new in its address, the test
     * stops and asks for it here.
     */
    protected function everythingTheyRead(string $name): string
    {
        $text = (string) json_encode($this->theirs($name), JSON_UNESCAPED_UNICODE);
        $known = ['event' => [self::EVENT], 'part' => ['presencial'], 'item' => ['alimentacao', 'camiseta'], 'card' => ['contact', 'identity', 'education', 'teams']];
        $read = 0;
        foreach (Endpoints::all() as $endpoint) {
            if ($endpoint->method !== 'GET' || preg_match('#^/api/app/(volunteer|profile)#', $endpoint->path) !== 1) {
                continue;
            }
            $addresses = [preg_replace('#^/api/app/(volunteer/?)?#', '', $endpoint->path) . '?'];
            foreach (array_filter($endpoint->parameters(), static fn(array $p): bool => $p[1]) as $parameter => $_) {
                $this->assertArrayHasKey($parameter, $known, "$endpoint->path needs \"$parameter\": add it above, so that this page is searched too");
                $addresses = array_merge(...array_map(static fn(string $a): array => array_map(static fn(string $value): string => "$a$parameter=$value&", $known[$parameter]), $addresses));
            }
            foreach ($addresses as $address) {
                $answer = $this->get($this->callers[$name], rtrim($address, '?&'));
                $read += (int) ($answer->status === 200);
                $text .= json_encode($answer->body, JSON_UNESCAPED_UNICODE);
            }
        }
        $this->assertGreaterThan(5, $read, 'or this test would look at nothing');
        $this->enviarFila();
        foreach ($this->carteiro->enviados as $email) {
            if (strtok($email['para'], '@') === mb_strtolower($name)) {
                $text .= json_encode($email, JSON_UNESCAPED_UNICODE);
            }
        }
        return $text;
    }
}
