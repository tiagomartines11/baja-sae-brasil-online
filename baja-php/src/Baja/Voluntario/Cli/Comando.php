<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Voluntario\Servicos;
use Throwable;

/**
 * What the volunteer scripts have in common (BAJAAPP-119): options, who is
 * running it, and errors that never print personal data.
 *
 * Exit codes: 0 done, 1 refused or failed, 2 bad options.
 */
abstract class Comando
{
    public const OK = 0;
    public const FALHOU = 1;
    public const USO = 2;

    /** @var callable(string): void */
    private $saida;

    /**
     * @param callable(string): void $saida where to print
     */
    public function __construct(protected Servicos $s, callable $saida)
    {
        $this->saida = $saida;
    }

    /** The help text. */
    abstract protected function uso(): string;

    /** @return array<string, bool> option name => does it take a value? */
    abstract protected function opcoes(): array;

    /** What is true of the database when it stops half way. */
    protected function aoFalhar(): string
    {
        return 'Nada foi gravado.';
    }

    /** @param array<string, string|true> $o */
    abstract protected function executar(array $o): int;

    /** @param list<string> $argumentos the command line, without the script name */
    final public function rodar(array $argumentos): int
    {
        $o = [];
        foreach ($argumentos as $argumento) {
            preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argumento, $p);
            $nome = $p[1] ?? '';
            $comValor = $this->opcoes()[$nome] ?? null;
            if ($comValor === null || $comValor !== (($p[2] ?? '') !== '') || isset($o[$nome])) {
                // The argument is not repeated: somebody may have typed a CPF there.
                $this->dizer("Opção desconhecida, repetida ou sem valor.\n\n" . $this->uso());
                return self::USO;
            }
            $o[$nome] = $comValor ? $p[2] : true;
        }
        $this->s->registro->comando(self::nome());
        try {
            return $this->executar($o);
        } catch (Recusado $e) {
            $this->dizer('Recusado: ' . $e->getMessage() . "\n");
        } catch (Throwable $e) {
            // Not the message: a database error can quote the row.
            $this->dizer(sprintf("Falhou: %s em %s:%d. %s\n", $e::class, basename($e->getFile()), $e->getLine(), $this->aoFalhar()));
        } finally {
            $this->s->registro->comando(null);
        }
        return self::FALHOU;
    }

    /** "cadastro-base" for CadastroBaseComando: how the record of every change calls it. */
    private static function nome(): string
    {
        $classe = substr(strrchr('\\' . static::class, '\\'), 1);
        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', preg_replace('/Comando$/', '', $classe)));
    }

    protected function dizer(string $texto): void
    {
        ($this->saida)($texto);
    }

    /** @param string[] $nomes */
    protected function faltam(array $o, array $nomes): bool
    {
        $faltam = array_diff($nomes, array_keys($o));
        if ($faltam === []) {
            return false;
        }
        $this->dizer('Falta --' . implode(', --', $faltam) . ".\n\n" . $this->uso());
        return true;
    }

    /** Who is running it: somebody at the server's terminal has no session, so they say it, and it is recorded. */
    protected function autor(string $usuario): User
    {
        $user = UserQuery::create()->findOneByUsername($usuario)
            ?? throw new Recusado(Recusado::SEM_PERMISSAO, 'O usuário de --autor não existe na área de juízes.');
        return $user->isTied() ? $user
            : throw new Recusado(Recusado::SEM_PERMISSAO, 'O usuário de --autor não está ligado a uma conta do fórum (scripts/vincular-contas.php).');
    }

    protected function exigir(bool $pode): void
    {
        if (!$pode) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'O usuário de --autor não tem permissão para isto (voluntario.manage).');
        }
    }
}
