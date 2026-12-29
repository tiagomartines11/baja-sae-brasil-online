<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db\Support;

use Baja\Pessoa\Banco;
use Baja\Registro\Registro;
use Baja\Tests\Unit\Registro\OQueRegistrar;
use PDOStatement;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Watches every write of the volunteers' tests, and notes those that a
 * service made with no record of the change (BAJAAPP-141).
 *
 * WHY, when RegistroCompletoTest already reads the code? Because reading has
 * blind spots: a function handed from one method to another, an exception on
 * a list. Here nothing is guessed. PHP says who called whom at the very
 * moment MySQL changed a row.
 *
 * HOW. The tests' connection makes objects of this class for its SQL
 * (vigiar()). After each INSERT, UPDATE or DELETE that changed a row of a
 * recorded table, it looks at who called. Somewhere up there must be one of
 * the methods of Registro, or a method allowed to write without it. If not,
 * it keeps the name of the service that the test had called.
 *
 * It does not throw: a service may catch the error and go on. The base class
 * asks at the end of each test (semRegistro()).
 */
final class ComandoVigiado extends PDOStatement
{
    /** @var array<string, string> the method the test called => the table it changed, and from where */
    private static array $suspeitas = [];

    private function __construct()
    {
    }

    public static function vigiar(ConnectionInterface $con): void
    {
        $con->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [self::class]);
    }

    public static function deixar(ConnectionInterface $con): void
    {
        $con->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }

    public function execute(?array $params = null): bool
    {
        $certo = parent::execute($params);
        if (preg_match(OQueRegistrar::ESCRITA, $this->queryString, $t) === 1 && $this->rowCount() > 0 && OQueRegistrar::registrada($t[1])) {
            $this->olhar($t[1]);
        }
        return $certo;
    }

    private function olhar(string $tabela): void
    {
        $porQuem = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $q) {
            $classe = $q['class'] ?? '';
            if ($classe === Registro::class || isset(OQueRegistrar::PODEM["$classe::$q[function]"])) {
                return;
            }
            // Only the services. The rest are Propel, the SQL helper, and the test itself.
            if (preg_match('/^Baja\\\\(Pessoa|Voluntario|Perfil)\\\\/', $classe) === 1 && $classe !== Banco::class) {
                $porQuem[] = "$classe::$q[function]";
            }
        }
        if ($porQuem !== []) {
            self::$suspeitas[end($porQuem)] = "$tabela, in " . $porQuem[0];
        }
    }

    /**
     * What was written with no record since the last time this was asked.
     *
     * A test may call a building block directly, such as
     * Pessoas::adicionarEmail(), to set its scene. In the application these
     * are only called inside a record, which the reader of the code checks:
     * they are its "leaks", and do not count here.
     *
     * @return array<string, string>
     */
    public static function semRegistro(): array
    {
        $achadas = self::$suspeitas;
        self::$suspeitas = [];
        return $achadas === [] ? [] : array_diff_key($achadas, OQueRegistrar::pecas());
    }
}
