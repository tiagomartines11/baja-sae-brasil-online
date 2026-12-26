<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Rbac\GrantableNodes;
use Baja\Rbac\Scope\ReparentEffect;

/**
 * The confirmation text for moving an event to another program
 * (juiz/evento.php) or a program under another one
 * (juiz/admin_programas.php), from a ReparentEffect (BAJAAPP-115).
 *
 * Plain text lines; the page escapes them.
 */
final class MudancaDeLugar
{
    /**
     * @param string $oQue what moves, as the sentence names it: "o evento 26BR", "o programa AERO_FORUM"
     * @return string[] one line per place that gains or loses access, gains first
     */
    public static function linhas(ReparentEffect $efeito, string $oQue): array
    {
        $linhas = [];
        foreach ($efeito->gaining as $lugar) {
            $linhas[] = 'Passam a alcançar ' . $oQue . ': os papéis dados em ' . GrantableNodes::describe($lugar['node'])
                . ' (' . self::papeis($lugar['grants']) . ').';
        }
        foreach ($efeito->losing as $lugar) {
            $linhas[] = 'Deixam de alcançar ' . $oQue . ': os papéis dados em ' . GrantableNodes::describe($lugar['node'])
                . ' (' . self::papeis($lugar['grants']) . ').';
        }
        if ($linhas === []) {
            $linhas[] = 'Ninguém ganha nem perde acesso com essa mudança.';
        }
        return $linhas;
    }

    private static function papeis(int $quantos): string
    {
        return match ($quantos) {
            0 => 'nenhum papel ativo lá agora',
            1 => '1 papel ativo lá agora',
            default => $quantos . ' papéis ativos lá agora',
        };
    }
}
