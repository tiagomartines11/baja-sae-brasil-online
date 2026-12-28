<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Registro;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Reads the code (without running it) and finds the writes that would leave
 * no row in the record of every change. Used by RegistroCompletoTest.
 *
 * HOW IT DECIDES. For every method it notes two things done OUTSIDE a call to
 * $this->registro->mudanca(), pessoa(), feito() or arquivo():
 *
 *   - writes: SQL that starts with INSERT, UPDATE or DELETE, and
 *     $banco->inserir();
 *   - calls to other methods.
 *
 * A method "leaks" when it writes to a table that must be recorded, or calls
 * a method that leaks. The one that matters is the outermost: it leaks and
 * nobody else calls it, so nobody else can be the one that records.
 *
 * WHAT IT CANNOT SEE: a table whose name is in a variable counts as one that
 * must be recorded; a call on something whose class it cannot tell counts as
 * a call to every method of that name.
 */
final class Escritas
{
    private const REGISTRAM = ['mudanca', 'pessoa', 'feito', 'arquivo'];

    /** @var array<string, array{escreve: array<string, int>, chama: array<string, true>, dentro: array<string, true>}> "Class::method" => what it does */
    public array $metodos = [];
    /** @var array<string, array<string, string>> class => its properties' classes */
    private array $propriedades = [];
    /** @var array<string, string> class => the class it extends */
    private array $acima = [];
    /** @var array<string, list<string>> interface => the classes that implement it */
    private array $implementam = [];
    /** @var array<string, ?string> every "Class::method" there is => the class it gives back */
    private array $nomes = [];
    /** @var array<string, ?string> the same, of interfaces */
    private array $promessas = [];
    private NodeFinder $achar;

    /**
     * Reads every file twice, one at a time: first who there is, then what
     * each one does. All of them in memory at once would be too much.
     *
     * @param array<string, string> $arquivos name => PHP code
     */
    public function __construct(array $arquivos)
    {
        $this->achar = new NodeFinder();
        foreach ($arquivos as $codigo) {
            foreach ($this->classes(self::arvore($codigo)) as $nome => $classe) {
                $this->conhecer($nome, $classe);
            }
        }
        foreach ($arquivos as $arquivo => $codigo) {
            $arvore = self::arvore($codigo);
            foreach ($this->classes($arvore) as $nome => $classe) {
                foreach ($classe->getMethods() as $metodo) {
                    $this->ler("$nome::{$metodo->name}", $nome, $metodo, $metodo->stmts ?? []);
                }
            }
            // A script or a page: what is not in a class.
            $this->ler($arquivo, null, null, array_values(array_filter($arvore, static fn(Node $n) => !$n instanceof Stmt\Namespace_ && !$n instanceof Stmt\ClassLike)));
        }
    }

    /** @return Node[] */
    private static function arvore(string $codigo): array
    {
        return (new NodeTraverser(new NameResolver()))->traverse((new ParserFactory())->createForHostVersion()->parse($codigo) ?? []);
    }

    /** @return array<string, Stmt\ClassLike> */
    private function classes(array $arvore): array
    {
        $classes = [];
        foreach ($this->achar->findInstanceOf($arvore, Stmt\ClassLike::class) as $classe) {
            if ($classe->namespacedName !== null) {
                $classes[$classe->namespacedName->toString()] = $classe;
            }
        }
        return $classes;
    }

    /**
     * @param callable $registrada (string $tabela): bool. Null: the name is in a variable
     * @param string[] $isentos "Class::method" that may write with no record
     * @return array<string, string> the outermost methods that leak => what they write, and through whom
     */
    public function semRegistro(callable $registrada, array $isentos): array
    {
        $chamados = [];
        foreach ($this->metodos as $m => $faz) {
            $chamados += array_diff_key($faz['chama'] + $faz['dentro'], [$m => true]);
        }
        return array_diff_key($this->vazam($registrada, $isentos), $chamados);
    }

    /** @return array<string, string> every method that leaks, as semRegistro() */
    public function vazam(callable $registrada, array $isentos): array
    {
        $vaza = [];
        foreach ($this->metodos as $m => $faz) {
            $tabelas = array_filter(array_keys($faz['escreve']), static fn(string $t) => $registrada($t === '?' ? null : $t));
            if ($tabelas !== [] && !in_array($m, $isentos, true)) {
                $vaza[$m] = implode(', ', $tabelas);
            }
        }
        do {
            $antes = count($vaza);
            foreach ($this->metodos as $m => $faz) {
                if (!isset($vaza[$m]) && !in_array($m, $isentos, true) && ($por = array_key_first(array_intersect_key($faz['chama'], $vaza))) !== null) {
                    $vaza[$m] = "$por: $vaza[$por]";
                }
            }
        } while (count($vaza) > $antes);
        return $vaza;
    }

    private function conhecer(string $nome, Stmt\ClassLike $classe): void
    {
        $this->propriedades[$nome] = [];
        foreach ($classe->getMethods() as $m) {
            $da = self::propria((string) self::classe($m->returnType), $nome, $this->acima) ?: null;
            if ($classe instanceof Stmt\Interface_) {
                $this->promessas["$nome::$m->name"] = $da;
            } else {
                $this->nomes["$nome::$m->name"] = $da;
            }
        }
        if ($classe instanceof Stmt\Class_ && $classe->extends !== null) {
            $this->acima[$nome] = $classe->extends->toString();
        }
        foreach ($classe instanceof Stmt\Class_ || $classe instanceof Stmt\Enum_ ? $classe->implements : [] as $i) {
            $this->implementam[$i->toString()][] = $nome;
        }
        foreach ($classe->getProperties() as $p) {
            foreach ($p->props as $um) {
                $this->propriedades[$nome][$um->name->toString()] = self::classe($p->type);
            }
        }
        foreach ($classe->getMethod('__construct')?->params ?? [] as $p) {
            if ($p->flags !== 0) {
                $this->propriedades[$nome][$p->var->name] = self::classe($p->type);
            }
        }
    }

    /** @param Node[] $comandos */
    private function ler(string $chave, ?string $classe, ?Stmt\ClassMethod $metodo, array $comandos): void
    {
        $variaveis = [];
        foreach ([...($metodo?->params ?? []), ...array_merge(...array_map(static fn(Expr\Closure|Expr\ArrowFunction $f) => $f->params, [...$this->achar->findInstanceOf($comandos, Expr\Closure::class), ...$this->achar->findInstanceOf($comandos, Expr\ArrowFunction::class)]))] as $p) {
            $variaveis[$p->var->name] ??= self::classe($p->type);
        }
        foreach ($this->achar->findInstanceOf($comandos, Expr\Assign::class) as $a) {
            if ($a->var instanceof Expr\Variable && is_string($a->var->name)) {
                $variaveis[$a->var->name] ??= $this->tipo($a->expr, $classe, $variaveis);
            }
        }
        $this->metodos[$chave] = ['escreve' => [], 'chama' => [], 'dentro' => []];
        foreach ($comandos as $c) {
            $this->andar($c, false, $chave, $classe, $variaveis);
        }
    }

    /** @param bool $dentro inside a call that records */
    private function andar(mixed $no, bool $dentro, string $chave, ?string $classe, array $variaveis): void
    {
        if (is_array($no)) {
            array_walk($no, fn($n) => $this->andar($n, $dentro, $chave, $classe, $variaveis));
            return;
        }
        if (!$no instanceof Node) {
            return;
        }
        if ($no instanceof Node\Scalar\String_ || $no instanceof Node\Scalar\InterpolatedString || $no instanceof Expr\BinaryOp\Concat) {
            if (!$dentro && preg_match(OQueRegistrar::ESCRITA, self::texto($no), $t) === 1) {
                $this->metodos[$chave]['escreve'][$t[1] === '$' ? '?' : $t[1]] = $no->getStartLine();
            }
        }
        if ($no instanceof Expr\MethodCall || $no instanceof Expr\NullsafeMethodCall || $no instanceof Expr\StaticCall) {
            $nome = $no->name instanceof Node\Identifier ? $no->name->toString() : '?';
            $de = $no instanceof Expr\StaticCall ? ($no->class instanceof Node\Name ? self::propria($no->class->toString(), $classe, $this->acima) : null) : $this->tipo($no->var, $classe, $variaveis);
            if ($nome === 'inserir' && str_ends_with((string) $de, '\Banco') && !$dentro) {
                $tabela = $no->args[0]->value;
                $this->metodos[$chave]['escreve'][$tabela instanceof Node\Scalar\String_ ? $tabela->value : '?'] = $no->getStartLine();
            }
            foreach ($this->alvos($de, $nome) as $alvo) {
                $this->metodos[$chave][$dentro ? 'dentro' : 'chama'][$alvo] = true;
            }
            $dentro = $dentro || (str_ends_with((string) $de, '\Registro\Registro') && in_array($nome, self::REGISTRAM, true));
        }
        foreach ($no->getSubNodeNames() as $parte) {
            $this->andar($no->$parte, $dentro, $chave, $classe, $variaveis);
        }
    }

    /** @return string[] the methods this call can reach */
    private function alvos(?string $de, string $nome): array
    {
        if ($de === null) {
            return array_values(preg_grep('/::' . preg_quote($nome, '/') . '$/', array_keys($this->nomes)));
        }
        for ($c = $de; $c !== null; $c = $this->acima[$c] ?? null) {
            if (array_key_exists("$c::$nome", $this->nomes) && !isset($this->implementam[$c])) {
                return ["$c::$nome"];
            }
        }
        return array_map(static fn(string $c) => "$c::$nome", $this->implementam[$de] ?? []);
    }

    /** The class of what this gives, when the code says it. */
    private function tipo(Expr $e, ?string $classe, array $variaveis): ?string
    {
        return match (true) {
            $e instanceof Expr\Variable => $e->name === 'this' ? $classe : ($variaveis[is_string($e->name) ? $e->name : ''] ?? null),
            $e instanceof Expr\PropertyFetch && $e->name instanceof Node\Identifier => $this->propriedade($this->tipo($e->var, $classe, $variaveis), $e->name->toString()),
            $e instanceof Expr\New_ && $e->class instanceof Node\Name => self::propria($e->class->toString(), $classe, $this->acima),
            $e instanceof Expr\Assign => $this->tipo($e->expr, $classe, $variaveis),
            // What a method says that it gives back: Servicos::daAplicacao().
            $e instanceof Expr\StaticCall && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier => $this->daDeVolta(self::propria($e->class->toString(), $classe, $this->acima), $e->name->toString()),
            $e instanceof Expr\MethodCall && $e->name instanceof Node\Identifier => $this->daDeVolta($this->tipo($e->var, $classe, $variaveis), $e->name->toString()),
            default => null,
        };
    }

    private function daDeVolta(?string $classe, string $metodo): ?string
    {
        for (; $classe !== null; $classe = $this->acima[$classe] ?? null) {
            if (isset(($this->nomes + $this->promessas)["$classe::$metodo"])) {
                return ($this->nomes + $this->promessas)["$classe::$metodo"];
            }
        }
        return null;
    }

    private function propriedade(?string $classe, string $nome): ?string
    {
        for (; $classe !== null; $classe = $this->acima[$classe] ?? null) {
            if (isset($this->propriedades[$classe][$nome])) {
                return $this->propriedades[$classe][$nome];
            }
        }
        return null;
    }

    /** The class a type names; "int" and the like are a class with no methods here. */
    private static function classe(?Node $tipo): ?string
    {
        $tipo = $tipo instanceof Node\NullableType ? $tipo->type : $tipo;
        return $tipo instanceof Node\Name || $tipo instanceof Node\Identifier ? $tipo->toString() : null;
    }

    private static function propria(string $nome, ?string $classe, array $acima): ?string
    {
        return match ($nome) {
            'self', 'static' => $classe,
            'parent' => $acima[$classe] ?? null,
            default => $nome,
        };
    }

    /** A string of the code, with "$" where it has a variable. */
    private static function texto(Node $no): string
    {
        return match (true) {
            $no instanceof Node\Scalar\String_ => $no->value,
            $no instanceof Node\InterpolatedStringPart => $no->value,
            $no instanceof Node\Scalar\InterpolatedString => implode('', array_map(self::texto(...), $no->parts)),
            $no instanceof Expr\BinaryOp\Concat => self::texto($no->left) . self::texto($no->right),
            default => '$',
        };
    }
}
