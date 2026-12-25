<?php
declare(strict_types=1);

namespace Baja\Rbac\Picker;

/**
 * What the "Dar um papel" form holds at one moment (BAJAAPP-116), read
 * from the request: the role, one row per place set ("+ outro lugar"), the
 * ticked provas and queues, and the end date.
 *
 * The same fields come in three ways, and are read the same way:
 *
 *   - the form sent with "continuar" (no JavaScript), to show the next level;
 *   - the form sent with "Dar papel", to give the role;
 *   - the page's script asking ?lugares=1 with the form's fields, to show
 *     the next level without reloading.
 *
 * The fields, as the form names them:
 *
 *   role                       the role's code
 *   linhas[i][programa]        the program chosen in row i, or "platform", or "topo"
 *   linhas[i][evento]          the event chosen in row i, or "programa" (the whole program)
 *   linhas[i][anteriores]      1 when row i lists the older events too
 *   linhas[i][visto]           the program and event row i's provas were
 *                              listed for ("BAJA_SU/26SU"); see stale()
 *   papel_visto                the role the form's levels were shown for
 *   nodes[]                    the ticked places ("prova:26SU/END", "evento:26SU")
 *   valid_until                the end date typed, 'Y-m-d', or empty
 *
 * Anything malformed is dropped: this is only what the form offers.
 * RoleGranting judges every place that is finally sent.
 */
final class PickerState
{
    /** At most this many rows: a bound on what one request works out. */
    public const MAX_ROWS = 20;

    /**
     * @param array<int, array{programa: string, evento: string, anteriores: bool, visto: ?string}> $rows by row number
     * @param string[] $nodes the ticked places, "type:id"
     */
    public function __construct(
        public readonly string $roleCode,
        public readonly array $rows,
        public readonly array $nodes,
        public readonly ?string $roleSeen,
        public readonly string $validUntil,
    ) {
    }

    /** @param array<string, mixed> $input $_POST or $_GET */
    public static function fromRequest(array $input): self
    {
        $text = fn($value): string => is_string($value) ? trim($value) : '';

        $rows = [];
        foreach (is_array($input['linhas'] ?? null) ? $input['linhas'] : [] as $number => $row) {
            if (!is_int($number) || $number < 0 || $number > 99 || !is_array($row) || count($rows) >= self::MAX_ROWS) {
                continue;
            }
            $rows[$number] = [
                'programa' => $text($row['programa'] ?? null),
                'evento' => $text($row['evento'] ?? null),
                'anteriores' => ($row['anteriores'] ?? '') === '1',
                'visto' => isset($row['visto']) ? $text($row['visto']) : null,
            ];
        }
        if ($rows === []) {
            $rows[0] = self::emptyRow();
        }
        ksort($rows);

        $nodes = [];
        foreach (is_array($input['nodes'] ?? null) ? $input['nodes'] : [] as $value) {
            if (is_string($value) && $value !== '') {
                $nodes[$value] = true;
            }
        }

        return new self(
            $text($input['role'] ?? null),
            $rows,
            array_keys($nodes),
            isset($input['papel_visto']) ? $text($input['papel_visto']) : null,
            $text($input['valid_until'] ?? null),
        );
    }

    /** "+ outro lugar": the same, with one more empty row at the end. */
    public function withNewRow(): self
    {
        if (count($this->rows) >= self::MAX_ROWS) {
            return $this;
        }
        $rows = $this->rows;
        $rows[max(array_keys($rows)) + 1] = self::emptyRow();
        return new self($this->roleCode, $rows, $this->nodes, $this->roleSeen, $this->validUntil);
    }

    /** "remover" on a row: the same without it. The last row stays (emptied). */
    public function withoutRow(int $number): self
    {
        $rows = $this->rows;
        unset($rows[$number]);
        if ($rows === []) {
            $rows[0] = self::emptyRow();
        }
        return new self($this->roleCode, $rows, $this->nodes, $this->roleSeen, $this->validUntil);
    }

    /** @return array{programa: string, evento: string, anteriores: bool, visto: ?string} */
    public static function emptyRow(): array
    {
        return ['programa' => '', 'evento' => '', 'anteriores' => false, 'visto' => null];
    }

    public function isTicked(string $nodeKey): bool
    {
        return in_array($nodeKey, $this->nodes, true);
    }
}
