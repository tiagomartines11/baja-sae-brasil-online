<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\ExclusaoPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;

/**
 * Deleting what is no longer needed (BAJAAPP-119).
 *
 *     sigilosas   sensitive answers (diet), so many days after the round ends
 *     sigilosas_guardadas   what the person asked to keep for the next event,
 *                 after they last answered. No period: nothing is kept
 *     logistica   the answers of the items (shirt, hotel), and what people wrote when
 *                 they answered about their activities, after the round ends
 *     inscricao   the answers of the sign-up form, days and preferences, after
 *                 the last round of the campaign ends; and a registration left as a
 *                 draft, after it was last saved
 *     selecao     what each run of the selection copied and decided about each
 *                 person, and the requests of chiefs, after the campaign's last
 *                 round ends. The runs themselves stay: rules, demand, who approved
 *     pessoa      the whole record of somebody who has done nothing since. See
 *                 pessoasInativas()
 *     mensagens   the record of e-mails sent and one-time links, after they were made
 *
 *     fotos       the photo, after the last thing the person did here (Fotos::tirarVencidas())
 *     registro    which fields of a person changed, and who changed them (Registro),
 *                 after each change. The changes of settings stay
 *
 *     sem_lugar   sensitive answers of people without a place, from the day after
 *                 the round's last day, when nobody can call them any more. This one has
 *                 no period to set (SigilosasPorLugar)
 *
 * HOW LONG is SAE's decision, so there is no number in the code. A kind with
 * no number is kept, and the command says so.
 *
 * NOT DELETED: that the person signed up and how it ended, their history,
 * and what they accepted and when. Only "pessoa" takes these, with everything
 * else about the person.
 */
final class Retencao
{
    /** Always applied. */
    public const SEM_LUGAR = 'sem_lugar';
    public const TIPOS = ['sigilosas', SigilosasGuardadas::RETENCAO, 'logistica', 'inscricao', 'selecao', 'mensagens', 'fotos', 'registro', 'pessoa'];

    public function __construct(private Banco $banco, private Clock $relogio, private SigilosasPorLugar $sigilosas, private Fotos $fotos, private ExclusaoPessoa $exclusao, private Registro $registro)
    {
    }

    public function definir(string $tipo, int $dias, ?int $autorId): void
    {
        if (!in_array($tipo, self::TIPOS, true) || $dias < 1 || $dias > 36500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Retenção: os tipos são ' . implode(', ', self::TIPOS) . ', com 1 dia ou mais.');
        }
        $this->registro->mudanca(Assunto::RETENCAO, $tipo, Quem::usuario($autorId), fn() => $this->banco->executar(
            'INSERT INTO voluntario_retencao (tipo, dias, autor_id, atualizado_em) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE autor_id = IF(dias = VALUES(dias), autor_id, VALUES(autor_id)),
             atualizado_em = IF(dias = VALUES(dias), atualizado_em, VALUES(atualizado_em)), dias = VALUES(dias)',
            [$tipo, $dias, $autorId, $this->relogio->now()->format('Y-m-d H:i:s')]
        ));
    }

    /**
     * @param bool $gravar false only counts
     * @return array<string, array{dias: int|null, linhas: int}> by kind; dias null: no period set, nothing deleted; except SEM_LUGAR, which has none and is always deleted
     */
    public function aplicar(bool $gravar): array
    {
        $dias = array_column($this->banco->linhas('SELECT tipo, dias FROM voluntario_retencao'), 'dias', 'tipo');
        $resultado = [];
        foreach ([self::SEM_LUGAR, ...self::TIPOS] as $tipo) {
            $resultado[$tipo] = ['dias' => null, 'linhas' => 0];
            $arquivos = [];
            if (isset($dias[$tipo]) || $tipo === self::SEM_LUGAR) {
                $limite = $this->relogio->now()->modify('-' . (int) ($dias[$tipo] ?? 0) . ' days');
                // Counting is doing it and going back, so the two can never disagree.
                $this->banco->con->beginTransaction();
                try {
                    $linhas = $this->registro->feito('retencao.aplicar', Quem::sistema(), function () use ($tipo, $limite, &$arquivos): int {
                        return match ($tipo) {
                            self::SEM_LUGAR => $this->sigilosas->doDia(),
                            'sigilosas' => $this->sigilosasDoEvento($limite->format('Y-m-d')),
                            SigilosasGuardadas::RETENCAO => $this->banco->executar('DELETE FROM voluntario_sigilosa_guardada WHERE criado_em < ?', [$limite->format('Y-m-d H:i:s')]),
                            'logistica' => $this->logistica($limite->format('Y-m-d')),
                            'inscricao' => $this->inscricao($limite->format('Y-m-d')),
                            'selecao' => $this->selecao($limite->format('Y-m-d')),
                            'pessoa' => $this->pessoasInativas($limite->format('Y-m-d H:i:s'), $arquivos),
                            'mensagens' => $this->mensagens($limite->format('Y-m-d H:i:s')),
                            'fotos' => count($arquivos = $this->fotos->tirarVencidas($limite->format('Y-m-d H:i:s'))),
                            // Only the rows about a person. The ones about settings stay.
                            'registro' => $this->banco->executar('DELETE FROM voluntario_registro WHERE pessoa_id IS NOT NULL AND criado_em < ?', [$limite->format('Y-m-d H:i:s')]),
                        };
                    }, static fn(int $linhas): array => $linhas === 0 ? [] : [['alvo' => $tipo, 'depois' => ['linhas' => $linhas]]]);
                    $gravar ? $this->banco->con->commit() : $this->banco->con->rollBack();
                } catch (\Throwable $e) {
                    $this->banco->con->rollBack();
                    throw $e;
                }
                $this->fotos->apagarArquivos($gravar ? $arquivos : []); // A file does not come back with a rollback, so only now.
                $resultado[$tipo]['linhas'] = $linhas;
                $resultado[$tipo]['dias'] = isset($dias[$tipo]) ? (int) $dias[$tipo] : null;
            }
        }
        return $resultado;
    }

    /** The day each filled in form stops being needed: its round's last day, or the campaign's for the sign-up. */
    private const FIM = 'COALESCE((SELECT r.fim FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) WHERE c.candidatura_id = e.candidatura_id),
        (SELECT MAX(r.fim) FROM voluntario_inscricao i JOIN voluntario_rodada r USING (campanha_id) WHERE i.inscricao_id = e.inscricao_id))';

    private function sigilosasDoEvento(string $antesDe): int
    {
        // Written down in the form, so that "deleted on purpose" is not mistaken for "lost" (Envios).
        $this->banco->executar(
            'UPDATE voluntario_envio e SET e.sensiveis_apagadas_em = ? WHERE e.sensiveis_apagadas_em IS NULL AND ' . self::FIM . ' < ?
             AND EXISTS (SELECT 1 FROM voluntario_pergunta p WHERE p.versao_id = e.versao_id AND p.sensivel = 1)',
            [$this->relogio->now()->format('Y-m-d H:i:s'), $antesDe]
        );
        return $this->banco->executar('DELETE s FROM voluntario_resposta_sigilosa s JOIN voluntario_envio e USING (envio_id) WHERE ' . self::FIM . ' < ?', [$antesDe]);
    }

    private function logistica(string $antesDe): int
    {
        return $this->banco->executar('DELETE e FROM voluntario_envio e WHERE e.item_id IS NOT NULL AND ' . self::FIM . ' < ?', [$antesDe])
            // Which days they were told, and that they confirmed, stay. Why somebody could not come may be about their health.
            + $this->banco->executar('UPDATE voluntario_alocacao_resposta a JOIN voluntario_alocacao_envio v USING (envio_id) JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id)
                SET a.comentario = NULL WHERE a.comentario IS NOT NULL AND r.fim < ?', [$antesDe])
            // And what HR wrote to them, which may answer it.
            + $this->banco->executar('UPDATE voluntario_alocacao_envio v JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_rodada r USING (rodada_id) SET v.mensagem = NULL WHERE v.mensagem IS NOT NULL AND r.fim < ?', [$antesDe]);
    }

    private function inscricao(string $antesDe): int
    {
        $linhas = $this->banco->executar('DELETE e FROM voluntario_envio e WHERE e.item_id IS NULL AND ' . self::FIM . ' < ?', [$antesDe]);
        foreach (['voluntario_disponibilidade', 'voluntario_preferencia'] as $tabela) {
            $linhas += $this->banco->executar(
                "DELETE t FROM $tabela t JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id)
                 JOIN (SELECT campanha_id, MAX(fim) AS fim FROM voluntario_rodada GROUP BY campanha_id) f USING (campanha_id) WHERE f.fim < ?",
                [$antesDe]
            );
        }
        return $linhas;
    }

    private function selecao(string $antesDe): int
    {
        $acabou = 'SELECT r.rodada_id FROM voluntario_rodada r JOIN (SELECT campanha_id, MAX(fim) AS fim FROM voluntario_rodada GROUP BY campanha_id) f USING (campanha_id) WHERE f.fim < ?';
        $linhas = 0;
        foreach (['voluntario_selecao_alteracao', 'voluntario_selecao_candidato'] as $tabela) {
            $linhas += $this->banco->executar("DELETE t FROM $tabela t JOIN voluntario_selecao s USING (selecao_id) WHERE s.rodada_id IN ($acabou)", [$antesDe]);
        }
        return $linhas + $this->banco->executar("DELETE FROM voluntario_pedido_chefe WHERE rodada_id IN ($acabou)", [$antesDe]);
    }

    /**
     * Erases who has not signed up, sent or changed anything, been to a round
     * or been edited by HR since that moment, on any of their joined records.
     * Whoever has a login of the judge area or a seat on a committee stays.
     *
     * It goes through ExclusaoPessoa, like a request from the person, so a
     * restored backup can erase them again.
     *
     * @param array $arquivos gets the photos to delete, once this is saved
     */
    private function pessoasInativas(string $antesDe, array &$arquivos): int
    {
        $codigos = $this->banco->coluna(
            Pessoas::DONO . ", sinais AS (
                SELECT pessoa_id, GREATEST(criado_em, COALESCE(atualizado_em, criado_em)) AS quando FROM pessoa
                UNION ALL SELECT i.pessoa_id, COALESCE(i.enviada_em, i.criado_em) FROM voluntario_inscricao i
                UNION ALL SELECT i.pessoa_id, CONCAT(r.fim, ' 23:59:59') FROM voluntario_inscricao i JOIN voluntario_candidatura c USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
                UNION ALL SELECT i.pessoa_id, m.criado_em FROM voluntario_inscricao i JOIN voluntario_candidatura c USING (inscricao_id) JOIN voluntario_candidatura_mudanca m USING (candidatura_id)
                UNION ALL SELECT k.pessoa_id, COALESCE(k.enviado_em, k.criado_em) FROM voluntario_cadastro k
                UNION ALL SELECT k.pessoa_id, m.criado_em FROM voluntario_cadastro k JOIN voluntario_cadastro_mudanca m USING (cadastro_id)
                UNION ALL SELECT i.pessoa_id, e.atualizado_em FROM voluntario_inscricao i JOIN voluntario_envio e USING (inscricao_id)
                UNION ALL SELECT h.pessoa_id, CONCAT(h.ano, '-12-31 23:59:59') FROM voluntario_historico h WHERE h.ano IS NOT NULL
                UNION ALL SELECT pessoa_id, criado_em FROM voluntario_historico
                UNION ALL SELECT pessoa_id, criado_em FROM voluntario_aceite
                UNION ALL SELECT pessoa_id, enviada_em FROM pessoa_foto
                UNION ALL SELECT pessoa_id, criado_em FROM pessoa_cargo
                UNION ALL SELECT pessoa_id, criado_em FROM pessoa_credencial
                UNION ALL SELECT pessoa_id, criado_em FROM pessoa_conta_mudanca
             ) SELECT p.codigo FROM dono d JOIN pessoa p ON p.pessoa_id = d.raiz JOIN pessoa q ON q.pessoa_id = d.pessoa_id JOIN sinais s ON s.pessoa_id = d.pessoa_id
               LEFT JOIN pessoa_comite o ON o.pessoa_id = d.pessoa_id AND (o.fim IS NULL OR o.fim >= ?)
             GROUP BY p.pessoa_id, p.codigo HAVING MAX(s.quando) < ? AND MAX(q.user_id) IS NULL AND MAX(o.pessoa_comite_id) IS NULL ORDER BY p.pessoa_id",
            [$this->relogio->now()->format('Y-m-d'), $antesDe]
        );
        $linhas = 0;
        foreach ($codigos as $codigo) {
            [$codigosDela, $fotos] = $this->exclusao->excluirSemOsArquivos($codigo, 'retencao-' . $this->relogio->now()->format('Y-m-d'), null);
            $linhas += count($codigosDela);
            $arquivos = [...$arquivos, ...$fotos];
        }
        return $linhas;
    }

    private function mensagens(string $antesDe): int
    {
        return $this->banco->executar("DELETE FROM voluntario_email WHERE estado NOT IN ('pendente', 'enviando') AND criado_em < ?", [$antesDe])
            + $this->banco->executar('DELETE FROM pessoa_link WHERE criado_em < ? AND expira_em < ?', [$antesDe, $this->relogio->now()->format('Y-m-d H:i:s')]);
    }
}
