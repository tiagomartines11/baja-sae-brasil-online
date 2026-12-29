<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/**
 * A config as the text somebody typed: its value, and where each part of it
 * is, so that a problem can be shown on its line.
 *
 * PHP's json_decode() only says "Syntax error", with no place, silently keeps
 * the last of two equal keys, and turns 2.0 into 2 when the value is written
 * again. So the text is read here, by JSON's own grammar, and what is stored
 * is this text, never a value written again from PHP.
 *
 *   value       what json_decode() gives (objects as stdClass); null when
 *               there is an error, or the text is blank
 *   error       the first mistake in the JSON, in Portuguese, or null
 *   duplicates  keys written twice in the same object
 */
final class JsonText
{
    /** Deeper than any config; stops a text made only of "[[[[...". */
    private const MOST_DEPTH = 60;

    /** An object inside a list goes on one line when it fits in this. */
    private const ONE_LINE = 100;

    public readonly mixed $value;

    /** @var array{line: int, column: int, message: string}|null */
    public readonly ?array $error;

    /** @var list<array{path: list<string|int>, line: int}> */
    public readonly array $duplicates;

    /** @var array<string, array{int, int, int}> path key => where its line starts being counted, and the value's start and end */
    private array $places = [];

    /** @var list<array{path: list<string|int>, line: int}> */
    private array $twice = [];

    private int $at = 0;

    private function __construct(public readonly string $text)
    {
        $value = null;
        $error = null;
        try {
            if (!mb_check_encoding($text, 'UTF-8')) {
                throw new JsonMistake('o texto tem caracteres inválidos', 0);
            }
            $this->space();
            if ($this->at < strlen($text)) {
                $this->value([], $this->at);
                $this->space();
                if ($this->at < strlen($text)) {
                    throw new JsonMistake('sobrou texto depois do fim: ' . $this->found(), $this->at);
                }
                $value = json_decode($text);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new JsonMistake('o JSON não pode ser lido (' . json_last_error_msg() . ')', 0);
                }
            }
        } catch (JsonMistake $mistake) {
            $before = substr($text, 0, $mistake->offset);
            $lineStart = strrpos($before, "\n");
            $error = [
                'line' => substr_count($before, "\n") + 1,
                'column' => mb_strlen($lineStart === false ? $before : substr($before, $lineStart + 1), 'UTF-8') + 1,
                'message' => $mistake->getMessage(),
            ];
            $this->places = [];
        }
        $this->value = $value;
        $this->error = $error;
        $this->duplicates = $error === null ? $this->twice : [];
    }

    public static function read(string $text): self
    {
        return new self($text);
    }

    public function isBlank(): bool
    {
        return trim($this->text) === '';
    }

    /**
     * The line of a part of the config: ['pontos', 'ACEPTS'] is the line where
     * "ACEPTS" is written. For a part that is not in the text, the line of the
     * closest one around it.
     *
     * @param list<string|int> $path
     */
    public function line(array $path): ?int
    {
        while ($path !== [] && !isset($this->places[self::key($path)])) {
            array_pop($path);
        }
        $place = $this->places[self::key($path)] ?? null;
        return $place === null ? null : substr_count(substr($this->text, 0, $place[0]), "\n") + 1;
    }

    /**
     * The value at the path, exactly as written; null when it is not there.
     *
     * @param list<string|int> $path
     */
    public function slice(array $path): ?string
    {
        $place = $this->places[self::key($path)] ?? null;
        return $place === null ? null : substr($this->text, $place[1], $place[2] - $place[1]);
    }

    /**
     * The same JSON with one line per part, easy to read. Only spaces and
     * line breaks change: every key, text and number stays as it was written.
     * The text itself when it has an error.
     */
    public function pretty(): string
    {
        return $this->error !== null || $this->isBlank() ? $this->text : $this->lines([], '', false);
    }

    /** @param list<string|int> $path */
    private function lines(array $path, string $indent, bool $inList): string
    {
        $raw = (string) $this->slice($path);
        if ($raw[0] !== '{' && $raw[0] !== '[') {
            return $raw;
        }
        $children = $this->children($path);
        [$open, $close] = $raw[0] === '{' ? ['{', '}'] : ['[', ']'];
        if ($children === []) {
            return $open . $close;
        }
        $deeper = $indent . '  ';
        $parts = [];
        foreach ($children as $child) {
            $label = $raw[0] === '{' ? $this->label($child) . ': ' : '';
            $parts[] = $label . $this->lines($child, $deeper, $raw[0] === '[');
        }
        // A list of plain values, and an object that is an item of a list
        // (a field, a column), are easier to read on one line.
        $line = $open . implode(', ', $parts) . $close;
        if (($inList || $raw[0] === '[') && !str_contains($line, "\n") && mb_strlen($line, 'UTF-8') <= self::ONE_LINE
            && ($raw[0] === '{' || !str_contains($line, '{'))) {
            return $line;
        }
        return $open . "\n" . $deeper . implode(",\n" . $deeper, $parts) . "\n" . $indent . $close;
    }

    /** @var array<string, list<list<string|int>>> path key => the paths right under it, in the order written */
    private array $under = [];

    /** @return list<list<string|int>> */
    private function children(array $path): array
    {
        return $this->under[self::key($path)] ?? [];
    }

    /** A key as it was written, with its quotes. */
    private function label(array $path): string
    {
        $start = $this->places[self::key($path)][0];
        return substr($this->text, $start, $this->textEnd($start) - $start);
    }

    /** @param list<string|int> $path */
    private static function key(array $path): string
    {
        return (string) json_encode(array_map('strval', $path), JSON_UNESCAPED_UNICODE);
    }

    // --- The grammar -----------------------------------------------------------

    /**
     * @param list<string|int> $path
     * @param int $label where the part begins: its key, or the value in a list
     */
    private function value(array $path, int $label): void
    {
        if (count($path) > self::MOST_DEPTH) {
            throw new JsonMistake('há partes demais uma dentro da outra', $this->at);
        }
        $start = $this->at;
        $next = $this->text[$start] ?? '';
        if ($next === '{') {
            $this->object($path);
        } elseif ($next === '[') {
            $this->list($path);
        } elseif ($next === '"') {
            $this->text();
        } elseif (preg_match('/-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?(?![\w.])|(?:true|false|null)(?!\w)/A', $this->text, $match, 0, $start) === 1) {
            $this->at += strlen($match[0]);
        } else {
            throw new JsonMistake(match (true) {
                $next === "'" => 'use aspas duplas ("), não simples (\')',
                $next === '' => 'o texto termina antes da hora: falta um valor',
                $next === '}' || $next === ']' => 'falta um valor, ou sobrou uma vírgula, antes de ' . $next,
                $next === ',' => 'há uma vírgula sobrando, ou falta um valor antes dela',
                preg_match('/[A-Za-z_$]/', $next) === 1 => 'falta colocar este texto entre aspas duplas: ' . $this->found(),
                default => 'era esperado um valor, mas há ' . $this->found(),
            }, $start);
        }
        $this->places[self::key($path)] = [$label, $start, $this->at];
    }

    /** @param list<string|int> $path */
    private function object(array $path): void
    {
        $opened = $this->at++;
        $keys = [];
        $this->space();
        if (($this->text[$this->at] ?? '') === '}') {
            $this->at++;
            return;
        }
        while (true) {
            $label = $this->at;
            $next = $this->text[$label] ?? '';
            if ($next !== '"') {
                throw new JsonMistake(match (true) {
                    $next === '' => 'falta fechar a chave { aberta na linha ' . (substr_count(substr($this->text, 0, $opened), "\n") + 1),
                    $next === '}' => 'há uma vírgula sobrando antes de }',
                    $next === ',' => 'há uma vírgula sobrando',
                    default => 'era esperado um nome entre aspas duplas, mas há ' . $this->found(),
                }, $label);
            }
            $name = $this->text();
            $child = [...$path, $name];
            if (isset($keys[$name])) {
                $this->twice[] = ['path' => $child, 'line' => substr_count(substr($this->text, 0, $label), "\n") + 1];
            } else {
                $this->under[self::key($path)][] = $child;
            }
            $keys[$name] = true;
            $this->space();
            if (($this->text[$this->at] ?? '') !== ':') {
                throw new JsonMistake('faltam os dois-pontos (:) depois de "' . $name . '"', $this->at);
            }
            $this->at++;
            $this->space();
            $this->value($child, $label);
            $this->space();
            if ($this->separator('}', $opened)) {
                return;
            }
        }
    }

    /** @param list<string|int> $path */
    private function list(array $path): void
    {
        $opened = $this->at++;
        $this->space();
        if (($this->text[$this->at] ?? '') === ']') {
            $this->at++;
            return;
        }
        for ($index = 0; ; $index++) {
            $child = [...$path, $index];
            $this->under[self::key($path)][] = $child;
            $this->value($child, $this->at);
            $this->space();
            if ($this->separator(']', $opened)) {
                return;
            }
        }
    }

    /** Reads the "," or the end. @return bool whether it was the end */
    private function separator(string $end, int $opened): bool
    {
        $next = $this->text[$this->at] ?? '';
        if ($next === $end) {
            $this->at++;
            return true;
        }
        if ($next !== ',') {
            throw new JsonMistake($next === ''
                ? 'falta fechar ' . $this->text[$opened] . ' com ' . $end . ' (aberto na linha ' . (substr_count(substr($this->text, 0, $opened), "\n") + 1) . ')'
                : 'falta uma vírgula, ou ' . $end . ', antes de ' . $this->found(), $this->at);
        }
        $this->at++;
        $this->space();
        return false;
    }

    /** Reads a text in quotes. @return string its value */
    private function text(): string
    {
        $start = $this->at;
        $end = $this->textEnd($start);
        $this->at = $end;
        return (string) json_decode(substr($this->text, $start, $end - $start));
    }

    private function textEnd(int $start): int
    {
        if (preg_match('/"(?:[^"\\\\\x00-\x1F]++|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+"/A', $this->text, $match, 0, $start) === 1) {
            return $start + strlen($match[0]);
        }
        preg_match('/"(?:[^"\\\\\x00-\x1F]++|\\\\(?:["\\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+/A', $this->text, $match, 0, $start);
        $stopped = $start + strlen($match[0]);
        throw new JsonMistake(match ($this->text[$stopped] ?? '') {
            '\\' => 'depois de \\ só pode vir " \\ / b f n r t ou u com 4 dígitos (para escrever uma \\, use duas)',
            "\t" => 'há uma tabulação dentro do texto entre aspas; use espaço ou \\t',
            default => 'falta fechar as aspas deste texto na mesma linha',
        }, ($this->text[$stopped] ?? '') === '\\' || ($this->text[$stopped] ?? '') === "\t" ? $stopped : $start);
    }

    private function space(): void
    {
        $this->at += strspn($this->text, " \t\r\n", $this->at);
    }

    /** The word or sign at this point, for a message. */
    private function found(): string
    {
        if (preg_match('/\G"[^"\r\n]{0,30}"/', $this->text, $match, 0, $this->at) === 1) {
            return $match[0];  // a whole name says more than its first quote
        }
        if ($this->at >= strlen($this->text)) {
            return 'o fim do texto';
        }
        preg_match('/[\w$.\-]{1,20}|./usA', $this->text, $match, 0, $this->at);
        return '"' . ($match[0] ?? '?') . '"';
    }
}
