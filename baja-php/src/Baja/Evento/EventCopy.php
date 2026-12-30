<?php
declare(strict_types=1);

namespace Baja\Evento;

use Propel\Runtime\Propel;

/**
 * The cars and scores of an event, copied into a test event that was just
 * cloned from it (juiz/clonar_evento.php), so that its results show the same.
 */
final class EventCopy
{
    /**
     * Call it in the transaction that makes the clone, after its provas and
     * resultados are there.
     *
     * The laps of the lap counting don't come: they belong to phones of the
     * other event. The scores they gave come, and the copy publishes nothing
     * over them until somebody turns that on.
     *
     * The cars come without their permanent teams: a test is not history.
     */
    public static function carsAndScores(string $from, string $to): void
    {
        EventLock::hold($to);
        self::run(
            'INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, cidade, equipe, equipe_curto, estado, presente, desclassificado)
             SELECT ?, equipe_id, escola, escola_curto, cidade, equipe, equipe_curto, estado, presente, desclassificado FROM equipe WHERE evento_id = ?',
            [$to, $from]
        );
        self::run(
            'INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos, versao)
             SELECT ?, prova_id, equipe_id, dados, vars, pontos, versao FROM input WHERE evento_id = ?',
            [$to, $from]
        );
        self::run(
            'INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner, dados)
             SELECT ?, prova_id, match_id, round, equipe1_id, equipe2_id, winner, dados FROM tournament WHERE evento_id = ?',
            [$to, $from]
        );
        // An award names the results it reads: 26BR_FIN becomes 98TT_FIN.
        self::run(
            'INSERT INTO premiacao (premiacao_id, evento_id, nome, status, categorias)
             SELECT CONCAT(CONVERT(? USING latin1), SUBSTRING(premiacao_id, 5)), ?, nome, status, REPLACE(CAST(categorias AS CHAR), ?, ?) FROM premiacao WHERE evento_id = ? AND premiacao_id LIKE ?',
            [$to, $to, "\"{$from}_", "\"{$to}_", $from, $from . '\_%']
        );
        self::run(
            'UPDATE prova copy JOIN prova original ON original.evento_id = ? AND original.prova_id = copy.prova_id
                SET copy.status = original.status, copy.totals = original.totals WHERE copy.evento_id = ?',
            [$from, $to]
        );
        self::run(
            "UPDATE prova SET params = JSON_SET(params, '$.contagem', JSON_MERGE_PATCH(COALESCE(JSON_EXTRACT(params, '$.contagem'), JSON_OBJECT()), JSON_OBJECT('modo_publicacao', 'desligada')))
              WHERE evento_id = ? AND params ->> '$.type' = 'laps'",
            [$to]
        );
    }

    /** @param list<string> $values */
    private static function run(string $sql, array $values): void
    {
        Propel::getWriteConnection('resultados')->prepare($sql)->execute($values);
    }
}
