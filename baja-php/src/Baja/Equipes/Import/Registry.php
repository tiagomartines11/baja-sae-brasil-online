<?php
declare(strict_types=1);

namespace Baja\Equipes\Import;

use Baja\Equipes\History;
use Baja\Equipes\Kind;
use Baja\Equipes\Records;
use Baja\Equipes\TopProgram;

/** What the database has when the import starts: all that Plan needs to know, so that Plan itself never reads it. */
final class Registry
{
    /**
     * @param array<string, string> $programs event => the program at the top of its branch
     * @param array<string, array{name: string, team: ?int}> $cars "26BR/25" => the car
     * @param array<int, array<string, mixed>> $schools id => fields
     * @param array<int, array<string, mixed>> $campuses id => fields
     * @param array<int, array<string, mixed>> $teams id => fields
     * @param array<string, string> $lastActions car => what was last done to its link
     * @param array<string, int> $imported car => the team that an import gave it, even if it was moved afterwards
     */
    public function __construct(
        public readonly array $programs = [],
        public readonly array $cars = [],
        public readonly array $schools = [],
        public readonly array $campuses = [],
        public readonly array $teams = [],
        public readonly array $lastActions = [],
        public readonly array $imported = [],
    ) {
    }

    /** @param bool $toChange keeps the schools, campuses and teams as they are until the transaction ends */
    public static function read(bool $toChange): self
    {
        $records = [];
        foreach ([Kind::SCHOOL, Kind::CAMPUS, Kind::TEAM] as $kind) {
            $records[$kind->value] = [];
            foreach (Records::rows("SELECT * FROM {$kind->table()} ORDER BY {$kind->idColumn()}" . ($toChange ? ' FOR UPDATE' : '')) as $row) {
                $records[$kind->value][(int) $row[$kind->idColumn()]] = Records::fromRow($kind, $row);
            }
        }
        $tree = TopProgram::tree();
        $programs = $cars = $lastActions = $imported = [];
        // Without the test events: their cars are of no team.
        foreach (Records::rows('SELECT evento_id, programa_id FROM evento WHERE teste = 0') as $row) {
            $programs[$row['evento_id']] = $tree->topOf($row['programa_id']);
        }
        foreach (Records::rows('SELECT evento_id, equipe_id, equipe, equipe_permanente_id FROM equipe JOIN evento USING (evento_id) WHERE teste = 0 ORDER BY evento_id, equipe_id') as $row) {
            $cars[History::carId($row['evento_id'], (int) $row['equipe_id'])] = [
                'name' => $row['equipe'],
                'team' => $row['equipe_permanente_id'] === null ? null : (int) $row['equipe_permanente_id'],
            ];
        }
        foreach (Records::rows('SELECT registro_id, acao, equipe_permanente_id FROM equipe_historico WHERE tipo = ? ORDER BY historico_id', [Kind::CAR->value]) as $row) {
            if (in_array($row['acao'], [History::CREATED, History::SAVED], true)) {
                continue; // about the car's data, not about its team
            }
            if ($row['acao'] === History::DELETED) {
                // Another car may have its number now.
                unset($lastActions[$row['registro_id']], $imported[$row['registro_id']]);
                continue;
            }
            $lastActions[$row['registro_id']] = $row['acao'];
            if ($row['acao'] === History::IMPORTED) {
                $imported[$row['registro_id']] = (int) $row['equipe_permanente_id'];
            }
        }
        return new self($programs, $cars, $records['instituicao'], $records['campus'], $records['equipe'], $lastActions, $imported);
    }
}
