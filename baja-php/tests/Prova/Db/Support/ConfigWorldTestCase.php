<?php
declare(strict_types=1);

namespace Baja\Tests\Prova\Db\Support;

use Baja\Tests\Support\WritableTestDatabase;

/**
 * What the tests of the new config editors share (BAJAAPP-35).
 *
 * BACKGROUND
 *
 * A "prova" is one test of the competition, and a "resultado" is a results
 * page that shows and ranks one or more provas. Each has a CONFIG, a text in
 * a format called JSON: the prova's says which fields the judges fill in and
 * how the points are worked out; the resultado's says which columns the page
 * has. The event has a third one, the menu of the results site.
 *
 * Whoever edits a config is called the admin here.
 *
 * THE EVENT
 *
 * JudgeWorld's made-up event (cars 1 to 45; provas NOR, ROL and LAP), and:
 *
 *   resultado NOR   the page of the prova NOR: position, points
 *   resultado LAP   the page of LAP
 *   prova BON       a bonus nobody types: 10 points for who is in the top 2
 *                   of the resultado NOR. So changing NOR's config can change
 *                   the points of BON as well
 *   resultado GER   the overall page: NOR + BON
 *
 * Cars 1 to 4 have a time in NOR: 10, 20, 30 and 40 seconds. NOR gives
 * 100 * (lowest time) / (the car's time), so 100, 50, 33.33 and 25 points.
 */
abstract class ConfigWorldTestCase extends JudgeWorldTestCase
{
    use AppApi {
        setUp as private setUpApi;
    }

    /** Manages the event, so may edit every config of it. Not a judge. */
    protected string $admin;

    protected function setUp(): void
    {
        $this->setUpApi();
        $world = $this->world;
        $this->admin = $world->judge . '_adm';
        $this->removeAdmin();
        $world->execute("INSERT INTO user (username, permissions) VALUES (?, '')", [$this->admin]);
        $world->execute(
            "INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_at)
             SELECT u.user_id, r.role_id, 'evento', ?, NOW() FROM user u JOIN role r ON r.code = 'event_manager' WHERE u.username = ?",
            [static::EVENT, $this->admin]
        );
        $world->addProva('BON', 'Bônus', [
            'posicoes' => ['P_NOR' => ['resultado' => static::EVENT . '_NOR']],
            'pontos' => ['BONPTS' => '$P_NOR !== null && $P_NOR <= 2 ? 10 : 0'],
        ]);
        $this->addResultado('NOR', 'Normal', ['NOR'], '$NORPTS');
        $this->addResultado('LAP', 'Enduro', ['LAP'], '$LAPPTS');
        $this->addResultado('GER', 'Geral', ['NOR', 'BON'], '$NORPTS + $BONPTS');
        foreach ([1 => 10, 2 => 20, 3 => 30, 4 => 40] as $car => $time) {
            $world->putScore('NOR', $car, ['PRES' => 'SIM', 'T' => $time, 'PEN' => 0]);
        }
        $world->pointsAfterAFullRecalculation('NOR');
    }

    protected function tearDown(): void
    {
        if (isset($this->world)) {
            $this->removeAdmin();
        }
        parent::tearDown();
    }

    private function removeAdmin(): void
    {
        $this->world->execute('DELETE user_role FROM user_role JOIN user USING (user_id) WHERE user.username = ?', [$this->admin]);
        $this->world->execute('DELETE FROM user WHERE username = ?', [$this->admin]);
    }

    /** @param list<string> $provas */
    protected function addResultado(string $id, string $name, array $provas, string $points): void
    {
        $this->world->execute('INSERT INTO resultado (evento_id, resultado_id, nome, inputs, colunas) VALUES (?, ?, ?, ?, ?)', [
            static::EVENT, static::EVENT . '_' . $id, $name, '| ' . implode(' | ', $provas) . ' |',  // as Propel stores a list
            json_encode(['pos' => 'Pontos', 'colunas' => [
                ['header' => 'Pos', 'val' => 'Pos'], ['header' => 'Equipe', 'val' => 'Equipe'], ['header' => 'Pontos', 'val' => $points],
            ]]),
        ]);
    }

    /** The address of one config: 'prova'/'NOR', 'resultado'/'GER', 'menu'/''. */
    protected static function address(string $kind, string $id, string $more = ''): string
    {
        $which = ['prova' => "&p=$id", 'resultado' => '&r=' . static::EVENT . '_' . $id, 'menu' => ''][$kind];
        return "/api/app/config/$kind$more?evt=" . static::EVENT . $which;
    }

    /** @return array<string, mixed> the config as the editor opens it */
    protected function open(string $kind, string $id): array
    {
        $answer = $this->call('GET', self::address($kind, $id), judge: $this->admin);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return self::json($answer);
    }

    /**
     * Presses a button of the editor.
     *
     * @param array<string, mixed> $page what open() gave
     * @param array<string, mixed> $changes what the admin typed over it
     * @return array<string, mixed>
     */
    protected function press(string $action, array $page, array $changes = []): array
    {
        $id = str_replace(static::EVENT . '_', '', $page['id']);
        $answer = $this->call('POST', self::address($page['kind'], $id), $changes + [
            'action' => $action, 'name' => $page['name'], 'provas' => $page['provas'], 'text' => $page['text'], 'version' => $page['version'],
        ], $this->admin);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE));
        return self::json($answer);
    }

    protected function finishTheEvent(): void
    {
        $this->world->execute('UPDATE evento SET finalizado = 1 WHERE evento_id = ?', [static::EVENT]);
    }

    /** The text in the database, byte by byte. */
    protected function storedText(string $prova): string
    {
        return (string) $this->world->one('SELECT params FROM prova WHERE evento_id = ? AND prova_id = ?', [static::EVENT, $prova]);
    }
}
