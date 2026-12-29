<?php
declare(strict_types=1);

// Some visitors of the site, seen from the server: a PHP process with a connection of its own, that does for each of them, one after the other,
// what a new volunteer does in one visit (EnviosSimultaneosTest). Arguments: the instant to begin at, the campaign, and the forum account numbers.
// The answers come from the standard input. Prints one line for each visitor: "ok", or where it stopped and why.
use Baja\Pessoa\Banco;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\Recusado;
use Baja\Tests\Support\FixedClock;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\Servicos;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

WritableTestDatabase::whyUnavailable();
$s = new Servicos(new Banco(WritableTestDatabase::propel()), new FixedClock('2099-01-10 10:00:00'));
[$cartoes, $daInscricao] = json_decode((string) file_get_contents('php://stdin'), true, 32, JSON_THROW_ON_ERROR);
$campanha = (int) $argv[2];
while (microtime(true) < (float) $argv[1]) {
    usleep(200);
}
foreach (array_slice($argv, 3) as $conta) {
    $passo = 'account';
    $nome = 'Gente ' . ucfirst(strtr($conta, '0123456789', 'abcdefghij')); // A name has no digits: 950001 is "Jfaaab".
    try {
        $pessoa = $s->contas->criar(new ContaForum((int) $conta, "gente$conta", "gente$conta@exemplo.invalid", true, '2099-01-02'), $nome, 'ZZEXEMPLO');
        // Saved in another tab meanwhile: the person reads it, and goes on.
        $aceitaMaisNovo = static function (callable $acao): void {
            try {
                $acao();
            } catch (Recusado $e) {
                if ($e->motivo !== Recusado::DESATUALIZADO) {
                    throw $e;
                }
            }
        };
        $passo = 'request';
        $aviso = $s->perfil->privacidade($pessoa, 'ZZEXEMPLO')['texto_id'];
        $versoes = array_column($s->voluntariado->situacao($pessoa, 'ZZEXEMPLO')['cartoes'], 'versao', 'codigo');
        $comVersao = array_map(static fn(string $codigo, array $dados) => ['versao' => $versoes[$codigo], 'dados' => $dados], array_keys($cartoes), $cartoes);
        $aceitaMaisNovo(static fn() => $s->voluntariado->pedir($pessoa, 'ZZEXEMPLO', $aviso, array_combine(array_keys($cartoes), $comVersao), null, $s->programas->regras('ZZEXEMPLO')['texto_id'] ?? null));
        $s->historicoProprio->nuncaParticipei($pessoa, 'ZZEXEMPLO', true);
        $passo = 'draft';
        $tela = $s->inscricoes->formulario($campanha, $pessoa);
        $aceitaMaisNovo(static fn() => $s->inscricoes->salvarRascunho($campanha, $pessoa, $daInscricao, $tela['salvo']['envio_id'] ?? null));
        $passo = 'sign-up';
        $s->inscricoes->inscrever($campanha, $pessoa, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $daInscricao, null, $tela['regras']['texto_id'] ?? null);
        echo "ok\n";
    } catch (Throwable $e) {
        echo "$passo: ", $e->getMessage(), "\n";
    }
}
