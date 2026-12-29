<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * The states a candidate goes through in a round, and which may follow which
 * (BAJAAPP-119). This is the only place that says so. Candidaturas::mudar()
 * is the only code that changes a state, and it logs every change.
 *
 *     inscrito -> elegivel / nao_elegivel          the rules, or HR (stage 3)
 *     elegivel -> selecionado / lista_de_espera / nao_selecionado
 *     selecionado -> confirmado                    the person said yes
 *     confirmado -> presente / ausente             a round people go to
 *                -> entregue / entregue_atrasado / nao_entregue   a round of reports
 *     almost any -> desistiu                       and back to inscrito, while sign-up is open
 *     almost any -> recusado                       HR does not want this person at the event: one at a time, with a reason.
 *                                                  Never the selection. The person may leave, and is refused again on coming back
 *
 * nao_selecionado only comes from imports of past seasons. Today whoever is
 * not selected waits in lista_de_espera until the event ends.
 *
 * What the person is told is another thing: EstadoPublico.
 *
 * HR may also go back: undo a selection, or correct a result.
 */
enum EstadoCandidatura: string
{
    case INSCRITO = 'inscrito';
    case ELEGIVEL = 'elegivel';
    case NAO_ELEGIVEL = 'nao_elegivel';
    case SELECIONADO = 'selecionado';
    case LISTA_DE_ESPERA = 'lista_de_espera';
    case NAO_SELECIONADO = 'nao_selecionado';
    case RECUSADO = 'recusado';
    case CONFIRMADO = 'confirmado';
    case DESISTIU = 'desistiu';
    case PRESENTE = 'presente';
    case AUSENTE = 'ausente';
    case ENTREGUE = 'entregue';
    case ENTREGUE_ATRASADO = 'entregue_atrasado';
    case NAO_ENTREGUE = 'nao_entregue';

    /** @return self[] */
    public function seguintes(): array
    {
        return match ($this) {
            self::INSCRITO => [self::ELEGIVEL, self::NAO_ELEGIVEL, self::RECUSADO, self::DESISTIU],
            self::ELEGIVEL => [self::NAO_ELEGIVEL, self::SELECIONADO, self::LISTA_DE_ESPERA, self::RECUSADO, self::DESISTIU],
            self::NAO_ELEGIVEL => [self::ELEGIVEL, self::RECUSADO, self::DESISTIU],
            self::LISTA_DE_ESPERA => [self::SELECIONADO, self::ELEGIVEL, self::NAO_ELEGIVEL, self::RECUSADO, self::DESISTIU],
            self::NAO_SELECIONADO => [self::LISTA_DE_ESPERA, self::SELECIONADO, self::RECUSADO, self::DESISTIU],
            self::SELECIONADO => [self::CONFIRMADO, self::LISTA_DE_ESPERA, self::RECUSADO, self::DESISTIU],
            self::CONFIRMADO => [self::SELECIONADO, self::RECUSADO, self::DESISTIU, ...self::RESULTADOS],
            self::DESISTIU => [self::INSCRITO, self::RECUSADO],
            self::RECUSADO => [self::INSCRITO, self::DESISTIU],
            default => [self::CONFIRMADO, ...array_values(array_filter(self::RESULTADOS, fn(self $e) => $e !== $this))],
        };
    }

    /** What the person may do alone, on their own page. Everything else is HR's or the selection's. */
    public const DA_PESSOA = [self::INSCRITO, self::CONFIRMADO, self::DESISTIU];

    /** Has a place in the round: gets the items to do, and their reminders. */
    public const COM_LUGAR = [self::SELECIONADO, self::CONFIRMADO];

    /** Did the person say that they are coming? A result, like "presente", only follows from that. */
    public function confirmou(): bool
    {
        return $this === self::CONFIRMADO || $this->conclusao() !== null;
    }

    private const RESULTADOS = [self::PRESENTE, self::AUSENTE, self::ENTREGUE, self::ENTREGUE_ATRASADO, self::NAO_ENTREGUE];

    /** Which kind of round this result is for (voluntario_rodada.conclusao); null when it is not a result. */
    public function conclusao(): ?string
    {
        return match ($this) {
            self::PRESENTE, self::AUSENTE => 'presenca',
            self::ENTREGUE, self::ENTREGUE_ATRASADO, self::NAO_ENTREGUE => 'entrega',
            default => null,
        };
    }
}
