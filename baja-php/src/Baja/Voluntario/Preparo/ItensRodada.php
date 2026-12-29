<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Perfil\Busca;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Itens;

/**
 * What a round asks after the selection, set up by HR on screen
 * (BAJAAPP-134). Itens keeps the rules; this knows who may, says what a change
 * does to people, and gives codes.
 *
 * THE KIND OF AN ITEM NEVER CHANGES HERE, and neither do its form and its
 * document: people may have answered. HR switches an item off and adds
 * another. An item may be added after the result is out: a hotel, for example.
 */
final class ItensRodada
{
    public function __construct(private Banco $banco, private Clock $relogio, private Grupos $grupos, private Itens $itens, private Formularios $formularios, private Situacao $situacao)
    {
    }

    /**
     * Every item of the round, also those switched off.
     *
     * @return list<array{item_id: int, codigo: string, nome: string, ajuda: ?string, tipo: string, prazo: ?string, lembretes: ?string, dias_para_chamados: ?int, ativo: bool, formulario: ?string, texto: ?string, feitos: int, faltam: int, com_prazo_proprio: int}>
     *         formulario, texto: their names. feitos, faltam: of who has a place. com_prazo_proprio: who has a deadline of their own and did not do it yet
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $conta = $this->contas($rodadaId);
        return array_map(static fn(array $i) => [
            'item_id' => (int) $i['item_id'], 'codigo' => $i['codigo'], 'nome' => $i['nome'], 'ajuda' => $i['ajuda'], 'tipo' => $i['tipo'], 'prazo' => $i['prazo'], 'lembretes' => $i['lembretes'],
            'dias_para_chamados' => $i['dias_para_chamados'] === null ? null : (int) $i['dias_para_chamados'], 'ativo' => (bool) $i['ativo'], 'formulario' => $i['formulario'], 'texto' => $i['texto'],
        ] + ($conta[(int) $i['item_id']] ?? ['feitos' => 0, 'faltam' => 0, 'com_prazo_proprio' => 0]), $this->banco->linhas(
            'SELECT i.*, f.nome AS formulario, t.titulo AS texto FROM voluntario_item i LEFT JOIN voluntario_formulario f USING (formulario_id) LEFT JOIN voluntario_texto t USING (texto_id) WHERE i.rodada_id = ? ORDER BY i.ordem, i.item_id',
            [$rodadaId]
        ));
    }

    /**
     * What an item can have: the forms with questions and the documents of
     * this program that some item already uses, in this event or in another.
     *
     * @return array{formularios: list<array{formulario_id: int, nome: string, usado_em: string}>, textos: list<array{texto_id: int, titulo: string, versao: string}>} usado_em: the last event that used it. The newest first
     */
    public function opcoes(int $rodadaId, User $leitor): array
    {
        $programa = (string) AcessoRodada::exigir($this->banco, $rodadaId, $leitor)['programa_id'];
        $formularios = [];
        foreach ($this->banco->linhas(
            'SELECT f.formulario_id, f.nome, c.nome AS usado_em FROM voluntario_item i JOIN voluntario_formulario f USING (formulario_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id)
             WHERE c.programa_id = ? ORDER BY c.campanha_id DESC, i.item_id',
            [$programa]
        ) as $f) {
            $formularios[$f['formulario_id']] ??= ['formulario_id' => (int) $f['formulario_id'], 'nome' => $f['nome'], 'usado_em' => $f['usado_em']];
        }
        $textos = $this->banco->linhas(
            'SELECT DISTINCT t.texto_id, t.titulo, t.versao FROM voluntario_item i JOIN voluntario_texto t USING (texto_id) JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id) WHERE c.programa_id = ? ORDER BY t.texto_id DESC',
            [$programa]
        );
        return ['formularios' => array_values($formularios), 'textos' => $textos];
    }

    /**
     * One more item. Its code comes from its name.
     *
     * @param array{nome: string, tipo: string, ajuda?: ?string, prazo?: ?string, lembretes?: ?string, dias_para_chamados?: ?int, formulario_id?: ?int, texto_id?: ?int} $dados formulario_id: one of opcoes(). One of another event is copied, as CopiaEvento does
     * @return int item_id
     * @throws Recusado SEM_PERMISSAO, VALOR_INVALIDO; EM_USO: a second "Confirmar presença"
     */
    public function adicionar(int $rodadaId, array $dados, User $autor): int
    {
        return $this->banco->transacao(function () use ($rodadaId, $dados, $autor): int {
            [$r, $c] = $this->travar($rodadaId, $autor);
            $tipo = $dados['tipo'];
            if ($tipo === 'confirmacao' && $this->banco->valor("SELECT 1 FROM voluntario_item WHERE rodada_id = ? AND tipo = 'confirmacao' AND ativo = 1", [$rodadaId]) !== null) {
                throw new Recusado(Recusado::EM_USO, 'Esta rodada já tem um item de confirmar presença.');
            }
            $escolhido = fn(string $lista, string $chave): bool => in_array($dados[$chave] ?? null, array_column($this->opcoes($rodadaId, $autor)[$lista], $chave), true);
            $formulario = $texto = null;
            if ($tipo === 'perguntas') {
                $formulario = $escolhido('formularios', 'formulario_id') ? $this->formularios->paraCampanha($dados['formulario_id'], $c, $autor->getUserId()) : throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha as perguntas.');
            } elseif ($tipo === 'documento') {
                $texto = $escolhido('textos', 'texto_id') ? $this->banco->valor("SELECT CONCAT(codigo, '@', versao) FROM voluntario_texto WHERE texto_id = ?", [$dados['texto_id']]) : throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha o documento.');
            }
            $id = $this->itens->salvar($rodadaId, $this->codigoLivre($rodadaId, $dados['nome']), $this->campos($dados) + [
                'tipo' => $tipo, 'formulario' => $formulario, 'texto' => $texto, 'ordem' => 1 + (int) $this->banco->valor('SELECT MAX(ordem) FROM voluntario_item WHERE rodada_id = ?', [$rodadaId]),
            ], $autor->getUserId());
            $this->situacao->exigirInteira((int) $r['campanha_id']);
            return $id;
        });
    }

    /**
     * What saving would do, in words. Nothing is saved.
     *
     * @param array<string, mixed> $dados nome, ajuda, prazo, lembretes, dias_para_chamados and ativo, all of them
     * @return string[]
     */
    public function previa(int $itemId, array $dados, User $leitor): array
    {
        $item = $this->item($itemId);
        AcessoRodada::exigir($this->banco, (int) $item['rodada_id'], $leitor);
        return $this->efeitos($item, $dados, $this->contas((int) $item['rodada_id'])[$itemId] ?? null);
    }

    /** @param array<string, mixed> $dados as in previa() @throws Recusado SEM_PERMISSAO, VALOR_INVALIDO */
    public function mudar(int $itemId, array $dados, User $autor): void
    {
        $rodadaId = (int) $this->item($itemId)['rodada_id'];
        $this->banco->transacao(function () use ($rodadaId, $itemId, $dados, $autor): void {
            [$r] = $this->travar($rodadaId, $autor);
            $this->trocar($this->item($itemId), $this->campos($dados) + ['ativo' => (bool) $dados['ativo']], $autor->getUserId());
            $this->situacao->exigirInteira((int) $r['campanha_id']);
        });
    }

    /** Some fields of an item change, and the others stay. It asks nobody who they are. @param array<string, mixed> $item its row @param array<string, mixed> $mudam as Itens::salvar() takes them */
    public function trocar(array $item, array $mudam, ?int $autorId): void
    {
        $prazo = array_key_exists('prazo', $mudam) ? $mudam['prazo'] : $item['prazo'];
        $dados = $mudam + [
            'nome' => $item['nome'], 'ajuda' => $item['ajuda'], 'tipo' => $item['tipo'], 'ordem' => (int) $item['ordem'], 'prazo' => $prazo, 'ativo' => (bool) $item['ativo'],
            'lembretes' => $item['lembretes'], 'dias_para_chamados' => $item['dias_para_chamados'] === null ? null : (int) $item['dias_para_chamados'],
            'formulario' => $item['formulario_id'] === null ? null : $this->banco->valor('SELECT codigo FROM voluntario_formulario WHERE formulario_id = ?', [$item['formulario_id']]),
            'texto' => $item['texto_id'] === null ? null : $this->banco->valor("SELECT CONCAT(codigo, '@', versao) FROM voluntario_texto WHERE texto_id = ?", [$item['texto_id']]),
        ];
        if ($prazo === null) { // Nothing to count the days from.
            $dados = ['lembretes' => null, 'dias_para_chamados' => null] + $dados;
        }
        $this->itens->salvar((int) $item['rodada_id'], $item['codigo'], $dados, $autorId);
    }

    /** What another deadline does to people, in words. @param array{feitos: int, faltam: int, com_prazo_proprio: int}|null $conta @return string[] */
    public function efeitosDoPrazo(array $item, ?string $prazo, ?array $conta): array
    {
        if ($prazo === $item['prazo'] || $conta === null || $conta['faltam'] === 0) {
            return [];
        }
        $efeitos = [];
        $mudam = $conta['faltam'] - $conta['com_prazo_proprio'];
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        if ($mudam > 0) {
            $quem = $mudam === 1 ? '1 pessoa ainda não fez' : "$mudam pessoas ainda não fizeram";
            $efeitos[] = "“{$item['nome']}”: $quem, e " . match (true) {
                $prazo === null => 'fica sem prazo.',
                $prazo < $agora => 'o prazo novo já passou: vai aparecer como atrasado.',
                default => 'passa a ler ' . Datas::hora($prazo) . '.',
            };
        }
        if ($conta['com_prazo_proprio'] > 0) {
            $efeitos[] = "“{$item['nome']}”: " . ($conta['com_prazo_proprio'] === 1 ? '1 pessoa tem um prazo só dela, que não muda.' : "{$conta['com_prazo_proprio']} pessoas têm um prazo só delas, que não muda.");
        }
        return $efeitos;
    }

    /** By item, of who has a place. @return array<int, array{feitos: int, faltam: int, com_prazo_proprio: int}> */
    public function contas(int $rodadaId): array
    {
        $proprios = [];
        foreach ($this->banco->linhas('SELECT p.item_id, p.candidatura_id FROM voluntario_item_pessoa p JOIN voluntario_item i USING (item_id) WHERE i.rodada_id = ? AND p.prazo IS NOT NULL', [$rodadaId]) as $p) {
            $proprios[$p['item_id']][$p['candidatura_id']] = true;
        }
        $conta = [];
        foreach ($this->itens->listas(array_map('intval', array_column($this->itens->comLugar($rodadaId), 'candidatura_id'))) as $quem => $lista) {
            foreach ($lista as $i) {
                $conta[$i['item_id']] ??= ['feitos' => 0, 'faltam' => 0, 'com_prazo_proprio' => 0];
                $conta[$i['item_id']][$i['feito'] ? 'feitos' : 'faltam']++;
                $conta[$i['item_id']]['com_prazo_proprio'] += (int) (!$i['feito'] && isset($proprios[$i['item_id']][$quem]));
            }
        }
        return $conta;
    }

    /** @return string[] */
    private function efeitos(array $item, array $dados, ?array $conta): array
    {
        $dados = $this->campos($dados) + ['ativo' => (bool) $dados['ativo']];
        $efeitos = $this->efeitosDoPrazo($item, $dados['prazo'], $conta);
        if ((bool) $item['ativo'] !== $dados['ativo']) {
            $efeitos[] = $dados['ativo'] ? 'Volta a ser pedido a quem tem lugar.' : 'Deixa de ser pedido. O que já foi respondido fica guardado' . (($conta['feitos'] ?? 0) > 0 ? " ({$conta['feitos']})." : '.');
            if (!$dados['ativo'] && $item['tipo'] === 'confirmacao') {
                $efeitos[] = 'Sem este item ninguém consegue confirmar presença, e a seleção não roda.';
            }
        }
        if ($conta !== null && ($item['nome'] !== $dados['nome'] || $item['ajuda'] !== $dados['ajuda'])) {
            $efeitos[] = 'Quem já tem lugar passa a ler o texto novo.';
        }
        return $efeitos;
    }

    /** What HR types, as Itens::salvar() takes it. Without a deadline there are no reminders. */
    private function campos(array $dados): array
    {
        $prazo = $dados['prazo'] ?? null;
        $ajuda = trim((string) ($dados['ajuda'] ?? ''));
        if (mb_strlen($ajuda) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A explicação tem até 500 caracteres.');
        }
        return [
            'nome' => trim($dados['nome']), 'ajuda' => $ajuda === '' ? null : $ajuda, 'prazo' => $prazo,
            'lembretes' => $prazo === null ? null : ($dados['lembretes'] ?? null), 'dias_para_chamados' => $prazo === null ? null : ($dados['dias_para_chamados'] ?? null),
        ];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the round and its campaign, locked, for whoever may change them now */
    private function travar(int $rodadaId, User $autor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
        return [$r, $this->grupos->travar((int) $r['campanha_id'], $autor)];
    }

    private function item(int $itemId): array
    {
        return $this->banco->linha('SELECT * FROM voluntario_item WHERE item_id = ?', [$itemId]) ?? throw Grupos::recusar();
    }

    private function codigoLivre(int $rodadaId, string $nome): string
    {
        $base = rtrim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', Busca::codigo($nome)), '-') ?: 'item', 0, 36), '-');
        for ($codigo = $base, $n = 2; $this->banco->valor('SELECT 1 FROM voluntario_item WHERE rodada_id = ? AND codigo = ?', [$rodadaId, $codigo]) !== null; $n++) {
            $codigo = "$base-$n";
        }
        return $codigo;
    }
}
