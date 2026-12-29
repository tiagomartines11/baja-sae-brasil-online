<?php
declare(strict_types=1);

namespace Baja\Equipes;

use Baja\Notas\ScoreRows;

/** What every change of the registry has in common: used by Schools, Teams and CarLinks. */
final class Change
{
    private const DUPLICATE_KEY = 1062;

    /**
     * Runs a change: all of it happens, or none.
     *
     * @template T
     * @param callable(): T $work may run again from the start, when MySQL asks
     * @return T
     * @throws Refused
     */
    public static function run(callable $work): mixed
    {
        return ScoreRows::step($work);
    }

    /**
     * Stores a record over the one that is there, and writes the history.
     * Call it with the record locked.
     *
     * @param array<string, mixed> $stored the record as it is
     * @param array<string, mixed> $new the fields that were typed, checked
     * @param string $opened Records::version() of what the person had on the screen
     * @return string Records::version() of what is stored now
     */
    public static function save(Kind $kind, int $id, array $stored, array $new, string $opened, string $user): string
    {
        $after = array_merge($stored, $new);
        if ($after === $stored) {
            return Records::version($stored); // also when somebody else saved exactly the same
        }
        if (Records::version($stored) !== $opened) {
            $last = History::last($kind, $id);
            throw new Refused(Refused::CONFLICT, ($last['by'] ?? 'Outra pessoa') . ' salvou enquanto você editava. Nada seu foi salvo ainda. Confira: salvar de novo grava o que está na sua tela por cima.', stored: $stored);
        }
        self::unique($kind, static fn() => Records::update($kind, $id, $new));
        History::add($kind, $id, $kind === Kind::TEAM ? $id : null, History::SAVED, $user, $stored, $after);
        return Records::version($after);
    }

    /** @param array<string, mixed> $fields */
    public static function create(Kind $kind, array $fields, string $user): int
    {
        $id = self::unique($kind, static fn(): int => Records::insert($kind, $fields));
        History::add($kind, $id, $kind === Kind::TEAM ? $id : null, History::CREATED, $user, null, $fields);
        return $id;
    }

    /** @param array<string, mixed> $stored */
    public static function delete(Kind $kind, int $id, array $stored, string $user): void
    {
        Records::delete($kind, $id);
        History::add($kind, $id, $kind === Kind::TEAM ? $id : null, History::DELETED, $user, $stored, null);
    }

    /**
     * Two names that differ only in accents or capitals are the same one: the
     * database refuses the second, and here that becomes a message.
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    private static function unique(Kind $kind, callable $write): mixed
    {
        try {
            return $write();
        } catch (\Throwable $error) {
            for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && ($cause->errorInfo[1] ?? null) === self::DUPLICATE_KEY) {
                    throw Refused::invalid(['name' => match ($kind) {
                        Kind::SCHOOL => 'Já existe uma escola com este nome (acentos e maiúsculas não contam).',
                        Kind::CAMPUS => 'Esta escola já tem um campus com este nome (acentos e maiúsculas não contam).',
                        Kind::TEAM => 'Este campus já tem uma equipe com este nome neste programa (acentos e maiúsculas não contam).',
                    }]);
                }
            }
            throw $error;
        }
    }
}
