<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use PHPUnit\Framework\Attributes\Group;
use SimpleXMLElement;

/**
 * The volunteer tables in MySQL are the ones schema.xml describes, and
 * deleting a person can really delete everything (BAJAAPP-119).
 *
 * BACKGROUND
 *
 * The tables are written down three times: in schema.xml (what the project
 * says they are), in the migration (what production runs) and in
 * baja-infra/mysql/init/15-voluntarios.sql, 16-voluntarios-inscricao.sql,
 * 17-voluntarios-cadastro.sql, 17-z-perfil.sql, 18-voluntarios-selecao.sql and
 * 19-voluntarios-alocacao.sql, 20-voluntarios-ajustes.sql,
 * 21-voluntarios-qual.sql, 22-voluntarios-presenca.sql,
 * 23-voluntarios-emails.sql and 25-voluntarios-contas.sql (what a new dev
 * database and CI run). Nothing keeps the three equal by itself. This test
 * compares the database it runs on with schema.xml. On a migrated database it
 * checks the migration; in CI it checks the init file.
 */
#[Group('voluntarios')]
final class EsquemaTest extends VoluntarioDbTestCase
{
    /** @return array<string, SimpleXMLElement> table name => its description, for this feature's tables */
    private static function tabelas(): array
    {
        $tabelas = [];
        foreach (simplexml_load_file(dirname(__DIR__, 3) . '/schema.xml')->table as $tabela) {
            if (preg_match('/^(pessoa|voluntario|comite|cargo$|curso$|tipo_vinculo|tipo_credencial|area_atuacao|atividade_catalogo|exclusao_pessoa)/', (string) $tabela['name']) === 1) {
                $tabelas[(string) $tabela['name']] = $tabela;
            }
        }
        return $tabelas;
    }

    /** Same tables, same columns in the same order, and the same answer to "may it be empty?". */
    public function testTheColumnsAreTheOnesInSchemaXml(): void
    {
        $tabelas = self::tabelas();
        $this->assertCount(87, $tabelas);
        foreach ($tabelas as $nome => $tabela) {
            $esperado = [];
            foreach ($tabela->column as $coluna) {
                $esperado[] = $coluna['name'] . ((string) $coluna['required'] === 'true' ? ' required' : '');
            }
            $this->assertSame($esperado, $this->banco->coluna(
                "SELECT CONCAT(COLUMN_NAME, IF(IS_NULLABLE = 'NO', ' required', '')) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
                [$nome]
            ), $nome);
        }
    }

    /** Same links between tables, with the same effect when what they point at is deleted; same unique rules. */
    public function testTheLinksAndUniqueRulesAreTheOnesInSchemaXml(): void
    {
        foreach (self::tabelas() as $nome => $tabela) {
            $links = [];
            foreach ($tabela->{'foreign-key'} as $fk) {
                $colunas = [];
                foreach ($fk->reference as $r) {
                    $colunas[] = "{$r['local']}={$r['foreign']}";
                }
                $regra = ['SETNULL' => 'SET NULL'][strtoupper((string) $fk['onDelete'])] ?? strtoupper((string) $fk['onDelete']);
                $links[] = "{$fk['name']}: " . implode(',', $colunas) . " in {$fk['foreignTable']}, $regra";
            }
            $this->assertEqualsCanonicalizing($links, $this->banco->coluna(
                "SELECT CONCAT(k.CONSTRAINT_NAME, ': ', GROUP_CONCAT(k.COLUMN_NAME, '=', k.REFERENCED_COLUMN_NAME ORDER BY k.ORDINAL_POSITION), ' in ', r.REFERENCED_TABLE_NAME, ', ', r.DELETE_RULE)
                 FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                   ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
                 WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = ? GROUP BY k.CONSTRAINT_NAME, r.REFERENCED_TABLE_NAME, r.DELETE_RULE",
                [$nome]
            ), $nome);

            $unicos = [];
            foreach ($tabela->unique as $u) {
                $unicos[] = (string) $u['name'];
            }
            $this->assertEqualsCanonicalizing($unicos, $this->banco->coluna(
                "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0 AND INDEX_NAME <> 'PRIMARY'",
                [$nome]
            ), $nome);
        }
    }

    /**
     * WHY IT MATTERS: a person has the right to be erased, and the erasure
     * log can only repeat ONE delete, of the pessoa row. So every table that
     * points at a person must go with it (CASCADE). A new table that forgets
     * this would either block the erasure or leave data behind. The same
     * holds for tables that hang from those tables.
     */
    public function testEverythingAboutAPersonGoesWithThePerson(): void
    {
        $daPessoa = ['pessoa'];
        for ($i = 0; $i < count($daPessoa); $i++) {
            $filhas = $this->banco->linhas(
                'SELECT TABLE_NAME AS tabela, CONSTRAINT_NAME AS nome, DELETE_RULE AS regra FROM information_schema.REFERENTIAL_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ?',
                [$daPessoa[$i]]
            );
            foreach ($filhas as $f) {
                // A correction points at the fact it corrects. Both are the same person's (Historico), so both go through pessoa_id.
                $this->assertSame($f['nome'] === 'voluntario_historico_substitui_id' ? 'SET NULL' : 'CASCADE', $f['regra'], $f['nome']);
                if (!in_array($f['tabela'], $daPessoa, true)) {
                    $daPessoa[] = $f['tabela'];
                }
            }
        }
        // A column that holds a person's id but no link would escape the walk above, and its rows would stay behind.
        $semLink = $this->banco->coluna(
            "SELECT CONCAT(c.TABLE_NAME, '.', c.COLUMN_NAME) FROM information_schema.COLUMNS c
             LEFT JOIN information_schema.KEY_COLUMN_USAGE k ON k.TABLE_SCHEMA = c.TABLE_SCHEMA AND k.TABLE_NAME = c.TABLE_NAME
               AND k.COLUMN_NAME = c.COLUMN_NAME AND k.REFERENCED_TABLE_NAME = 'pessoa'
             WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME <> 'pessoa' AND c.COLUMN_NAME REGEXP '^pessoa(_[a-z]+)?_id$' AND k.COLUMN_NAME IS NULL ORDER BY 1"
        );
        $this->assertSame(['pessoa_cargo.pessoa_cargo_id', 'pessoa_comite.pessoa_comite_id'], array_values(array_intersect($semLink, ['pessoa_cargo.pessoa_cargo_id', 'pessoa_comite.pessoa_comite_id'])));
        $this->assertCount(2, $semLink, 'Only the two tables whose own id is called pessoa_..._id: ' . implode(', ', $semLink));
        $this->assertContains('voluntario_historico', $daPessoa);
        $this->assertContains('voluntario_disponibilidade', $daPessoa, 'Two steps away from pessoa.');
    }
}
