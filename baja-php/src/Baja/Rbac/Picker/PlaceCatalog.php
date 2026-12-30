<?php
declare(strict_types=1);

namespace Baja\Rbac\Picker;

use Baja\Programa\ProgramaTree;
use Baja\Rbac\Scope\ProvaTypes;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Every place a role could be given on, with what the role page's place
 * picker shows about it (BAJAAPP-116): the programs (name, parent, order,
 * active), the events (program, name, dates), their provas and queues.
 *
 * Plain data, read once per request. It says nothing about who may give
 * roles where: PlacePicker asks that of GrantableNodes' rule (role.grant
 * on the place or above) for each place it offers.
 *
 * Built from the database by fromDatabase(), or from arrays in the unit
 * tests (tests/Unit/Rbac/Picker), which is why the constructor takes the
 * rows as they are.
 */
final class PlaceCatalog
{
    /** @var array<string, array{id: string, parent: ?string, nome: string, ordem: int, ativo: bool}> by programa_id */
    public readonly array $programas;

    /** @var array<string, array{id: string, programa: string, nome: string, data: string, inicio: ?string, fim: ?string, ano: ?int}> by evento_id */
    public readonly array $eventos;

    /**
     * @var array<string, array<int, array{id: string, nome: string, tipo: string}>> evento_id => its provas, by name;
     *      tipo is prova.params "type" ("normal", "laps", ...), so the picker
     *      offers a lap-counting role only on provas with lap counting
     */
    public readonly array $provas;

    /** @var array<string, array<int, array{id: int, nome: string}>> evento_id => its queues, by number */
    public readonly array $filas;

    private ProgramaTree $tree;

    /**
     * @param array<int, array{id: string, parent: ?string, nome: string, ordem: int, ativo: bool}> $programas
     * @param array<int, array{id: string, programa: string, nome: string, data: string, inicio: ?string, fim: ?string, ano: ?int}> $eventos
     * @param array<int, array{evento: string, id: string, nome: string, tipo?: string}> $provas tipo "normal" when not given
     * @param array<int, array{evento: string, id: int, nome: string}> $filas
     */
    public function __construct(array $programas, array $eventos, array $provas, array $filas)
    {
        $byId = [];
        $parents = [];
        foreach ($programas as $programa) {
            $byId[$programa['id']] = $programa;
            $parents[$programa['id']] = $programa['parent'];
        }
        $this->programas = $byId;
        $this->tree = new ProgramaTree($parents);

        $eventosById = [];
        foreach ($eventos as $evento) {
            $eventosById[$evento['id']] = $evento;
        }
        $this->eventos = $eventosById;

        // Provas by name, as a person looks for them ("Enduro", "Tração"),
        // ignoring case and accents where PHP's intl extension is there.
        $provasByEvent = [];
        foreach ($provas as $prova) {
            $provasByEvent[$prova['evento']][] = ['id' => $prova['id'], 'nome' => $prova['nome'], 'tipo' => $prova['tipo'] ?? ProvaTypes::DEFAULT_TYPE];
        }
        foreach ($provasByEvent as &$list) {
            usort($list, fn(array $a, array $b) => self::compareNames($a['nome'], $b['nome']) ?: strcmp($a['id'], $b['id']));
        }
        unset($list);
        $this->provas = $provasByEvent;

        $filasByEvent = [];
        foreach ($filas as $fila) {
            $filasByEvent[$fila['evento']][] = ['id' => $fila['id'], 'nome' => $fila['nome']];
        }
        foreach ($filasByEvent as &$list) {
            usort($list, fn(array $a, array $b) => $a['id'] <=> $b['id']);
        }
        unset($list);
        $this->filas = $filasByEvent;
    }

    public static function fromDatabase(ConnectionInterface $con): self
    {
        $programas = [];
        foreach ($con->query('SELECT programa_id, parent_id, nome, ordem, ativo FROM programa')->fetchAll(PDO::FETCH_NUM) as [$id, $parent, $nome, $ordem, $ativo]) {
            $programas[] = ['id' => (string) $id, 'parent' => $parent === null ? null : (string) $parent, 'nome' => (string) $nome, 'ordem' => (int) $ordem, 'ativo' => (bool) $ativo];
        }

        $eventos = [];
        foreach ($con->query("SELECT evento_id, programa_id, IF(teste, CONCAT(nome, ' (teste)'), nome), data, data_inicio, data_fim, ano FROM evento")->fetchAll(PDO::FETCH_NUM) as [$id, $programa, $nome, $data, $inicio, $fim, $ano]) {
            $eventos[] = [
                'id' => (string) $id,
                'programa' => (string) $programa,
                // evento.nome and evento.data are stored with HTML entities (&nbsp;) for the public pages.
                'nome' => self::plainText((string) $nome),
                'data' => self::plainText((string) $data),
                'inicio' => $inicio === null ? null : (string) $inicio,
                'fim' => $fim === null ? null : (string) $fim,
                'ano' => $ano === null ? null : (int) $ano,
            ];
        }

        $provas = [];
        foreach ($con->query('SELECT evento_id, prova_id, nome, params FROM prova')->fetchAll(PDO::FETCH_NUM) as [$evento, $id, $nome, $params]) {
            $provas[] = [
                'evento' => (string) $evento,
                'id' => (string) $id,
                'nome' => (string) $nome,
                'tipo' => ProvaTypes::typeFromParams($params === null ? null : (string) $params),
            ];
        }

        $filas = [];
        foreach ($con->query('SELECT evento_id, fila_id, nome FROM fila')->fetchAll(PDO::FETCH_NUM) as [$evento, $id, $nome]) {
            $filas[] = ['evento' => (string) $evento, 'id' => (int) $id, 'nome' => (string) $nome];
        }

        return new self($programas, $eventos, $provas, $filas);
    }

    /** The program itself and every program under it, at any depth. @return string[] */
    public function programaAndBelow(string $programaId): array
    {
        return [$programaId, ...$this->tree->descendantsOf($programaId)];
    }

    /** The programs above this one, nearest first. @return string[] */
    public function programasAbove(string $programaId): array
    {
        return $this->tree->ancestorsOf($programaId);
    }

    /**
     * Every program, as a tree: each one followed by the programs under it
     * (siblings by programa.ordem, then code), the inactive ones moved to
     * the end. For the picker's program select.
     *
     * @return string[] programa_ids
     */
    public function programasInTreeOrder(): array
    {
        $children = [];
        foreach ($this->programas as $id => $programa) {
            $parent = $programa['parent'];
            // A parent that is not a program (bad data) puts it at the top.
            $children[$parent !== null && isset($this->programas[$parent]) ? $parent : ''][] = $id;
        }
        $bySiblingOrder = fn(string $a, string $b) => [$this->programas[$a]['ordem'], $a] <=> [$this->programas[$b]['ordem'], $b];
        foreach ($children as &$list) {
            usort($list, $bySiblingOrder);
        }
        unset($list);

        $ordered = [];
        $seen = [];
        $walk = function (string $parent) use (&$walk, &$ordered, &$seen, $children): void {
            foreach ($children[$parent] ?? [] as $id) {
                if (isset($seen[$id])) {
                    continue; // a loop in programa.parent_id: list it once
                }
                $seen[$id] = true;
                $ordered[] = $id;
                $walk($id);
            }
        };
        $walk('');

        $active = array_values(array_filter($ordered, fn(string $id) => $this->programas[$id]['ativo']));
        $inactive = array_values(array_filter($ordered, fn(string $id) => !$this->programas[$id]['ativo']));
        return [...$active, ...$inactive];
    }

    public static function plainText(string $html): string
    {
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // &nbsp; decodes to a no-break space; a select shows it like any space.
        return trim(str_replace("\u{00A0}", ' ', $text));
    }

    private static function compareNames(string $a, string $b): int
    {
        static $collator = null;
        if ($collator === null && class_exists(\Collator::class)) {
            $collator = new \Collator('pt_BR');
            $collator->setStrength(\Collator::PRIMARY);
        }
        return $collator !== null ? (int) $collator->compare($a, $b) : strcasecmp($a, $b);
    }
}
