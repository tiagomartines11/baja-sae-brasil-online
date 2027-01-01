<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Profile\CardView;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\RegistrationEndpoints as VolunteerRegistration;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Recusado;
use Baja\Validacao\Telefone;

/** A registration as HR's pages get it: one line of the list, and the whole record. */
final class RegistrationView
{
    /** What toCheck() says that is about the CPF. */
    private const ABOUT_CPF = ['cpf_in_conflict', 'no_cpf'];

    /**
     * One line of the list.
     *
     * @param array<string, mixed> $item AnaliseCadastros::listar(), or ler()
     * @param bool                 $isRegional the page is of a regional, whose HR decides no rank
     */
    public static function item(array $item, Shown $shown, bool $isRegional): array
    {
        $suggested = $item['cargo_sugerido'];
        return [
            'id' => $item['cadastro_id'], 'name' => $item['nome'], 'nickname' => $item['apelido'], 'state' => $item['estado'], 'sent_at' => VolunteerArea::moment($item['enviado_em']),
            'cpf' => $shown->cpf ? $item['cpf'] : null, 'identity_checked' => $item['identidade_conferida'], 'graduated' => $item['formado'],
            'rank' => $item['cargo'] === null ? null : ['code' => $item['cargo']['codigo'], 'name' => $item['cargo']['nome']], 
            // For somebody without one: by their education, or what an old spreadsheet says.
            'suggested_rank' => $suggested === null ? null : ['id' => (int) $suggested['cargo_id'], 'code' => $suggested['codigo'], 'name' => $suggested['nome']],
            // What they said about teams. A plain "Não" has no words, needs nobody, and never gets a result.
            'relation' => $item['relacao'] === null ? null : [
                'id' => $item['relacao']['relacao_id'], 'has_tie' => $item['relacao']['tem_vinculo'], 'text' => $item['relacao']['texto'], 'is_waiting' => $item['relacao']['aguarda'], 'result' => self::result($item['relacao']),
            ],
            'to_check' => array_values(array_diff(self::toCheck($item, $isRegional), $shown->cpf ? [] : self::ABOUT_CPF, $shown->toHr ? [] : ['duplicates'])),
            // "This is wrong", about their history, waiting for an answer. It does not stop an approval.
            'mistakes' => $item['apontamentos'],
            // An old spreadsheet suggests a rank, and a regional is waiting for HR of the program above to decide it.
            'waits_for_rank' => !$isRegional && $item['espera_cargo'],
        ];
    }

    /**
     * What somebody has to look at before approving. With an empty list, the
     * registration can be approved together with others.
     *
     * @param array<string, mixed> $item listar()'s, or ler()'s
     * @param bool                 $isRegional as in item()
     * @return string[]
     */
    public static function toCheck(array $item, bool $isRegional): array
    {
        $duplicates = is_array($item['duplicatas']) ? count($item['duplicatas']['pares']) + $item['duplicatas']['de_outros'] : $item['duplicatas'];
        return array_keys(array_filter([
            // Only an old spreadsheet put them here: they confirmed nothing.
            'never_sent' => $item['enviado_em'] === null,
            'cpf_in_conflict' => $item['cpf'] === 'em_conflito',
            'no_cpf' => !in_array($item['cpf'], ['informado', 'em_conflito', 'de_novo'], true),
            'duplicates' => $duplicates > 0,
            // HR of the program above decides, and approves too.
            'rank_elsewhere' => $isRegional && $item['cargo_da_planilha'],
            'no_rank' => $item['cargo'] === null && $item['cargo_sugerido'] === null,
            // After somebody compared a document with it.
            'name_changed' => (bool) $item['nome_mudou'],
            // HR has to read it. The services say when, never the text itself.
            'relation' => $item['relacao'] !== null && $item['relacao']['aguarda'],
        ]));
    }

    /** @param array<string, mixed> $relation listar()'s, or RelacoesEquipe::ler()'s */
    private static function result(array $relation): ?string
    {
        return $relation['resultado'] ?? $relation['avaliacao']['resultado'] ?? null;
    }

    /** @param array<string, mixed>|null $evaluation of RelacoesEquipe::ler() */
    private static function evaluation(?array $evaluation, Shown $shown): ?array
    {
        return $evaluation === null ? null : [
            'result' => $evaluation['resultado'], 'reason' => $shown->toHr ? $evaluation['motivo'] : null, 'teams' => $evaluation['equipes'], 'activities' => array_column($evaluation['atividades'], 'nome'),
            'by' => $evaluation['quem'], 'at' => VolunteerArea::moment($evaluation['quando']),
        ];
    }

    /**
     * Everything about one, for the page where HR decides, and which SAE's
     * staff read without what Shown says is not for them.
     *
     * No full CPF and no sensitive text is here: it says only that there is
     * one. Reading it is another request, with a purpose (PersonEndpoints).
     *
     * @param array<string, mixed> $record AnaliseCadastros::ler()
     */
    public static function record(HrArea $area, array $record, Request $request): array
    {
        [$program, $user] = [HrArea::program($request), HrArea::user($request)];
        $services = $area->services;
        $shown = Shown::to($request);
        $person = $record['pessoa_id'];
        $standing = $services->analiseCadastros->situacao($person, $program, $user);
        $data = $record['dados'];
        // "identity.cpf": it would say whether there is one.
        $fields = static fn(array $list): array => $shown->cpf ? $list : array_values(array_filter($list, static fn(array $f): bool => !str_contains(($f['card'] ?? '') . '.' . $f['field'], 'cpf')));
        return self::item($record, $shown, $area->reach($request) !== null) + [
            // Seats, and not ranks: somebody may have both.
            'committees' => array_map(static fn(array $c): array => ['name' => $c['comite'], 'position' => $c['funcao'], 'from' => $c['inicio'], 'to' => $c['fim']], $record['comites']),
            // What the profile needs before they can sign up, and whatever looks wrong in it, needed or not.
            'missing' => $fields(VolunteerRegistration::missing($record['faltas'])),
            'wrong' => $fields(array_map(static fn(string $field, string $message): array => ['field' => CardView::withCard($field), 'message' => $message], array_keys($record['corrigir']), array_values($record['corrigir']))),
            'motivation' => $record['motivacao'],
            'photo' => self::photo($area, $person, $program),
            'name_change' => $record['nome_mudou'] === null ? null : ['before' => $record['nome_mudou']['antes'], 'after' => $record['nome_mudou']['depois'], 'at' => VolunteerArea::moment($record['nome_mudou']['quando'])],
            'cpf_masked' => $shown->cpf ? $record['cpf_mascarado'] : null,
            // Somebody else typed the same number. When HR checks it with this person, the others are asked again.
            'cpf_typed_by_others' => $shown->cpf && $services->cpf->quemMais($person) !== [],
            'phone' => $data['telefone'] === null ? null : Telefone::mostrar($data['telefone']), 'company' => $data['empresa'], 'company_city' => $data['empresa_cidade'],
            'sae_member' => $data['sae_associado'] === null ? null : (bool) $data['sae_associado'],
            'emails' => $record['emails'],
            'education' => array_map(static fn(array $f): array => [
                'level' => $f['nivel'], 'course' => $f['curso'], 'school' => $f['escola'], 'year' => self::number($f['ano_conclusao']), 'finished' => $f['concluida'] === null ? null : (bool) $f['concluida'],
            ], $record['formacoes']),
            'teams' => array_map(static fn(array $v): array => ['kind' => $v['tipo'], 'team' => $v['equipe'], 'school' => $v['escola'], 'from' => $v['inicio'], 'to' => $v['fim']], $record['vinculos']),
            'areas' => $record['areas'], 'other_areas' => $data['outras_areas'],
            'history' => array_map(static fn(array $h): array => [
                'id' => $h['historico_id'], 'is_own' => $h['da_pessoa'], 'may_correct' => $shown->toHr && $h['pode_corrigir'], 'mistake' => $h['apontamento'] === null ? null : ['id' => $h['apontamento']['apontamento_id'], 'text' => $h['apontamento']['texto'], 'at' => VolunteerArea::moment($h['apontamento']['quando'])],
                'year' => (int) $h['ano'], 'day' => $h['dia'], 'event' => $h['evento'], 'event_code' => $h['evento_codigo'], 'activity' => $h['atividade'], 'detail' => $h['atividade_texto'], 'activity_id' => (int) $h['atividade_catalogo_id'], 'certainty' => $h['certeza'], 'result' => $h['resultado'],
            ], $record['historico']),
            'identity' => $record['identidade'] === null ? null : ['means' => $record['identidade']['meio'], 'at' => VolunteerArea::moment($record['identidade']['em']), 'by' => $record['identidade']['por']],
            'account' => self::account($area, $person),
            'standing' => [
                'state' => $standing['situacao'] ?? FichaPessoa::SITUACAO_PADRAO,
                'since' => $standing['inicio'] ?? null, 'until' => $standing['expira_em'] ?? null, 'has_reason' => $standing !== null && Shown::to($request, $standing['programa_id'])->standingReason,
            ],
            // The states are the INTERNAL ones: only for HR.
            'signups' => array_map(static fn(array $i): array => [
                'id' => $i['inscricao_id'], 'event_name' => $i['nome'], 'state' => $i['estado'], 'sent_at' => VolunteerArea::moment($i['enviada_em']), 'has_sensitive_answers' => $shown->answers && $i['tem_sigilosas'],
                'parts' => array_map(static fn(array $r): array => ['name' => $r['nome'], 'state' => $r['estado'], 'is_unpublished' => $r['falta_publicar']], $i['rodadas']),
            ], $services->analiseInscricoes->daPessoa($person, $program, $user)),
            'relation_record' => $record['relacao'] === null ? null : [
                'answered_at' => VolunteerArea::moment($record['relacao']['quando']), 'evaluation' => self::evaluation($record['relacao']['avaliacao'], $shown),
                // For a "Não" that waits: what they had said before it, whether or not HR ever read that.
                'replaced' => $record['relacao']['trocada'] === null ? null : ['text' => $record['relacao']['trocada']['texto'], 'at' => VolunteerArea::moment($record['relacao']['trocada']['quando'])],
                // The last answer HR decided about, when it was not this one.
                'previous' => $record['relacao']['anterior'] === null ? null : ['text' => $record['relacao']['anterior']['texto'], 'evaluation' => self::evaluation($record['relacao']['anterior']['avaliacao'], $shown)],
            ],
            'changes' => array_map(static fn(array $m): array => [
                'from' => $m['de'], 'to' => $m['para'], 'origin' => $m['origem'], 'note' => $shown->toHr ? $m['motivo'] : null, 'message' => $m['mensagem'], 'by' => $m['quem'], 'at' => VolunteerArea::moment($m['quando']),
            ], $record['mudancas']),
            'duplicates' => !$shown->toHr ? null : [
                'pairs' => array_map(static function (array $pair) use ($services, $person): array {
                    $other = $pair['pessoas'][0] === $person ? $pair['pessoas'][1] : $pair['pessoas'][0];
                    return ['id' => $pair['par'], 'name' => $services->pessoas->nome($other), 'signs' => $pair['sinais'], 'waiting_since' => VolunteerArea::moment($pair['espera_desde'])];
                }, $record['duplicatas']['pares']),
                // Of people this user may not see: only how many.
                'hidden' => $record['duplicatas']['de_outros'],
            ],
        ];
    }

    /** Null when the program asks for none, and there is none from before. */
    public static function photo(HrArea $area, int $person, string $program): ?array
    {
        $photo = $area->services->fotos->ler($person);
        return $photo['codigo'] === null && $area->services->programas->foto($program) === null ? null : CardView::photo($photo);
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
