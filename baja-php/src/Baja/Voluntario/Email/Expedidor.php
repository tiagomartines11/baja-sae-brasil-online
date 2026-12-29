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
 * WHEN THE RELAY SAYS THAT THE DAY'S LIMIT WAS REACHED, which may last 24
 * hours, it tries one every 15 minutes. No message loses an attempt. As soon
 * as one is accepted, everything goes on. Our own limit (CotaDiaria) comes
 * first, so this should be rare: something else used the same account.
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

    /** For the monitor and the log. Not when some are left for urgent ones: that is as it should be. */
    private const LIMITES = [
        EstadoServico::LIMITE_DO_SERVIDOR => 'the mail server says that the limit of the day was reached; the messages wait, and go by themselves',
        CotaDiaria::ESGOTADA => 'VOLUNTARIO_EMAIL_POR_DIA was reached; the messages wait, and go by themselves',
    ];

    private bool $parar = false;
    /** What HR was told last: see EstadoServico::estouAqui(). */
    private ?string $limite = null;
    private bool $comAVez = false;
    private int $recusasSeguidas = 0;
    private bool $limiteDoServidor = false;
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
        ['recusando' => $recusando, 'limite' => $this->limiteDoServidor, 'esperar' => $esperar] = $this->estado->retomar();
        $this->recusasSeguidas = $recusando ? Despacho::RELAY_FORA_APOS : 0;
        $this->proximoEnvio = ($this->tempo)() + $esperar;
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
        $fim = $this->despacho->enviarProxima($this->carteiro, $this->ajustes->porDia, $this->limiteDoServidor);
        if ($fim === null) {
            if (($this->recusasSeguidas > 0 || $this->limiteDoServidor) && $this->fila->contagem()['pendente'] === 0) {
                [$this->recusasSeguidas, $this->limiteDoServidor] = [0, false]; // Nothing waits any more, so nothing is being refused.
            }
            return self::OLHAR_A_CADA;
        }
        if ($fim[1] === null) {
            return 0.0; // It made no sense any more, so the relay was not asked.
        }
        $this->recusasSeguidas = Despacho::talvezDoServidor($fim[1]) ? $this->recusasSeguidas + 1 : 0;
        // Only a message that is accepted ends the limit: any other answer says nothing about it.
        $limite = $fim[1] === Entrega::LIMITE_DIARIO || ($this->limiteDoServidor && $fim[1] !== Entrega::ACEITA);
        if ($limite || $this->limiteDoServidor) {
            $this->proximoEstouAqui = 0.0; // Written down at once: the next process goes on from it.
        }
        $this->limiteDoServidor = $limite;
        $pausa = match (true) {
            $this->limiteDoServidor => Despacho::ESPERA_LIMITE * 60.0,
            $this->relayFora() => self::DESCANSO,
            default => 60 / $this->ajustes->porMinuto,
        };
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
            $this->limite = $this->limiteDoServidor ? EstadoServico::LIMITE_DO_SERVIDOR : $this->despacho->cota($this->ajustes->porDia);
            $this->estado->estouAqui($this->relayFora(), $this->limite, $this->limiteDoServidor ? (int) ceil(max(0, $this->proximoEnvio - $agora)) : null);
            $this->proximoEstouAqui = $agora + self::DIZER_QUE_ESTOU_AQUI;
        }
        if ($agora >= $this->proximoSinal) {
            $this->sinal->dar(array_merge($this->ajustes->problemas, array_keys(array_filter([
                'another program is sending the e-mails' => $this->ajustes->problemas === [] && !$this->comAVez,
                self::LIMITES[$this->limite] ?? '' => isset(self::LIMITES[$this->limite]),
                'the mail server refuses every message' => $this->relayFora() && !$this->limiteDoServidor,
            ]))));
            $this->proximoSinal = $agora + self::SINAL_DE_VIDA;
        }
    }
}
