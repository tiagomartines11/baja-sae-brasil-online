<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Volunteer\FormView;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\Recusado;

/** A registration as HR's pages get it: one line of the list, and the whole record. */
final class RegistrationView
{
    /**
     * One line of the list.
     *
     * @param array<string, mixed> $item AnaliseCadastros::listar()
     * @param array{id: int, code: string, name: string}|null $suggested the rank for somebody new
     */
    public static function item(array $item, ?array $suggested): array
    {
        return [
            'id' => $item['cadastro_id'], 'name' => $item['nome'], 'nickname' => $item['apelido'], 'state' => $item['estado'], 'sent_at' => VolunteerArea::moment($item['enviado_em']),
            'cpf' => $item['cpf'], 'identity_checked' => $item['identidade_conferida'], 'graduated' => $item['formado'],
            'rank' => $item['cargo'] === null ? null : ['code' => $item['cargo']['codigo'], 'name' => $item['cargo']['nome']], 'suggested_rank' => $suggested,
            'to_check' => self::toCheck(['cargo_sugerido' => $suggested] + $item),
        ];
    }

    /**
     * What somebody has to look at before approving. With an empty list, the
     * registration can be approved together with others.
     *
     * @param array<string, mixed> $item listar()'s with "cargo_sugerido", or ler()'s
     * @return string[]
     */
    public static function toCheck(array $item): array
    {
        $duplicates = is_array($item['duplicatas']) ? count($item['duplicatas']['pares']) + $item['duplicatas']['de_outros'] : $item['duplicatas'];
        return array_keys(array_filter([
            // Only an old spreadsheet put them here: they confirmed nothing.
            'never_sent' => $item['enviado_em'] === null,
            'cpf_in_conflict' => $item['cpf'] === 'em_conflito',
            'no_cpf' => !in_array($item['cpf'], ['informado', 'em_conflito'], true),
            'duplicates' => $duplicates > 0,
            'no_rank' => $item['cargo'] === null && $item['cargo_sugerido'] === null,
        ]));
    }

    /**
     * Everything about one, for the page where HR decides.
     *
     * No full CPF and no sensitive text is here: it says only that there is
     * one. Reading it is another request, with a purpose (PersonEndpoints).
     *
     * @param array<string, mixed> $record AnaliseCadastros::ler()
     */
    public static function record(HrArea $area, array $record, string $program): array
    {
        $services = $area->services;
        $person = $record['pessoa_id'];
        $lookups = new HrLookups($services);
        $suggested = $record['cargo_sugerido'];
        $standing = $lookups->standing($person, $program);
        $data = $record['dados'];
        return self::item($record, $suggested === null ? null : ['id' => (int) $suggested['cargo_id'], 'code' => $suggested['codigo'], 'name' => $suggested['nome']]) + [
            'cpf_masked' => $record['cpf_mascarado'],
            'phone' => $data['telefone'], 'company' => $data['empresa'], 'company_city' => $data['empresa_cidade'],
            'sae_member' => $data['sae_associado'] === null ? null : (bool) $data['sae_associado'],
            'emails' => $record['emails'],
            'education' => array_map(static fn(array $f): array => [
                'level' => $f['nivel'], 'course' => $f['curso'], 'school' => $f['escola'], 'year' => self::number($f['ano_conclusao']), 'finished' => $f['concluida'] === null ? null : (bool) $f['concluida'],
            ], $record['formacoes']),
            'teams' => array_map(static fn(array $v): array => ['kind' => $v['tipo'], 'team' => $v['equipe'], 'school' => $v['escola'], 'from' => $v['inicio'], 'to' => $v['fim']], $record['vinculos']),
            'areas' => $record['areas'],
            'history' => array_map(static fn(array $h): array => [
                'year' => (int) $h['ano'], 'day' => $h['dia'], 'event' => $h['evento'], 'activity' => $h['atividade'], 'certainty' => $h['certeza'], 'result' => $h['resultado'],
            ], $record['historico']),
            'identity' => $record['identidade'] === null ? null : ['means' => $record['identidade']['meio'], 'at' => VolunteerArea::moment($record['identidade']['em']), 'by' => $record['identidade']['por']],
            'account' => self::account($area, $person),
            'standing' => [
                'state' => $services->ficha->situacaoEm($person, $program, $services->relogio->now()->format('Y-m-d')),
                'since' => $standing['inicio'] ?? null, 'until' => $standing['expira_em'] ?? null, 'has_reason' => $standing !== null,
            ],
            'answers' => $record['respostas'] === null ? null : FormView::answers($record['respostas']),
            'signups' => $lookups->signups($person, $program),
            'changes' => array_map(static fn(array $m): array => [
                'from' => $m['de'], 'to' => $m['para'], 'origin' => $m['origem'], 'note' => $m['motivo'], 'message' => $m['mensagem'], 'by' => $m['quem'], 'at' => VolunteerArea::moment($m['quando']),
            ], $record['mudancas']),
            'duplicates' => [
                'pairs' => array_map(static function (array $pair) use ($services, $person): array {
                    $other = $pair['pessoas'][0] === $person ? $pair['pessoas'][1] : $pair['pessoas'][0];
                    return ['id' => $pair['par'], 'name' => $services->pessoas->nome($other), 'signs' => $pair['sinais']];
                }, $record['duplicatas']['pares']),
                // Of people this user may not see: only how many.
                'hidden' => $record['duplicatas']['de_outros'],
            ],
        ];
    }

    /**
     * The forum account of the person. When the forum does not answer, the
     * rest of the page is still useful, so that is a state and not an error.
     *
     * @return array{state: string, username: ?string}
     */
    public static function account(HrArea $area, int $person): array
    {
        $id = $area->services->pessoas->contaForum($person);
        if ($id === null) {
            return ['state' => 'none', 'username' => null];
        }
        try {
            $account = $area->services->forum->buscar($id);
            return ['state' => $account === null ? 'inactive' : 'connected', 'username' => $account?->usuario];
        } catch (Recusado) {
            return ['state' => 'unknown', 'username' => null];
        }
    }

    private static function number(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
