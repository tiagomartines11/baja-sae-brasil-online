<?php

namespace Baja\Certificado\Insercao;

use Baja\Certificado\Nome;

/**
 * One mistyped CPF, corrected on the batch review screen (BAJAAPP-104).
 *
 * A failing CPF is still never stored as a CPF — see
 * ClassificacaoDocumento::leiturasPossiveis(). What this adds is the other
 * half of that rule's own advice, "a mistyped CPF is fixed in the sheet",
 * without the round trip through the spreadsheet: the operator types the
 * right number, and the wrong one is replaced, not stored.
 *
 * A correction belongs to a person in the paste, not to one row. The same
 * person usually has several rows in a batch (one certificate per role or
 * prova), typed the same wrong way each time, so the correction applies to
 * every row with the same pasted document AND the same name. Rows with the
 * same wrong document under a different name are left alone: two people can
 * share a typo, and one of them is not ours to renumber.
 */
final class CorrecaoCpf
{
    /**
     * The document problems a correction is offered for: the ones where the
     * value is a CPF that was typed or exported wrong.
     *
     * - DOCUMENTO_AMBIGUO: digits that fail the check digits, or too many
     *   digits to be a CPF. The commonest typo.
     * - NOTACAO_CIENTIFICA: `1.23457E+10`, Excel's rendering of a CPF in a
     *   number-formatted column. The digits are gone; the person typing the
     *   correction is the only way back to them.
     * - DOCUMENTO_CONTRADIZ: a letter in a column the operator said holds
     *   CPFs — an O for a 0, a stray l for a 1.
     *
     * Not offered for a missing document (nothing was typed, so nothing was
     * mistyped) or for a row that filled both the CPF and the passport
     * column (that is a question of which document, not of a typo).
     *
     * @var array<int, string>
     */
    public const PROBLEMAS = [
        Problema::DOCUMENTO_AMBIGUO,
        Problema::NOTACAO_CIENTIFICA,
        Problema::DOCUMENTO_CONTRADIZ,
    ];

    /**
     * The longest pasted value a correction is offered for, and the size of
     * certificado_lote_correcao.documento_original. Every mistyped CPF fits
     * with room to spare; anything longer is not a CPF with a typo in it.
     */
    public const TAMANHO_MAXIMO = 64;

    /**
     * @param int               $ancora    the first row of the group, where the
     *                                     correction is typed and by which the
     *                                     form refers to it
     * @param string            $original  the document as pasted
     * @param string            $cpf       eleven digits that pass the check digits
     * @param array<int, int>   $linhas    every row it applies to, ascending
     * @param array<int, int>   $outroNome rows with the same pasted document
     *                                     but a different name: shown, never changed
     */
    public function __construct(
        public readonly int $ancora,
        public readonly string $original,
        public readonly string $cpf,
        public readonly array $linhas,
        public readonly array $outroNome = []
    ) {
    }

    /**
     * Whether a pasted document is a mistyped CPF the screen can offer to
     * correct. Decided from the value and its column alone, before any other
     * validation, so that the groups are the same on every pass of the form.
     */
    public static function corrigivel(string $documento, string $coluna): bool
    {
        $documento = Texto::limpar($documento);

        if ($documento === '' || mb_strlen($documento, 'UTF-8') > self::TAMANHO_MAXIMO) {
            return false;
        }

        return in_array(
            ClassificacaoDocumento::de($documento, $coluna)->tipo,
            [
                ClassificacaoDocumento::AMBIGUO,
                ClassificacaoDocumento::NOTACAO_CIENTIFICA,
                ClassificacaoDocumento::CONTRADIZ_COLUNA,
            ],
            true
        );
    }

    /**
     * The typed correction as a CPF, or null when it is not one.
     *
     * The same rules every CPF in a batch goes through: formatting stripped,
     * a short value padded with the zeros a number-formatted column drops,
     * and the check digits decide. Classified as if it came from a CPF
     * column, because that is what the operator is saying it is.
     */
    public static function cpfValido(string $digitado): ?string
    {
        $classificacao = ClassificacaoDocumento::de($digitado, ClassificacaoDocumento::COLUNA_CPF);

        return $classificacao->tipo === ClassificacaoDocumento::CPF ? $classificacao->cpf : null;
    }

    /**
     * What makes two rows "the same person" for a correction: the pasted
     * document exactly as pasted, and the name folded the way the batch
     * already compares names and events (Nome::chave(): accents, case,
     * spacing and punctuation do not count).
     */
    public static function chave(string $documento, string $nome): string
    {
        return Texto::limpar($documento) . "\n" . Nome::chave($nome);
    }
}
