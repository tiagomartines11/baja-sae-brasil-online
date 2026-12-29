<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;

/**
 * Do the volunteers use this event, prova or queue? (BAJAAPP-119)
 *
 * MySQL already refuses to delete one that they do. This says why, in words,
 * for the admin pages to show instead of a database error.
 */
final class EmUso
{
    public function __construct(private Banco $banco)
    {
    }

    /** @throws Recusado EM_USO, with the reason to show on the page */
    public function exigirLivre(ScopeNode $lugar): void
    {
        [$nome, $usos] = match ($lugar->type) {
            ScopeType::EVENTO => ['Este evento', $this->doEvento($lugar->id)],
            ScopeType::PROVA => ['Esta prova', $this->daAtividade('prova_id', $lugar)],
            ScopeType::FILA => ['Esta fila', $this->daAtividade('fila_id', $lugar)],
            default => ['', []],
        };
        if ($usos !== []) {
            throw new Recusado(Recusado::EM_USO, "$nome não pode ser apagad" . ($lugar->type === ScopeType::EVENTO ? 'o' : 'a')
                . ', porque a área de voluntários usa: ' . implode('; ', $usos) . '. Nada foi apagado. Fale com quem cuida dos voluntários.');
        }
    }

    /** @return string[] */
    private function doEvento(string $eventoId): array
    {
        $usos = array_map(
            static fn(array $r) => "rodada \"{$r['rodada']}\" da campanha \"{$r['campanha']}\"",
            $this->banco->linhas(
                'SELECT r.nome AS rodada, c.nome AS campanha FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE r.evento_id = ? ORDER BY r.rodada_id',
                [$eventoId]
            )
        );
        $historico = (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_historico WHERE evento_id = ?', [$eventoId]);
        return $historico === 0 ? $usos : [...$usos, "histórico de participações ($historico)"];
    }

    /** @return string[] */
    private function daAtividade(string $coluna, ScopeNode $lugar): array
    {
        return array_map(
            static fn(array $a) => "atividade \"{$a['atividade']}\" da rodada \"{$a['rodada']}\"",
            $this->banco->linhas(
                "SELECT COALESCE(a.nome, k.nome) AS atividade, r.nome AS rodada FROM voluntario_atividade a
                 JOIN atividade_catalogo k USING (atividade_catalogo_id) JOIN voluntario_rodada r ON r.rodada_id = a.rodada_id
                 WHERE a.evento_id = ? AND a.`$coluna` = ? ORDER BY a.atividade_id",
                $lugar->eventAndLocalId()
            )
        );
    }
}
