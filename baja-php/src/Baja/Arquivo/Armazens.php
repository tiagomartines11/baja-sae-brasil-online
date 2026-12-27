<?php
declare(strict_types=1);

namespace Baja\Arquivo;

use Baja\Util\Env;
use RuntimeException;

/**
 * Which stores there are, and which one each kind of content goes to: only
 * the server's configuration says so (BAJAAPP-141, .env.example).
 *
 *     ARMAZENS=local                          their names, separated by commas
 *     ARMAZEM_LOCAL_TIPO=pasta                what "local" is
 *     ARMAZEM_LOCAL_PASTA=/var/lib/baja-arquivos
 *     ARMAZEM_DE_FOTO_VOLUNTARIO=local        where new photos go
 *
 * CHANGING IT LOSES NOTHING. The row of each file has the name of its store.
 * After ARMAZEM_DE_FOTO_VOLUNTARIO changes, new photos go to the new store
 * and the old ones are read from theirs, as long as it stays in ARMAZENS.
 *
 * A new type of store is a class that implements Armazem and one more line
 * in pelo(). Its key goes in the .env, never in the database.
 */
final class Armazens
{
    private const PADRAO = 'local';

    /** The store where new content of this kind goes. $conteudo is "foto_voluntario", for ARMAZEM_DE_FOTO_VOLUNTARIO. */
    public function para(string $conteudo): string
    {
        $nome = (string) Env::get('ARMAZEM_DE_' . strtoupper($conteudo), $this->nomes()[0]);
        return in_array($nome, $this->nomes(), true) ? $nome : throw new RuntimeException("ARMAZENS has no store called \"$nome\".");
    }

    public function pelo(string $nome): Armazem
    {
        if (!in_array($nome, $this->nomes(), true)) {
            throw new RuntimeException("ARMAZENS has no store called \"$nome\", and there are files in it.");
        }
        $da = static fn(string $o, ?string $padrao): string => (string) (Env::get('ARMAZEM_' . strtoupper($nome) . "_$o", $nome === self::PADRAO ? $padrao : null)
            ?? throw new RuntimeException('ARMAZEM_' . strtoupper($nome) . "_$o is not set."));
        return match ($tipo = $da('TIPO', 'pasta')) {
            'pasta' => new ArmazemPasta($da('PASTA', '/var/lib/baja-arquivos')),
            default => throw new RuntimeException("There is no type of store called \"$tipo\"."),
        };
    }

    /** @return non-empty-list<string> */
    public function nomes(): array
    {
        return array_map(trim(...), explode(',', (string) Env::get('ARMAZENS', self::PADRAO)));
    }
}
