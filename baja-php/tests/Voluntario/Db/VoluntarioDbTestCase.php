<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Tests\Rbac\Db\RbacDbTestCase;
use Baja\Tests\Support\WritableTestDatabase;
use Baja\Tests\Voluntario\Db\Support\ComandoVigiado;
use Baja\Util\Env;
use Baja\Voluntario\Servicos;

/**
 * Base of the volunteer database tests (BAJAAPP-119).
 *
 * THE MADE-UP WORLD
 *
 * The RBAC tests' world (RbacDbTestCase: programs BAJA, with BAJA_SE and
 * BAJA_SU under it, and AERO; one event of each in 2099; made-up users),
 * plus an empty program called ZZEXEMPLO. The clock is stopped at
 * 1 March 2099, 10:00.
 *
 * EVERYTHING IS INVENTED. Names belong to nobody. CPFs are made by cpf():
 * nine digits chosen here, plus the check digits that make them valid,
 * because the code under test refuses an invalid one.
 *
 * CLEANING UP. The history table refuses DELETE, and evento cannot be
 * deleted while something points at it, so the tests' own rows are removed
 * here, before the base class removes its events. The tests' rows are
 * recognised by their date, 2099, and by codes starting with "zz".
 *
 * PHOTOS go to an empty folder made for each test, and never to the real one.
 *
 * EVERY WRITE IS WATCHED (ComandoVigiado): a test fails when the service it
 * called changed something and left no record of it.
 *
 * HOW TO RUN
 *
 *     docker compose exec -e BAJA_TEST_DB=1 baja-app vendor/bin/phpunit --testsuite db --group voluntarios
 */
abstract class VoluntarioDbTestCase extends RbacDbTestCase
{
    protected Banco $banco;
    protected Servicos $s;

    /** @var array<string, array<int, array<string, mixed>>> list shared by every program => its rows before the test, by id */
    private array $antes = [];
    /** The key called "a": a made-up one, or the environment's own when this database already has real CPFs, which only that one opens. */
    private static ?string $chaveA = null;
    private ?string $chaveDeAntes = null;
    protected string $pastaDeFotos;
    private string|false $pastaDeAntes = false;

    protected function setUp(): void
    {
        if (WritableTestDatabase::whyUnavailable() === null) {
            $this->banco = new Banco(WritableTestDatabase::propel());
            $this->limpar();
            foreach (['tipo_vinculo' => 'tipo_vinculo_id', 'comite_funcao' => 'comite_funcao_id', 'area_atuacao' => 'area_id'] as $lista => $id) {
                $this->antes[$lista] = array_column($this->banco->linhas("SELECT * FROM $lista"), null, $id);
            }
        }
        parent::setUp();
        $this->chaveDeAntes = Env::get('STORAGE_ENCRYPTION_KEY');
        self::$chaveA = $this->quantas('pessoa_documento') > 0 && $this->chaveDeAntes !== null ? $this->chaveDeAntes : base64_encode(str_repeat('a', 32));
        self::usarChave('a');
        $this->pastaDeFotos = sys_get_temp_dir() . '/fotos-' . bin2hex(random_bytes(6));
        mkdir($this->pastaDeFotos, 0700);
        $this->pastaDeAntes = getenv('ARMAZEM_LOCAL_PASTA');
        unset($_ENV['ARMAZEM_LOCAL_PASTA']);
        putenv("ARMAZEM_LOCAL_PASTA=$this->pastaDeFotos");
        $this->con->exec("INSERT INTO programa (programa_id, nome) VALUES ('ZZEXEMPLO', 'Programa de teste')");
        $this->s = new Servicos($this->banco, $this->clock);
        Authorization::useServices($this->rbac);
        ComandoVigiado::vigiar($this->banco->con);
    }

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();
        $this->assertSame([], ComandoVigiado::semRegistro(), 'A service changed this and wrote no record of it (docs/voluntarios.md, "The record, when you write a service").');
    }

    protected function tearDown(): void
    {
        if (isset($this->s)) {
            ComandoVigiado::deixar($this->banco->con);
            ComandoVigiado::semRegistro(); // Of a test that failed: the next one starts clean.
            Authorization::useServices(null);
            $this->limpar();
            self::porNoAmbiente($this->chaveDeAntes);
        }
        if (isset($this->pastaDeFotos)) {
            putenv($this->pastaDeAntes === false ? 'ARMAZEM_LOCAL_PASTA' : "ARMAZEM_LOCAL_PASTA=$this->pastaDeAntes");
            exec('rm -rf ' . escapeshellarg($this->pastaDeFotos));
        }
        parent::tearDown();
    }

    /** An encryption key, always the same for the same letter; null takes the key away. */
    protected static function usarChave(?string $letra): void
    {
        self::porNoAmbiente(match ($letra) {
            null => null,
            'a' => self::$chaveA,
            default => base64_encode(str_repeat($letra, 32)),
        });
    }

    /** In both places Baja\Util\Env looks: a container may fill $_ENV, which wins. */
    private static function porNoAmbiente(?string $chave): void
    {
        unset($_ENV['STORAGE_ENCRYPTION_KEY']);
        putenv($chave === null ? 'STORAGE_ENCRYPTION_KEY' : 'STORAGE_ENCRYPTION_KEY=' . $chave);
    }

    /** The classes as a new request would build them: nothing remembered, the key read again. */
    protected function novaRequisicao(): void
    {
        $this->s = new Servicos($this->banco, $this->clock);
        $this->newRequest();
        Authorization::useServices($this->rbac);
    }

    /** A valid CPF that belongs to nobody, from any nine digits. */
    protected static function cpf(string $noveDigitos): string
    {
        $digitos = array_map('intval', str_split($noveDigitos));
        foreach ([10, 11] as $peso) {
            $soma = 0;
            foreach ($digitos as $i => $digito) {
                $soma += $digito * ($peso - $i);
            }
            $digitos[] = $soma % 11 < 2 ? 0 : 11 - $soma % 11;
        }
        return implode('', $digitos);
    }

    protected function pessoa(string $nome): int
    {
        return $this->s->pessoas->criar(['nome' => $nome], 'manual');
    }

    /** A made-up user holding one role on one node, as the pages would see them. */
    protected function usuarioCom(string $nome, string $papel, ScopeNode $onde): User
    {
        $this->giveDirectly($this->user($nome), $papel, $onde);
        $this->novaRequisicao();
        return UserQuery::create()->findOneByUserId($this->user($nome));
    }

    /** An activity of a test catalogue. Its code gets the prefix "zz-". */
    protected function atividade(string $codigo, ?string $acima = null, string $programa = 'BAJA'): int
    {
        return $this->s->cadastros->salvar('atividade_catalogo', $programa, 'zz-' . $codigo, ['nome' => ucfirst($codigo)], null, $acima === null ? null : 'zz-' . $acima);
    }

    /** Runs $acao, which must be refused for this reason, and returns the refusal. */
    protected function recusa(string $motivo, callable $acao): Recusado
    {
        try {
            $acao();
        } catch (Recusado $e) {
            $this->assertSame($motivo, $e->motivo, $e->getMessage());
            return $e;
        }
        $this->fail("Era para ser recusado ($motivo), e passou.");
    }

    protected function quantas(string $tabela, string $onde = '1 = 1'): int
    {
        return (int) $this->banco->valor("SELECT COUNT(*) FROM $tabela WHERE $onde");
    }

    private function limpar(): void
    {
        $deTeste = "criado_em >= '2099-01-01'";
        $doPrograma = "programa_id = 'ZZEXEMPLO' OR codigo LIKE 'zz%'";
        $this->banco->executar("DELETE FROM voluntario_registro WHERE $deTeste"); // Changes of settings, which belong to no person.
        // Everything about a person goes with the person (ON DELETE CASCADE), history included.
        $this->banco->executar("DELETE FROM pessoa WHERE $deTeste");
        $campanhas = "SELECT campanha_id FROM voluntario_campanha WHERE $deTeste";
        $rodadas = "SELECT rodada_id FROM voluntario_rodada WHERE campanha_id IN ($campanhas)";
        $this->banco->executar("DELETE FROM voluntario_demanda WHERE rodada_id IN ($rodadas)");
        $this->banco->executar("UPDATE voluntario_atividade SET parent_id = NULL WHERE rodada_id IN ($rodadas)");
        $this->banco->executar("DELETE FROM voluntario_atividade WHERE rodada_id IN ($rodadas)");
        $this->banco->executar("DELETE FROM voluntario_item WHERE rodada_id IN ($rodadas)");
        $selecoes = "SELECT selecao_id FROM voluntario_selecao WHERE rodada_id IN ($rodadas)";
        $this->banco->executar("DELETE FROM voluntario_selecao_aprovacao WHERE selecao_id IN ($selecoes)");
        $this->banco->executar("DELETE FROM voluntario_selecao WHERE rodada_id IN ($rodadas)");
        $this->banco->executar("DELETE FROM voluntario_regra_versao WHERE rodada_id IN ($rodadas)");
        $this->banco->executar("DELETE FROM voluntario_rodada WHERE campanha_id IN ($campanhas)");
        $this->banco->executar("DELETE FROM voluntario_campanha WHERE $deTeste");
        $this->banco->executar("DELETE v FROM voluntario_formulario_versao v JOIN voluntario_formulario f USING (formulario_id) WHERE f.programa_id = 'ZZEXEMPLO' OR f.codigo LIKE 'zz%'");
        $this->banco->executar("DELETE FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO' OR atualizado_em >= '2099-01-01'");
        foreach (['voluntario_formulario', 'voluntario_texto', 'voluntario_email_modelo'] as $lista) {
            $this->banco->executar("DELETE FROM $lista WHERE $doPrograma");
        }
        $this->banco->executar("DELETE FROM voluntario_remetente WHERE programa_id = 'ZZEXEMPLO'");
        $this->banco->executar('DELETE FROM voluntario_email_servico'); // A service that is running writes it again in seconds.
        $this->banco->executar("DELETE FROM voluntario_retencao WHERE atualizado_em >= '2099-01-01'");
        $this->banco->executar("DELETE FROM evento WHERE evento_id IN ('96ZX', '96ZS')");
        foreach (['atividade_catalogo', 'comite'] as $arvore) {
            $this->banco->executar("UPDATE $arvore SET parent_id = NULL WHERE $doPrograma");
        }
        foreach (['atividade_catalogo', 'comite', 'cargo', 'tipo_credencial', 'curso'] as $lista) {
            $this->banco->executar("DELETE FROM $lista WHERE $doPrograma");
        }
        // Shared lists: what the test added goes, and what it renamed gets its name back.
        foreach ($this->antes as $lista => $linhas) {
            $id = $lista === 'area_atuacao' ? 'area_id' : $lista . '_id';
            $this->banco->executar("DELETE FROM $lista" . ($linhas === [] ? '' : " WHERE $id NOT IN (" . implode(',', array_keys($linhas)) . ')'));
            foreach ($linhas as $linha) {
                $this->banco->executar("UPDATE $lista SET " . implode(', ', array_map(static fn($c) => "`$c` = ?", array_keys($linha))) . " WHERE $id = ?", [...array_values($linha), $linha[$id]]);
            }
        }
        $this->banco->executar("DELETE FROM voluntario_importacao WHERE $deTeste");
        $this->banco->executar("DELETE FROM exclusao_pessoa WHERE $deTeste");
        $this->banco->executar("DELETE FROM programa WHERE programa_id = 'ZZSUB'");
        $this->banco->executar("DELETE FROM programa WHERE programa_id = 'ZZEXEMPLO'");
    }
}
