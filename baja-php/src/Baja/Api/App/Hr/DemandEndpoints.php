<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Access;
use Baja\Api\App\ApiError;
use Baja\Api\App\Endpoint;
use Baja\Api\App\Place;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;

/**
 * How many people a round needs, on which day and for what (BAJAAPP-131).
 * Under /api/app/manage/volunteers/:
 *
 *     GET  demand/mine                    the rounds where I may write it: for who leads an activity
 *     GET  round/demand?round=12          the lines, and what a line may have
 *     GET  round/demand/event?round=12    every round of that round's event together, by activity, day and rank
 *     GET  round/demand/changes?round=12&line=34
 *     POST round/demand/save              a new line, or a change of one
 *     POST round/demand/close             no longer needed. It stays on file
 *     POST round/demand/reopen
 *     POST round/demand/copy              lines to other days
 *
 * WHO. HR says ?prog=BAJA. Who leads an activity adds it: ?prog=BAJA&activity=34.
 * The permission is checked there, and then the service checks every activity
 * of every line. A leader reads only the lines with an activity of theirs, and
 * changes only the ones where all of them are. SAE's staff, with voluntario.read
 * on the program, read every line and change none, and do not get the note.
 *
 * NOT FOR LEADERS, before the result is published (for the whole event: of
 * every round they lead something in, the only ones they get): how many people are already counted on a line, and whether the selection was approved. Both say something
 * about a result nobody may know yet.
 *
 * A change says what the page had on the screen: the line's "mark".
 */
final class DemandEndpoints
{
    /** Lines times days in one copy: a whole day of a big event to every other day. */
    private const MOST_COPIES = 1000;

    /** @return Endpoint[] */
    public static function all(): array
    {
        $endpoint = static fn(string $method, string $path, \Closure $handler, array $query = [], Permission ...$alsoWith): Endpoint => new Endpoint(
            $method, RegistrationEndpoints::PATH . $path, Access::permission(Permission::VOLUNTARIO_DEMAND, ...$alsoWith), HrArea::handler($handler), Place::programaOuAtividade(), $query
        );
        return [
            new Endpoint('GET', RegistrationEndpoints::PATH . '/demand/mine', Access::forumAccount(), HrArea::handler(self::mine(...))),
            $endpoint('GET', '/round/demand', self::demand(...), RoundArea::QUERY, Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/round/demand/event', self::event(...), RoundArea::QUERY, Permission::VOLUNTARIO_READ),
            $endpoint('GET', '/round/demand/changes', self::changes(...), RoundArea::QUERY + ['line' => ['/^\d{1,9}$/', true]], Permission::VOLUNTARIO_READ),
            $endpoint('POST', '/round/demand/save', self::save(...)),
            $endpoint('POST', '/round/demand/close', self::close(...)),
            $endpoint('POST', '/round/demand/reopen', self::reopen(...)),
            $endpoint('POST', '/round/demand/copy', self::copy(...)),
        ];
    }

    // ---- Reading -----------------------------------------------------------

    /** Rounds that are over are left out: there is nothing to write there any more. */
    private static function mine(HrArea $area, Request $request): array
    {
        $user = $request->caller()->user;
        $today = $area->services->relogio->now()->format('Y-m-d');
        $rounds = $user === null ? [] : array_filter($area->services->demandas->minhas($user), static fn(array $r): bool => $r['fim'] >= $today);
        $withEvent = $rounds === [] ? [] : array_map('intval', $area->services->banco->coluna("SELECT rodada_id FROM voluntario_rodada WHERE evento_id IS NOT NULL AND conclusao = 'presenca' AND rodada_id IN (" . Banco::marcas($rounds) . ')', array_column($rounds, 'rodada_id')));
        return ['rounds' => array_values(array_map(static fn(array $r): array => [
            'id' => $r['rodada_id'], 'name' => $r['nome'], 'event_name' => $r['campanha'], 'program' => $r['programa_id'], 'from' => $r['inicio'], 'to' => $r['fim'], 'is_published' => $r['publicada'], 'has_event' => in_array($r['rodada_id'], $withEvent, true),
            'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome']], $r['atividades']),
        ], $rounds))];
    }

    private static function demand(HrArea $area, Request $request): array
    {
        [$s, $user] = [$area->services, HrArea::user($request)];
        $round = self::round($area, $request);
        $options = $s->demandas->opcoes((int) $round['rodada_id'], $user);
        $seesAll = self::seesAll($round, $user);
        $named = static fn(string $id): \Closure => static fn(array $o): array => ['id' => (int) $o[$id], 'name' => $o['nome']];
        return RoundArea::head($round) + [
            'sees_all' => $seesAll, 'limit' => $seesAll && $round['limite_pessoas'] !== null ? (int) $round['limite_pessoas'] : null,
            'has_approval' => AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_MANAGE) && RoundArea::hasApproval($area, $request, $round),
            'hours' => $options['horas'] === null ? null : ['from' => $options['horas']['inicio'], 'to' => $options['horas']['fim']], 'days' => $options['dias'],
            'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome'], 'parent' => $a['parent_id'], 'level' => $a['nivel'], 'may_use' => $a['pode_usar']], $options['atividades']),
            'committee_name' => $options['comite']['nome'], 'ranks' => array_map($named('cargo_id'), $options['cargos']), 'credentials' => array_map($named('tipo_credencial_id'), $options['credenciais']),
            'lines' => self::lines($area, $request, $round),
        ];
    }

    /** The round only says which event: an activity's own round is one its leader may name. */
    private static function event(HrArea $area, Request $request): array
    {
        $round = self::round($area, $request);
        return self::eventAnswer($area->services->demandas->doEvento((string) ($round['evento_id'] ?? throw ApiError::forbidden()), HrArea::user($request)));
    }

    /**
     * @param array<string, mixed> $event from Demandas::doEvento()
     * @return array<string, mixed>
     */
    public static function eventAnswer(array $event): array
    {
        $showsFilled = $event['tudo'] || !in_array(false, array_column($event['rodadas'], 'publicada'), true);
        // Objects, also when empty: in JSON an empty PHP array is a list.
        $byRole = static fn(array $places): object => (object) array_map(static fn(array $p): array => ['needed' => $p['precisa'], 'filled' => $showsFilled ? $p['ocupadas'] : null, 'or_above' => $p['ou_acima']], $places);
        $byDay = static fn(array $days): object => (object) array_map($byRole, $days);
        return [
            'name' => $event['nome'], 'sees_all' => $event['tudo'],
            'rounds' => array_map(static fn(array $r): array => ['id' => $r['rodada_id'], 'name' => $r['nome'], 'is_published' => $r['publicada']], $event['rodadas']),
            'roles' => array_map(static fn(array $r): array => ['key' => $r['chave'], 'name' => $r['nome']], $event['papeis']),
            'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_catalogo_id'], 'name' => $a['nome'], 'by_day' => $byDay($a['dias']), 'total' => $byRole($a['total'])], $event['atividades']),
            'by_day' => $byDay($event['dias']), 'total' => $byRole($event['total']),
        ];
    }

    private static function changes(HrArea $area, Request $request): array
    {
        $line = self::lineOf($area, $request, self::round($area, $request), $request->query['line']);
        $said = static fn(?array $v): ?array => $v === null ? null : [
            'activities' => $v['atividades'], 'day' => $v['dia'], 'hours' => $v['horas'] === null ? null : array_combine(['from', 'to'], explode('-', $v['horas'])), 'people' => $v['quantidade'],
            'committee' => $v['comite'], 'rank' => $v['cargo'], 'rank_only' => $v['cargo_exato'], 'credential' => $v['credencial'], 'note' => $line['sua'] ? $v['nota'] : null, 'is_closed' => $v['estado'] === 'fechada',
        ];
        return ['changes' => array_map(
            static fn(array $c): array => ['before' => $said($c['antes']), 'after' => $said($c['depois']), 'by' => $c['quem'], 'at' => VolunteerArea::moment($c['quando'])],
            $area->services->demandas->mudancas($line['demanda_id'], HrArea::user($request))
        )];
    }

    // ---- Changing ----------------------------------------------------------

    private static function save(HrArea $area, Request $request): array
    {
        $data = self::data($request->body['data'] ?? null);
        $id = $request->body['line'] ?? null;
        return self::change($area, $request, static function (array $round) use ($area, $request, $data, $id): array {
            if ($id !== null) {
                self::seen($area, $request, $round, $id);
            }
            return [$area->services->demandas->salvar((int) $round['rodada_id'], $id, $data, HrArea::user($request))];
        });
    }

    private static function close(HrArea $area, Request $request): array
    {
        return self::change($area, $request, static function (array $round) use ($area, $request): array {
            $line = self::seen($area, $request, $round, $request->body['line'] ?? null);
            $area->services->demandas->fechar($line['demanda_id'], HrArea::user($request));
            return [$line['demanda_id']];
        });
    }

    private static function reopen(HrArea $area, Request $request): array
    {
        return self::change($area, $request, static function (array $round) use ($area, $request): array {
            $line = self::seen($area, $request, $round, $request->body['line'] ?? null);
            $area->services->demandas->reabrir($line['demanda_id'], HrArea::user($request));
            return [$line['demanda_id']];
        });
    }

    /**
     * Adds to the other days, and takes nothing away. A day that already has the
     * very same line is skipped, so pressing twice does no harm.
     */
    private static function copy(HrArea $area, Request $request): array
    {
        [$ids, $days] = [$request->body['lines'] ?? null, $request->body['days'] ?? null];
        foreach (['lines' => $ids, 'days' => $days] as $field => $list) {
            if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > self::MOST_COPIES) {
                throw ApiError::invalidFields([$field => $field === 'lines' ? 'Escolha as linhas.' : 'Escolha os dias.']);
            }
        }
        if (count($ids) * count($days) > self::MOST_COPIES) {
            throw ApiError::invalidFields(['days' => 'São linhas demais de uma vez. Escolha menos dias.']);
        }
        $skipped = 0;
        $answer = self::change($area, $request, static function (array $round) use ($area, $request, $ids, $days, &$skipped): array {
            $lines = array_column($area->services->demandas->listar((int) $round['rodada_id'], HrArea::user($request)), null, 'demanda_id');
            $there = [];
            foreach ($lines as $line) {
                if ($line['estado'] === 'aberta') {
                    $there[self::fingerprint(self::dataOf($line))] = true;
                }
            }
            $new = [];
            foreach (array_unique($days, SORT_REGULAR) as $day) {
                foreach (array_unique($ids, SORT_REGULAR) as $id) {
                    $data = ['dia' => $day] + self::dataOf($lines[is_int($id) ? $id : 0] ?? throw ApiError::forbidden());
                    if (isset($there[self::fingerprint($data)])) {
                        $skipped++;
                    } else {
                        $new[] = $area->services->demandas->salvar((int) $round['rodada_id'], null, $data, HrArea::user($request));
                    }
                }
            }
            return $new;
        });
        return ['skipped' => $skipped] + $answer;
    }

    /**
     * Everything inside happens, or nothing does. The round is locked first, so
     * two people take turns.
     *
     * @param \Closure(array<string, mixed>): int[] $work gives the lines it wrote
     * @return array{lines: list<array<string, mixed>>, skipped: int} those lines, as they are now
     */
    private static function change(HrArea $area, Request $request, \Closure $work): array
    {
        $ids = $area->services->banco->transacao(static fn(): array => $work(self::round($area, $request, lock: true)));
        return ['lines' => array_values(array_filter(self::lines($area, $request, self::round($area, $request)), static fn(array $l): bool => in_array($l['id'], $ids, true))), 'skipped' => 0];
    }

    /** The service asks for the permission on each activity: here, only that the round is of the program in the address. */
    private static function round(HrArea $area, Request $request, bool $lock = false): array
    {
        return RoundArea::ofProgram($area, $request, AcessoRodada::ler($area->services->banco, RoundArea::id($request), $lock));
    }

    // ---- One line ----------------------------------------------------------

    /** One this user may read. Any other answers like one that does not exist. */
    private static function lineOf(HrArea $area, Request $request, array $round, mixed $id): array
    {
        $lines = array_column($area->services->demandas->listar((int) $round['rodada_id'], HrArea::user($request)), null, 'demanda_id');
        return $lines[is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0] ?? throw ApiError::forbidden();
    }

    private static function seen(HrArea $area, Request $request, array $round, mixed $id): array
    {
        $line = self::lineOf($area, $request, $round, $id);
        RoundArea::sameAs($request, self::mark($line));
        return $line;
    }

    /** Every line, and not only those of the activities they lead. */
    private static function seesAll(array $round, User $user): bool
    {
        return AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_DEMAND) || AcessoRodada::pode($round, $user, Permission::VOLUNTARIO_READ);
    }

    /** @return list<array<string, mixed>> */
    private static function lines(HrArea $area, Request $request, array $round): array
    {
        $user = HrArea::user($request);
        $showsPlaced = $round['resultado_publicado_em'] !== null || self::seesAll($round, $user);
        return array_map(static function (array $l) use ($showsPlaced): array {
            $data = self::dataOf($l);
            return [
                'id' => $l['demanda_id'], 'mark' => $l['sua'] ? self::mark($l) : '', 'day' => $l['dia'], 'hours' => $data['inicio'] === null ? null : ['from' => $data['inicio'], 'to' => $data['fim']],
                'activities' => array_map(static fn(array $a): array => ['id' => $a['atividade_id'], 'name' => $a['nome']], $l['atividades']),
                'people' => $l['quantidade'], 'placed' => $showsPlaced ? $l['ocupadas'] : null, 'is_closed' => $l['estado'] === 'fechada',
                'committee' => $l['comite'], 'rank' => $l['cargo'] === null ? null : ['id' => $l['cargo']['cargo_id'], 'name' => $l['cargo']['nome'], 'only' => $l['cargo']['exato']],
                'credential' => $l['credencial'] === null ? null : ['id' => $l['credencial']['tipo_credencial_id'], 'name' => $l['credencial']['nome']],
                // Written by HR and the leaders, for themselves.
                'note' => $l['sua'] ? $l['nota'] : null, 'may_change' => $l['pode_editar'],
            ];
        }, $area->services->demandas->listar((int) $round['rodada_id'], $user));
    }

    /** What Demandas::salvar() would need to write this line again. */
    private static function dataOf(array $line): array
    {
        return [
            'atividades' => array_column($line['atividades'], 'atividade_id'), 'quantidade' => $line['quantidade'], 'dia' => $line['dia'],
            'inicio' => $line['horas_proprias'] ? substr($line['inicio'], 11, 5) : null, 'fim' => $line['horas_proprias'] ? substr($line['fim'], 11, 5) : null,
            'comite' => $line['comite'], 'cargo_id' => $line['cargo']['cargo_id'] ?? null, 'cargo_exato' => $line['cargo']['exato'] ?? false, 'tipo_credencial_id' => $line['credencial']['tipo_credencial_id'] ?? null, 'nota' => $line['nota'],
        ];
    }

    private static function fingerprint(array $data): string
    {
        ksort($data);
        return substr(hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** Changes whenever the line does. How many people are on it is not part of it: that is not what the page changes. */
    private static function mark(array $line): string
    {
        return self::fingerprint(self::dataOf($line) + ['estado' => $line['estado']]);
    }

    /** From the page's names to the service's, which checks the values. */
    private static function data(mixed $data): array
    {
        $fields = ['activities', 'people', 'day', 'hours', 'committee', 'rank', 'rank_only', 'credential', 'note'];
        if (!is_array($data) || array_diff_key($data, array_flip($fields)) !== []) {
            throw ApiError::invalidFields(['data' => 'Não entendemos esta linha. Recarregue a página.']);
        }
        $hours = $data['hours'] ?? null;
        $number = static fn(string $field): ?int => !isset($data[$field]) || is_int($data[$field]) ? $data[$field] ?? null : throw ApiError::invalidFields([$field => 'Escolha uma opção da lista.']);
        if ($hours !== null && (!is_array($hours) || !is_string($hours['from'] ?? null) || !is_string($hours['to'] ?? null))) {
            throw ApiError::invalidFields(['hours' => 'Informe as duas horas, ou nenhuma.']);
        }
        if (!is_string($data['note'] ?? '')) {
            throw ApiError::invalidFields(['note' => 'Escreva um texto.']);
        }
        foreach (['committee', 'rank_only'] as $field) {
            if (!is_bool($data[$field] ?? true)) {
                throw ApiError::invalidFields([$field => 'Marque ou desmarque.']);
            }
        }
        return [
            'atividades' => $data['activities'] ?? [], 'quantidade' => $data['people'] ?? null, 'dia' => $data['day'] ?? null, 'inicio' => $hours['from'] ?? null, 'fim' => $hours['to'] ?? null,
            'comite' => $data['committee'] ?? false, 'cargo_id' => $number('rank'), 'cargo_exato' => $data['rank_only'] ?? true, 'tipo_credencial_id' => $number('credential'), 'nota' => $data['note'] ?? null,
        ];
    }
}
