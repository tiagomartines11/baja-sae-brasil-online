<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Normalizer;

/**
 * Finding a name in a list by what somebody is typing (BAJAAPP-141), when
 * they type it in their own way: "eng mec" for Engenharia Mecânica, "UFSC" or
 * "u.f.s.c." for Universidade Federal de Santa Catarina.
 *
 * Every word typed must be the beginning of another word of the name, in any
 * order. The initials of the name count as one of its words, and so do the
 * short names the list has for it.
 */
final class Busca
{
    /** Left out of the initials, and nobody has to type them. */
    private const PEQUENAS = ['a', 'as', 'o', 'os', 'e', 'de', 'da', 'das', 'do', 'dos', 'em', 'na', 'no'];
    /** Short forms that are not the beginning of the word. */
    private const ABREVIADAS = ['sta' => 'santa', 'sto' => 'santo'];

    /** The name without what people write differently: capitals, accents, dots, other signs, more than one space. */
    public static function chave(string $texto): string
    {
        $texto = (string) preg_replace('/\p{Mn}+/u', '', Normalizer::normalize($texto, Normalizer::FORM_D) ?: '');
        $texto = (string) preg_replace('/(?<!\p{L})(\p{L})\.(?=\p{L}(?!\p{L}))/u', '$1', mb_strtolower($texto)); // "U.F.S.C." is one word, "Eng.Mec." is two.
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $texto));
    }

    /** A code for a name of a list that has none: the same for every way of writing it. */
    public static function codigo(string $nome): string
    {
        return mb_substr(str_replace(' ', '-', self::chave($nome)), 0, 120);
    }

    /**
     * How well the name answers what was typed.
     *
     * @param string[] $siglas its short names
     * @return int|null 0 is it exactly; then the smaller the better; null: it does not
     */
    public static function distancia(string $digitado, string $nome, array $siglas = []): ?int
    {
        $digitado = self::chave($digitado);
        $nome = self::chave($nome);
        $curtos = array_filter([self::iniciais($nome), ...array_map(self::chave(...), $siglas)], static fn(string $s) => $s !== '');
        if ($digitado === '') {
            return null;
        }
        if ($digitado === $nome || in_array($digitado, $curtos, true)) {
            return 0;
        }
        $procuradas = array_diff(explode(' ', $digitado), self::PEQUENAS) ?: [$digitado];
        $palavras = [...explode(' ', $nome), ...array_merge(...array_map(static fn(string $c) => explode(' ', $c), array_values($curtos)))];
        $primeira = $palavras[0];
        // The longest first: in "m mec", the "m" must not take the only word that "mec" fits.
        usort($procuradas, static fn(string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($procuradas as $p) {
            $servem = array_filter($palavras, static fn(string $palavra) => str_starts_with($palavra, $p) || $palavra === (self::ABREVIADAS[$p] ?? null));
            if ($servem === []) {
                return null;
            }
            unset($palavras[array_key_first($servem)]);
        }
        return match (true) {
            str_starts_with($nome, $digitado) => 1,
            !in_array($primeira, $palavras, true) => 2, // One of the words typed is the first of the name.
            default => 3,
        };
    }

    private static function iniciais(string $chave): string
    {
        $palavras = array_diff(explode(' ', $chave), self::PEQUENAS);
        return count($palavras) < 2 ? '' : implode('', array_map(static fn(string $p) => mb_substr($p, 0, 1), $palavras));
    }
}
