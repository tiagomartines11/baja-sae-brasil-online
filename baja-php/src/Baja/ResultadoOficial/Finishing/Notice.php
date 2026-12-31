<?php
declare(strict_types=1);

namespace Baja\ResultadoOficial\Finishing;

/** One thing the person reads before ending an event: something that stops it, or a warning. */
final class Notice
{
    /**
     * @param string $code what it is about, for the app (docs/app-api.yaml)
     * @param string $text in Portuguese
     * @param list<string> $details one of each phone: whose it is and, on a second line, when it was last heard from. That one changes with the clock, and must not push the others
     * @param ?array{kind: string, id: string} $fix where it is corrected: 'prova', 'resultado', 'count' or 'phones', and its id; or 'provas', their list
     * @param ?string $mark what makes it another warning, when the text does not say it all (the details change with the clock)
     */
    public function __construct(
        public readonly string $code,
        public readonly string $text,
        public readonly array $details = [],
        public readonly ?array $fix = null,
        public readonly ?string $mark = null,
    ) {
    }

    /** @return array{code: string, text: string, details: list<string>, fix: ?array{kind: string, id: string}} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'text' => $this->text, 'details' => $this->details, 'fix' => $this->fix];
    }

    /** As it is kept with the result. */
    public function line(): string
    {
        return $this->text . ($this->details === [] ? '' : ' ' . str_replace("\n", '. ', implode(' ', $this->details)));
    }

    /** "A", "A e B", "A, B e C" @param list<string> $names */
    public static function names(array $names): string
    {
        $last = array_pop($names);
        return $names === [] ? (string) $last : implode(', ', $names) . ' e ' . $last;
    }

    /** "1 carro", "3 carros" */
    public static function count(int $number, string $one, string $many): string
    {
        return $number . ' ' . ($number === 1 ? $one : $many);
    }
}
