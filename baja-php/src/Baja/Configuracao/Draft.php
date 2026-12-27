<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** A config somebody wants to check or save, as typed. */
final class Draft
{
    public readonly JsonText $json;

    /**
     * @param string       $id     the prova ("END"), the resultado ("26BR_GER"); "" for the menu
     * @param string       $name   what people see; "" for the menu
     * @param list<string> $provas a resultado's provas ("Inputs"); [] for the others
     */
    public function __construct(
        public readonly ConfigKind $kind,
        public readonly string $eventId,
        public readonly string $id,
        public readonly string $name,
        public readonly array $provas,
        string $text,
    ) {
        $this->json = JsonText::read($text);
    }

    /** Whether saving it would leave the stored config as it is. The order of the keys does not count: MySQL keeps its own. */
    public function sameAs(self $other): bool
    {
        return $this->name === $other->name
            && $this->provas === $other->provas
            && $this->json->error === null
            && self::ordered($this->json->value) === self::ordered($other->json->value);
    }

    private static function ordered(mixed $value): string
    {
        $sort = function (mixed $part) use (&$sort): mixed {
            if (is_object($part)) {
                $part = (array) $part;
                ksort($part, SORT_STRING);
                return (object) array_map($sort, $part);
            }
            return is_array($part) ? array_map($sort, $part) : $part;
        };
        return (string) json_encode($sort($value), JSON_PRESERVE_ZERO_FRACTION);
    }
}
