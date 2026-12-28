<?php
declare(strict_types=1);

namespace Robos;

use Baja\Pessoa\Banco;
use LogicException;

/**
 * Which rows, in every table, belong to something we own.
 *
 * It does not have a list of tables. It asks MySQL which table points at which
 * (the foreign keys) and follows them: a person owns their registration, the
 * registration owns its changes, and so on. A table made next month is
 * covered without anybody remembering to add it here.
 *
 * "Owns" means that MySQL deletes the row together with its owner (ON DELETE
 * CASCADE), plus the parts of an event, in PARTES, which MySQL only refuses
 * to orphan.
 */
final class MapaDoBanco
{
    /** table => the table it is a part of */
    private const PARTES = [
        'voluntario_rodada' => 'voluntario_campanha', 'voluntario_atividade' => 'voluntario_rodada', 'voluntario_item' => 'voluntario_rodada',
        'voluntario_demanda' => 'voluntario_rodada', 'voluntario_regra_versao' => 'voluntario_rodada', 'voluntario_selecao' => 'voluntario_rodada', 'voluntario_selecao_aprovacao' => 'voluntario_selecao',
    ];

    /** @var list<array{filha: string, colunas: string, mae: string, chave: string, dona: bool}> */
    private array $setas;

    /** @param array<string, string> $raizes table => the SQL condition of the rows that are ours to begin with */
    public function __construct(private Banco $banco, private array $raizes)
    {
        $this->setas = array_map(static fn(array $s) => [
            'filha' => $s['filha'], 'colunas' => $s['colunas'], 'mae' => $s['mae'], 'chave' => $s['chave'],
            'dona' => $s['regra'] === 'CASCADE' || (self::PARTES[$s['filha']] ?? null) === $s['mae'],
        ], $banco->linhas(
            "SELECT k.TABLE_NAME AS filha, k.REFERENCED_TABLE_NAME AS mae, r.DELETE_RULE AS regra,
                    GROUP_CONCAT(CONCAT('`', k.COLUMN_NAME, '`') ORDER BY k.ORDINAL_POSITION) AS colunas,
                    GROUP_CONCAT(CONCAT('`', k.REFERENCED_COLUMN_NAME, '`') ORDER BY k.ORDINAL_POSITION) AS chave
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_SCHEMA = DATABASE()
             GROUP BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.REFERENCED_TABLE_NAME, r.DELETE_RULE
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME"
        ));
    }

    /** @return list<string> */
    public function tabelas(): array
    {
        return $this->banco->coluna("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME");
    }

    /**
     * The condition that picks our rows of a table; null when none can be.
     *
     * @param list<string> $caminho the tables being worked out now, to notice a circle
     */
    public function nossas(string $tabela, array $caminho = []): ?string
    {
        if (in_array($tabela, $caminho, true)) {
            throw new LogicException('As tabelas apontam em círculo: ' . implode(' > ', [...$caminho, $tabela]));
        }
        $partes = isset($this->raizes[$tabela]) ? [$this->raizes[$tabela]] : [];
        foreach ($this->setas as $s) {
            // A table that points at itself (person merged into person) is settled by who gives the roots.
            if ($s['dona'] && $s['filha'] === $tabela && $s['mae'] !== $tabela) {
                $daMae = $this->nossas($s['mae'], [...$caminho, $tabela]);
                $partes[] = $daMae === null ? null : self::aponta($s, $daMae);
            }
        }
        $partes = array_filter($partes);
        return $partes === [] ? null : '(' . implode(' OR ', $partes) . ')';
    }

    /**
     * Rows that are NOT ours but point at something of ours. There should be
     * none: they would be somebody else's sign-up in our event, or a real
     * person whose registration a robot decided.
     *
     * @return array<string, int> "table.column" => how many
     */
    public function deForaApontandoParaNos(): array
    {
        $achadas = [];
        foreach ($this->setas as $s) {
            $daMae = $this->nossas($s['mae']);
            if ($daMae === null) {
                continue;
            }
            $nossas = $this->nossas($s['filha']);
            // IS NOT TRUE, and not NOT(...): with an empty column the condition is "unknown", which must count as not ours.
            $quantas = (int) $this->banco->valor("SELECT COUNT(*) FROM `{$s['filha']}` WHERE " . self::aponta($s, $daMae) . ($nossas === null ? '' : " AND $nossas IS NOT TRUE"));
            if ($quantas > 0) {
                $achadas[$s['filha'] . '.' . str_replace('`', '', $s['colunas'])] = $quantas;
            }
        }
        return $achadas;
    }

    /**
     * Rows that would go with ours but also belong to a person who is not a
     * robot: a pair of possible duplicates, for example, has two people.
     *
     * @return array<string, int> "table.column" => how many
     */
    public function nossasComOutraPessoa(): array
    {
        $achadas = [];
        foreach ($this->setas as $s) {
            $nossas = $s['mae'] === 'pessoa' && $s['dona'] ? $this->nossas($s['filha']) : null;
            if ($nossas === null) {
                continue;
            }
            $quantas = (int) $this->banco->valor("SELECT COUNT(*) FROM `{$s['filha']}` WHERE $nossas AND {$s['colunas']} IS NOT NULL AND " . self::aponta($s, (string) $this->nossas('pessoa')) . ' IS NOT TRUE');
            if ($quantas > 0) {
                $achadas[$s['filha'] . '.' . str_replace('`', '', $s['colunas'])] = $quantas;
            }
        }
        return $achadas;
    }

    /** @param array{colunas: string, mae: string, chave: string} $s */
    private static function aponta(array $s, string $daMae): string
    {
        return "(({$s['colunas']}) IN (SELECT {$s['chave']} FROM `{$s['mae']}` WHERE $daMae))";
    }
}
