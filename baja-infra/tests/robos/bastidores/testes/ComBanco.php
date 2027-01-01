<?php
declare(strict_types=1);

namespace Robos\Testes;

use Baja\Arquivo\Armazens;
use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Rbac\RbacServices;
use Baja\Rbac\SystemClock;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Servicos;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Robos\Preparo;
use Robos\Robo;

/**
 * Base of the tests that need a database (rodar.sh makes an empty one).
 *
 * In every test there are two kinds of made-up people: "real" ones, who stand
 * for the volunteers already there, and robots. Neither exists.
 */
abstract class ComBanco extends TestCase
{
    protected const NUMERO_DE_QUEM_NAO_E_ROBO = 1023;

    protected Banco $banco;
    protected Servicos $s;
    protected User $quemRoda;
    protected Armazens $armazens;
    private int $proximaConta = 800000;
    /** Where the photos go, in place of the server's folder. */
    private string $pasta;

    protected function setUp(): void
    {
        $porQue = WritableTestDatabase::whyUnavailable();
        $porQue === null || self::markTestSkipped($porQue);
        $this->banco = new Banco(WritableTestDatabase::propel());
        $this->esvaziar();
        $this->pasta = sys_get_temp_dir() . '/robos-fotos-' . bin2hex(random_bytes(6));
        mkdir($this->pasta);
        putenv("ARMAZEM_LOCAL_PASTA=$this->pasta");
        $this->armazens = new Armazens();
        $this->s = new Servicos($this->banco, new SystemClock());
        $this->quemRoda = UserQuery::create()->findOneByUsername('superadmin');
        // Those of HR: robos.sh has the forum make every account before the rest.
        foreach (['robo-901', 'robo-902', 'robo-903', 'robo-904', 'robo-905'] as $doRh) {
            $this->conta($doRh, "$doRh@robos.invalid");
        }
        $this->preparo()->carregarExemplo('/var/www/html/scripts/voluntarios-exemplos');
    }

    protected function tearDown(): void
    {
        if (isset($this->pasta)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->pasta, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->pasta);
        }
    }

    protected function preparo(): Preparo
    {
        return new Preparo($this->s, RbacServices::create($this->banco->con, new SystemClock()));
    }

    /** Each test starts with nobody, as if the database were new. Only possible because it is ours. */
    private function esvaziar(): void
    {
        $this->banco->executar('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->banco->coluna("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'baja_resultados' AND (TABLE_NAME LIKE 'voluntario\\_%' OR TABLE_NAME LIKE 'pessoa%' OR TABLE_NAME IN ('atividade_catalogo', 'cargo', 'comite', 'comite_funcao', 'tipo_credencial', 'tipo_vinculo', 'area_atuacao'))") as $tabela) {
            // Emptying an empty table is what takes long, and DELETE is quicker than TRUNCATE for a few rows. History refuses DELETE.
            if ($this->banco->valor("SELECT 1 FROM `$tabela` LIMIT 1") !== null) {
                $this->banco->executar($tabela === 'voluntario_historico' ? "TRUNCATE TABLE `$tabela`" : "DELETE FROM `$tabela`");
            }
        }
        $this->banco->executar('SET FOREIGN_KEY_CHECKS = 1');
        $this->banco->executar('DELETE FROM evento WHERE evento_id = ?', [Robo::COMPETICAO]);
        $this->banco->executar("DELETE FROM user_role WHERE user_id IN (SELECT user_id FROM user WHERE username LIKE 'robo-%')");
        $this->banco->executar("DELETE FROM user WHERE username LIKE 'robo-%'");
        $this->banco->executar('DELETE FROM phpbb_baja.phpbb_users WHERE user_id >= 800000');
    }

    /** A forum account, copied from one of the seed. */
    protected function conta(string $nome, string $email): int
    {
        $linha = $this->banco->linha("SELECT * FROM phpbb_baja.phpbb_users WHERE username = 'juiz1'");
        $id = $this->proximaConta++;
        $linha = ['user_id' => $id, 'username' => $nome, 'username_clean' => $nome, 'user_email' => $email] + $linha;
        $gravaveis = $this->banco->coluna("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'phpbb_baja' AND TABLE_NAME = 'phpbb_users' AND EXTRA NOT LIKE '%GENERATED%'");
        $linha = array_intersect_key($linha, array_flip($gravaveis));
        $this->banco->executar('INSERT INTO phpbb_baja.phpbb_users (`' . implode('`, `', array_keys($linha)) . '`) VALUES (' . Banco::marcas($linha) . ')', array_values($linha));
        return $id;
    }

    /** Somebody who opened the site, said who they are and sent the registration. */
    protected function voluntario(string $conta, string $email, string $nome, ?string $equipe = null): int
    {
        $pessoa = $this->s->contas->criar($this->s->forum->buscar($this->conta($conta, $email)), $nome, Robo::PROGRAMA);
        $this->mandarFoto($pessoa, preg_match(Robo::NOME, $conta) === 1 ? (int) substr($conta, -3) : self::NUMERO_DE_QUEM_NAO_E_ROBO);
        $tela = $this->s->voluntariado->situacao($pessoa, Robo::PROGRAMA);
        $versoes = array_column($tela['cartoes'], 'versao', 'codigo');
        $cartoes = [
            'contato' => ['telefone' => '11 90000-0000'], 'identificacao' => ['sem_cpf' => true], 'equipes' => ['tem_vinculo' => $equipe !== null, 'texto' => $equipe],
            'formacao' => ['formacoes' => [['nivel' => 'graduacao', 'escola' => 'Universidade Inventada', 'curso' => 'Engenharia de Robôs', 'concluida' => true, 'ano' => 2020]]],
        ];
        array_walk($cartoes, static function (array &$dados, string $cartao) use ($versoes): void {
            $dados = ['versao' => $versoes[$cartao], 'dados' => $dados];
        });
        $this->s->voluntariado->pedir($pessoa, Robo::PROGRAMA, (int) $tela['privacidade']['texto_id'], $cartoes, null, (int) $this->s->programas->regras(Robo::PROGRAMA)['texto_id']);
        return $pessoa;
    }

    /** The ten squares in the bottom of the drawing, as robos/foto.ts makes them. */
    protected function mandarFoto(int $pessoa, int $numero): void
    {
        $foto = imagecreatetruecolor(400, 400);
        imagefill($foto, 0, 0, imagecolorallocate($foto, 90, 120, 160));
        for ($i = 0; $i < 10; $i++) {
            $cor = ($numero >> (9 - $i)) & 1 ? 255 : 0;
            imagefilledrectangle($foto, $i * 40, 360, $i * 40 + 39, 399, imagecolorallocate($foto, $cor, $cor, $cor));
        }
        ob_start();
        imagepng($foto);
        $this->s->fotos->salvar($pessoa, (string) ob_get_clean());
    }

    /** @return array<string, int> the files of the photos there are now */
    protected function arquivos(): array
    {
        return $this->armazens->pelo('local')->listar('fotos');
    }

    /**
     * Signs up for the competition, free at these hours of its first days.
     *
     * @param array{string, string} $horas
     */
    protected function inscrever(int $pessoa, string $evento, array $horas = ['08:00', '12:00'], int $dias = 1): void
    {
        $id = $this->s->campanhas->id($evento);
        $comeca = $this->banco->valor("SELECT inicio FROM voluntario_rodada WHERE campanha_id = ? AND codigo = 'presencial'", [$id]);
        $this->s->historicoProprio->nuncaParticipei($pessoa, Robo::PROGRAMA, true);
        $tela = $this->s->inscricoes->formulario($id, $pessoa);
        $periodos = array_map(static function (int $n) use ($comeca, $horas): array {
            $dia = (new DateTimeImmutable($comeca))->modify("+$n days")->format('Y-m-d');
            return ['inicio' => "$dia $horas[0]", 'fim' => "$dia $horas[1]"];
        }, range(0, $dias - 1));
        $this->s->inscricoes->inscrever($id, $pessoa, $tela['formulario']['versao_id'], (int) $tela['privacidade']['texto_id'], [
            'rodadas' => ['presencial'], 'quando' => ['periodos' => $periodos], 'compromisso' => true,
            'restricao' => ['valor' => ['outra'], 'consentimento' => true], 'restricao-outra' => ['valor' => 'comida do robo-000', 'consentimento' => true],
        ], null);
    }

    /**
     * A whole run in miniature: people who arrived in different ways, HR's
     * decisions, a sign-up, a pair of possible duplicates, e-mails.
     */
    protected function robos(): void
    {
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        $rh = UserQuery::create()->findOneByUsername('robo-901');
        $nova = $this->voluntario('robo-001', 'robo-001@robos.invalid', 'Robô Um');
        $this->s->relacoes->semImpedimento(Robo::PROGRAMA, [$this->s->relacoes->ler($nova, Robo::PROGRAMA)['relacao_id']], $rh);
        $this->s->analiseCadastros->aprovar((int) $this->banco->valor('SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?', [$nova]), (int) $this->banco->valor("SELECT cargo_id FROM cargo WHERE codigo = 'assessor'"), $rh, true);
        $this->inscrever($nova, Robo::EVENTO);
        $candidatura = (int) $this->banco->valor('SELECT candidatura_id FROM voluntario_candidatura ORDER BY candidatura_id DESC LIMIT 1');
        $this->s->candidaturas->mudar($candidatura, EstadoCandidatura::ELEGIVEL, 'selecao', 'Motivo interno', $rh->getUserId());
        // The same name as somebody on file: HR is shown a pair of possible duplicates.
        $this->voluntario('robo-004', 'robo-004@robos.invalid', 'Robô Quatro', 'Fui da Equipe Inventada.');
    }

    /** @return array<string, mixed> as robos/planejar.ts makes it, but tiny */
    protected static function plano(): array
    {
        $pessoa = static fn(int $n, string $nome, string $chegada, ?string $antigo = null): array => [
            'conta' => sprintf('robo-%03d', $n), 'email' => sprintf('robo-%03d@robos.invalid', $n), 'nome' => $nome, 'telefone' => '11 90000-0000', 'chegada' => $chegada, 'email_no_cadastro' => $antigo, 'cpf' => null,
            'formacoes_no_cadastro' => $chegada === 'nova' ? [] : [['level' => 'graduacao', 'course' => 'Engenharia de Robôs', 'school' => 'Universidade Inventada', 'finished' => true, 'year' => 2015]], 'historico' => $chegada === 'nova' ? 'nunca' : 'registrado',
        ];
        return ['pessoas' => [
            $pessoa(1, 'Robô Um', 'nova'),
            $pessoa(2, 'Robô Dois', 'mesmo_email'),
            $pessoa(3, 'Robô Três', 'convidada', 'robo-003-antigo@robos.invalid'),
            $pessoa(4, 'Robô Quatro', 'repetida', 'robo-004-antigo@robos.invalid'),
        ], 'rh' => ['robo-901', 'robo-902'], 'leitor' => null];
    }

    /**
     * What every row of every table looks like, as one number per table. Two
     * equal photographs mean that not one letter changed.
     *
     * @return array<string, string>
     */
    protected function fotografia(): array
    {
        $tabelas = $this->banco->coluna("SELECT CONCAT('baja_resultados.`', TABLE_NAME, '`') FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'baja_resultados' AND TABLE_TYPE = 'BASE TABLE'");
        return array_column($this->banco->linhas('CHECKSUM TABLE ' . implode(', ', $tabelas) . ' EXTENDED'), 'Checksum', 'Table');
    }
}
