<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Voluntario\Retencao;
use RuntimeException;

/** scripts/voluntarios-retencao.php, minus the wiring. */
final class RetencaoComando extends Comando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-retencao.php [--gravar] [--conferi-as-fotos]

              Apaga o que passou do prazo de cada tipo de dado (docs/voluntarios.md).
              Sem --gravar é uma simulação. Um tipo sem prazo definido nunca é apagado,
              menos "sem_lugar": as respostas sensíveis de quem ficou sem lugar saem
              sempre no dia seguinte ao fim da rodada.

              Apaga também os arquivos de foto que não são de ninguém. Se forem muitos, para e avisa:
              o banco ou a pasta das fotos podem ser os errados.

              --conferi-as-fotos  apaga mesmo que sejam muitos, e esquece as fotos cujo arquivo se perdeu,
                                  para pedir outra. Só depois de ler "Photos" em docs/voluntarios.md

            TXT;
    }

    protected function opcoes(): array
    {
        return ['gravar' => false, 'conferi-as-fotos' => false];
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
        if (isset($o['gravar']) && $resultado['pessoa']['linhas'] > 0) {
            $this->dizer("\nCadastros inteiros foram apagados. Registre-os no erasure log, ou um backup restaurado os traria de volta:\n  php scripts/pessoa-excluir.php --pendentes\n");
        }
        return $this->fotos(isset($o['gravar']), isset($o['conferi-as-fotos']));
    }

    private function fotos(bool $gravar, bool $conferi): int
    {
        try {
            $f = $this->s->fotos->limpar($gravar, $conferi);
        } catch (RuntimeException $e) {
            $this->dizer("\nATENÇÃO: não deu para conferir os arquivos das fotos. {$e->getMessage()}\n");
            return self::FALHOU;
        }
        $this->dizer(sprintf("\n  %-20s %6d fotos    arquivos que não são de ninguém\n", 'fotos_sem_dono', $f['sem_dono']));
        if ($f['parou']) {
            $this->dizer("ATENÇÃO: são muitas, e nenhuma foi apagada. O banco ou a pasta das fotos podem ser os errados. Veja \"Photos\" em docs/voluntarios.md.\n");
        }
        if ($f['perdidas'] > 0) {
            $this->dizer("ATENÇÃO: {$f['perdidas']} foto(s) sem o arquivo. " . ($conferi ? ($gravar ? 'Esquecidas: vamos pedir outra.' : 'Com --gravar serão esquecidas, para pedir outra.') : 'Veja "Photos" em docs/voluntarios.md.') . "\n");
        }
        return $f['parou'] || ($f['perdidas'] > 0 && !$conferi) ? self::FALHOU : self::OK;
    }
}
