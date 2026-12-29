<?php
declare(strict_types=1);

namespace Baja\Configuracao;

use Baja\Formula\Syntax\FormulaSyntaxError;
use Baja\ResultsCheck\Finding;

/**
 * In Portuguese, for whoever configures an event, what the formula engine and
 * the config check (Baja\ResultsCheck) say in English for programmers. Only
 * words: what counts as a problem is decided there.
 */
final class Messages
{
    /** What FormulaSyntaxError says => the same in Portuguese. $1, $2 are the parts in brackets. */
    private const SYNTAX = [
        '/^the formula is too long .*at most (\d+)\)$/' => 'a fórmula é longa demais (o limite é $1 bytes)',
        '/^the formula could not be read/' => 'a fórmula tem caracteres inválidos',
        '/^the formula nests too deep/' => 'há parênteses demais, um dentro do outro',
        '/^assignments/' => '"=" sozinho não compara: para comparar, use "=="',
        '/^the bitwise operator "(.)"/' => '"$1" sozinho não pode ser usado: para "e" use "&&", para "ou" use "||"',
        '/^a comment "\/\*" is never closed$/' => 'um comentário "/*" não foi fechado',
        '/^a comment runs to the end/' => 'há um comentário até o fim da fórmula; apague-o',
        '/^a text started with (.) is never closed$/' => 'um texto aberto com $1 não foi fechado',
        '/^"\$" must be followed/' => 'depois de "$" deve vir o nome de uma variável, que não começa com número',
        '/^invalid number (\S+)/' => 'o número $1 não é válido; tire o zero do começo',
        '/^invalid "\\\\u/' => 'há um "\\u{...}" inválido em um texto',
        '/^(?:"\{\$"|only a plain \$NAME|variable variables)/' => 'dentro de "..." só pode haver uma variável simples; escreva o resto fora das aspas, juntando com ponto',
        '/^\$(\w+) is not allowed/' => 'a variável $$1 não pode ser usada em uma fórmula',
        '/^only one formula is allowed/' => 'só pode haver uma fórmula; tire o ";" e o que vem depois',
        '/^unexpected (.+): write brackets to compare/' => 'para comparar mais de duas coisas, use parênteses perto de $1',
        '/^unexpected (.+)$/' => 'há algo fora do lugar: $1',
        '/^Unparenthesized/' => 'há dois "? :" seguidos; coloque parênteses em volta de um deles',
        '/^expected (.+) but found (.+)$/' => 'era esperado $1, mas há $2',
        '/^function (\S+)\(\) is not allowed in a formula: only (.+) are$/' => 'a função $1() não existe para as fórmulas; as que existem são: $2',
        '/^only the functions (.+) can be called/' => 'só estas funções podem ser usadas: $1',
        '/^(\S+)\(\) takes only (\d+) argument/' => '$1() recebe no máximo $2 valor(es)',
        '/^"(\S+)" must be followed by "\("$/' => 'depois de "$1" deve vir "("',
        '/^isset\(\)/' => 'isset() só recebe variáveis, como isset($A)',
        '/^an array cannot have an empty item$/' => 'há um item vazio na lista (uma vírgula sobrando?)',
        '/^"\[\]" adds to an array/' => 'use $A[0], com um número, para ler um item da lista',
        '/^"new" is not allowed|^\(new|^only ->setTimestamp|^nothing is allowed after ->format|^the second argument of new/' => 'datas só podem ser escritas como (new \DateTime("now"))->setTimestamp($ts)->format("H:i")',
        '/^"(\+\+|--)" changes a variable/' => '"$1" não pode ser usado; escreva + 1 ou - 1',
        '/^(?:backticks|static access|namespaced|objects|"(.+)") .*not allowed/' => 'a fórmula usa algo que não é permitido',
    ];

    /** Words inside those messages. */
    private const WORDS = [
        'end of the formula' => 'o fim da fórmula', 'variable ' => 'a variável ', 'number ' => 'o número ',
        'text ' => 'o texto ', 'name "' => '"', ' or ' => ' ou ',
    ];

    /** What PHP says when a formula fails while it runs. */
    private const RUNNING = [
        '/^Division by zero$/' => 'divisão por zero',
        '/^Modulo by zero$/' => 'divisão por zero',
        '/^(max|min)\(\): Argument #1 \(\$value\) must contain at least one element$/' => '$1() de uma lista vazia',
        '/^Unsupported operand types: (?:string (\+) \w+|\w+ (\+) string)$/' => 'há um texto em uma conta com "+"; para juntar textos, use ponto (.)',
        '/^Unsupported operand types: \S+ (\S+) \S+$/' => 'a conta "$1" não funciona com estes valores',
        '/^Undefined constant "(.+)"$/' => '$1 não é um valor conhecido: falta o "$" de uma variável, ou as aspas de um texto?',
        '/must be of type .+, (\w+) given$/' => 'uma função recebeu um tipo de valor que ela não aceita',
    ];

    /** The part of a prova's or resultado's JSON where the path leads, in words. */
    public static function place(array $path, mixed $config): string
    {
        if ($path[0] === 'colunas' && isset($path[1])) {
            $column = ((array) ($config->colunas ?? []))[$path[1]] ?? null;
            $header = is_object($column) ? ($column->header ?? '') : '';
            $name = is_scalar($header) && (string) $header !== '' ? 'coluna "' . $header . '"' : 'coluna ' . ((int) $path[1] + 1);
            return implode(' › ', [$name, ...array_slice($path, 2)]);
        }
        return implode(' › ', $path);
    }

    public static function syntax(\Throwable $error): string
    {
        if (!$error instanceof FormulaSyntaxError) {
            return 'O valor não é uma fórmula: deve ser um texto entre aspas ou um número.';
        }
        foreach (self::SYNTAX as $pattern => $portuguese) {
            if (preg_match($pattern, $error->problem, $match) === 1) {
                $said = (string) preg_replace_callback('/(?<!\$)\$(\d)|\$\$(\d)/', static fn(array $use): string => isset($use[2])
                    ? '$' . ($match[(int) $use[2]] ?? '')
                    : strtr($match[(int) $use[1]] ?? '', self::WORDS), $portuguese);
                return 'A fórmula não pode ser lida: ' . $said . ' (caractere ' . $error->position . ' da fórmula).';
            }
        }
        return 'A fórmula não pode ser lida, perto do caractere ' . $error->position . ' dela.';
    }

    public static function running(string $error): string
    {
        $error = (string) preg_replace('/^[\w\\\\]+: /', '', $error);  // "TypeError: "
        foreach (self::RUNNING as $pattern => $portuguese) {
            if (preg_match($pattern, $error, $match) === 1) {
                return strtr($portuguese, ['$1' => $match[1] ?? '', '$2' => $match[2] ?? '']);
            }
        }
        return 'a conta não pode ser feita com estes valores';
    }

    /** @return array{string, string} a Problem's code and message */
    public static function finding(Finding $finding): array
    {
        $facts = $finding->facts;
        return match ($finding->problem) {
            Finding::UNKNOWN_VARIABLE => ['variable', self::variable($facts)],
            Finding::EMPTY_MIN_MAX => ['empty_list', $facts['function'] . '() de uma lista ' . ($facts['always'] ? 'sempre vazia' : 'que pode ficar vazia')
                . ' dá erro, e o valor fica vazio para o carro. ' . ($facts['function'] === 'max' ? 'MAIOR' : 'MENOR') . '(lista) não dá erro.'],
            Finding::FORMULA_ERROR => ['running', 'Dá erro para ' . $finding->teams . ' de ' . $finding->ofTeams . ' carros, e o valor fica vazio: ' . self::running($finding->detail) . '.'],
            Finding::RANKING => ['ranking', match ($facts['reason']) {
                'order' => '"pos_order" deve ser "asc" (menor primeiro) ou "desc" (maior primeiro). Como está, vale "desc".',
                'no_pos' => 'Há uma coluna de posição, mas falta o "pos": ninguém é classificado, e todos aparecem com "–".',
                'unknown_pos' => '"pos" não é o nome de nenhuma coluna nem variável: ninguém é classificado, e todos aparecem com "–".',
                'no_number' => '"pos" não dá um número para nenhum carro: todos aparecem com "–".',
            }],
            Finding::EMPTY_COLUMN => ['empty_column', 'A coluna está vazia para todos os carros.'
                . ($facts['variable'] === null ? '' : ' Pode estar certo, se ninguém tem $' . $facts['variable'] . ' ainda.')],
            default => ['config', $finding->detail],
        };
    }

    /** @param array<string, mixed> $facts UnknownVariables' */
    private static function variable(array $facts): string
    {
        $names = static fn(array $list): string => implode(', ', array_map(static fn(string $name): string => '$' . $name, $list));
        $variable = '$' . $facts['variable'];
        return match ($facts['reason']) {
            'unknown' => match (true) {
                $facts['similar'] !== [] => "$variable não existe. Existe " . $names($facts['similar']) . ': maiúsculas e minúsculas contam.',
                $facts['closest'] !== null => "$variable não existe. Você quis dizer \${$facts['closest']}?",
                default => "$variable não existe aqui, e fica vazia para todos os carros.",
            },
            'column' => "$variable é esta coluna ou uma mais à direita. As colunas são calculadas da esquerda para a direita, então aqui ela está vazia.",
            'total' => "$variable é um Total ou uma posição, e ainda não existe quando as posições são calculadas. Aqui ela está vazia.",
            'min_max' => "$variable é de min_max, que é calculado depois de vars. Aqui ela está vazia.",
            'itself' => "$variable é esta própria fórmula. Ela ainda não tem valor aqui, e fica vazia.",
            'circle' => "$variable e esta fórmula precisam uma da outra. Aqui ela está vazia.",
            'unreadable' => "$variable é calculada depois desta, porque há uma fórmula com erro de escrita. Aqui ela está vazia.",
        };
    }
}
