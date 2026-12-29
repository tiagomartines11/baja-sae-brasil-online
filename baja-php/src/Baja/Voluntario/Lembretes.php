<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Rbac\Clock;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use DateTimeImmutable;

/**
 * Reminders of what selected people still have to do (BAJAAPP-119). One
 * scheduled command calls agendar() once a day.
 *
 * An item with a deadline on the 20th and "7,3,1" is reminded on the 13th,
 * the 17th and the 19th. If the command did not run on the 13th, the reminder
 * goes on the 14th. Somebody selected on the 18th gets one e-mail, not two
 * late ones. Every item of one person goes in the same e-mail.
 *
 * voluntario_lembrete remembers which reminders were already used up, so
 * running twice sends nothing twice. Just before sending, Mensagens looks
 * again: whoever answered in the meantime gets nothing.
 */
final class Lembretes
{
    public function __construct(private Banco $banco, private Clock $relogio, private Itens $itens, private Fila $fila)
    {
    }

    /** @return array{pessoas: int, itens: int} e-mails put in the queue, and items they are about */
    public function agendar(): array
    {
        $agora = $this->relogio->now();
        $rodadas = $this->banco->linhas(
            "SELECT DISTINCT r.rodada_id, r.campanha_id, c.programa_id FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) JOIN voluntario_campanha c USING (campanha_id)
             WHERE i.ativo = 1 AND i.lembretes IS NOT NULL AND r.resultado_publicado_em IS NOT NULL ORDER BY r.rodada_id"
        );
        $feito = ['pessoas' => 0, 'itens' => 0];
        foreach ($rodadas as $r) {
            $pessoas = $this->itens->comLugar((int) $r['rodada_id']);
            $listas = $this->itens->listas(array_column($pessoas, 'candidatura_id'));
            foreach ($pessoas as $c) {
                $pendentes = array_filter($listas[$c['candidatura_id']] ?? [], Itens::daParaLembrar(...));
                if ($pendentes === []) {
                    continue;
                }
                // Marking a reminder as used and queueing its e-mail go together, or not at all.
                [$mensagens, $itens] = $this->banco->transacao(function () use ($r, $c, $pendentes, $agora): array {
                    $novos = 0;
                    foreach ($pendentes as $item) {
                        $novos += $this->gastar($item, (int) $c['candidatura_id'], $agora) ? 1 : 0;
                    }
                    if ($novos === 0) {
                        return [0, 0];
                    }
                    if ($this->fila->temPendente(Modelos::LEMBRETE, (int) $c['pessoa_id'], (int) $r['campanha_id'])) {
                        return [0, $novos]; // From another round, just now. Its text is written on sending, with everything.
                    }
                    $chave = "lembrete:{$r['campanha_id']}:{$c['pessoa_id']}:" . $agora->format('YmdHis');
                    $colocou = $this->fila->colocar($chave, Modelos::LEMBRETE, (string) $r['programa_id'], (int) $c['pessoa_id'], ['campanha_id' => (int) $r['campanha_id'], 'candidatura_id' => (int) $c['candidatura_id']]);
                    return [(int) $colocou, $novos];
                });
                $feito['pessoas'] += $mensagens;
                $feito['itens'] += $itens;
            }
        }
        return $feito;
    }

    /** Uses up every reminder of this item that is due. True when there was a new one. */
    private function gastar(array $item, int $candidaturaId, DateTimeImmutable $agora): bool
    {
        $prazo = substr($item['prazo'], 0, 10);
        $faltam = (int) $agora->setTime(0, 0)->diff(new DateTimeImmutable($prazo, $agora->getTimezone()))->format('%r%a');
        $novo = false;
        foreach (explode(',', $item['lembretes']) as $dias) {
            if ($faltam <= (int) $dias) {
                $novo = $this->banco->executar(
                    'INSERT INTO voluntario_lembrete (item_id, candidatura_id, prazo, dias, criado_em) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE dias = dias',
                    [$item['item_id'], $candidaturaId, $prazo, (int) $dias, $agora->format('Y-m-d H:i:s')]
                ) === 1 || $novo;
            }
        }
        return $novo;
    }
}
