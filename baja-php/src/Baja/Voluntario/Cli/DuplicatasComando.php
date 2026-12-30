<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Model\User;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\ArquivoPessoal;
use Baja\Voluntario\Importacao\Tabela;
use Baja\Voluntario\Servicos;

/**
 * scripts/pessoa-duplicatas.php, minus the wiring.
 *
 * Like the imports: a file with the personal data goes out, comes back with
 * the column "decisao" filled in, and the screen shows only pair numbers and
 * the random codes of the records.
 */
final class DuplicatasComando extends Comando
{
    public function __construct(Servicos $s, callable $saida, private string $pastaDoProjeto)
    {
        parent::__construct($s, $saida);
    }

    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/pessoa-duplicatas.php --autor=<usuário> --detalhes=<csv novo>
                 php scripts/pessoa-duplicatas.php --autor=<usuário> --decisoes=<csv> [--gravar]
                 php scripts/pessoa-duplicatas.php --autor=<usuário> --separar=<código> [--gravar]

              --detalhes   escreve os cadastros que podem ser da mesma pessoa, duas linhas para cada par, num arquivo
                           novo, fora da pasta do projeto, que só você consegue ler. TEM DADOS PESSOAIS: apague depois
              --decisoes   o mesmo arquivo, com a coluna "decisao" preenchida em UMA das duas linhas do par:
                             mesma              é a mesma pessoa, e o cadastro DESTA linha é o que fica
                             mesma-cpf-errado   o mesmo, e o CPF da OUTRA linha está errado e será apagado
                             diferente          são duas pessoas (tanto faz a linha)
                           Um par sem decisão continua na lista. Se uma conta do fórum passaria a ver um cadastro que não era
                           dela, a pessoa confirma antes, por um link que vai para o e-mail daquele cadastro: até lá o par
                           continua na lista, com a data em "espera desde"
              --separar    desfaz uma união: o código do cadastro que tinha sido unido a outro
              --gravar     sem isto é uma simulação, e nada é gravado
              --autor      seu usuário, com voluntario.approve nos programas das duas pessoas (para a lista, basta voluntario.manage)

            TXT;
    }

    protected function opcoes(): array
    {
        return ['autor' => true, 'detalhes' => true, 'decisoes' => true, 'separar' => true, 'gravar' => false];
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['autor'])) {
            return self::USO;
        }
        if (count(array_intersect_key($o, ['detalhes' => 0, 'decisoes' => 0, 'separar' => 0])) !== 1) {
            $this->dizer("Use uma destas: --detalhes, --decisoes ou --separar.\n\n" . $this->uso());
            return self::USO;
        }
        $autor = $this->autor($o['autor']);
        return match (true) {
            isset($o['detalhes']) => $this->listar($o['detalhes'], $autor),
            isset($o['decisoes']) => $this->decidir(self::decisoes($o['decisoes']), $autor, isset($o['gravar'])),
            default => $this->separar($o['separar'], $autor, isset($o['gravar'])),
        };
    }

    private function listar(string $caminho, User $autor): int
    {
        $lista = $this->s->duplicatas->pendentes($autor);
        if ($lista['pares'] === []) {
            $this->dizer("Nenhum par para você decidir.\n");
        } else {
            $linhas = [];
            foreach ($lista['pares'] as $p) {
                foreach ($p['pessoas'] as $pessoaId) {
                    $linhas[] = ['par' => $p['par'], 'decisao' => '', 'sinais' => implode(', ', $p['sinais']), 'espera desde' => $p['espera_desde'] ?? ''] + $this->s->duplicatas->comparar($pessoaId);
                }
            }
            ArquivoPessoal::csv($caminho, $this->pastaDoProjeto, [array_keys($linhas[0]), ...array_map(array_values(...), $linhas)]);
            $this->dizer(sprintf("%d par(es) para decidir. Preencha a coluna \"decisao\" do arquivo e passe-o em --decisoes.\nEle tem dados pessoais: apague-o quando terminar.\n", count($lista['pares'])));
        }
        if ($lista['de_outros'] > 0) {
            $this->dizer(sprintf("Outros %d par(es) têm alguém de um programa que não é seu: quem cuida de todos os programas decide.\n", $lista['de_outros']));
        }
        return self::OK;
    }

    /** @param list<array{par: int, decisao: string, fica: string}> $decisoes */
    private function decidir(array $decisoes, User $autor, bool $gravar): int
    {
        if ($decisoes === []) {
            $this->dizer("Nenhuma decisão no arquivo: a coluna \"decisao\" está vazia.\n");
            return self::OK;
        }
        $resultado = $this->s->duplicatas->decidir($decisoes, $autor, $gravar);
        $this->dizer($gravar ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado.\n");
        foreach ($resultado as $r) {
            $this->dizer(sprintf("  par %d: %s%s\n", $r['par'], $r['feito'] ? '' : 'RECUSADO. ', $r['texto']));
        }
        $recusados = count(array_filter($resultado, static fn(array $r) => !$r['feito']));
        $esperam = count(array_filter($resultado, static fn(array $r) => $r['espera']));
        $this->dizer(sprintf("%d feito(s), %d recusado(s).\n", count($resultado) - $recusados, $recusados));
        if ($esperam > 0) {
            $this->dizer(sprintf("Dos feitos, %d espera(m) a pessoa confirmar pelo link: só então os cadastros se juntam.\n", $esperam));
        }
        return $recusados === 0 ? self::OK : self::FALHOU;
    }

    private function separar(string $codigo, User $autor, bool $gravar): int
    {
        $con = $this->s->banco->con;
        $con->beginTransaction();
        try {
            $this->s->duplicatas->separar($codigo, $autor);
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        $gravar ? $con->commit() : $con->rollBack();
        $this->dizer(($gravar ? "SEPARADO.\n" : "SIMULAÇÃO: nada foi gravado. Este cadastro voltaria a ser de outra pessoa.\n")
            . "O que mudou depois da união não volta sozinho: veja \"Undoing\" em docs/voluntarios.md.\n");
        return self::OK;
    }

    /** @return list<array{par: int, decisao: string, fica: string}> */
    private static function decisoes(string $caminho): array
    {
        $tabela = Tabela::ler($caminho);
        [$par, $decisao, $codigo] = [$tabela->coluna('par'), $tabela->coluna('decisao'), $tabela->coluna('codigo')];
        $decisoes = [];
        foreach ($tabela->linhas as $numero => $celulas) {
            $texto = mb_strtolower(trim($celulas[$decisao] ?? ''));
            if ($texto === '') {
                continue;
            }
            $id = (int) ($celulas[$par] ?? 0);
            if (!in_array($texto, Duplicatas::DECISOES, true)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Linha $numero: a decisão é " . implode(', ', Duplicatas::DECISOES) . ', ou nada.');
            }
            if (isset($decisoes[$id]) && ($texto !== Duplicatas::DIFERENTE || $decisoes[$id]['decisao'] !== $texto)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Linha $numero: o par $id já tem uma decisão. Preencha só a linha do cadastro que fica.");
            }
            // The file puts a ' before what a spreadsheet program would run as a formula.
            $decisoes[$id] = ['par' => $id, 'decisao' => $texto, 'fica' => ltrim(trim($celulas[$codigo] ?? ''), "'")];
        }
        return array_values($decisoes);
    }
}
