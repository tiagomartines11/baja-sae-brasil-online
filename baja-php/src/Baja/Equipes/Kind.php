<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * What the registry of permanent teams is made of (BAJAAPP-13,
 * docs/equipes.md). Read this before the rest of the folder: the words are
 * easy to mix up.
 *
 *   SCHOOL  "instituição"       a school. Shared by every program: the same
 *                               one has a Baja team and an AeroDesign team.
 *   CAMPUS  "campus"            where a school teaches. Always at least one.
 *   TEAM    "equipe permanente" a team that comes back year after year. Of one
 *                               campus and one program.
 *   CAR     "carro"             one appearance in one event: number 25 of 26BR.
 *
 * WATCH OUT: a car is a row of the table `equipe`, which is older than this and
 * keeps its name, as does all the code that uses it. There "equipe" means a
 * car. Only here, and in the new screens, is it called a car. One team may
 * bring several cars to the same event, and a car may have no team at all.
 *
 * The values are what equipe_historico.tipo stores.
 */
enum Kind: string
{
    case SCHOOL = 'instituicao';
    case CAMPUS = 'campus';
    case TEAM = 'equipe';
    case CAR = 'carro';

    /** Where the records of this kind are. A car has no id of its own, only its event and number: Cars reads and writes it. */
    public function table(): string
    {
        return match ($this) {
            self::SCHOOL => 'instituicao',
            self::CAMPUS => 'campus',
            self::TEAM => 'equipe_permanente',
            self::CAR => throw new \LogicException('A car is not found by an id. See Cars.'),
        };
    }

    public function idColumn(): string
    {
        return $this->table() . '_id';
    }

    /** @return array<string, string> the name of each field here and in the API => its column */
    public function columns(): array
    {
        return match ($this) {
            self::SCHOOL => ['name' => 'nome', 'short_name' => 'nome_curto', 'initials' => 'sigla', 'site' => 'site', 'active' => 'ativo'],
            self::CAMPUS => ['school_id' => 'instituicao_id', 'name' => 'nome', 'short_name' => 'nome_curto', 'city' => 'cidade', 'state' => 'estado', 'country' => 'pais', 'active' => 'ativo'],
            self::TEAM => ['program' => 'programa_id', 'campus_id' => 'campus_id', 'name' => 'nome', 'short_name' => 'nome_curto', 'founded' => 'ano_fundacao', 'text' => 'texto', 'site' => 'site', 'social' => 'redes', 'active' => 'ativo'],
            // As they are in that event: the registry's names never replace them.
            self::CAR => ['name' => 'equipe', 'short_name' => 'equipe_curto', 'school' => 'escola', 'short_school' => 'escola_curto', 'city' => 'cidade', 'state' => 'estado', 'team_id' => 'equipe_permanente_id', 'present' => 'presente', 'disqualified' => 'desclassificado'],
        };
    }
}
