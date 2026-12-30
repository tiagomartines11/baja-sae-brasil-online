<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Registro;

use Baja\Registro\Assunto;
use Baja\Registro\Registro;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

/**
 * Is every change of the volunteer system written down? (BAJAAPP-141)
 *
 * WHY IT MATTERS
 *
 * When something looks wrong ("who closed the sign-up?"), the record is where
 * HR finds out. A service that changes data and says nothing leaves a hole
 * that nobody sees until the day the answer is needed. So these tests read
 * the CODE, and fail when somebody adds one.
 *
 * WHEN ONE FAILS. It names what is missing. Most of the time the answer is to
 * do the work inside $this->registro->mudanca() or pessoa(); see the class
 * Baja\Registro\Registro. If the new table or method really needs no record,
 * it goes in a list of OQueRegistrar, with the reason next to it.
 *
 * They need no database: the tables are read from schema.xml.
 */
final class RegistroCompletoTest extends TestCase
{
    /** Columns that are not in the record, and why. Ids, and when a row was written or last touched, are not here: sobra() skips them. */
    private const COLUNAS_DE_FORA = [
        'voluntario_presenca' => ['marcado_em'], // When it was marked, which the record says by itself.
        // Who did it: the record has its own.
        'voluntario_rodada' => ['resultado_publicado_por', 'evento_vinculado_por', 'dia_comeca', 'dia_termina'], // The hours: voluntario_rodada_mudanca has them.
        'voluntario_atividade' => ['evento_id', 'parent_id'], // From the round, and from the catalogue (Cadastros::arrumarRodada).
        // Where the person came from never changes; the account has its own history; "unida_a" is the action pessoa.unir.
        'pessoa' => ['codigo', 'forum_user_id', 'user_id', 'unida_a_id', 'origem', 'chave_importacao'],
        'pessoa_documento' => ['cpf_cifrado', 'origem', 'conferido'], // The CPF is compared by its fingerprint, and whether HR checked it by pessoa.identidade_*.
        'pessoa_email' => ['trazido_por_conta'], // Which account it came with. The address itself is compared.
        'voluntario_atividade_lider' => ['grant_id'], // user_role has who gave the role, and when.
        'pessoa_vinculo' => ['origem'],
        'pessoa_foto' => ['armazem', 'bytes', 'enviada_em'], // A new photo has a new code.
        'voluntario_sigilosa_guardada' => ['texto_id'],
        'voluntario_cadastro' => ['estado', 'origem'], // In voluntario_cadastro_mudanca.
        // The record has that a form was sent, and never an answer. What was sent before is still in these tables, a voluntario_envio each time.
        'voluntario_inscricao' => ['origem'],
        'voluntario_envio' => ['versao_id', 'sensiveis_apagadas_em'],
        'voluntario_disponibilidade' => ['disponibilidade_id'], 'voluntario_resposta' => '*', 'voluntario_resposta_item' => '*',
    ];

    /** @var array<string, string> table => the column that MySQL numbers */
    private static array $numeradas = [];

    /** A new table of the volunteers must be in a list of OQueRegistrar, or be a subject of the record (Assunto). In one only. */
    public function testEveryTableHasAnAnswer(): void
    {
        $listas = [...OQueRegistrar::dosAssuntos(), ...OQueRegistrar::DA_PESSOA, ...array_keys(OQueRegistrar::TEM_HISTORICO), ...array_keys(OQueRegistrar::NAO_PRECISA)];
        $this->assertSame($listas, array_values(array_unique($listas)), 'A table with two answers.');
        $doEsquema = preg_grep('/^(voluntario|pessoa)(_|$)/', array_keys(self::esquema()));
        $this->assertSame([[], []], [array_values(array_diff($doEsquema, $listas)), array_values(array_diff(preg_grep('/^(voluntario|pessoa)(_|$)/', $listas), $doEsquema))], 'Is what changes in it recorded, or does it have its own history?');
    }

    /**
     * Whoever starts the work (an endpoint, a command, a service nobody
     * calls yet) must not reach a write with no record on the way.
     *
     *     what this test would print, if Campanhas::mudarEstado() forgot
     *     -------------------------------------------------------------
     *     Baja\Voluntario\Campanhas::mudarEstado => voluntario_campanha
     */
    public function testNoWriteWithoutARecord(): void
    {
        $this->assertSame([], OQueRegistrar::escritas()->semRegistro(OQueRegistrar::registrada(...), array_keys(OQueRegistrar::PODEM + OQueRegistrar::SO_PARA_QUEM_LE)));
    }

    /** The list of exceptions is short because each one is needed. One that is not would hide the next mistake in that method. */
    public function testEveryExceptionIsNeeded(): void
    {
        foreach (array_keys(OQueRegistrar::PODEM + OQueRegistrar::SO_PARA_QUEM_LE) as $metodo) {
            $this->assertArrayHasKey($metodo, OQueRegistrar::escritas()->metodos);
            $this->assertArrayHasKey($metodo, OQueRegistrar::escritas()->vazam(OQueRegistrar::registrada(...), array_diff(array_keys(OQueRegistrar::PODEM + OQueRegistrar::SO_PARA_QUEM_LE), [$metodo])), "$metodo needs no exception any more.");
        }
    }

    /**
     * The reader itself, on made-up services. If it saw nothing, the test
     * above would always pass, and would be worth nothing.
     */
    public function testTheReaderSeesWhatItShould(): void
    {
        $servico = static fn(string $metodos): string => "<?php namespace Baja\\Teste; use Baja\\Pessoa\\Banco; use Baja\\Registro\\Registro;
            final class Servico { public function __construct(private Banco \$banco, private Registro \$registro, private Outro \$outro) {} $metodos }
            final class Outro { public function __construct(private Banco \$banco) {} public function apagar(): void { \$this->banco->executar('DELETE FROM pessoa_area WHERE area_id = 1'); } }";
        $casos = [
            // It writes and says nothing.
            'an UPDATE' => ["public function a() { \$this->banco->executar('UPDATE pessoa SET nome = 1'); }", ['a']],
            'an INSERT' => ["public function a() { \$this->banco->inserir('voluntario_item', []); }", ['a']],
            'a table in a variable' => ["public function a(string \$t) { \$this->banco->executar(\"DELETE FROM \$t\"); }", ['a']],
            'through another class' => ['public function a() { $this->outro->apagar(); }', ['a']],
            'through something of unknown class' => ['public function a($x) { $x->apagar(); }', ['a']],
            'through a method of its own' => ["public function a() { \$this->b(); } private function b() { \$this->banco->executar('UPDATE pessoa SET nome = 1'); }", ['a']],
            'next to a record, but not in it' => ["public function a() { \$this->registro->pessoa(1, null, fn() => 1); \$this->banco->executar('UPDATE pessoa SET nome = 1'); }", ['a']],
            // It is recorded, or needs no record.
            'inside a record' => ["public function a() { \$this->registro->pessoa(1, null, function () { \$this->b(); \$this->outro->apagar(); }); } private function b() { \$this->banco->executar('UPDATE pessoa SET nome = 1'); }", []],
            'a table with its own history' => ["public function a() { \$this->banco->inserir('pessoa_cargo', []); }", []],
            'only reading' => ["public function a() { \$this->banco->linhas('SELECT nome FROM pessoa FOR UPDATE'); }", []],
        ];
        foreach ($casos as $qual => [$metodos, $esperado]) {
            $achou = (new Escritas(['a.php' => $servico($metodos)]))->semRegistro(OQueRegistrar::registrada(...), []);
            unset($achou['Baja\Teste\Outro::apagar']); // Nobody calls it in the other cases.
            $this->assertSame($esperado, array_map(static fn(string $m) => explode('::', $m)[1], array_keys($achou)), $qual);
        }
    }

    /** A new column of a recorded table must be compared too, or be in COLUNAS_DE_FORA with the reason. */
    public function testEveryColumnIsCompared(): void
    {
        $sql = [];
        foreach (Assunto::cases() as $a) {
            $sql[$a->tabela()] = implode(' ', [...$a->campos(), ...$a->sobre()]);
        }
        $retrato = file_get_contents((new \ReflectionClass(Registro::class))->getFileName());
        foreach (OQueRegistrar::DA_PESSOA as $tabela) {
            preg_match_all("/SELECT (?:(?!SELECT).)*FROM $tabela\\b[^\"]*?(?=UNION|\")/s", $retrato, $consultas);
            $sql[$tabela] = preg_replace('/(?<![.\w])(?:[a-z]\.)?(?=\w)/', 'a.', implode(' ', $consultas[0]));
        }
        $esquecidas = $semNecessidade = [];
        foreach ($sql as $tabela => $dela) {
            $fora = self::COLUNAS_DE_FORA[$tabela] ?? [];
            foreach ($fora === '*' ? [] : self::sobra($tabela) as $coluna) {
                $comparada = preg_match("/\\ba\\.$coluna\\b/", $dela) === 1;
                if (!$comparada && !in_array($coluna, $fora, true)) {
                    $esquecidas[] = "$tabela.$coluna";
                }
                if ($comparada && in_array($coluna, $fora, true)) {
                    $semNecessidade[] = "$tabela.$coluna";
                }
            }
        }
        $this->assertSame([[], []], [$esquecidas, $semNecessidade]);
    }

    /** @return string[] the columns that somebody can change: not ids of the row or of whose it is, nor when it was written */
    private static function sobra(string $tabela): array
    {
        return array_values(array_filter(self::esquema()[$tabela], static fn(string $c) => $c !== self::chaveDe($tabela) && !in_array($c, ['pessoa_id', 'importacao_id', 'criado_em', 'atualizado_em', 'autor_id', 'evento_vinculado_em'], true)));
    }

    /** The column that MySQL numbers by itself, if there is one. */
    private static function chaveDe(string $tabela): ?string
    {
        self::esquema();
        return self::$numeradas[$tabela] ?? null;
    }

    /** @return array<string, string[]> table => its columns */
    private static function esquema(): array
    {
        static $tabelas = null;
        if ($tabelas === null) {
            foreach ((new SimpleXMLElement((string) file_get_contents(OQueRegistrar::raiz() . '/schema.xml')))->table as $t) {
                foreach ($t->column as $c) {
                    $tabelas[(string) $t['name']][] = (string) $c['name'];
                    if ((string) $c['autoIncrement'] === 'true') {
                        self::$numeradas[(string) $t['name']] = (string) $c['name'];
                    }
                }
            }
        }
        return $tabelas;
    }
}
