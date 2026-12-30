<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Validacao\Cpf;

/**
 * What a person told us about their own CPF (BAJAAPP-135): the number, or
 * that they have none.
 *
 * THE NUMBER MAY BE ON ANOTHER RECORD, and nothing they can see says so: not a
 * message, and not how the number is shown to them. HR finds the two records
 * among the duplicates.
 *
 *   - Nobody checked it: either of the two may have made a mistake. Both keep
 *     it, and it stops nothing (CofreCpf).
 *   - HR checked it with the other person: it is not stored here. We keep only
 *     its last digits, to show it masked like any other.
 */
final class CpfInformado
{
    public const INFORMADO = 'informado';
    public const NAO_TEM = 'nao_tem';
    /** HR checked that it is somebody else's: for HR. The person must not be told. */
    public const EM_CONFLITO = 'em_conflito';
    /** The encryption key was missing, so it could not be stored. The person is asked again. */
    public const NAO_GUARDADO = 'nao_guardado';
    /** They typed it, and HR checked it with another person since. The person is asked again, and not told why. */
    public const DE_NOVO = 'de_novo';

    /** How many times one person may write a CPF in an hour. */
    public const POR_HORA = 5;

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private CofreCpf $cofre, private Registro $registro)
    {
    }

    /**
     * @param string $cpf already checked: eleven digits
     * @param string $origem 'inscricao': the person wrote it, and that has a limit
     * @return string one of the constants
     * @throws Recusado ESTADO: they wrote it too many times
     */
    public function informar(int $pessoaId, #[\SensitiveParameter] string $cpf, string $origem = 'inscricao'): string
    {
        if ($origem === 'inscricao') {
            $this->contar($pessoaId);
        }
        [$situacao, $final] = [self::INFORMADO, null];
        try {
            $this->cofre->guardar($pessoaId, $cpf, $origem);
            $this->apontar($pessoaId, $this->cofre->quemMais($pessoaId));
        } catch (Recusado $e) {
            if ($e->motivo === Recusado::EM_USO) {
                $this->cofre->desfazerConferencia($pessoaId); // What HR checked was another number.
                $this->apontar($pessoaId, $this->cofre->buscar($cpf));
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

    /** Is the person asked for it again, and did not write it yet? They are not told why. */
    public function pedidoDeNovo(int $pessoaId): bool
    {
        return $this->situacao($pessoaId) === self::DE_NOVO && !$this->cofre->tem($pessoaId);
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

    /** @param int[] $outras who has the same number: HR sees them together */
    private function apontar(int $pessoaId, array $outras): void
    {
        foreach ($outras as $outra) {
            $this->pessoas->apontarDuplicata($pessoaId, $outra, ['cpf']);
        }
    }

    /** Each one is a line of the record of changes, without the number. The same number again is one more. */
    private function contar(int $pessoaId): void
    {
        $registros = $this->pessoas->travar($pessoaId);
        $quantas = (int) $this->banco->valor(
            "SELECT COUNT(*) FROM voluntario_registro WHERE acao = 'pessoa.informar_cpf' AND criado_em > ? AND pessoa_id IN (" . Banco::marcas($registros) . ')',
            [$this->relogio->now()->modify('-1 hour')->format('Y-m-d H:i:s'), ...$registros]
        );
        if ($quantas >= self::POR_HORA) {
            throw new Recusado(Recusado::ESTADO, 'Você já escreveu o CPF várias vezes. Espere uma hora e tente de novo.');
        }
        $this->registro->feito('pessoa.informar_cpf', Quem::pessoa(), static fn() => null, static fn(): array => [['pessoa' => $registros[0]]]);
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
