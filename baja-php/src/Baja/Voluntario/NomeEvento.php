<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Insercao\Texto;

/**
 * The name of an event, for people to read (BAJAAPP-135).
 *
 * The table evento has two: "titulo" (Baja SAE BRASIL - 2026) is the one
 * people recognise, and "nome" is the long one, with the number of the
 * edition. Both were written for a page, so they may have HTML in them, such
 * as "&nbsp;", which a volunteer must not see.
 */
final class NomeEvento
{
    /**
     * @param array{titulo?: ?string, nome?: ?string} $evento the row of evento; empty for one that is not in the system
     * @param string|null $outro what to say without them: the name somebody typed, or the code
     */
    public static function de(array $evento, ?string $outro = null): string
    {
        return self::limpo($evento['titulo'] ?? null) ?? self::limpo($evento['nome'] ?? null) ?? (string) $outro;
    }

    /** Without HTML entities, and with ordinary spaces; null when nothing is left. */
    public static function limpo(?string $texto): ?string
    {
        $texto = trim(Texto::normalizarEspacos(html_entity_decode((string) $texto, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return $texto === '' ? null : $texto;
    }
}
