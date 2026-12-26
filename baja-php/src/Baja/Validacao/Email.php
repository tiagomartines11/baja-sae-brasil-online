<?php
declare(strict_types=1);

namespace Baja\Validacao;

use Baja\Util\Mailer;

/**
 * An e-mail address somebody typed (BAJAAPP-135). Spaces go away and capitals
 * become small letters. An ending that is usually a slip gets a suggestion,
 * and is accepted all the same: we cannot know every address there is.
 */
final class Email
{
    /** @var array<string, string[]> the right one => how it is often mistyped */
    private const ENGANOS = [
        'gmail.com' => ['gmial.com', 'gmai.com', 'gamil.com', 'gmal.com', 'gnail.com', 'gmaill.com', 'gmail.con', 'gmail.co', 'gmail.cm', 'gmail.com.br'],
        'hotmail.com' => ['hotmial.com', 'hotmai.com', 'hotmal.com', 'homail.com', 'hotmail.con', 'hotmail.co', 'hotmail.cm'],
        'outlook.com' => ['outlok.com', 'outlock.com', 'outloock.com', 'outlook.con', 'outlook.co'],
        'yahoo.com.br' => ['yaho.com.br', 'yahho.com.br', 'yahoo.con.br', 'yahoo.com.b'],
        'icloud.com' => ['iclod.com', 'icloud.con', 'icloud.co', 'iclould.com'],
    ];

    public static function validar(#[\SensitiveParameter] string $digitado): Valor
    {
        $email = mb_strtolower((string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}]+/u', '', $digitado));
        if ($email === '') {
            return Valor::errado('Escreva o seu e-mail.');
        }
        if (!str_contains($email, '@')) {
            return Valor::errado('Falta o @ no e-mail.');
        }
        if (mb_strlen($email) > 254 || !Mailer::enderecoValido($email)) {
            return Valor::errado('Confira o e-mail: ele deve ser como nome@exemplo.com.');
        }
        [$nome, $final] = explode('@', $email, 2);
        foreach (self::ENGANOS as $certo => $enganos) {
            if (in_array($final, $enganos, true)) {
                return Valor::certo($email, null, "$nome@$certo");
            }
        }
        return Valor::certo($email);
    }
}
