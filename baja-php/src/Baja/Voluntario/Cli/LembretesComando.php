<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

/** scripts/voluntarios-lembretes.php, minus the wiring. */
final class LembretesComando extends Comando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-lembretes.php [--gravar]

              Põe na fila os lembretes de hoje. Quem manda é voluntarios-emails.php.
              Sem --gravar é uma simulação. Rodar duas vezes não repete lembrete.

            TXT;
    }

    protected function opcoes(): array
    {
        return ['gravar' => false];
    }

    protected function executar(array $o): int
    {
        $con = $this->s->banco->con;
        $con->beginTransaction();
        try {
            $feito = $this->s->lembretes->agendar();
            isset($o['gravar']) ? $con->commit() : $con->rollBack();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        $this->dizer(isset($o['gravar']) ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado.\n");
        $this->dizer(sprintf("  e-mails na fila  %5d\n  itens a lembrar  %5d\n", $feito['pessoas'], $feito['itens']));
        return self::OK;
    }
}
