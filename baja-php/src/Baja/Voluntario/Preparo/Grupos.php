<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\NomeEvento;

/**
 * An event, as HR thinks of it: "Nacional 2028", with its campaigns (one for
 * graduates, one for students) and the rounds of each (BAJAAPP-134).
 *
 * WHICH CAMPAIGNS ARE ONE EVENT: those of one program with the same
 * evento_nome. Without a name, those linked to the same event of the system.
 * A campaign with neither is an event by itself.
 *
 * WHO MAY DO WHAT, in the one place that says so. Seeing and preparing need
 * voluntario.manage. From the moment sign-up opens, a change to that campaign
 * needs voluntario.approve, because people already count on what it says.
 */
final class Grupos
{
    public function __construct(private Banco $banco, private Cadastros $cadastros)
    {
    }

    /**
     * The events of a program and of those under it, the newest first.
     *
     * @return list<array{nome: string, programa_id: string, evento_id: ?string, campanhas: list<array<string, mixed>>}> campanhas: their rows, each with "rodadas", in order; evento_id: only when every round that is linked has the same one
     * @throws Recusado SEM_PERMISSAO
     */
    public function todos(string $programaId, User $leitor): array
    {
        self::exigir($programaId, $leitor, Permission::VOLUNTARIO_MANAGE);
        $programas = array_values(array_unique([$programaId, ...$this->cadastros->programasAbaixo($programaId)]));
        $campanhas = $this->banco->linhas('SELECT * FROM voluntario_campanha WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY campanha_id DESC', $programas);
        $rodadas = [];
        foreach ($campanhas === [] ? [] : $this->banco->linhas(
            'SELECT r.*, e.titulo AS evento_titulo, e.nome AS evento_nome_sistema FROM voluntario_rodada r LEFT JOIN evento e USING (evento_id) WHERE r.campanha_id IN (' . Banco::marcas($campanhas) . ') ORDER BY r.ordem, r.rodada_id',
            array_column($campanhas, 'campanha_id')
        ) as $r) {
            $rodadas[$r['campanha_id']][] = $r;
        }
        $grupos = [];
        foreach ($campanhas as $c) {
            $c['rodadas'] = $rodadas[$c['campanha_id']] ?? [];
            $ligadas = array_values(array_filter($c['rodadas'], static fn(array $r) => $r['evento_id'] !== null));
            $chave = $c['programa_id'] . match (true) {
                $c['evento_nome'] !== null => ' nome ' . mb_strtolower($c['evento_nome']),
                $ligadas !== [] => ' evento ' . $ligadas[0]['evento_id'],
                default => ' campanha ' . $c['campanha_id'],
            };
            $grupos[$chave] ??= ['nome' => $c['evento_nome'] ?? ($ligadas === [] ? $c['nome'] : NomeEvento::de(['titulo' => $ligadas[0]['evento_titulo'], 'nome' => $ligadas[0]['evento_nome_sistema']], $c['nome'])), 'programa_id' => $c['programa_id'], 'evento_id' => null, 'campanhas' => []];
            array_unshift($grupos[$chave]['campanhas'], $c); // Inside an event, in the order they were made.
        }
        return array_map(static function (array $g): array {
            $eventos = array_unique(array_filter(array_merge(...array_map(static fn(array $c) => array_column($c['rodadas'], 'evento_id'), $g['campanhas']))));
            return ['evento_id' => count($eventos) === 1 ? (string) current($eventos) : null] + $g;
        }, array_values($grupos));
    }

    /**
     * The event this campaign is part of.
     *
     * @return array{nome: string, programa_id: string, evento_id: ?string, campanhas: list<array<string, mixed>>}
     * @throws Recusado SEM_PERMISSAO, with the same words when the campaign does not exist
     */
    public function de(int $campanhaId, User $leitor): array
    {
        $programa = $this->banco->valor('SELECT programa_id FROM voluntario_campanha WHERE campanha_id = ?', [$campanhaId]);
        foreach ($programa === null ? [] : $this->todos((string) $programa, $leitor) as $grupo) {
            if (in_array($campanhaId, array_map('intval', array_column($grupo['campanhas'], 'campanha_id')), true)) {
                return $grupo;
            }
        }
        throw self::recusar();
    }

    /** @param int|null $exceto a campaign of the event that is being renamed @throws Recusado EM_USO: two events with one name would be shown as one */
    public function exigirNomeLivre(string $nome, string $programaId, User $leitor, ?int $exceto = null): void
    {
        foreach ($this->todos($programaId, $leitor) as $outro) {
            $este = in_array($exceto, array_map('intval', array_column($outro['campanhas'], 'campanha_id')), true);
            if (!$este && $outro['programa_id'] === $programaId && mb_strtolower($outro['nome']) === mb_strtolower($nome)) {
                throw new Recusado(Recusado::EM_USO, "Já existe o evento \"{$outro['nome']}\". Escolha outro nome.");
            }
        }
    }

    /**
     * The campaign, locked, for whoever may change it now.
     *
     * @return array<string, mixed> its row
     * @throws Recusado SEM_PERMISSAO: sign-up was opened, and they only prepare
     */
    public function travar(int $campanhaId, User $autor): array
    {
        $c = $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ? FOR UPDATE', [$campanhaId]);
        if ($c === null || !Authorization::can($autor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) $c['programa_id']))) {
            throw self::recusar();
        }
        if (!self::podeMudar($c, $autor)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, "As inscrições de \"{$c['nome']}\" já foram abertas: agora só o RH de voluntários pode mudar isto.");
        }
        return $c;
    }

    /** @param array<string, mixed> $campanha its row */
    public static function podeMudar(array $campanha, User $usuario): bool
    {
        return Authorization::can($usuario, $campanha['estado'] === 'rascunho' ? Permission::VOLUNTARIO_MANAGE : Permission::VOLUNTARIO_APPROVE, ScopeNode::programa((string) $campanha['programa_id']));
    }

    /** May open and close sign-up, and change what many events share? */
    public static function decide(string $programaId, User $usuario): bool
    {
        return Authorization::can($usuario, Permission::VOLUNTARIO_APPROVE, ScopeNode::programa($programaId));
    }

    /** @throws Recusado SEM_PERMISSAO */
    public static function exigir(string $programaId, User $usuario, Permission $permissao): void
    {
        if (!Authorization::can($usuario, $permissao, ScopeNode::programa($programaId))) {
            throw self::recusar();
        }
    }

    public static function recusar(): Recusado
    {
        return new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode fazer isso neste evento, ou ele não existe.');
    }
}
