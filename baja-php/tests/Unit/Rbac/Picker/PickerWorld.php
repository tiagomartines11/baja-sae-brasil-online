<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Rbac\Picker;

use Baja\Rbac\Picker\EventWindow;
use Baja\Rbac\Picker\PlaceCatalog;
use Baja\Rbac\Picker\PlacePicker;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Role\Role;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use DateTimeImmutable;

/**
 * A made-up world for the place picker's unit tests (BAJAAPP-116). No
 * database: the programs, events, provas and queues are written out here.
 *
 * "Today" is 1 December 2026.
 *
 *     platform
 *       BAJA            Baja SAE BRASIL
 *         27BR          no dates yet ("a definir")                 prova END
 *         26BR          25 to 29 March 2026 (long over)           prova END
 *         BAJA_SU       Baja Sul (a region, under BAJA)
 *           26SU        20 to 22 November 2026 (ended 9 days ago)  provas END, TRA, SUS, AVF; queue 1
 *           25SU        20 to 23 November 2025 (a year ago)        prova END
 *         BAJA_SE       Baja Sudeste (a region, under BAJA)
 *           26SE        10 to 12 December 2026 (still to come)     prova END
 *       AERO            AeroDesign
 *         26AR          5 to 7 December 2026 (still to come)       prova PRJ
 *         AERO_FORUM    Fórum AeroDesign (under AERO), no events
 *       DRONE           Fórmula Drone, INACTIVE
 *         25FD          1 to 2 May 2025                            prova COR
 *
 * Every Enduro (END) has lap counting (prova type "laps"); every other
 * prova is judged ("normal"). That matters only to the lap-counting roles
 * (lapCounter() below), which are offered on lap-counted provas alone.
 *
 * Who may give roles where is a list of places the person "holds
 * role.grant on" (mayGrantOn below): holding a place reaches it and
 * everything under it, as in the real RBAC.
 */
trait PickerWorld
{
    private static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01 10:00:00');
    }

    private static function catalog(): PlaceCatalog
    {
        $programa = fn(string $id, ?string $parent, string $nome, int $ordem, bool $ativo = true)
            => ['id' => $id, 'parent' => $parent, 'nome' => $nome, 'ordem' => $ordem, 'ativo' => $ativo];
        $evento = fn(string $id, string $programa, ?string $inicio, ?string $fim, string $data = '')
            => ['id' => $id, 'programa' => $programa, 'nome' => "Evento $id", 'data' => $data, 'inicio' => $inicio, 'fim' => $fim, 'ano' => null];
        $prova = fn(string $evento, string $id, string $nome, string $tipo = 'normal') => ['evento' => $evento, 'id' => $id, 'nome' => $nome, 'tipo' => $tipo];

        return new PlaceCatalog(
            [
                // Deliberately not in tree order: the catalog sorts them.
                $programa('DRONE', null, 'Fórmula Drone', 70, false),
                $programa('AERO_FORUM', 'AERO', 'Fórum AeroDesign', 30),
                $programa('BAJA_SE', 'BAJA', 'Baja Sudeste', 12),
                $programa('AERO', null, 'AeroDesign', 20),
                $programa('BAJA_SU', 'BAJA', 'Baja Sul', 11),
                $programa('BAJA', null, 'Baja SAE BRASIL', 10),
            ],
            [
                $evento('27BR', 'BAJA', null, null, 'a definir'),
                $evento('26BR', 'BAJA', '2026-03-25', '2026-03-29'),
                $evento('26SU', 'BAJA_SU', '2026-11-20', '2026-11-22'),
                $evento('25SU', 'BAJA_SU', '2025-11-20', '2025-11-23'),
                $evento('26SE', 'BAJA_SE', '2026-12-10', '2026-12-12'),
                $evento('26AR', 'AERO', '2026-12-05', '2026-12-07'),
                $evento('25FD', 'DRONE', '2025-05-01', '2025-05-02'),
            ],
            [
                $prova('27BR', 'END', 'Enduro', 'laps'),
                $prova('26BR', 'END', 'Enduro', 'laps'),
                // Out of order on purpose: listed by name (Aceleração, Enduro, Suspensão, Tração).
                $prova('26SU', 'TRA', 'Tração'),
                $prova('26SU', 'END', 'Enduro', 'laps'),
                $prova('26SU', 'SUS', 'Suspensão'),
                $prova('26SU', 'AVF', 'Aceleração e Velocidade Final'),
                $prova('25SU', 'END', 'Enduro', 'laps'),
                $prova('26SE', 'END', 'Enduro', 'laps'),
                $prova('26AR', 'PRJ', 'Projeto'),
                $prova('25FD', 'COR', 'Corrida'),
            ],
            [['evento' => '26SU', 'id' => 1, 'nome' => 'ICTS']],
        );
    }

    /**
     * A picker for someone holding role.grant on each of $held, e.g.
     * ['programa:BAJA_SU'] for a manager of Baja Sul, ['platform:'] for a
     * platform admin.
     *
     * @param string[] $held
     */
    private static function pickerFor(array $held): PlacePicker
    {
        $catalog = self::catalog();
        $mayGrantOn = function (ScopeNode $node) use ($held, $catalog): bool {
            foreach (self::selfAndAbove($node, $catalog) as $key) {
                if (in_array($key, $held, true)) {
                    return true;
                }
            }
            return false;
        };
        return new PlacePicker($catalog, $mayGrantOn, new EventWindow(self::today()));
    }

    /** The node's key and the keys of every node above it, up to the platform. @return string[] */
    private static function selfAndAbove(ScopeNode $node, PlaceCatalog $catalog): array
    {
        $keys = [$node->key()];
        $programa = null;
        if ($node->type === ScopeType::PROVA || $node->type === ScopeType::FILA) {
            $evento = $node->eventoId();
            $keys[] = 'evento:' . $evento;
            $programa = $catalog->eventos[$evento]['programa'] ?? null;
        } elseif ($node->type === ScopeType::EVENTO) {
            $programa = $catalog->eventos[$node->id]['programa'] ?? null;
        } elseif ($node->type === ScopeType::PROGRAMA) {
            $keys = [];
            $programa = $node->id;
        }
        if ($programa !== null) {
            foreach ([$programa, ...$catalog->programasAbove($programa)] as $p) {
                $keys[] = 'programa:' . $p;
            }
        }
        $keys[] = 'platform:';
        return array_values(array_unique($keys));
    }

    /**
     * A role, as the database would hold it.
     *
     * @param ScopeType[] $allowedAt
     */
    private static function role(string $code, string $name, array $allowedAt): Role
    {
        return new Role(1, $code, $name, null, false, $allowedAt, [Permission::PROVA_ENTER_SCORES]);
    }

    private static function judge(): Role
    {
        return self::role('judge', 'Juiz', [ScopeType::PROVA]);
    }

    private static function eventManager(): Role
    {
        return self::role('event_manager', 'Gestor de evento', [ScopeType::EVENTO]);
    }

    private static function certificateManager(): Role
    {
        return self::role('certificate_manager', 'Gestor de certificados', [ScopeType::PROGRAMA]);
    }

    /** The lap counter: counting laps, on a prova, and nothing else. */
    private static function lapCounter(): Role
    {
        return new Role(1, 'lap_counter', 'Contador de voltas', null, false, [ScopeType::PROVA], [Permission::CONTAGEM_COUNT]);
    }

    /** A made-up role allowed on a whole event AND on its provas. */
    private static function eventOrProva(): Role
    {
        return self::role('zz_evento_ou_prova', 'Ajudante', [ScopeType::EVENTO, ScopeType::PROVA]);
    }

    /** The values of a level's options, in order. @return string[] */
    private static function values(array $level): array
    {
        return array_map(fn(array $option) => $option['valor'], $level['opcoes']);
    }
}
