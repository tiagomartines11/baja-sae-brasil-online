<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Validacao\Cpf;

/**
 * What a person told us about their own CPF (BAJAAPP-135): the number, or
 * that they have none.
 *
 * THE NUMBER MAY BE ON ANOTHER RECORD. They could be typing somebody else's to
 * learn who is here, so nothing they can see says so: not a message, and not
 * how the number is shown to them. We keep only its last digits, to show it
 * masked like any other, and HR finds the two records among the duplicates.
 */
final class CpfInformado
{
    public const INFORMADO = 'informado';
    public const NAO_TEM = 'nao_tem';
    /** On another record: for HR. The person must not be told. */
    public const EM_CONFLITO = 'em_conflito';
    /** The encryption key was missing, so it could not be stored. The person is asked again. */
    public const NAO_GUARDADO = 'nao_guardado';

    public function __construct(private Banco $banco, private Pessoas $pessoas, private CofreCpf $cofre)
    {
    }

    /**
     * @param string $cpf already checked: eleven digits
     * @return string one of the constants
     */
    public function informar(int $pessoaId, #[\SensitiveParameter] string $cpf, string $origem = 'inscricao'): string
    {
        [$situacao, $final] = [self::INFORMADO, null];
        try {
            $this->cofre->guardar($pessoaId, $cpf, $origem);
        } catch (Recusado $e) {
            if ($e->motivo === Recusado::EM_USO) {
                $this->pessoas->apontarDuplicata($pessoaId, (int) $this->cofre->buscar($cpf), ['cpf']);
                [$situacao, $final] = [self::EM_CONFLITO, substr($cpf, -3)];
            } elseif ($e->motivo === Recusado::SEM_CHAVE) {
                error_log('Voluntarios: a CPF was not stored, because STORAGE_ENCRYPTION_KEY is missing or wrong');
                $situacao = self::NAO_GUARDADO;
            } else {
                throw $e;
            }
        }
        $this->marcar($pessoaId, $situacao, $final);
        return $situacao;
    }

    /** They have none: a foreigner. Null takes that back. */
    public function dizerQueNaoTem(int $pessoaId, bool $naoTem): void
    {
        $this->marcar($pessoaId, $naoTem ? self::NAO_TEM : null, null);
    }

    /** One of the constants; null when they were never asked. */
    public function situacao(int $pessoaId): ?string
    {
        return $this->linha($pessoaId)['cpf_situacao'] ?? null;
    }

    /** "•••.•••.••9-09": the number they gave, whatever happened to it. Null when there is none, or it could not be stored. */
    public function mascarado(int $pessoaId): ?string
    {
        $linha = $this->linha($pessoaId);
        if (($linha['cpf_situacao'] ?? null) === self::EM_CONFLITO) {
            return Cpf::mostrar(str_repeat('•', 8) . ($linha['cpf_final'] ?? '•••'));
        }
        try {
            $cpf = $this->cofre->mascarado($pessoaId);
        } catch (Recusado) {
            $cpf = str_repeat('•', 11); // There is one, and without the key nobody can read it.
        }
        return $cpf === null ? null : Cpf::mostrar($cpf);
    }

    private function marcar(int $pessoaId, ?string $situacao, #[\SensitiveParameter] ?string $final): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        // Said once, for every record of the same person.
        $this->banco->executar('UPDATE pessoa SET cpf_situacao = NULL, cpf_final = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        $this->banco->executar('UPDATE pessoa SET cpf_situacao = ?, cpf_final = ? WHERE pessoa_id = ?', [$situacao, $final, $registros[0]]);
    }

    private function linha(int $pessoaId): ?array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->linha(
            'SELECT cpf_situacao, cpf_final FROM pessoa WHERE cpf_situacao IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY pessoa_id = ? DESC, pessoa_id LIMIT 1',
            [...$registros, $registros[0]]
        );
    }
}
