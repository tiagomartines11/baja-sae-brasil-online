<?php
declare(strict_types=1);

namespace Baja\Arquivo;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Files in a folder of the server (BAJAAPP-141). In production the folder is
 * a volume of its own, which only the app and the backup have. nginx does not.
 *
 * The folder must already exist. If it does not, the volume is missing, and
 * creating it here would keep people's photos inside the container, to be
 * lost at the next deploy.
 */
final class ArmazemPasta implements Armazem
{
    public function __construct(private string $pasta)
    {
    }

    public function gravar(string $chave, #[\SensitiveParameter] string $conteudo): void
    {
        $caminho = $this->caminho($chave);
        $pasta = dirname($caminho);
        if (!is_dir($pasta) && !@mkdir($pasta, 0700, true) && !is_dir($pasta)) {
            throw new RuntimeException('The store of files refused a new folder.');
        }
        // Written with another name first, so that whoever reads finds the whole file or none.
        $provisorio = $caminho . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($provisorio, $conteudo) !== strlen($conteudo) || !chmod($provisorio, 0600) || !rename($provisorio, $caminho)) {
            @unlink($provisorio);
            throw new RuntimeException('The store of files refused a new file.');
        }
    }

    public function ler(string $chave): ?string
    {
        $caminho = $this->caminho($chave);
        if (!is_file($caminho)) {
            return null;
        }
        $conteudo = @file_get_contents($caminho);
        return $conteudo === false ? throw new RuntimeException('The store of files did not open a file.') : $conteudo;
    }

    public function apagar(string $chave): void
    {
        $caminho = $this->caminho($chave);
        if (is_file($caminho) && !@unlink($caminho) && is_file($caminho)) {
            throw new RuntimeException('The store of files did not delete a file.');
        }
    }

    public function listar(string $pasta): array
    {
        $raiz = $this->caminho($pasta);
        if (!is_dir($raiz)) {
            return [];
        }
        $arquivos = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raiz, FilesystemIterator::SKIP_DOTS)) as $arquivo) {
            $arquivos[$pasta . substr($arquivo->getPathname(), strlen($raiz))] = $arquivo->getMTime();
        }
        return $arquivos;
    }

    private function caminho(string $chave): string
    {
        if (preg_match('#^[a-z0-9_]+(/[a-z0-9_-]+)*(\.[a-z0-9]+)*$#D', $chave) !== 1) {
            throw new RuntimeException('This is not the name of a file of ours.');
        }
        return is_dir($this->pasta) ? "{$this->pasta}/$chave" : throw new RuntimeException('The folder of the store of files does not exist: is the volume missing?');
    }
}
