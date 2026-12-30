<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\Cadastros;
use Baja\Voluntario\LinhasDemanda;

/**
 * The rules of a round (BAJAAPP-119): versions of a definition, see
 * DefinicaoRegras for what one has. A draft can be tried in a run as often as
 * HR likes, and discarded. A run can only be approved with a PUBLISHED version, which never
 * changes: another wording is another version.
 *
 * Writing needs voluntario.manage, publishing voluntario.approve.
 */
final class Regras
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /**
     * What a formula may use, for the page where rules are written.
     *
     * @return list<array{codigo: string, nome: string, tipo: string, explicacao: string}> codigo: written as $codigo in a formula. tipo: sim_nao, numero or texto
     */
    public function fatos(int $rodadaId, User $leitor): array
    {
        $fatos = $this->conhecidos(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
        return array_map(static fn(string $codigo, array $f) => ['codigo' => $codigo, 'nome' => $f[0], 'tipo' => $f[1], 'explicacao' => $f[2]], array_keys($fatos), $fatos);
    }

    /**
     * @return array{rascunho: ?array{versao_id: int, numero: int, definicao: array, atualizado_em: string}, publicada: ?array{versao_id: int, numero: int, definicao: array, publicada_em: string, por: ?string}}
     *         publicada: the one that applies now
     */
    public function ler(int $rodadaId, User $leitor): array
    {
        AcessoRodada::exigir($this->banco, $rodadaId, $leitor);
        $nova = $this->maisNova($rodadaId);
        $publicada = $this->publicada($rodadaId);
        return [
            'rascunho' => $nova === null || $nova['publicada_em'] !== null ? null : array_intersect_key($nova, ['versao_id' => 0, 'numero' => 0, 'definicao' => 0, 'atualizado_em' => 0]),
            'publicada' => $publicada === null ? null : array_intersect_key($publicada, ['versao_id' => 0, 'numero' => 0, 'definicao' => 0, 'publicada_em' => 0, 'por' => 0]),
        ];
    }

    /**
     * Writes the draft: the one there is, or a new one.
     *
     * @return int versao_id
     * @throws RegrasInvalidas with a message for each block that needs correcting
     */
    public function salvar(int $rodadaId, array $definicao, User $autor): int
    {
        return $this->banco->transacao(function () use ($rodadaId, $definicao, $autor): int {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $definicao = $this->conferir($r, $definicao);
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $json = json_encode($definicao, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $nova = $this->maisNova($rodadaId);
            if ($nova !== null && $nova['publicada_em'] === null) {
                $this->banco->executar('UPDATE voluntario_regra_versao SET definicao = ?, autor_id = ?, atualizado_em = ? WHERE versao_id = ?', [$json, $autor->getUserId(), $agora, $nova['versao_id']]);
                return $nova['versao_id'];
            }
            $numero = 1 + (int) $this->banco->valor('SELECT MAX(numero) FROM voluntario_regra_versao WHERE rodada_id = ?', [$rodadaId]); // A discarded one keeps its number.
            return $this->banco->inserir('voluntario_regra_versao', [
                'rodada_id' => $rodadaId, 'numero' => $numero, 'definicao' => $json, 'autor_id' => $autor->getUserId(), 'criado_em' => $agora, 'atualizado_em' => $agora,
            ]);
        });
    }

    /**
     * What salvar() checks, without saving.
     *
     * @param array<string, mixed> $rodada its row, with programa_id
     * @return array<string, mixed> the definition with every key there
     * @throws RegrasInvalidas
     */
    public function conferir(array $rodada, array $definicao): array
    {
        $definicao = DefinicaoRegras::conferir($definicao, $this->conhecidos($rodada), LinhasDemanda::dias($rodada));
        foreach (array_filter([$definicao['ajustes']['rodada_anterior'], ...($definicao['ajustes']['rodadas_de_relatorio'] ?? [])]) as $qual) {
            [$campanha, $codigo] = explode('/', $qual, 2);
            if ($this->banco->valor('SELECT 1 FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ? AND r.codigo = ?', [$campanha, $codigo]) === null) {
                throw new RegrasInvalidas(['ajustes' => "Não existe a rodada \"$qual\"."]);
            }
        }
        return $definicao;
    }

    /** From now on this version applies, and people may read its public texts. */
    public function publicar(int $versaoId, User $autor): void
    {
        $rodadaId = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_regra_versao WHERE versao_id = ?', [$versaoId]);
        $this->banco->transacao(function () use ($rodadaId, $versaoId, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $this->exigirRascunho($rodadaId, $versaoId);
            $this->banco->executar('UPDATE voluntario_regra_versao SET publicada_em = ?, publicada_por = ? WHERE versao_id = ?', [$this->relogio->now()->format('Y-m-d H:i:s'), $autor->getUserId(), $versaoId]);
        });
    }

    /**
     * Gives up on a draft: the last published version is the one to work on again, or none. What a run said with the draft can be read, and not approved.
     *
     * @throws Recusado ESTADO: it is not a draft any more
     */
    public function descartar(int $versaoId, User $autor): void
    {
        $rodadaId = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_regra_versao WHERE versao_id = ?', [$versaoId]);
        $this->banco->transacao(function () use ($rodadaId, $versaoId, $autor): void {
            AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            $this->exigirRascunho($rodadaId, $versaoId);
            $this->banco->executar('UPDATE voluntario_regra_versao SET descartada_em = ? WHERE versao_id = ?', [$this->relogio->now()->format('Y-m-d H:i:s'), $versaoId]);
        });
    }

    /**
     * The rules that keep somebody out, in plain words, for the sign-up page. No login needed.
     *
     * @return string[] empty while no version is published
     */
    public function publicas(int $rodadaId): array
    {
        return array_values(array_filter(array_column($this->publicada($rodadaId)['definicao']['elegibilidade'] ?? [], 'texto_publico')));
    }

    /** The version HR is working on: the draft, or the last published one. Does not ask who wants it. */
    public function maisNova(int $rodadaId): ?array
    {
        return $this->versao('v.rodada_id = ? AND v.descartada_em IS NULL', [$rodadaId]);
    }

    /** The version that applies. Does not ask who wants it. */
    public function publicada(int $rodadaId): ?array
    {
        return $this->versao('v.rodada_id = ? AND v.publicada_em IS NOT NULL', [$rodadaId]);
    }

    /** What the version that applies says, or a definition with no rule at all. @param array<string, mixed> $rodada its row */
    public function vigente(array $rodada): array
    {
        return $this->publicada((int) $rodada['rodada_id'])['definicao'] ?? DefinicaoRegras::conferir([], [], LinhasDemanda::dias($rodada));
    }

    private function exigirRascunho(int $rodadaId, int $versaoId): void
    {
        $nova = $this->maisNova($rodadaId);
        if ($nova === null || $nova['versao_id'] !== $versaoId || $nova['publicada_em'] !== null) {
            throw new Recusado(Recusado::ESTADO, 'Esta versão das regras já foi publicada ou descartada.');
        }
    }

    /** @return array{versao_id: int, numero: int, definicao: array, publicada_em: ?string, por: ?string, atualizado_em: string}|null */
    private function versao(string $onde, array $valores): ?array
    {
        $v = $this->banco->linha("SELECT v.*, u.username AS por FROM voluntario_regra_versao v LEFT JOIN user u ON u.user_id = v.publicada_por WHERE $onde ORDER BY v.numero DESC LIMIT 1", $valores);
        return $v === null ? null : ['versao_id' => (int) $v['versao_id'], 'numero' => (int) $v['numero'], 'definicao' => json_decode($v['definicao'], true, 32, JSON_THROW_ON_ERROR)] + $v;
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    private function conhecidos(array $rodada): array
    {
        $programas = $this->cadastros->programaEAcima((string) $rodada['programa_id']);
        return Fatos::todos(array_column($this->banco->linhas('SELECT codigo, nome FROM tipo_credencial WHERE programa_id IN (' . Banco::marcas($programas) . ') ORDER BY codigo', $programas), 'nome', 'codigo'));
    }
}
