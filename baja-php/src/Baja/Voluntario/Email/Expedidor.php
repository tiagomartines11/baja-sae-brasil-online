<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Util\Entrega;

/**
 * The service that sends the volunteer e-mails (BAJAAPP-158): looks at the
 * queue every two seconds, and sends the most urgent message that is due.
 * scripts/email-worker.php starts it; docs/voluntarios.md explains how to
 * run it.
 *
 * ONE AT A TIME, CHOSEN AT THE LAST MOMENT. Between two messages it waits
 * what the relay asks for. Only then it chooses, so an urgent message waits
 * for one other at most, and never for a list.
 *
 * WHEN THE RELAY REFUSES three in a row, the problem is the relay. It then
 * tries one message a minute until one goes, instead of using up everybody's
 * attempts.
 *
 * An error of the database ends it. The script starts a new one, with a new
 * connection.
 */
final class Expedidor
{
    private const OLHAR_A_CADA = 2.0;
    private const DESCANSO = 60.0;
    private const DIZER_QUE_ESTOU_AQUI = 10.0;
    private const SINAL_DE_VIDA = 60.0;

    private bool $parar = false;
    private bool $comAVez = false;
    private int $recusasSeguidas = 0;
    /** Moments, in the seconds of $tempo. */
    private float $proximoEnvio = 0.0;
    private float $proximoEstouAqui = 0.0;
    private float $proximoSinal = 0.0;

    /**
     * @param \Closure(string): void $anotar writes a line in the log. Never a name, an address or a text of a message
     * @param \Closure(): float $tempo seconds, from any beginning, that never go back
     * @param \Closure(float): void $dormir waits this many seconds
     */
    public function __construct(
        private Despacho $despacho,
        private EstadoServico $estado,
        private Fila $fila,
        private Carteiro $carteiro,
        private AjustesServico $ajustes,
        private SinalDeVida $sinal,
        private \Closure $anotar,
        private \Closure $tempo,
        private \Closure $dormir,
    ) {
    }

    /** For the signal that asks it to end: it finishes the message that is on its way. */
    public function parar(): void
    {
        $this->parar = true;
    }

    public function rodar(float $segundos): void
    {
        // The one before this may have left with the relay refusing everything.
        $this->recusasSeguidas = $this->estado->ler()['situacao'] === EstadoServico::RECUSADO ? Despacho::RELAY_FORA_APOS : 0;
        $fim = ($this->tempo)() + $segundos;
        try {
            while (!$this->parar && ($this->tempo)() < $fim) {
                $espera = $this->ajustes->problemas === [] && $this->tomarVez() ? $this->umaVolta() : self::OLHAR_A_CADA;
                $this->dizerComoEsta();
                if ($espera > 0 && !$this->parar) {
                    ($this->dormir)($espera);
                }
            }
        } finally {
            if ($this->comAVez) {
                $this->despacho->largarVez();
                $this->comAVez = false;
            }
        }
    }

    /** @return float how many seconds to wait before the next */
    private function umaVolta(): float
    {
        $falta = $this->proximoEnvio - ($this->tempo)();
        if ($falta > 0) {
            return min($falta, self::OLHAR_A_CADA);
        }
        $fim = $this->despacho->enviarProxima($this->carteiro);
        if ($fim === null) {
            if ($this->recusasSeguidas > 0 && $this->fila->contagem()['pendente'] === 0) {
                $this->recusasSeguidas = 0; // Nothing waits any more, so nothing is being refused.
            }
            return self::OLHAR_A_CADA;
        }
        if ($fim[1] === null) {
            return 0.0; // It made no sense any more, so the relay was not asked.
        }
        $this->recusasSeguidas = $fim[1] === Entrega::RECUSADA ? $this->recusasSeguidas + 1 : 0;
        $pausa = $this->relayFora() ? self::DESCANSO : 60 / $this->ajustes->porMinuto;
        $this->proximoEnvio = ($this->tempo)() + $pausa;
        return min($pausa, self::OLHAR_A_CADA);
    }

    private function relayFora(): bool
    {
        return $this->recusasSeguidas >= Despacho::RELAY_FORA_APOS;
    }

    private function tomarVez(): bool
    {
        if (!$this->comAVez) {
            $incertas = $this->despacho->tomarVez();
            $this->comAVez = $incertas !== null;
            if ($incertas > 0) {
                ($this->anotar)("$incertas message(s) were on their way when the last one died: they may have gone, and are not sent again");
            }
        }
        return $this->comAVez;
    }

    /** To HR (the pages read it) and to the monitor. */
    private function dizerComoEsta(): void
    {
        $agora = ($this->tempo)();
        if ($this->ajustes->problemas === [] && $agora >= $this->proximoEstouAqui) {
            $this->estado->estouAqui($this->relayFora());
            $this->proximoEstouAqui = $agora + self::DIZER_QUE_ESTOU_AQUI;
        }
        if ($agora >= $this->proximoSinal) {
            $this->sinal->dar(array_merge($this->ajustes->problemas, array_keys(array_filter([
                'another program is sending the e-mails' => $this->ajustes->problemas === [] && !$this->comAVez,
                'the mail server refuses every message' => $this->relayFora(),
            ]))));
            $this->proximoSinal = $agora + self::SINAL_DE_VIDA;
        }
    }
}
