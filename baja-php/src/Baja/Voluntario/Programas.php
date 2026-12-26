<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;

/**
 * How a program works with volunteers (table voluntario_programa,
 * BAJAAPP-119): its privacy notice, its registration form, and since when a forum account counts
 * as having a confirmed address.
 *
 * ONE REGISTRATION FOR A PROGRAM AND THOSE UNDER IT. The nearest program,
 * going up, that has a privacy notice is the one that keeps it: whoever is
 * approved in BAJA is approved for BAJA_SU too.
 */
final class Programas
{
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Formularios $formularios, private Textos $textos)
    {
    }

    /**
     * @param string|null $formulario the registration form, until the profile takes its place (BAJAAPP-135). Null: there is none
     * @param string|null $contasDesde AAAA-MM-DD; null: no account connects by itself, all use the link
     */
    public function configurar(string $programaId, ?string $formulario, string $privacidade, ?string $contasDesde, ?int $autorId): void
    {
        if ($contasDesde !== null && !Datas::valida($contasDesde)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, '"contas_confirmadas_desde" precisa ser uma data AAAA-MM-DD.');
        }
        $formularioId = $formulario === null ? null : $this->formularios->id($programaId, $formulario);
        if ($formularioId !== null) {
            $this->conferirFormulario($formularioId);
        }
        $valores = ['formulario_id' => $formularioId, 'privacidade_texto_id' => $this->textos->id($programaId, $privacidade), 'contas_confirmadas_desde' => $contasDesde];
        $atual = $this->banco->linha('SELECT formulario_id, privacidade_texto_id, contas_confirmadas_desde FROM voluntario_programa WHERE programa_id = ?', [$programaId]);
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
     * @return array{programa_id: string, formulario_id: ?int, privacidade_texto_id: int}
     * @throws Recusado ESTADO
     */
    public function cadastro(string $programaId): array
    {
        return $this->linha($programaId) ?? throw new Recusado(Recusado::ESTADO, 'O cadastro de voluntários deste programa ainda não está pronto.');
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

    /** @throws Recusado what is wrong with the form for a registration */
    public function conferirFormulario(int $formularioId): void
    {
        $perguntas = Formularios::perguntas($this->formularios->montar($this->formularios->versaoAtual($formularioId)));
        $fatos = array_column($perguntas, null, 'fato');
        foreach (['pessoa.nome', 'pessoa.cpf'] as $fato) {
            if (!($fatos[$fato]['obrigatoria'] ?? false)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "O formulário de cadastro precisa de uma pergunta obrigatória com o fato $fato.");
            }
        }
        foreach ($perguntas as $p) {
            if ($p['sensivel'] || in_array($p['fato'], Fatos::DO_EVENTO, true) || $p['rodada_id'] !== null || $p['opcoes'] === []) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Pergunta {$p['codigo']}: o cadastro não pode ter perguntas sigilosas, nem sobre um evento.");
            }
        }
    }

    private function linha(string $programaId): ?array
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $linha = $this->banco->linha('SELECT programa_id, formulario_id, privacidade_texto_id FROM voluntario_programa WHERE programa_id = ? AND privacidade_texto_id IS NOT NULL', [$programa]);
            if ($linha !== null) {
                return $linha;
            }
        }
        return null;
    }
}
