<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Programa\ProgramaResolver;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * Campaigns, their rounds, and the activities of a round (BAJAAPP-119).
 *
 * A ROUND MAY HAVE NO EVENT YET. Sign-up opens before the event is created in
 * the system, so everything here works without one; vincularEvento() links it
 * later. Until then an activity cannot point at a prova or a queue, because
 * those belong to an event. MySQL refuses it too.
 */
final class Rodadas
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Registro $registro)
    {
    }

    /** Creates the campaign, or updates its name and dates when the code exists. */
    public function salvarCampanha(string $programaId, string $codigo, string $nome, ?string $abreEm, ?string $fechaEm, ?int $autorId): int
    {
        $atual = $this->banco->linha('SELECT campanha_id, programa_id FROM voluntario_campanha WHERE codigo = ?', [$codigo]);
        if ($atual !== null && $atual['programa_id'] !== $programaId) {
            throw new Recusado(Recusado::EM_USO, "O código $codigo já é de uma campanha de outro programa.");
        }
        $id = $atual === null ? null : (int) $atual['campanha_id'];
        return $this->registro->mudanca(Assunto::CAMPANHA, $id, Quem::usuario($autorId), function () use ($id, $programaId, $codigo, $nome, $abreEm, $fechaEm, $autorId): int {
            if ($id === null) {
                return $this->banco->inserir('voluntario_campanha', [
                    'programa_id' => $programaId, 'codigo' => $codigo, 'nome' => $nome, 'abre_em' => $abreEm, 'fecha_em' => $fechaEm,
                    'autor_id' => $autorId, 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
                ]);
            }
            $this->banco->executar('UPDATE voluntario_campanha SET nome = ?, abre_em = ?, fecha_em = ? WHERE campanha_id = ?', [$nome, $abreEm, $fechaEm, $id]);
            return $id;
        });
    }

    /**
     * Creates the round, or updates it when the campaign has one with this
     * code. The event is not here on purpose: see vincularEvento().
     *
     * @param array<string, mixed> $dados nome, conclusao (presenca or entrega), inicio, fim; ordem, limite_pessoas, aprovacoes_necessarias
     */
    public function salvarRodada(int $campanhaId, string $codigo, array $dados, ?int $autorId): int
    {
        foreach (['inicio', 'fim'] as $data) {
            if (!Datas::valida((string) ($dados[$data] ?? ''))) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "A rodada $codigo precisa de início e fim, no formato AAAA-MM-DD.");
            }
        }
        if ($dados['fim'] < $dados['inicio'] || !in_array($dados['conclusao'] ?? null, ['presenca', 'entrega'], true) || ($dados['aprovacoes_necessarias'] ?? 1) < 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "Rodada $codigo: confira o fim (depois do início), a conclusão (presenca ou entrega) e o número de aprovações (1 ou mais).");
        }
        $dados = array_intersect_key($dados, array_flip(['nome', 'conclusao', 'inicio', 'fim', 'ordem', 'limite_pessoas', 'aprovacoes_necessarias']));
        $id = $this->banco->valor('SELECT rodada_id FROM voluntario_rodada WHERE campanha_id = ? AND codigo = ?', [$campanhaId, $codigo]);
        return $this->registro->mudanca(Assunto::RODADA, $id, Quem::usuario($autorId), function () use ($id, $campanhaId, $codigo, $dados): int {
            if ($id === null) {
                return $this->banco->inserir('voluntario_rodada', ['campanha_id' => $campanhaId, 'codigo' => $codigo] + $dados);
            }
            $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($dados)));
            $this->banco->executar("UPDATE voluntario_rodada SET $atribuicoes WHERE rodada_id = ?", [...array_values($dados), $id]);
            return (int) $id;
        });
    }

    /**
     * The events HR may link the round to: those of the campaign's program,
     * and of the programs under it. The one it has now comes first, then those
     * of the round's year, then the others, the newest first.
     *
     * @return list<array{evento_id: string, nome: string, ano: ?int, atual: bool}>
     * @throws Recusado SEM_PERMISSAO without voluntario.manage
     */
    public function eventosPossiveis(int $rodadaId, User $leitor): array
    {
        $rodada = $this->rodadaDe($rodadaId, $leitor);
        $programas = [$rodada['programa_id'], ...$this->cadastros->programasAbaixo((string) $rodada['programa_id'])];
        return array_map(static fn(array $e) => [
            'evento_id' => $e['evento_id'], 'nome' => NomeEvento::de($e, $e['evento_id']) . ($e['teste'] ? ' (teste)' : ''), 'ano' => $e['ano'] === null ? null : (int) $e['ano'], 'atual' => $e['evento_id'] === $rodada['evento_id'],
        ], $this->banco->linhas(
            'SELECT evento_id, titulo, nome, ano, teste FROM evento WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY evento_id <=> ? DESC, ano <=> ? DESC, ano DESC, evento_id DESC',
            [...$programas, $rodada['evento_id'], (int) substr((string) $rodada['inicio'], 0, 4)]
        ));
    }

    /**
     * HR links the round to its event, one of eventosPossiveis(), and its
     * activities to the event's provas and queues.
     *
     * AN ACTIVITY GOES TO THE PROVA OR QUEUE WITH THE SAME CODE AS LAST TIME:
     * the one it points at now or, in a copied round, the one it had in the
     * round it was copied from, and so on back. Without this, a role of the
     * judge area would be given on the whole event. Asking for the same event
     * again looks once more for what was missing: the provas are often created
     * after the event.
     *
     * @return array{ligadas: list<array{atividade: string, tipo: string, codigo: string, nome: string, nome_antes: ?string}>, sem: list<array{atividade: string, tipo: ?string, codigo: ?string, nome_antes: ?string}>}
     *         ligadas: connected now. sem: the event has no prova or queue with that code; tipo and codigo are null for an activity that asks for a role, and that nobody ever connected
     * @throws Recusado SEM_PERMISSAO without voluntario.manage;
     *                  ESTADO when the result was published: people read it as the result of that event
     */
    public function vincularEvento(int $rodadaId, string $eventoId, User $autor): array
    {
        $this->rodadaDe($rodadaId, $autor);
        return $this->banco->transacao(function () use ($rodadaId, $eventoId, $autor): array {
            $rodada = $this->rodada($rodadaId, travar: true);
            if ($rodada['resultado_publicado_em'] !== null && $rodada['evento_id'] !== $eventoId) {
                throw new Recusado(Recusado::ESTADO, 'O resultado desta rodada já foi publicado, então o evento não pode mais mudar.');
            }
            $lugares = $this->lugaresDeAntes($rodadaId);
            if ($rodada['evento_id'] !== $eventoId) {
                foreach ($this->atividades($rodadaId) as $a) {
                    if ($a['prova_id'] !== null || $a['fila_id'] !== null) {
                        $this->apontar((int) $a['atividade_id'], null, null, $autor);
                    }
                }
                $this->gravarEvento($rodadaId, $eventoId, $autor->getUserId());
            }
            return $this->ligar($rodadaId, $eventoId, $lugares, $autor);
        });
    }

    /** @param array<int, array{tipo: string, codigo: string, nome: ?string}> $lugares see lugaresDeAntes() */
    private function ligar(int $rodadaId, string $eventoId, array $lugares, User $autor): array
    {
        $feito = ['ligadas' => [], 'sem' => []];
        foreach ($this->banco->linhas(
            'SELECT a.atividade_id, a.atividade_catalogo_id, a.prova_id, a.fila_id, a.papel_id, COALESCE(a.nome, k.nome) AS nome FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ? ORDER BY a.ordem, k.ordem, a.atividade_id',
            [$rodadaId]
        ) as $a) {
            if ($a['prova_id'] !== null || $a['fila_id'] !== null) {
                continue;
            }
            $lugar = $lugares[(int) $a['atividade_catalogo_id']] ?? null;
            if ($lugar === null) {
                $feito['sem'] = [...$feito['sem'], ...($a['papel_id'] === null ? [] : [['atividade' => $a['nome'], 'tipo' => null, 'codigo' => null, 'nome_antes' => null]])];
                continue;
            }
            $prova = $lugar['tipo'] === 'prova';
            $nome = $this->banco->valor($prova ? 'SELECT nome FROM prova WHERE evento_id = ? AND prova_id = ?' : 'SELECT nome FROM fila WHERE evento_id = ? AND fila_id = ?', [$eventoId, $lugar['codigo']]);
            $linha = ['atividade' => $a['nome'], 'tipo' => $lugar['tipo'], 'codigo' => $lugar['codigo'], 'nome_antes' => $lugar['nome']];
            if ($nome === null) {
                $feito['sem'][] = $linha;
                continue;
            }
            $this->apontar((int) $a['atividade_id'], $prova ? $lugar['codigo'] : null, $prova ? null : (int) $lugar['codigo'], $autor);
            $feito['ligadas'][] = ['nome' => NomeEvento::limpo($nome) ?? $lugar['codigo']] + $linha;
        }
        return $feito;
    }

    private function apontar(int $atividadeId, ?string $provaId, ?int $filaId, User $autor): void
    {
        $this->registro->mudanca(Assunto::ATIVIDADE, $atividadeId, Quem::usuario($autor->getUserId()), fn() => $this->banco->executar('UPDATE voluntario_atividade SET prova_id = ?, fila_id = ? WHERE atividade_id = ?', [$provaId, $filaId, $atividadeId]));
    }

    /**
     * Which prova or queue each activity had: here or, when it has none, in
     * the round this one was copied from, and the one before that.
     *
     * @return array<int, array{tipo: string, codigo: string, nome: ?string}> by atividade_catalogo_id
     */
    private function lugaresDeAntes(int $rodadaId): array
    {
        $lugares = [];
        for ($de = $rodadaId, $passos = 0; $de !== null && $passos < 20; $passos++) { // 20 seasons; and a circle, which nothing makes, would end too.
            foreach ($this->banco->linhas(
                'SELECT a.atividade_catalogo_id, a.prova_id, a.fila_id, COALESCE(p.nome, f.nome) AS nome FROM voluntario_atividade a
                 LEFT JOIN prova p ON p.evento_id = a.evento_id AND p.prova_id = a.prova_id LEFT JOIN fila f ON f.evento_id = a.evento_id AND f.fila_id = a.fila_id
                 WHERE a.rodada_id = ? AND (a.prova_id IS NOT NULL OR a.fila_id IS NOT NULL)',
                [$de]
            ) as $a) {
                $lugares[(int) $a['atividade_catalogo_id']] ??= ['tipo' => $a['prova_id'] !== null ? 'prova' : 'fila', 'codigo' => (string) ($a['prova_id'] ?? $a['fila_id']), 'nome' => NomeEvento::limpo($a['nome'])];
            }
            $de = $this->banco->valor('SELECT copiada_de_id FROM voluntario_rodada WHERE rodada_id = ?', [$de]);
        }
        return $lugares;
    }

    /** For the command that loads the file: it does not check who asks. The event must be of the campaign's program, or of one below it. */
    public function gravarEvento(int $rodadaId, string $eventoId, ?int $autorId = null): void
    {
        $this->registro->mudanca(Assunto::RODADA, $rodadaId, Quem::usuario($autorId), function () use ($rodadaId, $eventoId, $autorId): void {
            $rodada = $this->rodada($rodadaId, travar: true);
            if ($rodada['evento_id'] === $eventoId) {
                return;
            }
            $programas = new ProgramaResolver($this->banco->con);
            $doEvento = $programas->programaOfEvento($eventoId);
            if ($doEvento === null) {
                throw new Recusado(Recusado::NAO_EXISTE, "Não existe o evento $eventoId.");
            }
            if (!$programas->tree()->isAtOrAbove((string) $rodada['programa_id'], $doEvento)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "O evento $eventoId é de outro programa.");
            }
            if ($this->banco->valor('SELECT 1 FROM voluntario_atividade WHERE rodada_id = ? AND (prova_id IS NOT NULL OR fila_id IS NOT NULL) LIMIT 1', [$rodadaId]) !== null) {
                throw new Recusado(Recusado::EM_USO, 'Há atividades ligadas a provas ou filas do evento atual: desligue-as antes de trocar o evento.');
            }
            // The activities repeat the round's event (a composite foreign key keeps them equal), so they let go of the old one first.
            $this->banco->executar('UPDATE voluntario_atividade SET evento_id = NULL WHERE rodada_id = ?', [$rodadaId]);
            $this->banco->executar('UPDATE voluntario_rodada SET evento_id = ?, evento_vinculado_em = ?, evento_vinculado_por = ? WHERE rodada_id = ?', [$eventoId, $this->relogio->now()->format('Y-m-d H:i:s'), $autorId, $rodadaId]);
            $this->banco->executar('UPDATE voluntario_atividade SET evento_id = ? WHERE rodada_id = ?', [$eventoId, $rodadaId]);
        });
    }

    /**
     * Puts an activity of the catalogue in the round, or updates it when it
     * is already there. Its place in the round's tree follows the catalogue:
     * under the nearest activity above it that is also in the round.
     *
     * @param array<string, mixed> $dados nome, ordem, mostrar_ao_voluntario, avalia_equipes, prova_id, fila_id; papel_id and orientacao only when copying another round (PapeisAlocacao::definir and OrientacoesAtividade::salvar check them)
     */
    public function salvarAtividade(int $rodadaId, int $catalogoId, array $dados, ?int $autorId): int
    {
        // Not grupo_whatsapp: a copy must not bring it along (clonarAtividades).
        $dados = array_intersect_key($dados, array_flip(['nome', 'ordem', 'mostrar_ao_voluntario', 'avalia_equipes', 'prova_id', 'fila_id', 'papel_id', 'orientacao']));
        return $this->banco->transacao(function () use ($rodadaId, $catalogoId, $dados, $autorId): int {
            $rodada = $this->rodada($rodadaId, travar: true);
            $programa = $this->banco->valor('SELECT programa_id FROM atividade_catalogo WHERE atividade_catalogo_id = ?', [$catalogoId]);
            if ($programa === null || !in_array($programa, $this->cadastros->programaEAcima((string) $rodada['programa_id']), true)) {
                throw new Recusado(Recusado::NAO_EXISTE, 'Esta atividade não está no catálogo do programa.');
            }
            $lugar = ($dados['prova_id'] ?? null) !== null || ($dados['fila_id'] ?? null) !== null;
            if ($lugar && $rodada['evento_id'] === null) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'Vincule a rodada ao evento antes de ligar uma atividade a uma prova ou fila.', Recusado::SEM_EVENTO);
            }
            $id = $this->banco->valor('SELECT atividade_id FROM voluntario_atividade WHERE rodada_id = ? AND atividade_catalogo_id = ?', [$rodadaId, $catalogoId]);
            $id = $this->registro->mudanca(Assunto::ATIVIDADE, $id, Quem::usuario($autorId), function () use ($id, $rodada, $catalogoId, $dados): int {
                if ($id === null) {
                    return $this->banco->inserir('voluntario_atividade', ['rodada_id' => $rodada['rodada_id'], 'evento_id' => $rodada['evento_id'], 'atividade_catalogo_id' => $catalogoId] + $dados);
                }
                if ($dados !== []) {
                    $atribuicoes = implode(', ', array_map(static fn(string $c) => "`$c` = ?", array_keys($dados)));
                    $this->banco->executar("UPDATE voluntario_atividade SET $atribuicoes WHERE atividade_id = ?", [...array_values($dados), $id]);
                }
                return (int) $id;
            });
            $this->cadastros->arrumarRodada($rodadaId);
            return $id;
        });
    }

    /**
     * Copies the activities of an earlier round: names, order and settings.
     * Not the provas and queues, which belong to the other event, nor who
     * leads each one, nor the WhatsApp groups: the people in them are the ones
     * of last time. The round remembers which one it was copied from, so that
     * vincularEvento() can find the provas and queues again.
     *
     * @return int how many were copied; activities the round already had are left as they are
     */
    public function clonarAtividades(int $deRodadaId, int $paraRodadaId, ?int $autorId): int
    {
        return $this->banco->transacao(function () use ($deRodadaId, $paraRodadaId, $autorId): int {
            $jaTem = $this->banco->coluna('SELECT atividade_catalogo_id FROM voluntario_atividade WHERE rodada_id = ?', [$paraRodadaId]);
            $copiadas = 0;
            foreach ($this->atividades($deRodadaId) as $a) {
                if (!in_array($a['atividade_catalogo_id'], $jaTem, true)) {
                    $this->salvarAtividade($paraRodadaId, (int) $a['atividade_catalogo_id'], array_diff_key($a, ['prova_id' => 0, 'fila_id' => 0]), $autorId);
                    $copiadas++;
                }
            }
            $this->registro->mudanca(Assunto::RODADA, $paraRodadaId, Quem::usuario($autorId), fn() => $this->banco->executar('UPDATE voluntario_rodada SET copiada_de_id = ? WHERE rodada_id = ? AND copiada_de_id IS NULL AND rodada_id <> ?', [$deRodadaId, $paraRodadaId, $deRodadaId]));
            return $copiadas;
        });
    }

    /** @return list<array<string, mixed>> */
    public function atividades(int $rodadaId): array
    {
        return $this->banco->linhas('SELECT * FROM voluntario_atividade WHERE rodada_id = ? ORDER BY ordem, atividade_id', [$rodadaId]);
    }

    public function arvore(int $rodadaId): ArvoreAtividades
    {
        return new ArvoreAtividades(array_column($this->atividades($rodadaId), 'parent_id', 'atividade_id'));
    }

    /** @throws Recusado NAO_EXISTE */
    public function idDaRodada(string $campanha, string $rodada): int
    {
        return (int) ($this->banco->valor(
            'SELECT r.rodada_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ? AND r.codigo = ?',
            [$campanha, $rodada]
        ) ?? throw new Recusado(Recusado::NAO_EXISTE, "Não existe a rodada \"$rodada\" na campanha \"$campanha\"."));
    }

    /** @return array<string, mixed> the round's row, with its campaign's programa_id */
    public function rodada(int $rodadaId, bool $travar = false): array
    {
        return $this->banco->linha(
            'SELECT r.*, c.programa_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = ?' . ($travar ? ' FOR UPDATE' : ''),
            [$rodadaId]
        ) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Rodada não encontrada.');
    }

    /** The round, once this user may manage it. The same words when it does not exist. @return array<string, mixed> */
    private function rodadaDe(int $rodadaId, User $usuario): array
    {
        $programa = $this->banco->valor('SELECT c.programa_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.rodada_id = ?', [$rodadaId]);
        if ($programa === null || !Authorization::can($usuario, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) $programa))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não pode mudar o evento desta rodada, ou ela não existe.');
        }
        return $this->rodada($rodadaId);
    }

    /**
     * Who leads this activity in the round. Replaces who was there.
     *
     * @param int[] $pessoaIds
     */
    public function definirLideres(int $atividadeId, array $pessoaIds, ?int $autorId): void
    {
        $this->banco->transacao(function () use ($atividadeId, $pessoaIds, $autorId): void {
            $tinha = $this->banco->coluna('SELECT pessoa_id FROM voluntario_atividade_lider WHERE atividade_id = ? ORDER BY pessoa_id FOR UPDATE', [$atividadeId]);
            // Whoever stays is not touched: "since when" is in the person's copy of their data.
            foreach (array_diff($tinha, $pessoaIds) as $pessoaId) {
                $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $pessoaId], Quem::usuario($autorId), fn() => $this->banco->executar('DELETE FROM voluntario_atividade_lider WHERE atividade_id = ? AND pessoa_id = ?', [$atividadeId, $pessoaId]));
            }
            foreach (array_diff(array_unique($pessoaIds), $tinha) as $pessoaId) {
                $this->registro->mudanca(Assunto::LIDER, [$atividadeId, $pessoaId], Quem::usuario($autorId), fn() => $this->banco->inserir('voluntario_atividade_lider', ['atividade_id' => $atividadeId, 'pessoa_id' => $pessoaId, 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]));
            }
        });
    }

    /** @return int[] */
    public function lideres(int $atividadeId): array
    {
        $pessoas = new Pessoas($this->banco, $this->relogio);
        $ids = $this->banco->coluna('SELECT pessoa_id FROM voluntario_atividade_lider WHERE atividade_id = ? ORDER BY pessoa_id', [$atividadeId]);
        return array_values(array_unique(array_map(static fn($id) => $pessoas->sobrevivente((int) $id), $ids)));
    }
}
