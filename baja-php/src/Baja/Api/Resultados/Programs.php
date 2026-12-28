<?php
declare(strict_types=1);

namespace Baja\Api\Resultados;

use Baja\Model\Evento;
use Baja\Model\ProgramaQuery;
use Baja\Programa\ProgramaTree;

/**
 * The competition programs, to say in the JSON which one an event is of:
 * Baja SAE BRASIL, one of its regions, Fórmula SAE...
 */
final class Programs
{
    /** @param array<string, string> $nameById every program's name, by its id */
    public function __construct(private ProgramaTree $tree, private array $nameById)
    {
    }

    public static function load(): self
    {
        $parentById = [];
        $nameById = [];
        foreach (ProgramaQuery::create()->find() as $programa) {
            $parentById[$programa->getProgramaId()] = $programa->getParentId();
            $nameById[$programa->getProgramaId()] = (string) $programa->getNome();
        }
        return new self(new ProgramaTree($parentById), $nameById);
    }

    /**
     * @return array{id: string, name: ?string, site: string} site: the
     *         program at the top, whose site lists the event. BAJA for a
     *         regional event (BAJA_SU).
     */
    public function of(Evento $evento): array
    {
        $id = (string) $evento->getProgramaId();
        return ['id' => $id, 'name' => $this->nameById[$id] ?? null, 'site' => $this->tree->topOf($id)];
    }
}
