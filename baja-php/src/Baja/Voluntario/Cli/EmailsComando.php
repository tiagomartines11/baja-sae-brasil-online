<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Pessoa\Recusado;
use Baja\Voluntario\Email\AjustesServico;
use Baja\Voluntario\Email\Carteiro;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Email\CotaDiaria;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Email\Permitidos;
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
            Uso: php scripts/voluntarios-emails.php --enviar [--maximo=100] [--por-minuto=20] [--por-dia=1500] [--sem-espera]
                 php scripts/voluntarios-emails.php --situacao
                 php scripts/voluntarios-emails.php --previa=<e-mail> --programa=<código> [--campanha=<código>]

              --enviar    manda os e-mails que estão na fila, e termina. Só com o serviço
                          email-worker parado: é ele que manda, em segundos
              --por-dia   quantos podem sair em 24 horas, contando os que já saíram. Os 300
                          últimos ficam para os urgentes
              --sem-espera  com --enviar: sem os 30 segundos dos avisos de atividade
              --situacao  diz se o serviço está funcionando e quantos e-mails há em cada
                          situação, sem mandar nada
              --previa    mostra um e-mail como ele chega, com dados inventados. Com --campanha, o texto dela

            TXT;
    }

    protected function opcoes(): array
    {
        return ['enviar' => false, 'maximo' => true, 'por-minuto' => true, 'por-dia' => true, 'sem-espera' => false, 'situacao' => false, 'previa' => true, 'programa' => true, 'campanha' => true];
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
            $this->dizer(self::servico($this->s->estadoEmails->ler()));
            $this->mostrar('Na fila, ao todo:', $this->s->fila->contagem());
            return self::OK;
        }
        if (!isset($o['enviar']) || preg_grep('/^\d{1,5}$/', [$o['maximo'] ?? '100', $o['por-minuto'] ?? '20', $o['por-dia'] ?? '1'], PREG_GREP_INVERT) !== []) {
            $this->dizer($this->uso());
            return self::USO;
        }
        if (Permitidos::ninguem()) { // Sending would mark every message as "bloqueado", and they would never go.
            throw new Recusado(Recusado::ESTADO, 'Ninguém pode receber e-mails deste servidor, porque VOLUNTARIO_EMAIL_PERMITIDOS está vazio no .env. Nada foi enviado, e tudo continua na fila.');
        }
        if (isset($o['sem-espera'])) {
            $this->s->fila->semEspera();
        }
        $porDia = (int) ($o['por-dia'] ?? AjustesServico::POR_DIA);
        $c = $this->s->despacho->enviar($this->carteiro, (int) ($o['maximo'] ?? 100), (int) ($o['por-minuto'] ?? 20), $this->dormir, $porDia);
        if ($c === null) {
            $this->dizer("O serviço email-worker, ou outra execução, já está enviando. Nada a fazer.\n");
            return self::OK;
        }
        $this->mostrar(array_sum($c) === 0 ? 'Nada para enviar.' : 'Nesta execução:', array_filter($c));
        $this->dizer([
            CotaDiaria::ESGOTADA => "Já saíram $porDia em 24 horas, o máximo de um dia: o resto espera na fila.\n",
            CotaDiaria::RESERVA => "Já saíram quase todos os $porDia de um dia: por enquanto, só vão os urgentes.\n",
        ][$this->s->despacho->cota($porDia)] ?? '');
        return $c['falhou'] + $c['incerto'] > 0 || ($c['pendente'] > 0 && $c['enviado'] === 0) ? self::FALHOU : self::OK;
    }

    /** @param array{situacao: string, desde: ?string} $estado */
    private static function servico(array $estado): string
    {
        $desde = $estado['desde'] === null ? '' : ' desde ' . date('d/m/Y H:i', strtotime($estado['desde']));
        return match ($estado['situacao']) {
            EstadoServico::FUNCIONANDO => "Serviço de e-mails: funcionando.\n",
            EstadoServico::NINGUEM => "Serviço de e-mails: NADA SAI. Ninguém pode receber, porque VOLUNTARIO_EMAIL_PERMITIDOS está vazio no .env. Tudo espera na fila.\n",
            EstadoServico::RECUSADO => "Serviço de e-mails: funcionando, mas o servidor de e-mail recusa tudo$desde.\n",
            EstadoServico::LIMITE_DO_DIA => "Serviço de e-mails: funcionando, mas o limite do dia foi atingido$desde. O resto espera, e vai sozinho.\n",
            EstadoServico::SO_URGENTES => "Serviço de e-mails: funcionando, mas só com os urgentes$desde, porque o limite do dia está perto. O resto espera, e vai sozinho.\n",
            default => 'Serviço de e-mails: PARADO' . ($desde === '' ? ' (nunca foi ligado aqui)' : $desde) . ".\n",
        };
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
