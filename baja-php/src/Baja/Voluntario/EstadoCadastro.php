<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/**
 * The states of a person's registration as a volunteer of a program, and
 * which may follow which (BAJAAPP-119).
 *
 *     rascunho          being filled in, HR does not see it
 *     em_analise        sent, waiting for HR
 *     falta_informacao  HR asked for something; sending again goes back to em_analise
 *     aprovado          lasts: nobody asks again each year
 *     recusado          only HR can open it again
 */
enum EstadoCadastro: string
{
    case RASCUNHO = 'rascunho';
    case EM_ANALISE = 'em_analise';
    case FALTA_INFORMACAO = 'falta_informacao';
    case APROVADO = 'aprovado';
    case RECUSADO = 'recusado';

    /** For the person and for HR. */
    public function rotulo(): string
    {
        return match ($this) {
            self::RASCUNHO => 'Rascunho',
            self::EM_ANALISE => 'Em análise',
            self::FALTA_INFORMACAO => 'Falta informação',
            self::APROVADO => 'Aprovado',
            self::RECUSADO => 'Não aprovado',
        };
    }

    /** @return self[] */
    public function seguintes(): array
    {
        return match ($this) {
            self::RASCUNHO => [self::EM_ANALISE],
            self::EM_ANALISE => [self::FALTA_INFORMACAO, self::APROVADO, self::RECUSADO],
            self::FALTA_INFORMACAO => [self::EM_ANALISE, self::APROVADO, self::RECUSADO],
            self::APROVADO, self::RECUSADO => [self::EM_ANALISE],
        };
    }
}
