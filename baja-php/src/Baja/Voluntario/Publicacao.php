<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Selecao\Selecoes;

/**
 * Publishing the result of a round (BAJAAPP-119). Before it, the people of
 * the round read "Inscrito", and have no items and no reminders. Done once,
 * and there is no way back: people will have read it. Who is called from the
 * waitlist later sees it at once.
 *
 * IT SENDS THE E-MAILS. The selected get one that says so. Everybody else
 * still in the round gets one that only says that the result is out: nobody
 * reads a refusal in an e-mail. Whoever left gets nothing. A round that is
 * already over (an imported one) sends none.
 *
 * The selected are asked to confirm on their page. The button there is the
 * round's item of type "confirmacao": without one, nothing is published.
 *
 * If the round ever had a run of the selection, it needs an approved one, and
 * nothing it read may have changed since (Selecoes::paraPublicar).
 */
final class Publicacao
{
    /** No page adds an item: it comes from the campaign's file (CadastroBase). */
    public const FALTA_CONFIRMACAO = 'Falta na rodada o item de confirmar presença: o e-mail do resultado pede que a pessoa confirme na página dela, e sem o item não há botão. '
        . 'Peça a quem cuida do sistema para pôr na rodada, no arquivo da campanha, um item ativo do tipo "confirmacao", e carregar o arquivo de novo.';

    public function __construct(private Banco $banco, private Clock $relogio, private Selecoes $selecoes, private Candidaturas $candidaturas, private Fila $fila, private SigilosasPorLugar $sigilosas, private Registro $registro)
    {
    }

    /**
     * @throws Recusado SEM_PERMISSAO without voluntario.approve; ESTADO when it was already published, when nobody has a place yet, when they would have nowhere to confirm it, or when the approval of the
     *         selection no longer counts; NAO_EXISTE when the text of an e-mail is missing
     */
    public function publicar(int $rodadaId, User $autor): void
    {
        $this->banco->transacao(function () use ($rodadaId, $autor): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, Permission::VOLUNTARIO_APPROVE, travar: true);
            $impede = $this->impede($r);
            if ($impede !== null) {
                throw new Recusado(Recusado::ESTADO, $impede);
            }
            // Whoever no selection decided about is on the waitlist from now on, and the record says since when.
            $sem = array_filter($this->pessoasDa($rodadaId), static fn(array $p) => self::semResultado($p['estado']));
            $this->candidaturas->aplicarSelecao(array_fill_keys(array_column($sem, 'candidatura_id'), EstadoCandidatura::LISTA_DE_ESPERA), 'Publicação do resultado, sem ter passado por uma seleção', $autor->getUserId());
            $this->registro->mudanca(Assunto::RODADA, $rodadaId, Quem::usuario($autor->getUserId()), fn() => $this->banco->executar(
                'UPDATE voluntario_rodada SET resultado_publicado_em = ?, resultado_publicado_por = ? WHERE rodada_id = ?',
                [$this->relogio->now()->format('Y-m-d H:i:s'), $autor->getUserId(), $rodadaId]
            ));
            $this->sigilosas->publicou((int) $r['campanha_id']); // After the lines above: only now has everybody their final state.
            if (self::mandaEmails($r, $this->relogio->now()->format('Y-m-d'))) {
                $this->avisar($r);
            }
        });
    }

    /**
     * What publishing would do, for HR to read before pressing the button.
     *
     * @return array{selecionados: int, lista_de_espera: int, nao_elegiveis: int, recusados: int, sem_resultado: int, impede: ?string}
     *         sem_resultado: signed up after the selection, or never went through one. They will be on the waitlist. impede: why it cannot be published now, in words
     */
    public function previa(int $rodadaId, User $leitor): array
    {
        $r = AcessoRodada::exigir($this->banco, $rodadaId, $leitor, Permission::VOLUNTARIO_READ);
        $conta = ['selecionados' => 0, 'lista_de_espera' => 0, 'nao_elegiveis' => 0, 'recusados' => 0, 'sem_resultado' => 0];
        foreach ($this->pessoasDa($rodadaId) as $p) {
            $conta[match (true) {
                in_array($p['estado'], EstadoCandidatura::COM_LUGAR, true) => 'selecionados',
                $p['estado'] === EstadoCandidatura::RECUSADO => 'recusados',
                $p['estado'] === EstadoCandidatura::NAO_ELEGIVEL => 'nao_elegiveis',
                self::semResultado($p['estado']) => 'sem_resultado',
                default => 'lista_de_espera',
            }]++;
        }
        return $conta + ['impede' => $this->impede($r)];
    }

    /** @return array{em: string, por: ?string}|null when, and the username of who did it; null: not yet */
    public function quando(int $rodadaId): ?array
    {
        return $this->banco->linha(
            'SELECT r.resultado_publicado_em AS em, u.username AS por FROM voluntario_rodada r LEFT JOIN user u ON u.user_id = r.resultado_publicado_por WHERE r.rodada_id = ? AND r.resultado_publicado_em IS NOT NULL',
            [$rodadaId]
        );
    }

    private function impede(array $r): ?string
    {
        if ($r['resultado_publicado_em'] !== null) {
            return 'O resultado desta rodada já foi publicado.';
        }
        $daSelecao = $this->selecoes->paraPublicar($r)['impede'];
        if ($daSelecao !== []) {
            return implode(' ', $daSelecao);
        }
        $comLugar = array_filter($this->pessoasDa((int) $r['rodada_id']), static fn(array $p) => in_array($p['estado'], EstadoCandidatura::COM_LUGAR, true));
        // By mistake, this would tell everybody that they are on the waitlist.
        if ($comLugar === []) {
            return 'Ninguém foi selecionado nesta rodada ainda, então não há resultado para publicar.';
        }
        return self::semConfirmacao($this->banco, $r, $this->relogio->now()->format('Y-m-d')) ? self::FALTA_CONFIRMACAO : null;
    }

    /**
     * Would the selected be asked to confirm with no button to do it?
     * Selecoes::falta() asks too, so that HR learns it before a run.
     */
    public static function semConfirmacao(Banco $banco, array $rodada, string $hoje): bool
    {
        return self::mandaEmails($rodada, $hoje)
            && $banco->valor("SELECT 1 FROM voluntario_item WHERE rodada_id = ? AND tipo = 'confirmacao' AND ativo = 1 LIMIT 1", [$rodada['rodada_id']]) === null;
    }

    /**
     * Is this a result that the person cannot read yet? It is there from the
     * moment HR approves the selection, or refuses somebody. A round that is
     * over is not waiting for anything: old seasons were imported without a date of publication.
     *
     * @param array{resultado_publicado_em: ?string, fim: string} $rodada
     */
    public static function falta(array $rodada, EstadoCandidatura $estado, string $hoje): bool
    {
        return $rodada['resultado_publicado_em'] === null && $rodada['fim'] >= $hoje && !self::semResultado($estado) && $estado !== EstadoCandidatura::DESISTIU;
    }

    /** Not of a round that is already over. */
    private static function mandaEmails(array $rodada, string $hoje): bool
    {
        return $rodada['fim'] >= $hoje;
    }

    private static function semResultado(EstadoCandidatura $estado): bool
    {
        return $estado === EstadoCandidatura::INSCRITO || $estado === EstadoCandidatura::ELEGIVEL;
    }

    private function avisar(array $r): void
    {
        $avisos = [Modelos::RESULTADO_SELECIONADO => [], Modelos::RESULTADO_PUBLICADO => []];
        foreach ($this->pessoasDa((int) $r['rodada_id']) as $p) {
            if ($p['estado']->conclusao() === null) {
                $avisos[in_array($p['estado'], EstadoCandidatura::COM_LUGAR, true) ? Modelos::RESULTADO_SELECIONADO : Modelos::RESULTADO_PUBLICADO]["resultado:{$r['rodada_id']}:{$p['pessoa_id']}"] = $p;
            }
        }
        foreach ($avisos as $modelo => $para) {
            $this->fila->colocarVarios($modelo, (string) $r['programa_id'], (int) $r['campanha_id'], $para);
        }
    }

    /** @return list<array{pessoa_id: int, candidatura_id: int, estado: EstadoCandidatura}> each person once, with the sign-up that counts. Not who left */
    private function pessoasDa(int $rodadaId): array
    {
        return array_map(static fn(array $p) => ['pessoa_id' => (int) $p['raiz'], 'candidatura_id' => (int) $p['candidatura_id'], 'estado' => EstadoCandidatura::from($p['estado'])], $this->banco->linhas(
            Pessoas::DONO . ", minhas AS (
                SELECT d.raiz, c.candidatura_id, c.estado, ROW_NUMBER() OVER (PARTITION BY d.raiz ORDER BY c.estado <> 'recusado', i.enviada_em DESC, c.candidatura_id) AS lugar
                FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) WHERE c.rodada_id = ? AND c.estado <> 'desistiu' AND i.estado = 'enviada'
             ) SELECT raiz, candidatura_id, estado FROM minhas WHERE lugar = 1 ORDER BY raiz",
            [$rodadaId]
        ));
    }
}
