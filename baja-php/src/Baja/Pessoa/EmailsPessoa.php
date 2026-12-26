<?php
declare(strict_types=1);

namespace Baja\Pessoa;

/**
 * More than one e-mail address (BAJAAPP-135).
 *
 * The main one is the forum's, and is changed there. A person may add others.
 * Each one waits in pessoa_email_pendente, and counts for nothing, until they
 * open the link we send to it: whoever types an address has not proved that
 * they read it.
 */
final class EmailsPessoa
{
    /**
     * Sends a link to this address. The answer is always the same, also when
     * the address is on another record: the person must not learn that.
     *
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas email: the address is not valid
     * @throws Recusado ESTADO when too many are waiting
     */
    public function pedir(int $pessoaId, string $programaId, #[\SensitiveParameter] string $email): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * The person opened the link, signed in with this account. It only works
     * for the account of the person who asked for it.
     *
     * @return int the person
     * @throws Recusado LINK_INVALIDO, whatever the reason
     */
    public function confirmar(#[\SensitiveParameter] string $segredo, ContaForum $conta): int
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /** Takes back one that still waits for its link. */
    public function cancelar(int $pessoaId, #[\SensitiveParameter] string $email): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /**
     * Removes a confirmed one.
     *
     * @throws Recusado ESTADO for the main one, which is the forum's; NAO_EXISTE
     */
    public function remover(int $pessoaId, #[\SensitiveParameter] string $email): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }
}
