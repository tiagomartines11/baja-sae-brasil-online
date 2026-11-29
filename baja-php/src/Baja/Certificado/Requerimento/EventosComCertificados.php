<?php

namespace Baja\Certificado\Requerimento;

use Baja\Model\ParticipanteQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Which events have certificates yet (BAJAAPP-104, addendum 6).
 *
 * People open "Falta um certificado que eu deveria ter" for an event whose
 * certificates simply have not been issued yet, and every one of those
 * reports is answered "wait". So /requerimento stops a missing-certificate
 * report for such an event at the form, and says why.
 *
 * "Has certificates" means at least one certificate row for the event that
 * is not voided (participantes.anulado_em IS NULL). An event whose only
 * certificates were all voided has none a person could be missing one
 * alongside, so it counts as not issued.
 *
 * The one place this is asked. The form uses it to mark the events in its
 * dropdown and to refuse the report on the server; nothing else repeats the
 * query.
 */
final class EventosComCertificados
{
    /**
     * What the person is told, next to the event field and as the server's
     * error on it. Exactly as addendum 7 words it.
     */
    public const MENSAGEM = 'Os certificados deste evento ainda não foram emitidos. Volte em alguns dias.';

    /** Appended to the event's name in the dropdown. */
    public const MARCA_NO_NOME = '(certificados ainda não emitidos)';

    /**
     * Of the given events, the ones with no certificate yet.
     *
     * One query for the whole list: the form shows every event, and asking
     * once per event would be one query per option.
     *
     * @param array<int, string> $codigos event codes
     * @return array<int, string> the codes, of those given, with no non-voided certificate
     */
    public static function semCertificados(array $codigos): array
    {
        if ($codigos === []) {
            return [];
        }

        $comCertificados = [];
        foreach (
            ParticipanteQuery::create()
                ->filterByEventoId($codigos, Criteria::IN)
                ->filterByAnuladoEm(null, Criteria::ISNULL)
                ->select(['EventoId'])
                ->distinct()
                ->find() as $codigo
        ) {
            $comCertificados[(string) $codigo] = true;
        }

        return array_values(array_filter(
            $codigos,
            static fn ($codigo): bool => !isset($comCertificados[(string) $codigo])
        ));
    }

    /** Whether one event has at least one certificate that is not voided. */
    public static function tem(string $codigo): bool
    {
        return self::semCertificados([$codigo]) === [];
    }
}
