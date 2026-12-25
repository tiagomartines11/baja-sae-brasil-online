<?php
declare(strict_types=1);

namespace Baja\Model;

/**
 * A user cannot be saved because the `user` table already has one whose name
 * the database considers equal (see User::preSave()). The message is in
 * Portuguese and fit to show to whoever is adding the user.
 */
final class UsernameTaken extends \InvalidArgumentException
{
    public function __construct(string $wanted, string $existing)
    {
        parent::__construct(
            'Não é possível cadastrar "' . $wanted . '": já existe o usuário "' . $existing
            . '", e o sistema não aceita dois nomes que só mudam nos acentos ou em letras parecidas.'
            . ' Confira o nome no fórum.'
        );
    }
}
