<?php
declare(strict_types=1);

namespace Baja\Perfil;

/**
 * A part of the platform that uses the profile (BAJAAPP-135): volunteering
 * today, teams one day. Each one says in its own class which cards and which
 * fields it needs, and the profile shows a person only what the parts they
 * belong to asked for. So the profile knows nothing about any of them.
 */
interface ParteDaPlataforma
{
    /** "voluntarios" */
    public function codigo(): string;

    /** Is this person part of it, or on the way to be? */
    public function participa(int $pessoaId, string $programaId): bool;

    /**
     * The fields it uses, as "card.field". A program may ask for more than another.
     *
     * @return array<string, array{obrigatorio: bool, porque: string}> porque: one line for the person, why we ask
     */
    public function campos(string $programaId): array;

    /** The cards only this part has. @return Cartao[] */
    public function cartoes(): array;

    /** What the person is in it, for the top of the page. @return string[] */
    public function papeis(int $pessoaId, string $programaId): array;
}
