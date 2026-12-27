<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;

/**
 * How a program works with volunteers (table voluntario_programa,
 * BAJAAPP-119): its privacy notice, its rules for volunteers, and since when a
 * forum account counts as having a confirmed address.
 *
 * ONE REGISTRATION FOR A PROGRAM AND THOSE UNDER IT. The nearest program,
 * going up, that has a privacy notice is the one that keeps it: whoever is
 * approved in BAJA is approved for BAJA_SU too.
 */
final class Programas
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Textos $textos)
    {
    }

    /**
     * @param string|null $contasDesde AAAA-MM-DD; null: no account connects by itself, all use the link
     * @param string|null $regras      the code of the text with the rules for volunteers, which needs a "corpo" and an "endereco"; null: none
     */
    public function configurar(string $programaId, string $privacidade, ?string $contasDesde, ?int $autorId, ?string $regras = null): void
    {
        if ($contasDesde !== null && !Datas::valida($contasDesde)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, '"contas_confirmadas_desde" precisa ser uma data AAAA-MM-DD.');
        }
        $regrasId = $regras === null ? null : $this->textos->id($programaId, $regras);
        if ($regrasId !== null && in_array(null, $this->textos->ler($regrasId), true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O texto das "regras" precisa de "corpo" e de "endereco".');
        }
        $valores = ['privacidade_texto_id' => $this->textos->id($programaId, $privacidade), 'regras_texto_id' => $regrasId, 'contas_confirmadas_desde' => $contasDesde];
        $atual = $this->banco->linha('SELECT privacidade_texto_id, regras_texto_id, contas_confirmadas_desde FROM voluntario_programa WHERE programa_id = ?', [$programaId]);
        if ($atual === $valores) {
            return;
        }
        $this->banco->executar('DELETE FROM voluntario_programa WHERE programa_id = ?', [$programaId]);
        $this->banco->inserir('voluntario_programa', ['programa_id' => $programaId] + $valores + ['autor_id' => $autorId, 'atualizado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
    }

    /** The program that keeps the registrations of this one: itself when nobody set anything up. */
    public function doCadastro(string $programaId): string
    {
        return $this->linha($programaId)['programa_id'] ?? $programaId;
    }

    /**
     * @return array{programa_id: string, privacidade_texto_id: int}
     * @throws Recusado ESTADO
     */
    public function cadastro(string $programaId): array
    {
        return $this->linha($programaId) ?? throw new Recusado(Recusado::ESTADO, 'O cadastro de voluntários deste programa ainda não está pronto.');
    }

    /** The rules for volunteers of the nearest program that has them, going up; null when none has. @return array<string, mixed>|null as in Textos::ler() */
    public function regras(string $programaId): ?array
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor('SELECT regras_texto_id FROM voluntario_programa WHERE programa_id = ?', [$programa]);
            if ($id !== null) {
                return $this->textos->ler((int) $id);
            }
        }
        return null;
    }

    /** May people register? Not before the program has its "cadastro". */
    public function cadastroAberto(string $programaId): bool
    {
        return $this->linha($programaId) !== null;
    }

    /** Did an account created on this day have to prove its address? phpBB did not always ask. */
    public function contaConfirma(string $programaId, ?string $criadaEm): bool
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $desde = $this->banco->valor('SELECT contas_confirmadas_desde FROM voluntario_programa WHERE programa_id = ?', [$programa]);
            if ($desde !== null) {
                return $criadaEm !== null && $criadaEm >= $desde;
            }
        }
        return false;
    }

    private function linha(string $programaId): ?array
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $linha = $this->banco->linha('SELECT programa_id, privacidade_texto_id FROM voluntario_programa WHERE programa_id = ? AND privacidade_texto_id IS NOT NULL', [$programa]);
            if ($linha !== null) {
                return $linha;
            }
        }
        return null;
    }
}
