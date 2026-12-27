<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Certificado\Insercao\Texto;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/** Reading what a page sent, which may be anything at all (BAJAAPP-135). */
final class Entrada
{
    /** A text without the spaces around it, and with one kind of line break; '' when it is empty. Something that is not a text is refused. */
    public static function texto(#[\SensitiveParameter] mixed $valor, string $campo): string
    {
        if ($valor !== null && !is_string($valor) && !is_int($valor)) {
            throw self::erro($campo, 'Não entendemos este valor. Recarregue a página.');
        }
        $valor = str_replace("\r\n", "\n", (string) $valor);
        return Texto::utf8Valido($valor) ? Texto::limpar($valor) : throw self::erro($campo, 'Este texto tem letras que não conseguimos ler. Escreva de novo.');
    }

    /** A text of one line, up to a size; null when it is empty. */
    public static function linha(#[\SensitiveParameter] mixed $valor, string $campo, int $maximo): ?string
    {
        $texto = Texto::normalizarEspacos(self::texto($valor, $campo));
        if (mb_strlen($texto) > $maximo) {
            throw self::erro($campo, "Use até $maximo letras.");
        }
        return $texto === '' ? null : $texto;
    }

    /** Yes or no, and nothing that only looks like one. */
    public static function simNao(mixed $valor, string $campo): bool
    {
        return is_bool($valor) ? $valor : throw self::erro($campo, 'Escolha sim ou não.');
    }

    /** @return list<mixed> */
    public static function lista(#[\SensitiveParameter] mixed $valor, string $campo, int $maximo): array
    {
        if (!is_array($valor) || !array_is_list($valor)) {
            throw self::erro($campo, 'Não entendemos este valor. Recarregue a página.');
        }
        return count($valor) <= $maximo ? $valor : throw self::erro($campo, "Use até $maximo.");
    }

    public static function erro(string $campo, string $mensagem): RespostasInvalidas
    {
        return new RespostasInvalidas([$campo => $mensagem]);
    }

    /**
     * Runs each one and gives together everything that is wrong, so that the
     * person corrects it all at once.
     *
     * @param array<string, callable(): mixed> $leituras
     * @return array<string, mixed> what each one gave
     * @throws RespostasInvalidas
     */
    public static function todas(array $leituras): array
    {
        $valores = $erros = [];
        foreach ($leituras as $campo => $ler) {
            try {
                $valores[$campo] = $ler();
            } catch (RespostasInvalidas $e) {
                $erros += $e->erros;
            }
        }
        return $erros === [] ? $valores : throw new RespostasInvalidas($erros);
    }
}
