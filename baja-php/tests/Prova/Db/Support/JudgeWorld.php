<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db\Support;

use Baja\Model\Map\EquipeTableMap;
use Baja\Model\Map\InputTableMap;
use Baja\Model\Map\ProvaTableMap;
use Baja\Model\ProvaQuery;
use PDO;
use Propel\Runtime\Propel;

/**
 * The small made-up event the tests of the judges' saves run in, and the
 * questions they ask about it.
 *
 * WHAT IS IN IT
 *
 * Cars 1 to 45 (all invented; car 9 is absent), two judges who may score
 * every prova below, and these provas:
 *
 *   NOR  a normal prova: the judge fills in one form per car. It has one
 *        field of each kind. Its points are 100 for the lowest time T and
 *        proportionally fewer for the others, plus a penalty PEN (zero or
 *        negative). So saving ONE car can change the points of EVERY car,
 *        which is what makes a recalculation necessary.
 *   ROL  a "rolling" prova (penalties at the endurance): every save ADDS an
 *        entry to the car's list.
 *   LAP  a lap counting prova: the count writes VOLTAS, LAST and BEST, and
 *        people type DESCLAS.
 *
 * Each test class uses an event id of its own, so that classes can run at
 * the same time. Everything is removed at the end: all the rows hang off
 * the event (ON DELETE CASCADE), except the judge and the log lines.
 */
final class JudgeWorld
{
    public const CARS = 45;
    public const ABSENT = 9;

    /** A second judge, for two people on the same car. */
    public readonly string $otherJudge;

    public function __construct(public readonly PDO $database, public readonly string $event, public readonly string $judge)
    {
        $this->otherJudge = $judge . '_b';
    }

    public function create(): void
    {
        $this->remove();  // left over from a run that was interrupted
        $this->database->beginTransaction();  // one write to disk instead of sixty
        $this->execute(
            "INSERT INTO evento (evento_id, titulo, nome, tipo, ano, ativo, finalizado, spoilers, programa_id) VALUES (?, 'Fixture BAJAAPP-136', 'Evento de teste (notas)', 0, 2004, 0, 0, 0, 'BAJA')",
            [$this->event]
        );
        for ($car = 1; $car <= self::CARS; $car++) {
            $this->execute(
                "INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado, presente, desclassificado) VALUES (?, ?, 'ESCOLA DE TESTE', ?, 'SP', ?, 0)",
                [$this->event, $car, 'EQUIPE ' . $car, $car === self::ABSENT ? 0 : 1]
            );
        }
        $this->addProva('NOR', 'Prova normal', [
            'inputs' => [
                ['code' => 'PRES', 'name' => 'Presente', 'type' => 'enum', 'options' => ['SIM', 'NÃO'], 'pass' => 1],
                ['code' => 'T', 'name' => 'Tempo [s]', 'type' => 'number', 'precision' => 2, 'pass' => 1, 'sensitive' => true],
                ['code' => 'PEN', 'name' => 'Penalidade', 'type' => 'number', 'precision' => 1, 'negative' => true, 'pass' => 1],
                ['code' => 'HORA', 'name' => 'Hora', 'type' => 'time', 'pass' => 1],
                ['code' => 'ITENS', 'name' => 'Itens', 'type' => 'enum', 'options' => ['A', 'B', 'C'], 'multiple' => true, 'pass' => 2],
                ['code' => 'NOTA', 'name' => 'Nota', 'type' => 'enum-assoc', 'options' => [['Bom', '10'], ['Ruim', '0']], 'pass' => 2],
            ],
            'min_max' => ['T' => '$T'],
            'pontos' => ['NORPTS' => '$T ? ROUND(100 * $Tmin / $T, 2) + $PEN : 0'],
        ]);
        $this->addProva('ROL', 'Penalizações', [
            'type' => 'rolling',
            'inputs' => [
                ['code' => 'PTS', 'name' => 'Pontos', 'type' => 'number', 'pass' => 1],
                ['code' => 'MOT', 'name' => 'Motivo', 'type' => 'enum', 'options' => ['Excesso', 'Bandeira'], 'pass' => 1],
            ],
        ]);
        $this->addProva('LAP', 'Enduro', [
            'type' => 'laps',
            'inputs' => [
                ['code' => 'VOLTAS', 'name' => 'Voltas', 'type' => 'number'],
                ['code' => 'LAST', 'name' => 'Última passagem (s)', 'type' => 'number'],
                ['code' => 'BEST', 'name' => 'Melhor volta (s)', 'type' => 'number'],
                ['code' => 'DESCLAS', 'name' => 'Desclassificado', 'type' => 'enum', 'options' => ['SIM', 'NÃO'], 'pass' => 1],
            ],
            'min_max' => ['V' => '$VOLTAS'],
            'pontos' => ['LAPPTS' => "\$DESCLAS=='SIM' ? 0 : (400 * \$VOLTAS / \$Vmax)"],
        ]);
        $this->execute("INSERT INTO user (username, permissions) VALUES (?, ''), (?, '')", [$this->judge, $this->otherJudge]);
        // Each with a forum account of their own: several of these worlds may exist at the same time.
        $this->execute('UPDATE user SET forum_user_id = 800000 + user_id WHERE username IN (?, ?)', [$this->judge, $this->otherJudge]);
        foreach (['NOR', 'ROL', 'LAP'] as $prova) {
            $this->letJudgeScore($prova);
        }
        $this->database->commit();
    }

    public function remove(): void
    {
        if ($this->database->inTransaction()) {
            $this->database->rollBack();
        }
        // Only tests ever delete grants; this one removes the judge's own.
        $this->execute('DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username IN (?, ?)', [$this->judge, $this->otherJudge]);
        $this->execute('DELETE FROM user WHERE username IN (?, ?)', [$this->judge, $this->otherJudge]);
        $this->execute('DELETE FROM log WHERE pagina LIKE ?', [$this->event . '\_%']);
        $this->execute('DELETE FROM evento WHERE evento_id = ?', [$this->event]);
    }

    /** @param array<string, mixed> $params the prova's configuration */
    public function addProva(string $prova, string $name, array $params): void
    {
        $this->execute(
            "INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES (?, ?, ?, 1, ?, '{}')",
            [$this->event, $prova, $name, json_encode($params)]
        );
    }

    /**
     * A results page that ranks these provas by a formula. "GER" becomes the
     * resultado "13SE_GER".
     *
     * @param list<string> $provas
     */
    public function addResultado(string $id, string $name, array $provas, string $points): void
    {
        $this->execute('INSERT INTO resultado (evento_id, resultado_id, nome, inputs, colunas) VALUES (?, ?, ?, ?, ?)', [
            $this->event, $this->event . '_' . $id, $name, '| ' . implode(' | ', $provas) . ' |',  // as Propel stores a list
            json_encode(['pos' => 'Pontos', 'colunas' => [
                ['header' => 'Pos', 'val' => 'Pos'], ['header' => 'Equipe', 'val' => 'Equipe'], ['header' => 'Pontos', 'val' => $points],
            ]]),
        ]);
    }

    public function letJudgeScore(string $prova, string $role = 'judge'): void
    {
        $this->execute(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
             SELECT u.user_id, r.role_id, 'prova', ?, NULL, NOW(), NULL
             FROM user u JOIN role r ON r.code = ? WHERE u.username IN (?, ?)",
            [$this->event . '/' . $prova, $role, $this->judge, $this->otherJudge]
        );
    }

    /** Lets the judge also manage the event: "Refresh Pontos" is on a page for whoever does. */
    public function letJudgeManageTheEvent(): void
    {
        $this->execute(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
             SELECT u.user_id, r.role_id, 'evento', ?, NOW() FROM user u JOIN role r ON r.code = 'event_manager' WHERE u.username = ?",
            [$this->event, $this->judge]
        );
    }

    /** Puts a score straight into the database, as if saved long ago. Its points are not worked out. */
    public function putScore(string $prova, int $car, array $dados): void
    {
        $this->execute(
            "INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES (?, ?, ?, ?, '{}', '{}')",
            [$this->event, $prova, $car, json_encode($dados)]
        );
    }

    /** What is stored for the car: its typed values, or null when it has no row at all. */
    public function stored(string $prova, int $car): ?array
    {
        $dados = $this->one('SELECT dados FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?', [$this->event, $prova, $car]);
        return $dados === false ? null : json_decode((string)$dados, true);
    }

    /** How many times a person saved the car, as stored; null when it has no row. */
    public function version(string $prova, int $car): ?int
    {
        $version = $this->one('SELECT versao FROM input WHERE evento_id = ? AND prova_id = ? AND equipe_id = ?', [$this->event, $prova, $car]);
        return $version === false ? null : (int)$version;
    }

    /** Whether the prova is marked "points outdated" (table recalculo). */
    public function isOutdated(string $prova): bool
    {
        return (bool)$this->one('SELECT pedido > feito FROM recalculo WHERE evento_id = ? AND prova_id = ?', [$this->event, $prova]);
    }

    /** @return array<int, mixed> car => its stored points (the prova's first and only column) */
    public function points(string $prova): array
    {
        $statement = $this->database->prepare('SELECT equipe_id, pontos FROM input WHERE evento_id = ? AND prova_id = ? ORDER BY equipe_id');
        $statement->execute([$this->event, $prova]);
        $points = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$car, $pontos]) {
            $points[(int)$car] = array_values((array)json_decode((string)$pontos, true))[0] ?? null;
        }
        return $points;
    }

    /** @return list<array{user: string, car: ?int, data: array}> the prova's log lines, oldest first */
    public function logLines(string $prova): array
    {
        $statement = $this->database->prepare('SELECT user, equipe, dados FROM log WHERE pagina = ? ORDER BY id');
        $statement->execute([$this->event . '_' . $prova]);
        return array_map(
            fn(array $row) => ['user' => (string)$row[0], 'car' => $row[1] === null ? null : (int)$row[1], 'data' => json_decode((string)$row[2], true)],
            $statement->fetchAll(PDO::FETCH_NUM),
        );
    }

    /**
     * Works the whole prova out again from what is stored, and gives the
     * points. The reference the other tests compare with: if the points
     * stored before calling this are different, some car was left outdated.
     */
    public function pointsAfterAFullRecalculation(string $prova): array
    {
        self::asInARequest(fn() => ProvaQuery::create()->filterByEventoId($this->event)->findOneByProvaId($prova)->refreshVarsAndPontos());
        return $this->points($prova);
    }

    /**
     * Runs the application's code in this process the way a web request
     * does: Propel starts empty and hands the same object back for the same
     * row. The calculation of the points relies on that. (The database tests
     * switch it off, see WritableTestDatabase.)
     */
    public static function asInARequest(callable $work): mixed
    {
        Propel::enableInstancePooling();
        try {
            foreach ([InputTableMap::class, ProvaTableMap::class, EquipeTableMap::class] as $map) {
                $map::clearInstancePool();
            }
            return $work();
        } finally {
            Propel::disableInstancePooling();
        }
    }

    public function one(string $sql, array $params): mixed
    {
        $statement = $this->database->prepare($sql);
        $statement->execute($params);
        return $statement->fetchColumn();
    }

    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->database->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }
}
