<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;

/**
 * What is still to do in a round, for the pages of HR (BAJAAPP-131): how each
 * item is going, who is missing what, and what HR writes down. Itens has the
 * rules and does not ask who is asking; this class does.
 *
 * Everything needs voluntario.manage, or voluntario.read to only look. What
 * people answered about food needs one of the kitchen's as well. Everything is empty until the round's
 * result is published, and only about people who have a place.
 */
final class ItensRh
{
    public function __construct(private Banco $banco, private Clock $relogio, private Itens $itens, private Cozinha $cozinha)
    {
    }

    /**
     * How each item is going.
     *
     * @return array{pessoas: int, itens: list<array{item_id: int, codigo: string, nome: string, tipo: string, prazo: ?string, feitos: int, faltam: int, atrasados: int}>}
     *         pessoas: who has a place, so feitos + faltam; an item of the kind "alocacao" only counts who was already sent their activities. atrasados are part of faltam. prazo: everybody's; one person may have another
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $itens = [];
        foreach ($this->banco->linhas('SELECT item_id, codigo, nome, tipo, prazo FROM voluntario_item WHERE rodada_id = ? AND ativo = 1 ORDER BY ordem, item_id', [$rodadaId]) as $i) {
            $itens[(int) $i['item_id']] = ['item_id' => (int) $i['item_id']] + $i + ['feitos' => 0, 'faltam' => 0, 'atrasados' => 0];
        }
        $pessoas = array_column($this->itens->comLugar($rodadaId), 'candidatura_id');
        foreach ($this->itens->listas($pessoas) as $lista) {
            foreach ($lista as $i) {
                $itens[$i['item_id']][$i['feito'] ? 'feitos' : 'faltam']++;
                $itens[$i['item_id']]['atrasados'] += (int) $i['atrasado'];
            }
        }
        return ['pessoas' => count($pessoas), 'itens' => array_values($itens)];
    }

    /**
     * How many people gave each answer to one item, with no names.
     *
     * An item with a sensitive question says what people cannot eat. Its answers are only for whoever may open the caterer's list, and each reading
     * is written down like that one (Cozinha). For the others,
     * "nao_confirmadas" and "perguntas" are null: they read how many answered and how many are missing.
     *
     * @return array{nome: string, da_cozinha: bool, responderam: int, sem_resposta: int, nao_confirmadas: ?int, perguntas: ?array<string, mixed>}|null as Itens::totais(); null: not an item of this round, or one with no questions
     * @throws Recusado SEM_PERMISSAO
     */
    public function totais(int $rodadaId, int $itemId, User $leitor): ?array
    {
        $rodada = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $item = array_column($this->daRodada($rodadaId, $leitor)['itens'], null, 'item_id')[$itemId] ?? null;
        if (($item['tipo'] ?? null) !== 'perguntas') {
            return null;
        }
        $daCozinha = $this->itens->ehDaCozinha($itemId);
        return ['nome' => $item['nome'], 'da_cozinha' => $daCozinha] + ($daCozinha && !$this->cozinha->abrirTotais($rodada, $leitor)
            ? ['responderam' => $item['feitos'], 'sem_resposta' => $item['faltam'], 'nao_confirmadas' => null, 'perguntas' => null]
            : $this->itens->totais($itemId));
    }

    /**
     * Who is missing something, by name.
     *
     * @param array{item?: string, atrasado?: string} $filtros item: item_id, only who is missing that one; atrasado: "sim", only what passed the deadline
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, telefone, itens (only the ones missing that the filters ask for, as in Itens::da())
     */
    public function pendentes(int $rodadaId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $filtros = array_filter($filtros, static fn(mixed $v) => $v !== '');
        if (array_diff_key($filtros, ['item' => 0, 'atrasado' => 0]) !== [] || ($filtros['atrasado'] ?? 'sim') !== 'sim' || !is_string($filtros['item'] ?? '1') || !ctype_digit($filtros['item'] ?? '1')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Filtro desconhecido.');
        }
        $mostrar = static fn(array $i) => !$i['feito'] && (!isset($filtros['item']) || $i['item_id'] === (int) $filtros['item']) && (!isset($filtros['atrasado']) || $i['atrasado']);
        $pessoas = array_column($this->itens->comLugar($rodadaId), null, 'candidatura_id');
        $faltam = array_filter(array_map(static fn(array $lista) => array_values(array_filter($lista, $mostrar)), $this->itens->listas(array_keys($pessoas))));
        $pessoas = array_intersect_key($pessoas, $faltam);
        $pagina = max(1, $pagina);
        $daPagina = array_slice($pessoas, ($pagina - 1) * Pagina::POR_PAGINA, Pagina::POR_PAGINA, true);
        $contatos = $daPagina === [] ? [] : array_column($this->banco->linhas('SELECT pessoa_id, apelido, telefone FROM pessoa WHERE pessoa_id IN (' . Banco::marcas($daPagina) . ')', array_column($daPagina, 'pessoa_id')), null, 'pessoa_id');
        return new Pagina(array_map(static fn(array $p) => [
            'candidatura_id' => (int) $p['candidatura_id'], 'pessoa_id' => (int) $p['pessoa_id'], 'nome' => $p['nome'],
            'apelido' => $contatos[$p['pessoa_id']]['apelido'], 'telefone' => $contatos[$p['pessoa_id']]['telefone'], 'itens' => $faltam[$p['candidatura_id']],
        ], array_values($daPagina)), count($pessoas), $pagina);
    }

    /** Everything of one person, done or not: to look at it, or to take back a tick. @return list<array<string, mixed>> as Itens::da(); empty: they have no place */
    public function dePessoa(int $candidaturaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]), $leitor, Permission::VOLUNTARIO_READ);
        return $this->itens->da($candidaturaId);
    }

    /**
     * Staff's own item, like "got the shirt": done, or ticked by mistake.
     *
     * @throws Recusado SEM_PERMISSAO; NAO_EXISTE: not an item of this kind and round; ESTADO: this person has no place
     */
    public function marcar(int $itemId, int $candidaturaId, bool $feito, User $autor): void
    {
        $this->exigir($itemId, $autor);
        $this->itens->marcar($itemId, $candidaturaId, $feito, $autor->getUserId());
    }

    /**
     * Where a document is: pendente, enviado (to be signed), assinado or recusado.
     *
     * @param string|null $recebidoEm the day the signed one came back, AAAA-MM-DD, today at the latest; only for assinado, and then it is needed
     * @param string|null $endereco their own copy in the signing service, https. Null: the address on record stays
     * @throws Recusado as in marcar(), and VALOR_INVALIDO
     */
    public function documento(int $itemId, int $candidaturaId, string $estado, ?string $recebidoEm, User $autor, ?string $endereco = null): void
    {
        $this->exigir($itemId, $autor);
        if ($recebidoEm !== null && Datas::valida($recebidoEm) && $recebidoEm > $this->relogio->now()->format('Y-m-d')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O dia em que o documento voltou não pode estar no futuro.');
        }
        $endereco ??= $this->banco->valor('SELECT endereco FROM voluntario_item_pessoa WHERE item_id = ? AND candidatura_id = ?', [$itemId, $candidaturaId]);
        $this->itens->documento($itemId, $candidaturaId, $estado, $endereco, $recebidoEm, $autor->getUserId());
    }

    /**
     * Another deadline for one person, with its own reminders.
     *
     * @param string|null $prazo AAAA-MM-DD HH:MM:SS, still to come; null: everybody's again
     * @throws Recusado as in marcar(), and VALOR_INVALIDO
     */
    public function mudarPrazo(int $itemId, int $candidaturaId, ?string $prazo, User $autor): void
    {
        $this->exigir($itemId, $autor);
        if ($prazo !== null && $prazo <= $this->relogio->now()->format('Y-m-d H:i:s')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O novo prazo precisa ser depois de agora.');
        }
        $this->itens->mudarPrazo($itemId, $candidaturaId, $prazo, $autor->getUserId());
    }

    private function exigir(int $itemId, User $autor): void
    {
        AcessoRodada::exigir($this->banco, (int) $this->banco->valor('SELECT rodada_id FROM voluntario_item WHERE item_id = ?', [$itemId]), $autor);
    }
}
