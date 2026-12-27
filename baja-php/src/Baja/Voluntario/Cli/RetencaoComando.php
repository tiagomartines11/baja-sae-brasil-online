<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Voluntario\Retencao;

/** scripts/voluntarios-retencao.php, minus the wiring. */
final class RetencaoComando extends Comando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-retencao.php [--gravar]

              Apaga o que passou do prazo de cada tipo de dado (docs/voluntarios.md).
              Sem --gravar é uma simulação. Um tipo sem prazo definido nunca é apagado,
              menos "sem_lugar": as respostas sensíveis de quem ficou sem lugar saem
              sempre no dia seguinte ao fim da rodada.

            TXT;
    }

    protected function opcoes(): array
    {
        return ['gravar' => false];
    }

    protected function aoFalhar(): string
    {
        return 'Os tipos já listados foram tratados; os outros, não.';
    }

    protected function executar(array $o): int
    {
        $resultado = $this->s->retencao->aplicar(isset($o['gravar']));
        $this->dizer(isset($o['gravar']) ? "APAGADO.\n" : "SIMULAÇÃO: nada foi apagado.\n");
        foreach ($resultado as $tipo => $r) {
            $this->dizer(sprintf("  %-20s %6d linhas   %s\n", $tipo, $r['linhas'], match (true) {
                $tipo === Retencao::SEM_LUGAR => 'quem ficou sem lugar: no dia seguinte ao fim da rodada',
                $r['dias'] === null => 'sem prazo definido: tudo fica',
                default => "prazo de {$r['dias']} dias",
            }));
        }
        return self::OK;
    }
}
