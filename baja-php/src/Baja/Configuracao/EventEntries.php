<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Model\Input;
use Baja\Model\InputQuery;
use Baja\Model\ProvaQuery;
use Baja\Model\ResultadoQuery;
use Baja\Results\TeamInput;
use Baja\ResultsCheck\UnknownVariables;

/** What an event has now, for checking a config against it. Only reads. */
final class EventEntries
{
    /**
     * The entries of these provas, each with its team. New objects on every
     * call, so that a calculation in memory never reaches somebody else's.
     *
     * @param list<string> $provaIds
     * @return array<string, list<Input>> by prova; every prova asked for is there
     */
    public static function of(string $eventId, array $provaIds): array
    {
        $entries = array_fill_keys($provaIds, []);
        if ($provaIds === []) {
            return $entries;
        }
        \Baja\Model\Map\InputTableMap::clearInstancePool();
        $inputs = InputQuery::create()->filterByEventoId($eventId)->filterByProvaId($provaIds)->joinWithEquipe()->orderByProvaId()->orderByEquipeId()->find();
        foreach ($inputs as $input) {
            $entries[(string) $input->getProvaId()][] = $input;
        }
        \Baja\Model\Map\InputTableMap::clearInstancePool();
        return $entries;
    }

    /** The entry as the results builder reads it (TeamInput::forResultado()). */
    public static function teamInput(Input $input): TeamInput
    {
        $team = $input->getEquipe();
        return new TeamInput(
            $input->getEquipeId(),
            $team->getEquipeId(),
            $team->getEquipe(),
            $team->getEscola(),
            $team->getEstado(),
            $team->getDesclassificado(),
            $input->getDados(),
            $input->getVars(),
            $input->getPontos(),
        );
    }

    /** @return list<string> */
    public static function provaIds(string $eventId): array
    {
        return array_map('strval', ProvaQuery::create()->filterByEventoId($eventId)->select('ProvaId')->find()->getData());
    }

    /** @return list<string> */
    public static function resultadoIds(string $eventId): array
    {
        return array_map('strval', ResultadoQuery::create()->filterByEventoId($eventId)->select('ResultadoId')->find()->getData());
    }

    /**
     * Every name the configs of these provas give their cars.
     *
     * @param list<string> $provaIds
     * @return array<string, true>
     */
    public static function declared(string $eventId, array $provaIds): array
    {
        $names = [];
        foreach (ProvaQuery::create()->filterByEventoId($eventId)->filterByProvaId($provaIds)->find() as $prova) {
            $names += UnknownVariables::declaredBy($prova);
        }
        return $names;
    }
}
