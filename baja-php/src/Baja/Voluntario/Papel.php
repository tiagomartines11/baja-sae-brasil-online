<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;

/**
 * What a volunteer is AT ONE EVENT: "Comitê", or else their rank
 * (BAJAAPP-135). The only place with this rule.
 *
 * RANK AND COMMITTEE ARE DIFFERENT THINGS. Juiz is a rank (pessoa_cargo).
 * Comitê is an appointment, a seat with dates (pessoa_comite), and somebody
 * may have both. At an event, whoever has a seat on the first day of the
 * round, in a committee OF THE EVENT'S OWN PROGRAM, is shown and counted as
 * "Comitê". A seat in BAJA counts at the national event, not at a regional
 * one, where the same person is shown by their rank. And the other way round.
 * A round with no event yet goes by the program of its campaign.
 *
 * IT IS NOT A RANK. A line of the demand asks for Comitê or for a rank, and
 * they are different places (Selecao\Motor::aceita). So whatever returns this
 * returns the rank next to it, as "cargo".
 */
final class Papel
{
    /** In the place of a rank's code. No rank may have it: Cadastros refuses. */
    public const COMITE = 'comite';
    private const NOME = 'Comitê';

    /**
     * For a query that starts with Pessoas::DONO: who is Comitê in which
     * round, as raiz and rodada_id, once each. Its value: one campaign or one round.
     *
     * @param string $de "campanha_id" or "rodada_id", what the value is
     */
    public static function comiteSql(string $de): string
    {
        return "SELECT DISTINCT d.raiz, r.rodada_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) LEFT JOIN evento e ON e.evento_id = r.evento_id JOIN comite k ON k.programa_id = COALESCE(e.programa_id, c.programa_id)
                JOIN pessoa_comite s ON s.comite_id = k.comite_id AND s.inicio <= r.inicio AND (s.fim IS NULL OR s.fim >= r.inicio) JOIN dono d ON d.pessoa_id = s.pessoa_id WHERE r.$de = ?";
    }

    /** @return array<int, true> the people who are Comitê in this round, by pessoa_id (the record that counts) */
    public static function comites(Banco $banco, int $rodadaId): array
    {
        return array_fill_keys(array_map(intval(...), $banco->coluna(Pessoas::DONO . ' ' . self::comiteSql('rodada_id'), [$rodadaId])), true);
    }

    /**
     * @param array{codigo: string, nome: string}|null $cargo their rank
     * @return array{codigo: string, nome: string}|null null: neither
     */
    public static function de(bool $comite, ?array $cargo): ?array
    {
        return $comite ? ['codigo' => self::COMITE, 'nome' => self::NOME] : $cargo;
    }

    /** Is this text, from a spreadsheet or a list, the word that is not a rank? */
    public static function ehComite(string $texto): bool
    {
        return Historico::nomeSimples($texto) === Historico::nomeSimples(self::NOME);
    }
}
