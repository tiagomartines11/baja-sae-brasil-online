<?php
declare(strict_types=1);

/**
 * The backstage of the robots, inside the baja-app container. Whoever runs them never
 * runs this by hand: ../robos.sh does.
 *
 *     php robos.php conferir                     may the robots run here?
 *     php robos.php preparar --autor=X < plano   the event, the people on file and HR's roles
 *     php robos.php entregar                     sends the e-mails until its input closes
 *     php robos.php medir                        how busy the database and PHP are, one line of JSON every 2 seconds, until its input closes
 *     php robos.php regras                       checks the rules, prints JSON
 *     php robos.php selecao                      one step of the selection for each line it reads ({"passo": "escolher"}), and answers with one line of JSON. Only on the test stack
 *     php robos.php chamar-uma <conta> <candidatura> <linha>   used by "selecao": gets ready, waits for the signal, calls somebody
 *     php robos.php tirar-papeis --autor=X       HR robots stop being HR
 *     php robos.php olhar                        what cleaning would delete, as JSON
 *     php robos.php apagar                       deletes it
 *
 * EVERY command first asks Guarda. There is no option to skip it.
 */

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Servicos;
use Robos\AoMesmoTempo;
use Robos\Ambiente;
use Robos\Entregador;
use Robos\Guarda;
use Robos\Limpeza;
use Robos\Medidor;
use Robos\Preparo;
use Robos\Regras;
use Robos\Selecao;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/carregar.php';
require '/var/www/html/src/config.php';

$sair = static function (string $motivo, int $codigo = 1): never {
    fwrite(STDERR, $motivo . "\n");
    exit($codigo);
};
$mostrar = static function (mixed $dados): void {
    echo json_encode($dados, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
};

try {
    $banco = Banco::daAplicacao();
    $motivos = Guarda::motivosParaRecusar(Ambiente::fatos($banco));
} catch (Throwable) {
    $motivos = ['Não consegui consultar o banco para saber que servidor é este.'];
}
$motivos === [] || $sair("OS ROBÔS NÃO RODAM AQUI:\n- " . implode("\n- ", $motivos), 3);

$s = Servicos::daAplicacao();
$autor = static function () use ($argv, $sair): User {
    $nome = preg_match('/^--autor=(.+)$/', $argv[2] ?? '', $p) === 1 ? $p[1] : $sair('Falta --autor=<seu usuário na área de juízes>: o papel dos robôs do RH é dado em seu nome.', 2);
    return UserQuery::create()->findOneByUsername($nome) ?? $sair('O usuário de --autor não existe na área de juízes.', 2);
};
// Whoever started this closes its input to say "enough"; the same happens if that program dies.
$chega = static function (): bool {
    stream_set_blocking(STDIN, false);
    fread(STDIN, 1024);
    return feof(STDIN);
};
$selecao = static function () use ($s, $sair): Selecao {
    // The selection makes a competition, and has no page to look at yet. So it is not for a server that people use.
    getenv('ROBOS_PERMITIDOS') === 'teste' || $sair('A seleção com robôs é só na pilha de teste.', 3);
    return new Selecao($s, AoMesmoTempo::chamar(...));
};
$preparo = static fn(): Preparo => new Preparo($s, RbacServices::create($banco->con, new SystemClock()));

try {
    switch ($argv[1] ?? '') {
        case 'conferir':
            echo 'Pode: marca "', getenv('ROBOS_PERMITIDOS'), '", domínio ', getenv('BAJA_DOMAIN'), ", e-mails só para o Mailpit.\n";
            break;
        case 'preparar':
            $plano = json_decode((string) stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
            if (getenv('ROBOS_PERMITIDOS') === 'teste') {
                $preparo()->carregarExemplo('/var/www/html/scripts/voluntarios-exemplos');
            }
            // On opening day there is nobody of HR, so nobody gives a role.
            $mostrar($preparo()->fazer($plano, $plano['rh'] === [] ? null : $autor()));
            break;
        case 'entregar':
            $mostrar(['enviados' => (new Entregador($s, new CarteiroSmtp()))->ate($chega)]);
            break;
        case 'medir':
            (new Medidor($banco))->ate($chega, $mostrar);
            break;
        case 'regras':
            $mostrar((new Regras($banco))->conferir());
            break;
        case 'selecao':
            $passos = $selecao();
            while (($linha = fgets(STDIN)) !== false) {
                $passo = json_decode($linha, true)['passo'] ?? null;
                if ($passo === null) { // The last line is the robots' own result, which is not for us.
                    continue;
                }
                try {
                    $mostrar($passos->passo($passo));
                } catch (Throwable $e) {
                    // The report has to say where it stopped, and not the message: it could quote somebody.
                    $mostrar(['erro' => sprintf('%s em %s:%d', $e instanceof Recusado ? "recusado ({$e->motivo})" : $e::class, basename($e->getFile()), $e->getLine())]);
                    throw $e;
                }
            }
            break;
        case 'chamar-uma':
            $passos = $selecao();
            echo "pronto\n";
            fgets(STDIN);
            try {
                $passos->chamarUma($argv[2], (int) $argv[3], (int) $argv[4]);
                echo "conseguiu\n";
            } catch (Recusado) {
                echo "recusado\n";
            }
            break;
        case 'tirar-papeis':
            $mostrar(['tirados' => $preparo()->tirarPapeis($autor())]);
            break;
        case 'olhar':
            $mostrar((new Limpeza($banco))->olhar());
            break;
        case 'apagar':
            $mostrar(['tabelas' => (new Limpeza($banco))->apagar()]);
            break;
        default:
            $sair('Comando desconhecido. Use robos.sh.', 2);
    }
} catch (Recusado | GrantRefused | RuntimeException $e) {
    $sair($e->getMessage());
} catch (Throwable $e) {
    // Not the message: a database error can quote a row.
    $sair(sprintf('Falhou: %s em %s:%d', $e::class, basename($e->getFile()), $e->getLine()));
}
