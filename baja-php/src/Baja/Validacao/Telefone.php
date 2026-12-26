<?php
declare(strict_types=1);

namespace Baja\Validacao;

/**
 * A mobile phone (BAJAAPP-135). Stored as +5519999999999, shown as
 * (19) 99999-9999.
 *
 * BRAZIL: an area code that exists, the 9, and eight more digits. A landline
 * is refused: during the event we send messages.
 * OTHER COUNTRIES: it starts with "+" and the country's code, and has 8 to 15
 * digits, the most a phone may have anywhere. Nothing else is checked.
 */
final class Telefone
{
    /** The 67 area codes. 20, 23, 25... were never given to anybody. */
    private const DDDS = [
        11, 12, 13, 14, 15, 16, 17, 18, 19, 21, 22, 24, 27, 28, 31, 32, 33, 34, 35, 37, 38, 41, 42, 43, 44, 45, 46, 47, 48, 49, 51, 53, 54, 55,
        61, 62, 63, 64, 65, 66, 67, 68, 69, 71, 73, 74, 75, 77, 79, 81, 82, 83, 84, 85, 86, 87, 88, 89, 91, 92, 93, 94, 95, 96, 97, 98, 99,
    ];

    public static function validar(#[\SensitiveParameter] string $digitado): Valor
    {
        $numero = (string) preg_replace('/[\s\x{00A0}\x{200B}\x{FEFF}().\x{2010}-\x{2015}-]+/u', '', $digitado);
        if ($numero === '') {
            return Valor::errado('Escreva o seu celular, com o DDD.');
        }
        if (preg_match('/^\+?\d+$/', $numero) !== 1) {
            return Valor::errado('O telefone só tem números. Confira o que você digitou.');
        }
        if ($numero[0] === '+' && !str_starts_with($numero, '+55')) {
            return preg_match('/^\+[1-9]\d{7,14}$/', $numero) === 1 ? Valor::certo($numero) : Valor::errado('Confira o telefone: com o código do país, ele tem de 8 a 15 números.');
        }
        // 55 is also an area code: without the "+", it is the country only when there are digits enough.
        $numero = $numero[0] === '+' || (str_starts_with($numero, '55') && strlen($numero) >= 12) ? substr(ltrim($numero, '+'), 2) : $numero;
        $numero = preg_replace('/^0/', '', $numero);
        $tamanho = strlen($numero);
        $erro = match (true) {
            $tamanho > 11 => 'Há números a mais no telefone. Se ele é de outro país, comece com + e o código do país.',
            $tamanho === 8, $tamanho === 9 => 'Falta o DDD: os 2 números da sua região, como em (11) 91234-5678.',
            $tamanho < 8 => 'Faltam números no telefone. Escreva o DDD e o celular, como em (11) 91234-5678.',
            !in_array((int) substr($numero, 0, 2), self::DDDS, true) => 'Este DDD não existe. Confira os 2 primeiros números.',
            $tamanho === 10 && $numero[2] < '6' => 'Este parece ser um telefone fixo. Precisamos de um celular.',
            $tamanho === 10 => 'Falta 1 número no celular. Depois do DDD, ele começa com 9.',
            $numero[2] !== '9' => 'Depois do DDD, o celular começa com 9. Confira os números.',
            default => null,
        };
        return $erro === null ? Valor::certo("+55$numero", self::mostrar("+55$numero")) : Valor::errado($erro);
    }

    /**
     * Would validar() accept what is in this column? For a query over many
     * people. The two must agree: a test runs every example through both.
     */
    public static function certoSql(string $coluna): string
    {
        $ddds = implode('|', self::DDDS);
        $numero = "REGEXP_REPLACE($coluna, '[\\\\s\\\\x{00A0}\\\\x{200B}\\\\x{FEFF}().\\\\x{2010}-\\\\x{2015}-]+', '')";
        return "REGEXP_LIKE($numero, '^((\\\\+?55)?0?($ddds)9[0-9]{8}|\\\\+(?!55)[1-9][0-9]{7,14})$')";
    }

    /** A stored one, the way people write it here; one from another country, or that is not right, as it is. */
    public static function mostrar(#[\SensitiveParameter] string $guardado): string
    {
        return preg_match('/^\+55(\d\d)(\d{5})(\d{4})$/', $guardado, $p) === 1 ? "($p[1]) $p[2]-$p[3]" : $guardado;
    }
}
