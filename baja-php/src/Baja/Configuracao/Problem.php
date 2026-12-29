<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** One thing that is wrong, or probably wrong, with a config. */
final class Problem
{
    /** Saving is refused, unless the stored config has the same problem already. */
    public const ERROR = 'error';
    /** Shown, never in the way. */
    public const WARNING = 'warning';

    /**
     * @param string $code    what kind of problem: 'json', 'formula', 'circle'... (docs/app-api.yaml lists them)
     * @param string $where   the part of the config, in words: 'pontos › ACEPTS', 'coluna "Total"'; "" for the whole
     * @param string $message what is wrong and, when it helps, what to do. In Portuguese
     * @param ?int   $line    its line in the text, counting from 1
     * @param bool   $isNew   false when the stored config has the same problem
     * @param list<list<string>> $paths the parts it is about, as keys: [['pontos', 'ACEPTS']]. A circle has several
     * @param list<Mark> $marks   what is wrong inside the formula, when it is about one
     * @param ?string $suggestion for a name nothing gives, the one that was probably meant, without the "$"
     */
    public function __construct(
        public readonly string $severity,
        public readonly string $code,
        public readonly string $where,
        public readonly string $message,
        public readonly ?int $line = null,
        public readonly bool $isNew = true,
        public readonly array $paths = [],
        public readonly array $marks = [],
        public readonly ?string $suggestion = null,
    ) {
    }

    public function blocks(): bool
    {
        return $this->severity === self::ERROR && $this->isNew;
    }

    /** The same problem in another version of the config, wherever it is written there. */
    public function key(): string
    {
        return $this->code . '|' . $this->where . '|' . $this->message;
    }

    public function known(): self
    {
        return new self($this->severity, $this->code, $this->where, $this->message, $this->line, false, $this->paths, $this->marks, $this->suggestion);
    }
}
