<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Programa\ProgramaTree;

/**
 * A tree of activities, of any depth: Projeto > Dinâmico > Suspensão
 * (BAJAAPP-119). Used for the catalogue and for the activities of a round.
 *
 * The walking, and stopping when the data has a loop, is ProgramaTree's; this
 * class adds numeric ids and the counting of experience.
 */
final class ArvoreAtividades
{
    private ProgramaTree $arvore;

    /** @param array<int, int|null> $acima every activity's id => the id of the one directly above it, or null at the top */
    public function __construct(array $acima)
    {
        $this->arvore = new ProgramaTree(array_map(static fn(?int $id) => $id === null ? null : (string) $id, $acima));
    }

    public function tem(int $id): bool
    {
        return $this->arvore->has((string) $id);
    }

    /** @return int[] every activity above, nearest first; not itself */
    public function acimaDe(int $id): array
    {
        return array_map('intval', $this->arvore->ancestorsOf((string) $id));
    }

    /** @return int[] every activity below, at any depth, nearest first; not itself */
    public function abaixoDe(int $id): array
    {
        return array_map('intval', $this->arvore->descendantsOf((string) $id));
    }

    /** Would putting $id under $novoAcima make a loop? */
    public function fariaLaco(int $id, int $novoAcima): bool
    {
        return $id === $novoAcima || in_array($novoAcima, $this->abaixoDe($id), true);
    }

    /**
     * Experience counts UPWARDS: who worked on Suspensão also has experience
     * in Dinâmico and in Projeto. It never counts downwards: who worked on
     * Projeto in general has shown nothing about Suspensão.
     *
     * What is counted is events, not rows: three days of Suspensão at one
     * event, or Suspensão and Freios at the same event, are one event of
     * experience in Projeto.
     *
     * @param iterable<array{atividade: int, evento: string}> $fatos
     * @return array<int, int> activity id => in how many events
     */
    public function experiencia(iterable $fatos): array
    {
        $eventos = [];
        foreach ($fatos as $fato) {
            foreach ([$fato['atividade'], ...$this->acimaDe($fato['atividade'])] as $id) {
                $eventos[$id][$fato['evento']] = true;
            }
        }
        return array_map('count', $eventos);
    }
}
