<?php

namespace Baja\Certificado\Insercao;

/**
 * Every CPF correction in one pass of the batch review screen.
 *
 * Nothing here is stored between requests. Like the paste itself, the
 * corrections travel with the form: what the operator typed this time in a
 * "Corrigir CPF" field, plus a hidden field for each correction accepted on
 * an earlier pass. Every pass re-checks all of them against the paste, so a
 * forged or stale field can do no more than a correction typed by hand —
 * and a hand-typed one still has to pass the check digits.
 *
 * Rows are numbered from 1, in paste order, exactly as Validador numbers
 * them, and a correction is referred to by its "anchor": the first row of the
 * group of rows it applies to. The anchor is a property of the paste (same
 * document, same name, earliest row), so it is the same on every pass.
 */
final class CorrecoesCpf
{
    /** @var array<int, CorrecaoCpf> anchor row => accepted correction */
    private array $aceitas = [];

    /** @var array<int, CorrecaoCpf> row number => the correction that applies to it */
    private array $porLinha = [];

    /** @var array<int, string> anchor row => why the typed value was refused */
    private array $recusas = [];

    /** @var array<int, string> anchor row => the refused value, to show it back in the field */
    private array $digitadas = [];

    /**
     * @var array<int, array{ancora: int, linhas: array<int, int>, outroNome: array<int, int>}>
     *      row number => the group it belongs to, for every correctable row
     */
    private array $grupos = [];

    private function __construct()
    {
    }

    /** No corrections at all: what every caller but the review screen wants. */
    public static function nenhuma(): self
    {
        return new self();
    }

    /**
     * Read the corrections out of a posted review form.
     *
     * @param array<int, array<string, string>> $brutas     the rows, as Mapeamento::aplicar() gives them
     * @param array<int|string, string>         $digitadas  anchor => value typed in "Corrigir CPF" this pass
     * @param array<int|string, string>         $aceitas    anchor => CPF accepted on an earlier pass
     * @param array<int|string, string>         $desfazer   anchor => anything: corrections to drop
     */
    public static function doFormulario(
        array $brutas,
        array $digitadas,
        array $aceitas = [],
        array $desfazer = []
    ): self {
        $correcoes = new self();
        $correcoes->agrupar($brutas);

        $ancoras = array_unique(array_merge(array_keys($digitadas), array_keys($aceitas)));
        sort($ancoras);

        foreach ($ancoras as $ancora) {
            $ancora = (int) $ancora;

            // Only a real anchor counts. Anything else is a field this page
            // never rendered, and the row number in it means nothing.
            if (($correcoes->grupos[$ancora]['ancora'] ?? null) !== $ancora) {
                continue;
            }

            if (isset($desfazer[$ancora]) && $desfazer[$ancora] !== '') {
                continue;
            }

            $digitado = Texto::limpar((string) ($digitadas[$ancora] ?? ''));

            if ($digitado !== '') {
                $cpf = CorrecaoCpf::cpfValido($digitado);

                if ($cpf !== null) {
                    $correcoes->aceitar($ancora, $cpf, $brutas);
                    continue;
                }

                // Refused, and nothing changes: an earlier correction of the
                // same rows (there cannot be one in practice, the field is
                // not shown once a correction is accepted) would still stand.
                $correcoes->recusas[$ancora] = sprintf(
                    '"%s" não é um CPF válido: os dígitos verificadores não conferem. '
                    . 'Nenhuma linha foi alterada.',
                    $digitado
                );
                $correcoes->digitadas[$ancora] = $digitado;
            }

            // A correction accepted on an earlier pass. Checked again, so a
            // hidden field edited in the browser is held to the same rule.
            $anterior = CorrecaoCpf::cpfValido((string) ($aceitas[$ancora] ?? ''));
            if ($anterior !== null) {
                $correcoes->aceitar($ancora, $anterior, $brutas);
            }
        }

        return $correcoes;
    }

    /**
     * Every row with its correction applied, for Validador.
     *
     * The corrected row is a CPF-column row holding the corrected CPF, so
     * everything that follows (matching participants already on file, name
     * divergence, duplicates in the batch and on file) runs on the right
     * number, from scratch. The pasted value is kept beside it, for the
     * screen and for the record.
     *
     * @param array<int, array<string, string>> $brutas
     * @return array<int, array<string, string>>
     */
    public function aplicar(array $brutas): array
    {
        $saida = [];
        $numero = 0;

        foreach ($brutas as $bruta) {
            $numero++;
            $correcao = $this->porLinha[$numero] ?? null;

            if ($correcao !== null) {
                $bruta['documento']            = $correcao->cpf;
                $bruta['documento_coluna']     = ClassificacaoDocumento::COLUNA_CPF;
                $bruta['documento_secundario'] = '';
            }

            $saida[] = $bruta;
        }

        return $saida;
    }

    /** The correction applied to one row, if any. */
    public function daLinha(int $numero): ?CorrecaoCpf
    {
        return $this->porLinha[$numero] ?? null;
    }

    /** @return array<int, CorrecaoCpf> every accepted correction, by anchor row */
    public function todas(): array
    {
        return $this->aceitas;
    }

    /**
     * Whether "Corrigir CPF" should be offered on this row: its pasted
     * document is a mistyped CPF and nothing has corrected it yet.
     */
    public function podeCorrigir(int $numero): bool
    {
        return isset($this->grupos[$numero]) && !isset($this->porLinha[$numero]);
    }

    /**
     * The group a correctable row belongs to: which row carries the field,
     * which rows a correction there would change, and which rows share the
     * pasted document under another name and would be left alone.
     *
     * @return array{ancora: int, linhas: array<int, int>, outroNome: array<int, int>}|null
     */
    public function grupo(int $numero): ?array
    {
        return $this->grupos[$numero] ?? null;
    }

    /** Why the value typed for this anchor was refused, if it was. */
    public function recusa(int $ancora): ?string
    {
        return $this->recusas[$ancora] ?? null;
    }

    /** The refused value, so the field can show what was typed. */
    public function digitada(int $ancora): string
    {
        return $this->digitadas[$ancora] ?? '';
    }

    /** @param array<int, array<string, string>> $brutas */
    private function agrupar(array $brutas): void
    {
        $porChave     = [];
        $porDocumento = [];
        $numero       = 0;

        foreach ($brutas as $bruta) {
            $numero++;
            $documento = Texto::limpar((string) ($bruta['documento'] ?? ''));
            $coluna    = (string) ($bruta['documento_coluna'] ?? ClassificacaoDocumento::COLUNA_QUALQUER);

            if (!CorrecaoCpf::corrigivel($documento, $coluna)) {
                continue;
            }

            $porChave[CorrecaoCpf::chave($documento, (string) ($bruta['nome'] ?? ''))][] = $numero;
            $porDocumento[$documento][] = $numero;
        }

        foreach ($porChave as $chave => $linhas) {
            $documento = substr((string) $chave, 0, (int) strpos((string) $chave, "\n"));
            $grupo = [
                'ancora'    => $linhas[0],
                'linhas'    => $linhas,
                'outroNome' => array_values(array_diff($porDocumento[$documento], $linhas)),
            ];

            foreach ($linhas as $linha) {
                $this->grupos[$linha] = $grupo;
            }
        }
    }

    /** @param array<int, array<string, string>> $brutas */
    private function aceitar(int $ancora, string $cpf, array $brutas): void
    {
        $grupo    = $this->grupos[$ancora];
        $original = Texto::limpar((string) ($brutas[$ancora - 1]['documento'] ?? ''));

        $correcao = new CorrecaoCpf($ancora, $original, $cpf, $grupo['linhas'], $grupo['outroNome']);

        $this->aceitas[$ancora] = $correcao;
        foreach ($grupo['linhas'] as $linha) {
            $this->porLinha[$linha] = $correcao;
        }
    }
}
