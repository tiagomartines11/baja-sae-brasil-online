<?php
declare(strict_types=1);

/**
 * The backstage of the robots, inside the baja-app container. Whoever runs them never
 * runs this by hand: ../robos.sh does.
 *
 *     php robos.php conferir                     may the robots run here?
 *     php robos.php preparar --autor=X < plano   the two events, the people on file and HR's roles. With --temporada at the end, first asks if the real HR did its part
 *     php robos.php entregar                     sends the e-mails until its input closes
 *     php robos.php medir                        how busy the database and PHP are, one line of JSON every 2 seconds, until its input closes
 *     php robos.php regras                       checks the rules, prints JSON
 *     php robos.php tirar-papeis --autor=X       HR robots stop being HR
 *     php robos.php olhar                        what cleaning would delete, as JSON
 *     php robos.php apagar                       deletes it
 *
 * EVERY command first asks Guarda. There is no option to skip it.
 */

use Baja\Arquivo\Armazens;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Voluntario\Email\CarteiroSmtp;
use Baja\Voluntario\Servicos;
use Robos\Ambiente;
use Robos\Entregador;
use Robos\Guarda;
use Robos\Limpeza;
use Robos\Medidor;
use Robos\Preparo;
use Robos\Regras;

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
    $user = UserQuery::create()->findOneByUsername($nome) ?? $sair('O usuário de --autor não existe na área de juízes.', 2);
    return $user->isTied() ? $user : $sair('O usuário de --autor não está ligado a uma conta do fórum (scripts/vincular-contas.php).', 2);
};
// Whoever started this closes its input to say "enough"; the same happens if that program dies.
$chega = static function (): bool {
    stream_set_blocking(STDIN, false);
    fread(STDIN, 1024);
    return feof(STDIN);
};
$preparo = static fn(): Preparo => new Preparo($s, RbacServices::create($banco->con, new SystemClock()));
$limpeza = static fn(): Limpeza => new Limpeza($banco, new Armazens());
$naPilha = getenv('ROBOS_PERMITIDOS') === 'teste';

try {
    switch ($argv[1] ?? '') {
        case 'conferir':
            echo 'Pode: marca "', getenv('ROBOS_PERMITIDOS'), '", domínio ', getenv('BAJA_DOMAIN'), ", e-mails só para o Mailpit.\n";
            break;
        case 'preparar':
            $plano = json_decode((string) stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
            if ($naPilha) {
                $preparo()->carregarExemplo('/var/www/html/scripts/voluntarios-exemplos');
            }
            // Next to real people nobody gets a permission that the test can do without.
            $naPilha || $plano['leitor'] === null || $sair('Quem pode ler respostas sigilosas é só para a pilha de teste.');
            $naPilha || ($plano['regional'] ?? null) === null || $sair('O RH de um regional é só para a pilha de teste: as pessoas do regional são de verdade.');
            // On opening day there is nobody of HR, so nobody gives a role.
            $mostrar($preparo()->fazer($plano, $plano['rh'] === [] ? null : $autor(), in_array('--temporada', $argv, true)));
            break;
        case 'entregar':
            $mostrar(['enviados' => (new Entregador($s, new CarteiroSmtp()))->ate($chega)]);
            break;
        case 'medir':
            (new Medidor($banco))->ate($chega, $mostrar);
            break;
        case 'regras':
            $mostrar((new Regras($banco, new Armazens()))->conferir());
            break;
        case 'tirar-papeis':
            $mostrar(['tirados' => $preparo()->tirarPapeis($autor())]);
            break;
        case 'olhar':
            $mostrar($limpeza()->olhar());
            break;
        case 'apagar':
            $mostrar($limpeza()->apagar());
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
