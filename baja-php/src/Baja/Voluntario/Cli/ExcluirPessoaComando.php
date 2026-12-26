<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Certificado\Nome;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Servicos;

/**
 * scripts/pessoa-excluir.php, minus the wiring.
 *
 * Who to erase is asked on the terminal, never given as an option: options
 * stay in the shell's history and in the list of running programs.
 */
final class ExcluirPessoaComando extends Comando
{
    /** @var callable(string): string */
    private $perguntar;

    /** @param callable(string): string $perguntar asks, and returns what was typed */
    public function __construct(Servicos $s, callable $saida, callable $perguntar)
    {
        parent::__construct($s, $saida);
        $this->perguntar = $perguntar;
    }

    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/pessoa-excluir.php --pedido=<referência> --autor=<usuário> [--manter-papeis] [--gravar]
                 php scripts/pessoa-excluir.php --pendentes
                 php scripts/pessoa-excluir.php --registrada=<código>

              Apaga uma pessoa e tudo o que está ligado a ela. Pergunta quem: CPF, e-mail ou código.
              Sem --gravar só mostra o que seria apagado.

              --pedido         a referência do pedido, sem dados da pessoa (ex.: LGPD-2027-003)
              --autor          seu usuário, com voluntario.manage em todos os programas
              --manter-papeis  apagar mesmo que a pessoa ainda tenha papéis na área de juízes
              --pendentes      o que foi apagado aqui e falta registrar no erasure log
              --registrada     confirma que o erasure log já tem este código

            TXT;
    }

    protected function opcoes(): array
    {
        return ['pedido' => true, 'autor' => true, 'manter-papeis' => false, 'gravar' => false, 'pendentes' => false, 'registrada' => true];
    }

    protected function executar(array $o): int
    {
        $exclusao = $this->s->exclusao;
        if (isset($o['registrada'])) {
            $exclusao->marcarRegistrada($o['registrada']);
            $this->dizer("Anotado.\n");
            return self::OK;
        }
        if (isset($o['pendentes'])) {
            $pendentes = $exclusao->pendentes();
            $this->dizer($pendentes === [] ? "Nada pendente.\n" : self::comandos($pendentes));
            return $pendentes === [] ? self::OK : self::FALHOU;
        }
        if ($this->faltam($o, ['pedido', 'autor'])) {
            return self::USO;
        }
        $autor = $this->autor($o['autor']);
        // The record is shared by every program, so erasing it needs all of them.
        $this->exigir(Authorization::canEverywhere($autor, Permission::VOLUNTARIO_MANAGE));

        $pessoaId = $this->procurar(trim(($this->perguntar)('CPF, e-mail ou código da pessoa: ')));
        $codigo = (string) $this->s->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$pessoaId]);
        $plano = $exclusao->plano($codigo);
        $iniciais = implode(' ', array_map(static fn(string $p) => mb_strtoupper(mb_substr($p, 0, 1)) . '.', Nome::parts($this->s->pessoas->nome($pessoaId))));
        $this->dizer(sprintf("Pessoa %s (iniciais %s), %d cadastro(s).\n", $codigo, $iniciais, count($plano['codigos'])));
        if ($plano['importacoes'] !== []) {
            $this->dizer('Veio das importações ' . implode(', ', $plano['importacoes']) . ". Importar de novo uma planilha com esta pessoa a traria de volta: tire a linha da planilha.\n");
        }
        if ($plano['tem_login']) {
            $this->dizer(sprintf("Tem login na área de juízes, com %d papel(is). O login não é apagado aqui.\n", $plano['papeis']));
        }
        if ($plano['login_de_mesmo_nome'] && !$plano['tem_login']) {
            $this->dizer("ATENÇÃO: há um login na área de juízes com o mesmo usuário do fórum desta pessoa. Confira se é dela e retire os papéis.\n");
        }
        $this->dizer("Não são apagados aqui, confira à mão: certificados, o login na área de juízes e a conta do fórum.\n");
        if (!isset($o['gravar'])) {
            $this->dizer("\nSIMULAÇÃO: nada foi apagado. Para apagar, repita com --gravar.\n");
            return self::OK;
        }
        $codigos = $exclusao->excluir($codigo, $o['pedido'], $autor->getUserId(), isset($o['manter-papeis']));
        $this->dizer("\nAPAGADO.\n" . self::comandos(array_map(static fn(string $c) => ['pedido' => $o['pedido'], 'pessoa_codigo' => $c], $codigos)));
        return self::OK;
    }

    private function procurar(#[\SensitiveParameter] string $texto): int
    {
        $pessoas = $this->s->pessoas;
        $achadas = match (true) {
            // Only digits, dots and dashes: an e-mail or a code can have the digits of a valid CPF inside.
            preg_match('/^[\d.\-\s]+$/', $texto) === 1 && CofreCpf::normalizar($texto) !== null => array_filter([$this->s->cpf->buscar($texto)]),
            Pessoas::email($texto) !== null => $pessoas->porEmail($texto),
            default => array_filter([$pessoas->porCodigo($texto)]),
        };
        return match (count($achadas)) {
            1 => array_values($achadas)[0],
            0 => throw new Recusado(Recusado::NAO_EXISTE, 'Ninguém encontrado.'),
            default => throw new Recusado(Recusado::VALOR_INVALIDO, 'Mais de uma pessoa tem este e-mail: use o CPF ou o código.'),
        };
    }

    /** @param list<array{pedido: string, pessoa_codigo: string}> $exclusoes */
    private static function comandos(array $exclusoes): string
    {
        $texto = "\nFALTA registrar no erasure log, para que um backup restaurado não traga a pessoa de volta.\nNo servidor, na pasta baja-infra, rode cada linha:\n\n";
        foreach ($exclusoes as $e) {
            $texto .= "  docker compose --profile tools run --rm erasure-log record --request {$e['pedido']} --database baja_resultados --table pessoa --column codigo --value {$e['pessoa_codigo']}\n"
                . "  docker compose exec baja-app php scripts/pessoa-excluir.php --registrada={$e['pessoa_codigo']}\n";
        }
        return $texto;
    }
}
