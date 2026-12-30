<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Banco;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * The selection of a round: who gets a place. Under /api/app/manage/volunteers/:
 *
 *     GET  round/selection?round=12   the newest run: its counts, who approved it, what is missing
 *     POST round/selection/run        does it (again)
 *     POST round/selection/people     its people, with filters
 *     POST round/selection/decide     about one or several. Only who decides, like the next two
 *     POST round/selection/undo       takes a decision back
 *     POST round/selection/approve
 *
 * Whether each thing is allowed is Selecoes' to say. Publishing the result is in
 * PublicationEndpoints.
 *
 * WHAT WAS ON THE SCREEN is compared before anything is done, with the round locked:
 *
 *     run       the run the page showed, so a second click does not run twice
 *     decide    a "mark" of each person: their result, and who decided it
 *     approve   the "mark" of the whole result
 *
 * Two people of HR can decide about different people at the same time.
 */
final class SelectionEndpoints
{
    private const PATH = RegistrationEndpoints::PATH . '/round/selection';
    /** A page of the list has fewer. */
    private const MOST_PEOPLE = 200;
    private const FILTERS = ['result' => 'resultado', 'text' => 'texto', 'priority' => 'faixa', 'day' => 'dia', 'activity' => 'atividade', 'decided' => 'alterado', 'newcomer' => 'reservado'];
    /** The columns of the table: Selecoes::candidatos(). */
    private const SORT = ['name' => 'nome', 'result' => 'resultado', 'place' => 'lugar'];

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, Permission $permission = Permission::VOLUNTARIO_MANAGE, array $query = []): Endpoint => new Endpoint(
            $method, self::PATH . $path, Access::permission($permission), HrArea::handler($handler), Place::programa(), $query
        );
        return [
            $endpoint('GET', '', self::selection(...), Permission::VOLUNTARIO_READ, RoundArea::QUERY),
            $endpoint('POST', '/run', self::run(...)),
            // A POST, although it saves nothing: a name must not be in an address.
            $endpoint('POST', '/people', self::people(...), Permission::VOLUNTARIO_READ),
            $endpoint('POST', '/decide', self::decide(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/undo', self::undo(...), Permission::VOLUNTARIO_APPROVE),
            $endpoint('POST', '/approve', self::approve(...), Permission::VOLUNTARIO_APPROVE),
        ];
    }

    // ---- Reading -----------------------------------------------------------

    private static function selection(HrArea $area, Request $request): array
    {
        [$s, $user, $round] = [$area->services, HrArea::user($request), RoundArea::read($area, $request, Permission::VOLUNTARIO_READ)];
        $id = (int) $round['rodada_id'];
        $last = $s->selecoes->daRodada($id, $user)[0]['selecao_id'] ?? null;
        return RoundArea::head($round) + [
            'may_decide' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_APPROVE),
            'missing' => RoundArea::missing($area, $request, $round),
            'selection' => $last === null ? null : self::details($area, $request, $last),
        ];
    }

    /** One run, without the people. */
    private static function details(HrArea $area, Request $request, int $id): array
    {
        [$s, $user, $isHr] = [$area->services, HrArea::user($request), Shown::to($request)->toHr];
        $run = $s->selecoes->ler($id, $user);
        // The rules and the demand as they were when it ran: both may have changed since.
        $rules = self::ranWith($area, $id, 'regras');
        $demand = self::ranWith($area, $id, 'demanda');
        $activities = array_column(array_merge(...array_column($demand, 'atividades')), 'nome', 'atividade_id');
        asort($activities);
        $days = array_values(array_unique(array_filter(array_column($demand, 'dia'))));
        sort($days);
        $numbered = static fn(array $list, string $text): array => array_map(static fn(int $i): array => ['number' => $i + 1, 'text' => $list[$i][$text] ?? null], array_keys($list));
        return [
            'id' => $id, 'state' => $run['estado'], 'mark' => $run['impressao'], 'at' => VolunteerArea::moment($run['criado_em']), 'by' => $run['por'],
            'rules' => ['number' => $run['regra_versao'], 'is_published' => $run['regra_publicada']],
            'counts' => $run['contagem'], 'limit' => $run['limite'], 'newcomers' => ['places' => $run['reservadas']['lugares'], 'taken' => $run['reservadas']['ocupadas']],
            'gaps' => array_map(static fn(array $f): array => [
                'line' => $f['demanda_id'], 'day' => $f['dia'], 'activities' => $f['atividades'], 'people' => $f['quantidade'], 'missing' => $f['faltam'],
                'fit' => array_map(static fn(array $p): array => ['name' => $p['nome'], 'position' => $p['ordem']], $f['cabem']), 'fit_total' => $f['cabem_total'],
            ], $run['faltas']),
            'default_days' => array_map(static fn(array $d): array => ['day' => $d['dia'], 'activity' => $d['atividade'], 'limit' => $d['maximo'], 'people' => $d['pessoas']], $run['padrao']),
            'approvals' => array_map(static fn(array $a): array => ['by' => $a['quem'], 'at' => VolunteerArea::moment($a['quando']), 'counts' => $a['vale']], $run['aprovacoes']),
            'approvals_needed' => $run['aprovacoes_necessarias'], 'approved_at' => VolunteerArea::moment($run['aprovada_em']),
            'approved_by_me' => array_filter($run['aprovacoes'], static fn(array $a): bool => $a['vale'] && $a['quem'] === $user->getUsername()) !== [],
            'out_of_date' => $run['desatualizada'],
            'days' => $days, 'activities' => array_map(static fn(int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($activities), $activities),
            'priorities' => array_map(static fn(array $p): array => ['number' => $p['number'], 'name' => $p['text']], $numbered(self::priorities($rules, $isHr), 'nome')),
            // For the decision to keep somebody out by a rule. Only with a text: it is what they will read.
            'eligibility' => !$isHr ? [] : array_values(array_filter($numbered($rules['elegibilidade'] ?? [], 'texto_publico'), static fn(array $r): bool => $r['text'] !== null)),
        ];
    }

    private static function people(HrArea $area, Request $request): array
    {
        $round = RoundArea::read($area, $request, Permission::VOLUNTARIO_READ);
        $isHr = Shown::to($request)->toHr;
        $run = self::runOf($area, $request, $round);
        $page = $request->body['page'] ?? 1;
        $page = $area->services->selecoes->candidatos($run, HrArea::filters($request, self::FILTERS), HrArea::user($request), is_int($page) ? $page : throw ApiError::invalidFields(['page' => 'Página desconhecida.']), HrArea::sort($request, self::SORT));
        $registrations = $area->registrationsOf(array_column($page->itens, 'pessoa_id'), $request);
        $photos = $area->photosOf(array_column($page->itens, 'pessoa_id'));
        $priorities = array_column(self::priorities(self::ranWith($area, $run, 'regras'), $isHr), 'nome');
        return [
            'items' => array_map(static fn(array $p): array => [
                'id' => $p['candidatura_id'], 'registration' => $registrations[$p['pessoa_id']] ?? null, 'name' => $p['nome'], 'nickname' => $p['apelido'], 'photo' => $photos[$p['pessoa_id']] ?? null, 'role' => $p['papel']['nome'] ?? null,
                'result' => $p['resultado'], 'position' => $p['ordem'], 'priority' => $p['faixa'] === null ? null : ['number' => $p['faixa']['numero'], 'name' => $priorities[$p['faixa']['numero'] - 1]], 'is_newcomer' => $p['reservado'],
                // Why, in HR's words, may quote a decision, a head judge's request or the CPF. Who only reads gets what the person themself reads.
                'reason' => $isHr ? $p['motivo'] : (string) $p['explicacao'], 'blocks' => $isHr ? $p['bloqueios'] : array_values(array_diff($p['bloqueios'], ['cpf'])), 'away_from' => $p['equipes_vedadas'],
                'places' => array_map(static fn(array $l): array => ['line' => $l['demanda_id'], 'day' => $l['dia'], 'activities' => $l['atividades'], 'is_default' => $l['padrao']], $p['lugares']),
                'decision' => $p['alteracao'] === null ? null : ['kind' => $p['alteracao']['decisao'], 'reason' => $isHr ? $p['alteracao']['motivo'] : null, 'by' => $p['alteracao']['quem'], 'at' => VolunteerArea::moment($p['alteracao']['quando'])],
                'mark' => self::mark($p['resultado'], $p['alteracao']['alteracao_id'] ?? null),
            ], $page->itens),
            'total' => $page->total, 'page' => $page->pagina, 'pages' => $page->paginas(),
        ];
    }

    /**
     * The priorities a run had. One that asks whether a head judge requested the
     * person has no name for who only reads: the name would say who was requested.
     *
     * @return list<array<string, mixed>> as in the rules
     */
    private static function priorities(array $rules, bool $isHr): array
    {
        return array_map(
            static fn(array $p): array => !$isHr && str_contains($p['formula'] ?? '', '$pedido_do_chefe') ? ['nome' => null] + $p : $p,
            $rules['prioridades'] ?? []
        );
    }

    // ---- Changing ----------------------------------------------------------

    private static function run(HrArea $area, Request $request): array
    {
        RoundArea::change($area, $request, static function (array $round) use ($area, $request): void {
            RoundArea::sameAs($request, $area->services->selecoes->daRodada((int) $round['rodada_id'], HrArea::user($request))[0]['selecao_id'] ?? null);
            $area->services->selecoes->rodar((int) $round['rodada_id'], HrArea::user($request));
        });
        return self::selection($area, $request);
    }

    private static function decide(HrArea $area, Request $request): array
    {
        [$decision, $rule] = [$request->body['decision'] ?? null, $request->body['rule'] ?? null];
        if (!is_string($decision)) {
            throw ApiError::invalidFields(['decision' => 'Escolha uma decisão.']);
        }
        if ($decision === 'nao_elegivel' && !is_int($rule)) {
            throw ApiError::invalidFields(['rule' => 'Escolha a regra.']);
        }
        $reason = HrArea::requiredText($request, 'reason', 500, 'Escreva o motivo.');
        return self::changePeople($area, $request, static fn(int $run, array $ids): array => $area->services->selecoes->mudar($run, $ids, $decision, $reason, HrArea::user($request), $rule));
    }

    private static function undo(HrArea $area, Request $request): array
    {
        return self::changePeople($area, $request, static function (int $run, array $ids) use ($area, $request): array {
            if (count($ids) !== 1) {
                throw ApiError::invalidFields(['people' => 'Desfaça uma decisão de cada vez.']);
            }
            return $area->services->selecoes->desfazer($run, $ids[0], HrArea::user($request));
        });
    }

    /**
     * Changes somebody's result, if every one of them is still as the page showed.
     *
     * "changed" of the answer is everybody whose result is another one, also those
     * nobody decided about: giving somebody a place may take it from somebody
     * else. "people" is how all of them are now, and who was decided about: the
     * page writes it in their rows, which stay where they are.
     *
     * @param \Closure(int, int[]): list<array{candidatura_id: int, nome: string, de: string, para: string}> $work gets the run and the people
     */
    private static function changePeople(HrArea $area, Request $request, \Closure $work): array
    {
        $people = $request->body['people'] ?? null;
        if (!is_array($people) || !array_is_list($people) || $people === [] || count($people) > self::MOST_PEOPLE) {
            throw ApiError::invalidFields(['people' => 'Escolha as pessoas.']);
        }
        $seen = [];
        foreach ($people as $person) {
            if (!is_array($person) || !is_int($person['id'] ?? null) || !is_string($person['mark'] ?? null)) {
                throw ApiError::invalidFields(['people' => 'Escolha as pessoas.']);
            }
            $seen[$person['id']] = $person['mark'];
        }
        [$run, $changed] = RoundArea::change($area, $request, static function (array $round) use ($area, $request, $seen, $work): array {
            $run = self::runOf($area, $request, $round);
            $now = array_column(self::now($area, $run, array_keys($seen)), 'mark', 'id');
            if (array_diff_key($seen, $now) !== []) {
                throw ApiError::forbidden();
            }
            if (array_diff_assoc($seen, $now) !== []) {
                throw new ApiError(409, ApiError::OUT_OF_DATE, 'O resultado de alguém desta lista mudou depois que você abriu a página. Nada foi feito. Atualize a lista e confira.');
            }
            return [$run, $work($run, array_keys($seen))];
        }, Permission::VOLUNTARIO_APPROVE);
        return [
            'selection' => self::details($area, $request, $run),
            'changed' => array_map(static fn(array $c): array => ['id' => $c['candidatura_id'], 'name' => $c['nome'], 'from' => $c['de'], 'to' => $c['para']], $changed),
            'people' => self::now($area, $run, array_values(array_unique([...array_keys($seen), ...array_column($changed, 'candidatura_id')]))),
        ];
    }

    private static function approve(HrArea $area, Request $request): array
    {
        $mark = $request->body['mark'] ?? null;
        if (!is_string($mark)) {
            throw ApiError::invalidFields(['mark' => 'Falta dizer o que estava na tela.']);
        }
        RoundArea::change($area, $request, static function (array $round) use ($area, $request, $mark): void {
            $area->services->selecoes->aprovar(self::runOf($area, $request, $round), HrArea::user($request), $mark);
        }, Permission::VOLUNTARIO_APPROVE);
        return self::selection($area, $request);
    }

    // ---- What was on the screen --------------------------------------------

    /** The run the page is about, which must be the newest of this round. */
    private static function runOf(HrArea $area, Request $request, array $round): int
    {
        $newest = $area->services->selecoes->daRodada((int) $round['rodada_id'], HrArea::user($request))[0]['selecao_id'] ?? null;
        $asked = $request->body['selection'] ?? null;
        if ($newest === null || !is_int($asked)) {
            throw ApiError::forbidden();
        }
        return $asked === $newest ? $newest : throw new ApiError(409, ApiError::OUT_OF_DATE, 'Alguém rodou a seleção de novo. Nada foi feito. Recarregue a página para ver.');
    }

    /** How these people are at this moment, without who is not in this run. @param int[] $people */
    private static function now(HrArea $area, int $run, array $people): array
    {
        $demand = array_column(self::ranWith($area, $run, 'demanda'), null, 'demanda_id');
        return array_map(static fn(array $p): array => [
            'id' => (int) $p['candidatura_id'], 'result' => $p['resultado'], 'position' => $p['ordem'] === null ? null : (int) $p['ordem'], 'is_newcomer' => (bool) $p['reservado'], 'reason' => $p['motivo'],
            'places' => array_map(static fn(int $l): array => ['line' => $l, 'day' => $demand[$l]['dia'], 'activities' => array_column($demand[$l]['atividades'], 'nome'), 'is_default' => $demand[$l]['padrao'] ?? false], json_decode((string) $p['lugares'], true) ?? []),
            'decision' => $p['decisao'] === null ? null : ['kind' => $p['decisao'], 'reason' => $p['porque'], 'by' => $p['quem'], 'at' => VolunteerArea::moment($p['quando'])],
            'mark' => self::mark($p['resultado'], $p['alteracao_id'] === null ? null : (int) $p['alteracao_id']),
        ], $area->services->banco->linhas(
            'SELECT c.candidatura_id, c.resultado, c.ordem, c.reservado, c.motivo, c.lugares, a.alteracao_id, a.decisao, a.motivo AS porque, a.criado_em AS quando, u.username AS quem
             FROM voluntario_selecao_candidato c
             LEFT JOIN voluntario_selecao_alteracao a ON a.selecao_id = c.selecao_id AND a.candidatura_id = c.candidatura_id AND a.desfeita_em IS NULL
             LEFT JOIN user u ON u.user_id = a.autor_id
             WHERE c.selecao_id = ? AND c.candidatura_id IN (' . Banco::marcas($people) . ')',
            [$run, ...$people]
        ));
    }

    /** A part of what a run was made from: "regras" or "demanda". */
    private static function ranWith(HrArea $area, int $run, string $part): array
    {
        return json_decode((string) $area->services->banco->valor('SELECT JSON_EXTRACT(configuracao, ?) FROM voluntario_selecao WHERE selecao_id = ?', ["$.$part", $run]), true, 32, JSON_THROW_ON_ERROR);
    }

    private static function mark(string $result, ?int $decision): string
    {
        return "$result:" . ($decision ?? 'nobody');
    }
}
