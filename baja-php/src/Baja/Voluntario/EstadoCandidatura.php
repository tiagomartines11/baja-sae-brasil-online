<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * The states a candidate goes through in a round (BAJAAPP-119). Fixed in the
 * code; every change is logged (voluntario_candidatura_mudanca).
 *
 * Only the list, for now: the imports write the final state of past rounds.
 * Which change may follow which comes with sign-up, in stage 2.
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
}
