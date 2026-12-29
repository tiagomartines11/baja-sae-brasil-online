<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Recusado;

/**
 * A new file with personal data (BAJAAPP-119): only its owner can read it,
 * it is never inside the project, which is public, and never written over
 * another one, whose permissions may be wider or which may hold decisions.
 */
final class ArquivoPessoal
{
    /** @return resource open for writing */
    public static function criar(string $caminho, string $pastaDoProjeto): mixed
    {
        $pasta = realpath(dirname($caminho));
        if ($pasta === false || str_starts_with($pasta . '/', rtrim((string) realpath($pastaDoProjeto), '/') . '/')) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O arquivo tem dados pessoais: ele precisa ficar numa pasta que exista, fora da pasta do projeto.');
        }
        $umask = umask(0077);
        $arquivo = @fopen($pasta . '/' . basename($caminho), 'x');
        umask($umask);
        return $arquivo !== false ? $arquivo : throw new Recusado(Recusado::VALOR_INVALIDO, 'Não consegui criar o arquivo. Ele já existe? Use outro nome.');
    }

    /** For a spreadsheet program. @param list<list<string|int|null>> $linhas the header first */
    public static function csv(string $caminho, string $pastaDoProjeto, #[\SensitiveParameter] array $linhas): void
    {
        $arquivo = self::criar($caminho, $pastaDoProjeto);
        fwrite($arquivo, "\xEF\xBB\xBF");
        foreach ($linhas as $linha) {
            // A cell starting with = + - @ would run as a formula when the file is opened.
            fputcsv($arquivo, array_map(static fn($c) => preg_match('/^[=+\-@]/', (string) $c) === 1 ? "'" . $c : (string) $c, $linha), ';', '"', '', "\r\n");
        }
        fclose($arquivo);
    }
}
