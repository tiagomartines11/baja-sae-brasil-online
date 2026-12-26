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
[$doCadastro, $daInscricao] = json_decode((string) file_get_contents('php://stdin'), true, 32, JSON_THROW_ON_ERROR);
$campanha = (int) $argv[2];
while (microtime(true) < (float) $argv[1]) {
    usleep(200);
}
foreach (array_slice($argv, 3) as $conta) {
    $passo = 'account';
    try {
        $pessoa = $s->contas->criar(new ContaForum((int) $conta, "gente$conta", "gente$conta@exemplo.invalid", true, '2099-01-02'), "Gente $conta", 'ZZEXEMPLO');
        $respostas = ['nome' => "Gente $conta"] + $doCadastro;
        $passo = 'draft';
        try {
            $s->cadastroVoluntario->salvarRascunho('ZZEXEMPLO', $pessoa, $respostas, null);
        } catch (Recusado $e) {
            if ($e->motivo !== Recusado::DESATUALIZADO) { // Saved in another tab meanwhile: the person reads it, and goes on.
                throw $e;
            }
        }
        $passo = 'registration';
        $tela = $s->cadastroVoluntario->formulario('ZZEXEMPLO', $pessoa);
        $s->cadastroVoluntario->enviar('ZZEXEMPLO', $pessoa, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $respostas);
        $passo = 'sign-up';
        $tela = $s->inscricoes->formulario($campanha, $pessoa);
        $s->inscricoes->enviar($campanha, $pessoa, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], $daInscricao);
        echo "ok\n";
    } catch (Throwable $e) {
        echo "$passo: ", $e->getMessage(), "\n";
    }
}
