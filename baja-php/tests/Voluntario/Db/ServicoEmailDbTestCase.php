<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Voluntario\Email\AjustesServico;
use Baja\Voluntario\Email\Carteiro;
use Baja\Voluntario\Email\Expedidor;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Email\SinalDeVida;

/**
 * What the tests of the e-mail service share: a clock that they move, and
 * short words to fill the queue and to look at it.
 *
 * HOW TIME PASSES HERE. Nobody waits. The service asks to sleep two seconds,
 * and the test answers at once, after moving the clock two seconds. So
 * servico(60) is a whole minute of the service, and takes no time. What
 * should happen in the middle of it is said before, with aos():
 *
 *     $this->aos(20, fn() => ...);     when 20 seconds have passed, HR does this
 *     $this->servico(60);              the service works for one minute
 */
abstract class ServicoEmailDbTestCase extends AlocacaoDbTestCase
{
    /** Seconds since the beginning of the test. */
    protected float $segundos = 0.0;
    /** @var array<int, callable> second => what happens then */
    protected array $planos = [];
    /** @var list<array{0: float, 1: string}> when each e-mail went, and to whom */
    protected array $saidas = [];
    /** Whoever carries the messages, when it is not the $carteiro of the other tests. */
    protected ?Carteiro $correio = null;
    /** @var string[] what the service wrote in its log */
    protected array $anotado = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['SMTP_HOST' => 'nenhum.invalid', 'SMTP_PORT' => '25', 'SMTP_FROM_EMAIL' => 'teste@exemplo.invalid', 'VOLUNTARIO_EMAIL_POR_MINUTO' => '60', 'VOLUNTARIO_EMAIL_POR_DIA' => null] as $nome => $valor) {
            $this->ambiente($nome, $valor);
        }
        $this->carteiro->durante = function (): void {
            $this->saidas[] = [$this->segundos, strtok(end($this->carteiro->enviados)['para'], '@')];
        };
    }

    protected function comLugar(array $quem): array
    {
        $gente = parent::comLugar($quem);
        $this->saidas = []; // What they got on the way there.
        return $gente;
    }

    protected function aos(int $segundo, callable $acontece): void
    {
        $this->planos[$segundo] = $acontece;
    }

    protected function passar(float $segundos): void
    {
        $inicio = $this->clock->now()->modify('-' . (int) floor($this->segundos) . ' seconds');
        $this->segundos += $segundos;
        $this->clock->moveTo($inicio->modify('+' . (int) floor($this->segundos) . ' seconds')->format('Y-m-d H:i:s'));
        foreach ($this->planos as $segundo => $acontece) {
            if ($segundo <= $this->segundos) {
                unset($this->planos[$segundo]);
                $acontece();
            }
        }
    }

    protected function novoServico(): Expedidor
    {
        $anotar = function (string $linha): void {
            $this->anotado[] = $linha;
        };
        return new Expedidor(
            $this->s->despacho, $this->s->estadoEmails, $this->s->fila, $this->correio ?? $this->carteiro, AjustesServico::doAmbiente(), new SinalDeVida('', $anotar), $anotar,
            tempo: fn(): float => $this->segundos,
            dormir: fn(float $s) => $this->passar($s),
        );
    }

    /** The service works for this long. */
    protected function servico(int $segundos): void
    {
        $this->novoServico()->rodar($segundos);
    }

    /** Somebody the program knows, with an address: ana@exemplo.invalid. */
    protected function conhecida(string $nome): int
    {
        $id = $this->pessoa("$nome Teste");
        $this->s->pessoas->adicionarEmail($id, mb_strtolower($nome) . '@exemplo.invalid');
        return $id;
    }

    /** Puts one message in the queue, to a new person with this name. */
    protected function naFila(string $modelo, string $nome): void
    {
        $this->s->fila->colocar("teste:$nome", $modelo, 'ZZEXEMPLO', $this->conhecida($nome), ['campanha_id' => $this->campanha]);
    }

    protected function convites(int $quantos): void
    {
        for ($i = 1; $i <= $quantos; $i++) {
            $this->naFila(Modelos::CONVITE, "Convidada$i");
        }
    }

    protected function estadoDe(string $nome): string
    {
        return (string) $this->banco->valor("SELECT CONCAT(estado, COALESCE(CONCAT(' ', erro), '')) FROM voluntario_email WHERE chave = ?", ["teste:$nome"]);
    }

    /** @return string[] who got something, in order */
    protected function quem(): array
    {
        return array_column($this->saidas, 1);
    }
}
