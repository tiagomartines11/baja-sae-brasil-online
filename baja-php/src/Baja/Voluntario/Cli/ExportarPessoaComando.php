<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Pessoa\ExportacaoPessoa;
use Baja\Voluntario\ArquivoPessoal;
use Baja\Voluntario\Servicos;
use Throwable;

/** scripts/pessoa-exportar.php, minus the wiring. */
final class ExportarPessoaComando extends PessoaComando
{
    public function __construct(Servicos $s, callable $saida, callable $perguntar, private string $pastaDoProjeto)
    {
        parent::__construct($s, $saida, $perguntar);
    }

    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/pessoa-exportar.php --pedido=<referência> --autor=<usuário> --arquivo=<html novo> [--com-anotacoes]

              Faz uma cópia de tudo o que o sistema de voluntários guarda sobre uma pessoa, para entregar a ela.
              Pergunta quem: CPF, e-mail ou código. Não muda nada, mas anota a leitura do CPF e dos dados sensíveis.

              --pedido    a referência do pedido, sem dados da pessoa (ex.: LGPD-2027-003)
              --autor     seu usuário, com voluntario.manage, voluntario.read_cpf e voluntario.read_sensitive
                          em todos os programas
              --arquivo   a página a criar: um arquivo novo, fora da pasta do projeto, que só você consegue ler.
                          TEM DADOS PESSOAIS: apague depois de entregar
              --com-anotacoes  também o que o RH escreveu para uso interno (o motivo de uma recusa, de uma
                          situação, de uma avaliação). Sem isto, a cópia só diz que a anotação existe

            TXT;
    }

    protected function opcoes(): array
    {
        return ['pedido' => true, 'autor' => true, 'arquivo' => true, 'com-anotacoes' => false];
    }

    protected function aoFalhar(): string
    {
        return 'Nenhum arquivo ficou.';
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['pedido', 'autor', 'arquivo'])) {
            return self::USO;
        }
        $autor = $this->autor($o['autor']);
        // Before asking who, so that somebody without permission does not learn whether a person exists.
        ExportacaoPessoa::exigirPermissao($autor);
        $pessoaId = $this->perguntarQuem();
        $this->apresentar($pessoaId);

        // The file first: nothing is read, and logged as read, if there is nowhere to write it.
        $arquivo = ArquivoPessoal::criar($o['arquivo'], $this->pastaDoProjeto);
        try {
            $partes = $this->s->exportacao->montar($pessoaId, $autor, $o['pedido'], isset($o['com-anotacoes']));
            $pagina = ExportacaoPessoa::pagina($partes, $this->s->relogio->now()->format('d/m/Y H:i'));
            if (fwrite($arquivo, $pagina) !== strlen($pagina) || !fclose($arquivo)) {
                throw new \RuntimeException('incomplete file');
            }
        } catch (Throwable $e) {
            unlink($o['arquivo']);
            throw $e;
        }
        $this->dizer(sprintf("\nPRONTO: o arquivo tem %d partes.\n", count($partes)));
        $deFora = ExportacaoPessoa::anotacoesDeFora($partes);
        if ($deFora > 0) {
            $this->dizer("Ficaram de fora $deFora anotação(ões) internas do RH. A cópia diz que elas existem. Para incluir: --com-anotacoes.\n");
        }
        $this->dizer("Não estão nele, confira à mão: certificados, o login na área de juízes e a conta do fórum.\n\n");
        $this->dizer("Antes de entregar, LEIA o arquivo: uma resposta ou anotação pode falar de outra pessoa.\nEntregue só à própria pessoa, e depois apague-o.\n");
        return self::OK;
    }
}
