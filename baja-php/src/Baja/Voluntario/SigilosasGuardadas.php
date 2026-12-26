<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * "Guardar para o próximo evento" (BAJAAPP-119): the person's last answer to
 * a sensitive question (diet), kept only because they ticked that choice.
 */
final class SigilosasGuardadas
{
    /** Is anything kept? Not what. */
    public function tem(int $pessoaId): bool
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }

    /** The person changed their mind. */
    public function apagar(int $pessoaId): void
    {
        throw new \LogicException('BAJAAPP-119, stage 2b: only the signature so far.');
    }
}
