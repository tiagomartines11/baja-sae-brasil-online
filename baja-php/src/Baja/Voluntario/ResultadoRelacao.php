<?php
declare(strict_types=1);

namespace Baja\Voluntario;

/** What HR may decide about somebody's relation with a team (RelacoesEquipe). For HR only: the person is never shown it. */
enum ResultadoRelacao: string
{
    case SEM_IMPEDIMENTO = 'sem_impedimento';
    /** Away from some teams or activities. */
    case RESTRITO = 'restrito';
    /** Until HR decides again. */
    case NAO_ELEGIVEL = 'nao_elegivel';

    public function rotulo(): string
    {
        return match ($this) {
            self::SEM_IMPEDIMENTO => 'Sem impedimento',
            self::RESTRITO => 'Com restrição',
            self::NAO_ELEGIVEL => 'Não elegível enquanto durar',
        };
    }
}
