<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Model\ProgramaQuery;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\RegistroCadastro;
use Baja\Voluntario\Servicos;

/**
 * Lists HR's pages show that no service gives yet (BAJAAPP-120). They only
 * read, and decide nothing. When BAJAAPP-119 has a function for one of them,
 * it goes from here.
 */
final class HrLookups
{
    public function __construct(private Servicos $s)
    {
    }

    /**
     * The programs this user manages the volunteers of, in the site's order.
     *
     * A regional keeps no registrations of its own (Programas::doCadastro).
     * Its events are among those of the program above it, so it is here only
     * for somebody who manages the regional and not the program above.
     *
     * @return list<array<string, mixed>>
     */
    public function programs(?User $user): array
    {
        $programs = [];
        foreach (ProgramaQuery::create()->orderByOrdem()->orderByProgramaId()->find() as $program) {
            $id = (string) $program->getProgramaId();
            $may = static fn(Permission $permission): bool => Authorization::can($user, $permission, ScopeNode::programa($id));
            $keeps = $this->keepsRegistrations($id);
            if (!$may(Permission::VOLUNTARIO_MANAGE) || (!$keeps && !$this->hasEventsOfItsOwn($user, $id))) {
                continue;
            }
            $programs[] = [
                'id' => $id, 'name' => (string) $program->getNome(), 'ranks' => $this->ranks($id), 'keeps_registrations' => $keeps,
                'may_approve' => $may(Permission::VOLUNTARIO_APPROVE), 'may_read_cpf' => $may(Permission::VOLUNTARIO_READ_CPF), 'may_read_sensitive' => $may(Permission::VOLUNTARIO_READ_SENSITIVE),
            ];
        }
        return $programs;
    }

    private function keepsRegistrations(string $programId): bool
    {
        return $this->s->programas->doCadastro($programId) === $programId
            && $this->s->banco->valor('SELECT 1 FROM voluntario_programa WHERE programa_id = ? UNION SELECT 1 FROM voluntario_cadastro WHERE programa_id = ? LIMIT 1', [$programId, $programId]) !== null;
    }

    private function hasEventsOfItsOwn(User $user, string $programId): bool
    {
        $above = $this->s->programas->doCadastro($programId);
        return ($above === $programId || !Authorization::can($user, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa($above)))
            && $this->s->banco->valor('SELECT 1 FROM voluntario_campanha WHERE programa_id = ? LIMIT 1', [$programId]) !== null;
    }

    /**
     * The registration of each person that counts in this program, to link
     * to it. Whoever has none, or only a draft, is left out, and so is
     * everybody when the program keeps none.
     *
     * @param int[] $people
     * @return array<int, int> person => registration
     */
    public function registrations(array $people, string $programId): array
    {
        if ($people === [] || $this->s->programas->doCadastro($programId) !== $programId) {
            return [];
        }
        return array_map(intval(...), array_column($this->s->banco->linhas(
            Pessoas::DONO . ', cada AS (
                SELECT d.raiz, k.cadastro_id, k.estado, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY ' . RegistroCadastro::ORDEM . ') AS lugar
                FROM voluntario_cadastro k JOIN dono d USING (pessoa_id) WHERE k.programa_id = ? AND d.raiz IN (' . Banco::marcas($people) . ")
             ) SELECT raiz, cadastro_id FROM cada WHERE lugar = 1 AND estado <> 'rascunho'",
            [$programId, ...array_values($people)]
        ), 'cadastro_id', 'raiz'));
    }

    /**
     * How to reach each person: the address we write to, as
     * Pessoas::emailPrincipal() chooses it, and the telephone, as
     * Pessoas::dados() does. In two queries, however many people there are.
     *
     * @param int[] $people
     * @return array<int, array{email: ?string, phone: ?string}> by person
     */
    public function contacts(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $first = fn(string $value, string $from, string $order): array => array_column($this->s->banco->linhas(
            Pessoas::DONO . ", cada AS (
                SELECT d.raiz, $value AS valor, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY $order) AS lugar
                FROM $from t JOIN dono d USING (pessoa_id) WHERE $value IS NOT NULL AND d.raiz IN (" . Banco::marcas($people) . ')
             ) SELECT raiz, valor FROM cada WHERE lugar = 1',
            array_values($people)
        ), 'valor', 'raiz');
        $emails = $first('t.email', 'pessoa_email', 't.principal DESC, t.pessoa_id = d.raiz DESC, t.email_id');
        $phones = $first('t.telefone', 'pessoa', 't.pessoa_id = d.raiz DESC, t.pessoa_id');
        $contacts = [];
        foreach ($people as $id) {
            $contacts[$id] = ['email' => $emails[$id] ?? null, 'phone' => $phones[$id] ?? null];
        }
        return $contacts;
    }

    /** What somebody approved can be, the lowest rank first. @return list<array{id: int, code: string, name: string}> */
    private function ranks(string $programId): array
    {
        $programs = $this->s->cadastros->programaEAcima($programId);
        return array_map(static fn(array $r): array => ['id' => (int) $r['cargo_id'], 'code' => $r['codigo'], 'name' => $r['nome']], $this->s->banco->linhas(
            'SELECT cargo_id, codigo, nome FROM cargo WHERE ativo = 1 AND programa_id IN (' . Banco::marcas($programs) . ') ORDER BY ordem, cargo_id',
            $programs
        ));
    }

    /**
     * Where the person signed up, in this program and the ones under it, the
     * newest first. The states are the INTERNAL ones: only for HR.
     *
     * @return list<array<string, mixed>>
     */
    public function signups(int $personId, string $programId): array
    {
        $records = $this->s->pessoas->registros($personId);
        $programs = array_values(array_unique([$programId, ...$this->s->cadastros->programasAbaixo($programId)]));
        $signups = [];
        foreach ($this->s->banco->linhas(
            "SELECT i.inscricao_id, i.estado, i.enviada_em, c.nome AS evento, r.nome AS rodada, k.estado AS situacao,
                EXISTS (SELECT 1 FROM voluntario_envio e JOIN voluntario_resposta_sigilosa s USING (envio_id) WHERE e.inscricao_id = i.inscricao_id AND e.item_id IS NULL AND e.estado = 'enviado') AS tem_sigilosas
             FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) LEFT JOIN voluntario_candidatura k USING (inscricao_id) LEFT JOIN voluntario_rodada r ON r.rodada_id = k.rodada_id
             WHERE i.estado <> 'rascunho' AND i.pessoa_id IN (" . Banco::marcas($records) . ') AND c.programa_id IN (' . Banco::marcas($programs) . ') ORDER BY c.campanha_id DESC, i.inscricao_id, r.ordem, r.rodada_id',
            [...$records, ...$programs]
        ) as $row) {
            $id = (int) $row['inscricao_id'];
            $signups[$id] ??= [
                'id' => $id, 'event_name' => $row['evento'], 'state' => $row['estado'], 'sent_at' => VolunteerArea::moment($row['enviada_em']),
                'has_sensitive_answers' => (bool) $row['tem_sigilosas'], 'parts' => [],
            ];
            if ($row['rodada'] !== null) {
                $signups[$id]['parts'][] = ['name' => $row['rodada'], 'state' => $row['situacao']];
            }
        }
        return array_values($signups);
    }

    /**
     * The standing in force today, and which row says so. Null: nobody ever
     * wrote one, so it is the ordinary one (FichaPessoa::SITUACAO_PADRAO).
     *
     * @return array{situacao_id: int, inicio: string, expira_em: ?string}|null
     */
    public function standing(int $personId, string $programId): ?array
    {
        $records = $this->s->pessoas->registros($personId);
        $programs = $this->s->cadastros->programaEAcima($programId);
        $today = $this->s->relogio->now()->format('Y-m-d');
        // The same choice as FichaPessoa::situacaoEm().
        return $this->s->banco->linha(
            'SELECT situacao_id, inicio, expira_em FROM pessoa_situacao WHERE pessoa_id IN (' . Banco::marcas($records) . ') AND inicio <= ? AND (expira_em IS NULL OR expira_em >= ?)
             AND programa_id IN (' . Banco::marcas($programs) . ') ORDER BY inicio DESC, situacao_id DESC LIMIT 1',
            [...$records, $today, $today, ...$programs]
        );
    }
}
