<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;

/**
 * Who of a round HR put there without a sign-up (Inclusoes), for the lists
 * that mark them (BAJAAPP-119). It does not ask who wants it.
 *
 * "FALTA COMPLETAR": the person never sent a registration themselves, so
 * they did not read the privacy notice nor accept the rules. It ends by
 * itself on the day they send it (Voluntariado::pedir()).
 *
 * @phpstan-type Marca array{quem: ?string, quando: string, motivo: string, falta_completar: bool}
 */
final class MarcasInclusao
{
    public function __construct(private Banco $banco, private Programas $programas)
    {
    }

    /**
     * @param array<string, mixed> $rodada its row, see AcessoRodada
     * @return array<int, Marca> by candidatura_id; whoever signed up is not here. Somebody included twice, after leaving, has the last time
     */
    public function daRodada(array $rodada): array
    {
        $marcas = [];
        foreach ($this->banco->linhas(
            Pessoas::DONO . ', enviaram AS (SELECT DISTINCT e.raiz FROM voluntario_cadastro k JOIN dono e USING (pessoa_id) WHERE k.programa_id = ? AND k.enviado_em IS NOT NULL)
             SELECT n.candidatura_id, u.username AS quem, n.criado_em AS quando, n.motivo, x.raiz IS NULL AS falta_completar
             FROM voluntario_inclusao n JOIN voluntario_candidatura c USING (candidatura_id) JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
             LEFT JOIN enviaram x ON x.raiz = d.raiz LEFT JOIN user u ON u.user_id = n.autor_id
             WHERE c.rodada_id = ? ORDER BY n.inclusao_id',
            [$this->programas->doCadastro((string) $rodada['programa_id']), $rodada['rodada_id']]
        ) as $m) {
            $marcas[(int) $m['candidatura_id']] = ['falta_completar' => (bool) $m['falta_completar']] + array_diff_key($m, ['candidatura_id' => 0]);
        }
        return $marcas;
    }

    /** @param int[] $registros every record of the person */
    public function completou(array $registros, string $programaId): bool
    {
        return $this->banco->valor(
            'SELECT 1 FROM voluntario_cadastro WHERE programa_id = ? AND enviado_em IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1',
            [$this->programas->doCadastro($programaId), ...$registros]
        ) !== null;
    }
}
