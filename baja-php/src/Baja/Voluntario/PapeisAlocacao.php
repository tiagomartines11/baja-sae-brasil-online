<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Expiry\GrantExpiry;
use Baja\Rbac\Grant\Grant;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Picker\PlaceCatalog;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Scope\ProvaTypes;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Alocacao\Retratos;
use Baja\Voluntario\Alocacao\Versoes;
use DateTimeImmutable;

/**
 * The roles of the judge area that come with an activity (BAJAAPP-119): who
 * is allocated to Suspensão needs "judge" on its prova.
 *
 * NOTHING IS GIVEN BY ITSELF. An activity may say which role it needs. From
 * that comes a list, and somebody gives or takes away each role with a button.
 * The rules of RoleGranting decide who may: it takes role.grant there, and
 * everything the role can do. "RH de voluntários" cannot give judge roles.
 *
 * WHERE. On the activity's prova or queue, or else on the round's event. A
 * role given here ends with the last day of the event.
 *
 * Only roles given here are ever on the list to take away. One that somebody
 * got in another way is left alone.
 */
final class PapeisAlocacao
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private LoginsJuizes $logins, private Retratos $retratos, private Versoes $versoes, private Registro $registro)
    {
    }

    /**
     * The activities of the round with the role each one asks for, and the ones it could.
     *
     * @return list<array{atividade_id: int, nome: string, papel: ?string, onde: ?string, papeis: list<array{codigo: string, nome: string}>}> papel: a role's code. onde: in words; null while the role fits nowhere, because the round has no event or the activity no prova, and then nobody is asked to give it. papeis: empty while the round has no event
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $papeis = array_filter(Authorization::services()->roles->all(), static fn(Role $p) => !$p->isSystem);
        return array_values(array_map(static function (array $a) use ($papeis): array {
            $servem = array_filter($papeis, static fn(Role $p) => self::onde($a, $p) !== null);
            return [
                'atividade_id' => (int) $a['atividade_id'], 'nome' => $a['nome'], 'papel' => $a['papel']?->code, 'onde' => $a['papel'] === null || self::onde($a, $a['papel']) === null ? null : self::nomeDe($a, $a['papel']),
                'papeis' => array_values(array_map(static fn(Role $p) => ['codigo' => $p->code, 'nome' => $p->name], $servem)),
            ];
        }, $this->atividades($rodadaId)));
    }

    /** @param string|null $papel a role's code, one of "papeis" in daRodada(); null: none. Needs voluntario.approve */
    public function definir(int $atividadeId, ?string $papel, User $autor): void
    {
        $rodadaId = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_atividade WHERE atividade_id = ?', [$atividadeId]);
        $this->banco->transacao(function () use ($rodadaId, $atividadeId, $papel, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $escolhido = $papel === null ? null : Authorization::services()->roles->byCode($papel);
            if ($papel !== null && ($escolhido === null || $escolhido->isSystem || self::onde($this->atividades($rodadaId)[$atividadeId], $escolhido) === null)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Este acesso não serve para esta atividade. Confira se a rodada está ligada ao evento, e a atividade à prova ou à fila.');
            }
            $this->registro->mudanca(Assunto::ATIVIDADE, $atividadeId, Quem::usuario($autor->getUserId()), fn() => $this->banco->executar('UPDATE voluntario_atividade SET papel_id = ? WHERE atividade_id = ?', [$escolhido?->id, $atividadeId]));
        });
    }

    /**
     * What should be given, and what should be taken away.
     *
     * @return array{dar: list<array{candidatura_id: int, nome: string, atividade_id: int, atividade: string, papel: string, onde: string, ate: ?string, confirmada: bool, impede: ?string}>,
     *         tirar: list<array{grant_id: int, candidatura_id: int, nome: string, papel: string, onde: string, ate: ?string, pode: bool}>}
     *         papel: its name. ate: when it would end. confirmada: did they confirm their activities? impede: in words, why this user cannot give it now; null: they can. pode: may this user take it away?
     */
    public function pendentes(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $precisam = $this->precisam($r);
        $gente = $this->retratos->gente($r);
        $versoes = $this->versoes->de(array_keys($precisam));
        $logins = array_column($this->banco->linhas(Pessoas::DONO . ' SELECT d.raiz, MAX(p.user_id) AS user_id, MAX(p.forum_user_id) AS conta FROM dono d JOIN pessoa p USING (pessoa_id) GROUP BY d.raiz'), null, 'raiz');
        $dar = $tirar = $podeDar = $jaTem = [];
        foreach ($precisam as $id => $porLugar) {
            $login = $logins[$gente[$id]['pessoa_id']];
            foreach ($porLugar as $chave => [$a, $papel, $no]) {
                $jaTem[$chave] ??= $this->quemTem($papel, $no);
                if (isset($jaTem[$chave][$login['user_id']])) {
                    continue;
                }
                $podeDar[$chave] ??= $this->ate((int) $leitor->getUserId(), $papel, $no);
                [$ate, $impede] = $podeDar[$chave];
                $dar[] = [
                    'candidatura_id' => $id, 'nome' => $gente[$id]['nome'], 'atividade_id' => (int) $a['atividade_id'], 'atividade' => $a['nome'], 'papel' => $papel->name, 'onde' => self::nomeDe($a, $papel),
                    'ate' => $ate?->format('Y-m-d H:i:s'), 'confirmada' => Versoes::confirmou($versoes[$id][0] ?? null),
                    'impede' => $impede ?? ($login['user_id'] === null && $login['conta'] === null ? 'A pessoa ainda não conectou a conta do fórum.' : null),
                ];
            }
        }
        foreach ($this->dados($rodadaId) as $d) {
            if (!isset($precisam[$d['candidatura_id']][$d['chave']])) {
                $grant = $this->quemTem(null, $d['no'])[$d['user_id']][$d['grant_id']] ?? null;
                $tirar[] = ['grant_id' => (int) $d['grant_id'], 'candidatura_id' => (int) $d['candidatura_id'], 'nome' => $d['nome'], 'papel' => $d['papel'], 'onde' => $this->nomeDoLugar($d['no']), 'ate' => $d['valid_until'],
                    'pode' => $grant !== null && Authorization::services()->granting->mayRevoke((int) $leitor->getUserId(), $grant)];
            }
        }
        return ['dar' => $dar, 'tirar' => $tirar];
    }

    /** Creates their login of the judge area when they have none. @throws Recusado SEM_PERMISSAO, ESTADO (no forum account connected, not on the list, event without an end) */
    public function dar(int $candidaturaId, int $atividadeId, User $autor): void
    {
        $rodadaId = $this->rodadaDa($candidaturaId);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $atividadeId, $autor): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $destes = array_filter($this->precisam($r)[$candidaturaId] ?? [], static fn(array $p) => (int) $p[0]['atividade_id'] === $atividadeId);
            [, $papel, $no] = reset($destes) ?: throw new Recusado(Recusado::ESTADO, 'Esta pessoa não precisa mais deste acesso. Veja a lista de novo.');
            [$ate, $impede] = $this->ate((int) $autor->getUserId(), $papel, $no);
            if ($impede !== null) { // Before making them a login.
                throw new Recusado($ate === null ? Recusado::SEM_PERMISSAO : Recusado::ESTADO, $impede);
            }
            $userId = $this->logins->garantir($this->pessoas->travar($this->retratos->gente($r)[$candidaturaId]['pessoa_id']))
                ?? throw new Recusado(Recusado::ESTADO, 'A pessoa ainda não conectou a conta do fórum.');
            if (!isset($this->quemTem($papel, $no)[$userId])) {
                $grantId = $this->pelasRegras(static fn() => Authorization::services()->granting->grant((int) $autor->getUserId(), $userId, $papel->code, $no, $ate));
                $this->banco->inserir('voluntario_papel_dado', ['grant_id' => $grantId, 'candidatura_id' => $candidaturaId, 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
            }
        });
    }

    /** @param int $grantId of "tirar" in pendentes() */
    public function tirar(int $grantId, User $autor): void
    {
        $candidaturaId = (int) $this->banco->valor('SELECT candidatura_id FROM voluntario_papel_dado WHERE grant_id = ?', [$grantId]);
        $rodadaId = $this->rodadaDa($candidaturaId);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $grantId, $autor): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $dado = array_column($this->dados($rodadaId), null, 'grant_id')[$grantId] ?? null;
            if ($dado === null || isset($this->precisam($r)[$candidaturaId][$dado['chave']])) {
                throw new Recusado(Recusado::ESTADO, 'Este acesso já terminou, ou a pessoa voltou a precisar dele. Veja a lista de novo.');
            }
            $this->pelasRegras(static fn() => Authorization::services()->granting->revoke((int) $autor->getUserId(), $grantId));
        });
    }

    /**
     * Which role each person needs, and where, because of the lines they are on now. Two activities on the same prova need it once.
     *
     * @return array<int, array<string, array{0: array<string, mixed>, 1: Role, 2: ScopeNode}>> by candidatura_id, and by "role place"
     */
    private function precisam(array $rodada): array
    {
        if ($rodada['resultado_publicado_em'] === null) {
            return [];
        }
        $retrato = $this->retratos->de($rodada);
        $atividades = array_filter($this->atividades((int) $rodada['rodada_id']), static fn(array $a) => $a['papel'] !== null && self::onde($a, $a['papel']) !== null);
        $precisam = [];
        foreach (array_intersect_key($retrato->lugares(), $this->retratos->gente($rodada)) as $id => $linhas) {
            foreach ($linhas as $demandaId) {
                foreach (array_intersect_key($atividades, array_column($retrato->linhas()[$demandaId]['atividades'], null, 'atividade_id')) as $a) {
                    $no = self::onde($a, $a['papel']);
                    $precisam[$id][self::chave($a['papel']->code, $no->key())] ??= [$a, $a['papel'], $no];
                }
            }
        }
        return $precisam;
    }

    /** @return list<array<string, mixed>> the roles given from here to people of this round, and still in force: grant_id, candidatura_id, nome, papel (name), chave, no (ScopeNode), user_id, valid_until */
    private function dados(int $rodadaId): array
    {
        return array_map(static fn(array $d) => $d + ['no' => $no = ScopeNode::fromStored($d['scope_type'], $d['scope_id']), 'chave' => self::chave($d['codigo'], $no->key())], $this->banco->linhas(
            Pessoas::DONO . ' SELECT x.grant_id, x.candidatura_id, p.nome, r.name AS papel, r.code AS codigo, g.scope_type, g.scope_id, g.user_id, g.valid_until
             FROM voluntario_papel_dado x JOIN user_role g USING (grant_id) JOIN role r USING (role_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id)
             JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz WHERE c.rodada_id = ? AND g.revoked_at IS NULL AND (g.valid_until IS NULL OR g.valid_until > ?) ORDER BY p.nome, x.grant_id',
            [$rodadaId, $this->relogio->now()->format('Y-m-d H:i:s')]
        ));
    }

    /** @return array<int, array<string, mixed>> the round's activities by id, in order: nome, papel (Role or null), and the prova or queue with its name */
    private function atividades(int $rodadaId): array
    {
        $roles = Authorization::services()->roles;
        $atividades = [];
        foreach ($this->banco->linhas(
            "SELECT a.atividade_id, a.evento_id, a.prova_id, a.fila_id, a.papel_id, COALESCE(a.nome, k.nome) AS nome, e.nome AS evento, p.nome AS prova, p.params, f.nome AS fila
             FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) LEFT JOIN evento e ON e.evento_id = a.evento_id
             LEFT JOIN prova p ON p.evento_id = a.evento_id AND p.prova_id = a.prova_id LEFT JOIN fila f ON f.evento_id = a.evento_id AND f.fila_id = a.fila_id WHERE a.rodada_id = ? ORDER BY a.ordem, a.atividade_id",
            [$rodadaId]
        ) as $a) {
            $atividades[(int) $a['atividade_id']] = ['papel' => $a['papel_id'] === null ? null : $roles->byId((int) $a['papel_id'])] + $a;
        }
        return $atividades;
    }

    /** Where this role would be given for this activity: its prova, its queue, or the event. Null: nowhere. */
    private static function onde(array $a, Role $papel): ?ScopeNode
    {
        return match (true) {
            $a['evento_id'] === null => null,
            $a['prova_id'] !== null && $papel->isAllowedAt(ScopeType::PROVA) => $papel->fitsProvaOfType(ProvaTypes::typeFromParams($a['params'])) ? ScopeNode::prova($a['evento_id'], $a['prova_id']) : null,
            $a['fila_id'] !== null && $papel->isAllowedAt(ScopeType::FILA) => ScopeNode::fila($a['evento_id'], $a['fila_id']),
            $papel->isAllowedAt(ScopeType::EVENTO) => ScopeNode::evento($a['evento_id']),
            default => null,
        };
    }

    private static function nomeDe(array $a, Role $papel): string
    {
        return PlaceCatalog::plainText((string) match (self::onde($a, $papel)?->type) {
            ScopeType::PROVA => $a['prova'],
            ScopeType::FILA => $a['fila'],
            default => $a['evento'] ?? $a['evento_id'],
        });
    }

    /** The name of a place where a role was given: the activity may be linked to another one since. */
    private function nomeDoLugar(ScopeNode $no): string
    {
        [$evento, $local] = $no->type === ScopeType::EVENTO ? [$no->id, null] : $no->eventAndLocalId();
        $nome = match ($no->type) {
            ScopeType::PROVA => $this->banco->valor('SELECT nome FROM prova WHERE evento_id = ? AND prova_id = ?', [$evento, $local]),
            ScopeType::FILA => $this->banco->valor('SELECT nome FROM fila WHERE evento_id = ? AND fila_id = ?', [$evento, $local]),
            default => $this->banco->valor('SELECT nome FROM evento WHERE evento_id = ?', [$evento]),
        };
        return PlaceCatalog::plainText((string) ($nome ?? $no->id));
    }

    /** @return array<int, array<int, Grant>> who has this role there (null: any role), given from here or in any other way: user_id, and then grant_id */
    private function quemTem(?Role $papel, ScopeNode $no): array
    {
        $quem = [];
        foreach (Authorization::services()->grants->activeOnNode($no, $this->relogio->now(), $papel?->id) as $g) {
            $quem[$g->userId][$g->id] = $g;
        }
        return $quem;
    }

    /**
     * When the role would end if this user gave it now: with the last day of the event, or before that when their own right to give it ends sooner.
     *
     * @return array{0: ?DateTimeImmutable, 1: ?string} null: it is not theirs to give. And why it cannot be given, in words
     */
    private function ate(int $userId, Role $papel, ScopeNode $no): array
    {
        $fim = $this->banco->valor('SELECT data_fim FROM evento WHERE evento_id = ?', [$no->eventoId()]);
        $doEvento = $fim === null ? null : GrantExpiry::endAfterEvent(new DateTimeImmutable($fim, $this->relogio->now()->getTimezone()), 0);
        if ($doEvento === null) {
            return [$this->relogio->now(), 'O evento não tem a data em que termina: preencha-a antes, porque o acesso termina com ele.'];
        }
        if ($doEvento <= $this->relogio->now()) {
            return [$doEvento, 'O evento já terminou.'];
        }
        try {
            // Asked without a date, it answers with the latest one this user may give.
            return [min($doEvento, Authorization::services()->granting->previewEnd($userId, $papel->code, $no) ?? $doEvento), null];
        } catch (GrantRefused) {
            return [null, 'Você não pode dar este acesso aqui. Peça a quem administra o evento.'];
        }
    }

    private function rodadaDa(int $candidaturaId): int
    {
        return (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
    }

    private function pelasRegras(callable $acao): mixed
    {
        try {
            return $acao();
        } catch (GrantRefused) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode dar ou tirar este acesso aqui. Peça a quem administra o evento.');
        }
    }

    private static function chave(string $papel, string $lugar): string
    {
        return "$papel $lugar";
    }
}
