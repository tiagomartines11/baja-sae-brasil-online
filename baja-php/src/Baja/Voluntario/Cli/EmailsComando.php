<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Email\Carteiro;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Servicos;

/** scripts/voluntarios-emails.php, minus the wiring. */
final class EmailsComando extends Comando
{
    /** @var callable(float): void */
    private $dormir;

    /** @param callable(float): void|null $dormir for tests, which do not wait */
    public function __construct(Servicos $s, callable $saida, private Carteiro $carteiro = new CarteiroSmtp(), ?callable $dormir = null)
    {
        parent::__construct($s, $saida);
        $this->dormir = $dormir ?? static fn(float $segundos) => usleep((int) ($segundos * 1_000_000));
    }

    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-emails.php --enviar [--maximo=100] [--por-minuto=20]
                 php scripts/voluntarios-emails.php --situacao
                 php scripts/voluntarios-emails.php --previa=<e-mail> --programa=<código> [--campanha=<código>]

              --enviar    manda os e-mails que estão na fila (comando agendado)
              --situacao  mostra quantos há em cada situação, sem mandar nada
              --previa    mostra um e-mail como ele chega, com dados inventados. Com --campanha, o texto dela

            TXT;
    }

    protected function opcoes(): array
    {
        return ['enviar' => false, 'maximo' => true, 'por-minuto' => true, 'situacao' => false, 'previa' => true, 'programa' => true, 'campanha' => true];
    }

    protected function aoFalhar(): string
    {
        return 'O que já foi enviado está anotado e não vai de novo.';
    }

    protected function executar(array $o): int
    {
        if (isset($o['previa'], $o['programa'])) {
            $email = in_array($o['previa'], Modelos::codigos(), true) ? $this->s->modelos->previa($o['programa'], $o['previa'], isset($o['campanha']) ? $this->s->campanhas->id($o['campanha']) : null)
                : throw new Recusado(Recusado::NAO_EXISTE, 'Os e-mails que existem: ' . implode(', ', Modelos::codigos()) . '.');
            $de = $this->s->modelos->remetente($o['programa']);
            $this->dizer("De: {$de['nome']}\nResponder a: {$de['responder_a']}\nAssunto: {$email['assunto']}\n\n{$email['corpo']}\n");
            return self::OK;
        }
        if (isset($o['situacao'])) {
            $this->mostrar('Na fila, ao todo:', $this->s->fila->contagem());
            return self::OK;
        }
        if (!isset($o['enviar']) || preg_grep('/^\d{1,5}$/', [$o['maximo'] ?? '100', $o['por-minuto'] ?? '20'], PREG_GREP_INVERT) !== []) {
            $this->dizer($this->uso());
            return self::USO;
        }
        $c = $this->s->fila->enviar($this->carteiro, (int) ($o['maximo'] ?? 100), (int) ($o['por-minuto'] ?? 20), $this->dormir);
        if ($c === null) {
            $this->dizer("Outra execução ainda está enviando. Nada a fazer.\n");
            return self::OK;
        }
        $this->mostrar(array_sum($c) === 0 ? 'Nada para enviar.' : 'Nesta execução:', array_filter($c));
        return $c['falhou'] + $c['incerto'] > 0 || ($c['pendente'] > 0 && $c['enviado'] === 0) ? self::FALHOU : self::OK;
    }

    private function mostrar(string $titulo, array $contagem): void
    {
        $nomes = [
            'pendente' => 'esperando (de novo, se foi recusado)', 'enviando' => 'saindo agora', 'enviado' => 'enviado', 'incerto' => 'pode ter ido: confira, não vai de novo',
            'falhou' => 'não foi, e não vai mais', 'bloqueado' => 'fora da lista deste servidor', 'cancelado' => 'não fazia mais sentido',
        ];
        $this->dizer("$titulo\n");
        foreach ($contagem as $estado => $quantos) {
            $this->dizer(sprintf("  %-10s %5d   %s\n", $estado, $quantos, $nomes[$estado]));
        }
    }
}
