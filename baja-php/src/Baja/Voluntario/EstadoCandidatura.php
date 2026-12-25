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
            self::INSCRITO => [self::ELEGIVEL, self::NAO_ELEGIVEL, self::DESISTIU],
            self::ELEGIVEL => [self::NAO_ELEGIVEL, self::SELECIONADO, self::LISTA_DE_ESPERA, self::NAO_SELECIONADO, self::DESISTIU],
            self::NAO_ELEGIVEL => [self::ELEGIVEL, self::DESISTIU],
            self::LISTA_DE_ESPERA => [self::SELECIONADO, self::NAO_SELECIONADO, self::DESISTIU],
            self::NAO_SELECIONADO => [self::LISTA_DE_ESPERA, self::SELECIONADO, self::DESISTIU],
            self::SELECIONADO => [self::CONFIRMADO, self::LISTA_DE_ESPERA, self::NAO_SELECIONADO, self::DESISTIU],
            self::CONFIRMADO => [self::SELECIONADO, self::DESISTIU, ...self::RESULTADOS],
            self::DESISTIU => [self::INSCRITO],
            default => [self::CONFIRMADO, ...array_values(array_filter(self::RESULTADOS, fn(self $e) => $e !== $this))],
        };
    }

    /** What the person may do alone, on their own page. Everything else is HR's or the selection's. */
    public const DA_PESSOA = [self::INSCRITO, self::CONFIRMADO, self::DESISTIU];

    /** Has a place in the round: gets the items to do, and their reminders. */
    public const COM_LUGAR = [self::SELECIONADO, self::CONFIRMADO];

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
