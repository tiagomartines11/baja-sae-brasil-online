<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use DateTimeImmutable;

/** Dates as they are typed and as they are stored. */
final class Datas
{
    /** Is this a real day, written AAAA-MM-DD? 2027-02-30 is not. */
    public static function valida(string $data): bool
    {
        $lida = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        return $lida !== false && $lida->format('Y-m-d') === $data;
    }

    /** "qui., 18/03", as the pages write a day (dayLabel in dates.ts). */
    public static function curta(string $dia): string
    {
        $d = new DateTimeImmutable($dia);
        return ['dom.', 'seg.', 'ter.', 'qua.', 'qui.', 'sex.', 'sáb.'][(int) $d->format('w')] . $d->format(', d/m');
    }

    /** "19/01 às 23:59", as the pages write a moment (momentLabel). */
    public static function hora(string $momento): string
    {
        return (new DateTimeImmutable($momento))->format('d/m \\à\\s H:i');
    }

    /** "05/03/2026" or "2026-03-05" as "2026-03-05"; null for anything else. */
    public static function ler(string $texto): ?string
    {
        if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', trim($texto), $p) === 1) {
            $texto = sprintf('%04d-%02d-%02d', $p[3], $p[2], $p[1]);
        }
        return self::valida(trim($texto)) ? trim($texto) : null;
    }
}
