<?php
declare(strict_types=1);

namespace Baja\Api\App;

/**
 * A limit of one endpoint, on top of those in Limits. For what a person needs
 * once in a while and a machine would like to do thousands of times, such as
 * making us send an e-mail.
 */
final class StricterLimit
{
    /**
     * @param string $name the counter; two endpoints with the same name share it
     * @param int $perAccount for one forum account, wherever it is
     * @param int $perAddress for one internet address, everybody on it together
     */
    public function __construct(
        public readonly string $name,
        public readonly int $perAccount,
        public readonly int $perAddress,
        public readonly int $seconds = 3600,
    ) {
    }
}
