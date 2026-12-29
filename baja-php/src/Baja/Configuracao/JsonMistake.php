<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** Where JsonText stopped understanding the text. Never leaves that class. */
final class JsonMistake extends \Exception
{
    /** @param int $offset in bytes, from the start of the text */
    public function __construct(string $message, public readonly int $offset)
    {
        parent::__construct($message);
    }
}
