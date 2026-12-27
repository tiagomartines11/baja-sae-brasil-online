<?php
declare(strict_types=1);

namespace Baja\Arquivo;

/**
 * A place that keeps files: a folder now, a bucket one day (BAJAAPP-141).
 *
 * IT GIVES THE CONTENT TO OUR API, AND NEVER AN ADDRESS. There is no "link to
 * this file" here on purpose: with one, whoever had the link would not have
 * to ask us any more.
 *
 * It knows nothing about people. Who may read a file is for whoever calls.
 *
 * A name ("chave") is made by our code, as "fotos/3f/3f9a...-256.jpg", and
 * never by somebody outside.
 *
 * Every function throws a RuntimeException when the place does not answer.
 */
interface Armazem
{
    /** All of it or nothing: nobody ever reads half a file. */
    public function gravar(string $chave, #[\SensitiveParameter] string $conteudo): void;

    /** Null when there is no such file. */
    public function ler(string $chave): ?string;

    /** Nothing happens when there is no such file. */
    public function apagar(string $chave): void;

    /** @return array<string, int> the name of every file under this folder => when it was written (Unix time) */
    public function listar(string $pasta): array;
}
