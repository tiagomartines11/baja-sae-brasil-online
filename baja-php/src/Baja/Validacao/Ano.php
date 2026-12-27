<?php
declare(strict_types=1);

namespace Baja\Validacao;

/** The year of a graduation, or of an event (BAJAAPP-135). */
final class Ano
{
    /** Nobody graduated longer ago than this. */
    private const ANTES = 80;
    /** Nor expects to graduate later than this. */
    private const DEPOIS = 10;
    /** The first year an event in somebody's history may have. */
    private const PRIMEIRO_EVENTO = 1990;

    /** @param bool $concluida true: the year they graduated. False: the year they expect to */
    public static function deFormacao(string $digitado, bool $concluida, int $esteAno): Valor
    {
        $ano = self::ler($digitado);
        return match (true) {
            is_string($ano) => Valor::errado($ano),
            $ano < $esteAno - self::ANTES => Valor::errado('Confira o ano: ele está muito no passado.'),
            $concluida && $ano > $esteAno => Valor::errado('Este ano ainda não chegou. Se você não concluiu, marque isso.'),
            !$concluida && $ano < $esteAno => Valor::errado('Este ano já passou. Se você já concluiu, marque isso.'),
            !$concluida && $ano > $esteAno + self::DEPOIS => Valor::errado('Confira o ano: ele está muito no futuro.'),
            default => Valor::certo((string) $ano),
        };
    }

    public static function deEvento(string $digitado, int $esteAno): Valor
    {
        $ano = self::ler($digitado);
        return match (true) {
            is_string($ano) => Valor::errado($ano),
            $ano > $esteAno => Valor::errado('Este ano ainda não chegou.'),
            $ano < self::PRIMEIRO_EVENTO => Valor::errado('Confira o ano: ele está muito no passado.'),
            default => Valor::certo((string) $ano),
        };
    }

    /** @return int|string the year, or what is wrong */
    private static function ler(string $digitado): int|string
    {
        $ano = trim($digitado);
        return match (true) {
            $ano === '' => 'Escreva o ano.',
            preg_match('/^\d{4}$/', $ano) !== 1 => 'Escreva o ano com 4 números, como 2024.',
            default => (int) $ano,
        };
    }
}
