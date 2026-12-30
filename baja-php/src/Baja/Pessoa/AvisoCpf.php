<?php
declare(strict_types=1);

namespace Baja\Pessoa;

use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * Tells somebody that their CPF is asked for again (CofreCpf::conferirIdentidade).
 *
 * The e-mail is the one that says "there is news in your registration", and
 * nothing more: what to do is on their page, and why they are asked is
 * nowhere (CpfInformado).
 *
 * Nobody waits for this e-mail to go, and nothing fails without it.
 */
final class AvisoCpf
{
    /** The queue's key begins with this. Mensagens looks at it before sending: they may have written the number meanwhile. */
    public const CHAVE = 'cpf:';

    public function __construct(private Banco $banco, private Pessoas $pessoas, private Modelos $modelos, private Fila $fila)
    {
    }

    /**
     * In the transaction that asked them again, after it was written in the
     * record of changes. That row's number makes the key: one message for each
     * time, also when the same two people are compared twice.
     *
     * @return bool whether a message was put in the queue
     */
    public function avisar(int $pessoaId): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        // Somebody who never sent a registration did not ask us for anything, and would not know what this is about.
        $programas = $this->banco->coluna("SELECT programa_id FROM voluntario_cadastro WHERE enviado_em IS NOT NULL AND pessoa_id IN ($em) ORDER BY cadastro_id", $registros);
        if ($programas === [] || $this->pessoas->emailPrincipal($registros[0]) === null) {
            return false;
        }
        $vez = $this->banco->valor("SELECT MAX(registro_id) FROM voluntario_registro WHERE pessoa_id IN ($em)", $registros);
        foreach ($programas as $programa) {
            if ($this->modelos->existe((string) $programa, Modelos::CADASTRO)) {
                return $this->fila->colocar(self::CHAVE . $vez, Modelos::CADASTRO, (string) $programa, $registros[0]);
            }
        }
        return false;
    }
}
