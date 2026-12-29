<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * What the person is told about a round (BAJAAPP-119). The only place that
 * turns the internal state into it.
 *
 * Until HR publishes the result, whoever signed up reads "Inscrito", whatever
 * happened inside. After that, everybody who was neither selected nor refused
 * is on the waitlist, which is used until the event ends.
 */
enum EstadoPublico: string
{
    case INSCRITO = 'inscrito';
    case SELECIONADO = 'selecionado';
    case LISTA_DE_ESPERA = 'lista_de_espera';
    case RECUSADO = 'recusado';
    case NAO_ELEGIVEL = 'nao_elegivel';
    case CONFIRMADO = 'confirmado';
    case DESISTIU = 'desistiu';

    public static function de(EstadoCandidatura $estado, bool $publicado): self
    {
        return match (true) {
            $estado === EstadoCandidatura::DESISTIU => self::DESISTIU,
            $estado->conclusao() !== null => self::CONFIRMADO, // The round is over and they were in it: nothing left to announce.
            !$publicado => self::INSCRITO,
            default => match ($estado) {
                EstadoCandidatura::SELECIONADO => self::SELECIONADO,
                EstadoCandidatura::CONFIRMADO => self::CONFIRMADO,
                EstadoCandidatura::RECUSADO => self::RECUSADO,
                EstadoCandidatura::NAO_ELEGIVEL => self::NAO_ELEGIVEL,
                default => self::LISTA_DE_ESPERA,
            },
        };
    }

    /** For the page. */
    public function rotulo(): string
    {
        return match ($this) {
            self::INSCRITO => 'Inscrito',
            self::SELECIONADO => 'Selecionado',
            self::LISTA_DE_ESPERA => 'Lista de espera',
            self::RECUSADO => 'Recusado',
            self::NAO_ELEGIVEL => 'Não elegível',
            self::CONFIRMADO => 'Confirmado',
            self::DESISTIU => 'Desistiu',
        };
    }
}
