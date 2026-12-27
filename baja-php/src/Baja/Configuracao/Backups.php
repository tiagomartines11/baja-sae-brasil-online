<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * The backups of a prova or resultado, in the same column and format as the
 * old pages, so that both can use them: one JSON object with the last five
 * versions as "-1" (the newest) to "-5", and those somebody named.
 *
 * Only pieces of text are moved: no version is written again from PHP.
 */
final class Backups
{
    private const AUTOMATIC = ['-1', '-2', '-3', '-4', '-5'];
    /** As the old page's form, and enough for a name. */
    public const LONGEST_NAME = 60;

    /** @param array<string|int, string> $texts name => JSON text */
    private function __construct(private array $texts)
    {
    }

    public static function read(string $stored): self
    {
        $json = JsonText::read($stored);
        $texts = [];
        foreach (is_object($json->value) || is_array($json->value) ? array_keys((array) $json->value) : [] as $name) {
            $text = (string) $json->slice([(string) $name]);
            if ($text !== 'null') {
                $texts[$name] = $text;
            }
        }
        return new self($texts);
    }

    /** @return list<array{name: string, automatic: bool, text: string}> the automatic ones first, the newest first */
    public function all(): array
    {
        $all = [];
        foreach (self::AUTOMATIC as $name) {
            if (isset($this->texts[$name])) {
                $all[] = ['name' => $name, 'automatic' => true, 'text' => JsonText::read($this->texts[$name])->pretty()];
            }
        }
        foreach ($this->texts as $name => $text) {
            if (!in_array((string) $name, self::AUTOMATIC, true)) {
                $all[] = ['name' => (string) $name, 'automatic' => false, 'text' => JsonText::read($text)->pretty()];
            }
        }
        return $all;
    }

    /** A new "-1"; the others move one down, and the oldest is dropped. */
    public function push(string $text): self
    {
        $texts = $this->texts;
        for ($place = 5; $place > 1; $place--) {
            unset($texts['-' . $place]);
            if (isset($texts['-' . ($place - 1)])) {
                $texts['-' . $place] = $texts['-' . ($place - 1)];
            }
        }
        $texts['-1'] = $text;
        return new self($texts);
    }

    public static function isName(string $name): bool
    {
        return trim($name) !== '' && mb_strlen($name) <= self::LONGEST_NAME && !in_array($name, self::AUTOMATIC, true);
    }

    public function with(string $name, string $text): self
    {
        return new self([$name => $text] + $this->texts);
    }

    public function without(string $name): self
    {
        return new self(array_diff_key($this->texts, [$name => true]));
    }

    public function json(): string
    {
        $parts = [];
        foreach ($this->texts as $name => $text) {
            $parts[] = json_encode((string) $name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . ': ' . $text;
        }
        return '{' . implode(', ', $parts) . '}';
    }
}
