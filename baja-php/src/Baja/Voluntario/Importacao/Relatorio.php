<?php
declare(strict_types=1);

namespace Baja\Voluntario\Importacao;

use Baja\Voluntario\ArquivoPessoal;

/**
 * What an import did, or would do (BAJAAPP-119).
 *
 * TWO READERS. resumo() goes to the screen, which may be copied to a ticket
 * or kept in a log: counts and row numbers only, never what is in a cell.
 * gravarDetalhes() writes the names and values needed to solve what is
 * pending, to a file only its owner can read.
 */
final class Relatorio
{
    public const NOVA = 'pessoa nova';
    public const CONHECIDA = 'pessoa já cadastrada';
    public const PENDENTE = 'pendente';
    public const IGNORADA = 'ignorada';
    public const ERRO = 'erro';
    public const AVISO = 'aviso';
    /** The row went in, except an address that whoever was already there does not have: it needs a decision. */
    public const E_MAIL_A_CONFERIR = 'e-mail a conferir';
    public const DESCONHECIDO = 'código desconhecido';

    /** @var array<string, array<int, true>> kind => row numbers */
    private array $linhas = [];
    /** @var array<string, int> what was written => how many */
    private array $gravados = [];
    /** @var list<array{linha: int, chave: string, tipo: string, detalhe: string, nome: string, pessoas: string}> */
    private array $detalhes = [];

    public bool $gravou = false;

    /** @param string $detalhe goes to the details file only */
    public function anotar(string $tipo, int $linha, string $detalhe = '', string $chave = '', #[\SensitiveParameter] string $nome = '', array $codigos = []): void
    {
        $this->linhas[$tipo][$linha] = true;
        if ($detalhe !== '') {
            $this->detalhes[] = ['linha' => $linha, 'chave' => $chave, 'tipo' => $tipo, 'detalhe' => $detalhe, 'nome' => $nome, 'pessoas' => implode(' ', $codigos)];
        }
    }

    /** @param array<string, int> $gravados */
    public function somar(array $gravados): void
    {
        foreach ($gravados as $o => $quantos) {
            $this->gravados[$o] = ($this->gravados[$o] ?? 0) + $quantos;
        }
    }

    /** @return int[] */
    public function linhas(string $tipo): array
    {
        return array_keys($this->linhas[$tipo] ?? []);
    }

    /** How many rows were written, of one kind or in all. */
    public function gravados(?string $o = null): int
    {
        return $o === null ? array_sum($this->gravados) : $this->gravados[$o] ?? 0;
    }

    /** A code nobody explained stops the import: guessing would write wrong history, which cannot be edited. */
    public function bloqueado(): bool
    {
        return $this->linhas(self::DESCONHECIDO) !== [];
    }

    public function resumo(): string
    {
        $texto = '';
        foreach ([self::NOVA, self::CONHECIDA, self::PENDENTE, self::IGNORADA, self::ERRO, self::AVISO, self::E_MAIL_A_CONFERIR, self::DESCONHECIDO] as $tipo) {
            $linhas = $this->linhas($tipo);
            $mostrar = !in_array($tipo, [self::NOVA, self::CONHECIDA], true) && $linhas !== [];
            $texto .= sprintf("  %-22s %4d%s\n", $tipo, count($linhas), $mostrar ? '   linhas ' . implode(', ', $linhas) : '');
        }
        $texto .= $this->gravou ? "Gravado:\n" : "Seria gravado:\n";
        ksort($this->gravados);
        foreach (array_filter($this->gravados) as $o => $quantos) {
            $texto .= sprintf("  %-22s %4d\n", $o, $quantos);
        }
        return $texto . (array_filter($this->gravados) === [] ? "  nada: tudo já estava no sistema\n" : '');
    }

    /** One line per thing to look at. The column "decisao" is for João to fill in and give back with --decisoes. */
    public function gravarDetalhes(string $caminho, string $pastaDoProjeto): void
    {
        $linhas = array_map(static fn(array $d) => [...array_values($d), ''], $this->detalhes);
        ArquivoPessoal::csv($caminho, $pastaDoProjeto, [['linha', 'chave', 'tipo', 'detalhe', 'nome', 'pessoas', 'decisao'], ...$linhas]);
    }
}
