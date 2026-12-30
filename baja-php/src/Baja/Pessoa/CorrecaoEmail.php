<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Model\User;
use Baja\Perfil\Entrada;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * HR corrects the address of a record (BAJAAPP-162): the one on file is old,
 * or was typed wrong, and the person cannot receive the link that connects
 * their forum account.
 *
 *     1. HR types the new address, and why
 *     2. the new address takes the place of the main one, and gets a link
 *     3. the old address gets a message: it was changed, and whom to write to.
 *        It does not say which one is the new one
 *
 * ONLY FOR A RECORD WITH NO ACCOUNT. With one, the address is the forum's, and
 * only the person changes it, there.
 *
 * Links sent before stop working. The other addresses of the record stay. Each
 * correction is a row of pessoa_email_correcao, with who and why, and there are
 * at most POR_DIA of them for one person in 24 hours.
 */
final class CorrecaoEmail
{
    private const POR_DIA = 3;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private AcessoPessoa $acesso,
        private Links $links,
        private Contas $contas,
        private Fila $fila,
        private Registro $registro,
    ) {
    }

    /**
     * Needs voluntario.approve.
     *
     * @param string $programaId whose e-mail texts to use
     * @param bool   $mandarLink false: the caller sends a link of its own to the new address
     * @throws Recusado SEM_PERMISSAO. VALOR_INVALIDO the reason. ESTADO they have an account, it was corrected too often today, or HR did not write the message to the old address yet
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas email
     */
    public function corrigir(int $pessoaId, #[\SensitiveParameter] string $email, string $motivo, User $autor, string $programaId, bool $mandarLink = true): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $email = EmailsPessoa::digitado($email);
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > 500) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Informe o motivo, com até 500 caracteres.');
        }
        $this->banco->transacao(function () use ($pessoaId, $email, $motivo, $autor, $programaId, $mandarLink): void {
            $registros = $this->pessoas->travar($pessoaId);
            $antigo = $this->pessoas->emailPrincipal($registros[0])['email'] ?? null;
            $this->conferir($registros, $antigo, $email);
            $correcaoId = $this->banco->inserir('pessoa_email_correcao', [
                'pessoa_id' => $registros[0], 'email_antigo' => $antigo, 'motivo' => $motivo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
            ]);
            $this->registro->pessoa($registros[0], Quem::usuario($autor->getUserId()), fn() => $this->trocar($registros, $antigo, $email));
            if ($antigo !== null) {
                // It is no longer on the record: Mensagens finds the address in the row of the correction.
                self::comTexto(Modelos::EMAIL_CORRIGIDO, fn() => $this->fila->colocar(Modelos::EMAIL_CORRIGIDO . ":$correcaoId", Modelos::EMAIL_CORRIGIDO, $programaId, $registros[0]));
            }
            if ($mandarLink) {
                self::comTexto(Modelos::LINK_CONTA, fn() => $this->contas->mandarLink($registros[0], (int) $this->pessoas->emailPrincipal($registros[0])['email_id'], $programaId, "correcao:$correcaoId"));
            }
            foreach (array_diff($this->pessoas->porEmail($email), $registros) as $outra) {
                $this->pessoas->apontarDuplicata($registros[0], $outra, ['email']);
            }
        }, concorrida: true);
    }

    private function conferir(array $registros, #[\SensitiveParameter] ?string $antigo, #[\SensitiveParameter] string $novo): void
    {
        if ($this->pessoas->contaForum($registros[0]) !== null) {
            throw new Recusado(Recusado::ESTADO, 'Esta pessoa já ligou a conta do fórum: o e-mail do cadastro é o da conta, e só ela muda, no fórum.');
        }
        if ($antigo === $novo) {
            throw Entrada::erro('email', 'Este já é o e-mail do cadastro.');
        }
        $desde = $this->relogio->now()->modify('-1 day')->format('Y-m-d H:i:s');
        if ((int) $this->banco->valor('SELECT COUNT(*) FROM pessoa_email_correcao WHERE criado_em > ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$desde, ...$registros]) >= self::POR_DIA) {
            throw new Recusado(Recusado::ESTADO, 'O e-mail desta pessoa já foi corrigido ' . self::POR_DIA . ' vezes hoje. Tente de novo amanhã.');
        }
    }

    private function trocar(array $registros, #[\SensitiveParameter] ?string $antigo, #[\SensitiveParameter] string $novo): void
    {
        $this->links->cancelarTodos($registros);
        $this->pessoas->adicionarEmail($registros[0], $novo);
        $this->pessoas->tornarPrincipal($registros[0], $novo);
        $this->banco->executar('DELETE FROM pessoa_email WHERE email = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$antigo, ...$registros]);
    }

    /** Nothing changes while a message that has to go has no text. HR reads which one to write. */
    private static function comTexto(string $modelo, callable $colocar): void
    {
        try {
            $colocar();
        } catch (Recusado $e) {
            throw $e->motivo !== Recusado::NAO_EXISTE ? $e
                : new Recusado(Recusado::ESTADO, 'Antes de corrigir, escreva o texto do e-mail “' . Modelos::NOMES[$modelo] . '”, em Preparar.');
        }
    }
}
