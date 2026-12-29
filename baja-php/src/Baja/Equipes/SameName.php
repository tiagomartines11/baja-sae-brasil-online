<?php
declare(strict_types=1);

namespace Baja\Equipes;

/** When two names are the same name written in another way. */
final class SameName
{
    /** As the tables compare names, or a little stricter: RegistryTest checks it. */
    private static ?\Collator $collator = null;

    /**
     * Equal for two names that the database takes for the same one: accents and
     * capitals make no difference (utf8mb4_0900_ai_ci), "Itajuba" is "ITAJUBÁ".
     */
    public static function key(string $name): string
    {
        if (self::$collator === null) {
            self::$collator = new \Collator('root');
            self::$collator->setStrength(\Collator::PRIMARY);
        }
        return bin2hex((string) self::$collator->getSortKey($name));
    }

    /**
     * Whether two different names look like one school or team typed twice:
     * apart from accents, capitals, spaces and punctuation they are equal, or
     * one letter in ten differs. Only good enough to point them out to a person.
     */
    public static function looksLike(string $one, string $other): bool
    {
        [$one, $other] = [self::letters($one), self::letters($other)];
        $longest = max(strlen($one), strlen($other));
        return $one === $other || ($longest <= 255 && levenshtein($one, $other) <= intdiv($longest, 10));
    }

    private static function letters(string $name): string
    {
        $plain = preg_replace('/\p{M}/u', '', (string) \Normalizer::normalize($name, \Normalizer::NFD));
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $plain));
    }
}
