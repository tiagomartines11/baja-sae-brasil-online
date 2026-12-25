<?php
declare(strict_types=1);

namespace Baja\Pessoa;

/** An active forum account, as the forum describes it now (BAJAAPP-119). */
final class ContaForum
{
    /**
     * @param bool $emailConfirmado did the forum make this account prove the address? Only then can an equal address connect by itself
     */
    public function __construct(
        public readonly int $id,
        public readonly string $usuario,
        #[\SensitiveParameter] public readonly string $email,
        public readonly bool $emailConfirmado,
    ) {
    }
}
