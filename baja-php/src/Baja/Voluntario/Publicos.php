<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;

/**
 * Is this campaign for this person? (BAJAAPP-135)
 *
 * The answer comes from their education, and may be "we don't know": nothing
 * on file, or an old import that says "graduação" and not whether it was
 * finished. Then nobody guesses: the page asks.
 *
 * It is asked again each time. Somebody who graduates in March belongs to
 * another audience from then on, and a sign-up already sent stays theirs.
 */
final class Publicos
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas)
    {
    }

    /** NAO_FORMADOS or FORMADOS; null when we don't know. */
    public function da(int $pessoaId): ?Publico
    {
        $registros = $this->pessoas->registros($pessoaId);
        $sql = self::sql((int) $this->relogio->now()->format('Y'));
        return Publico::tryFrom((string) $this->banco->valor("SELECT $sql FROM pessoa_formacao f WHERE f.pessoa_id IN (" . Banco::marcas($registros) . ')', $registros));
    }

    /**
     * @param array<string, mixed> $campanha its row
     * @return bool|null null: it depends on their education, which we don't know
     */
    public function serve(array $campanha, int $pessoaId): ?bool
    {
        $publico = Publico::from((string) $campanha['publico']);
        if ($publico === Publico::TODOS || $this->temExcecao((int) $campanha['campanha_id'], $pessoaId)) {
            return true;
        }
        $da = $this->da($pessoaId);
        return $da === null ? null : $da === $publico;
    }

    /**
     * For a query over pessoa_formacao f, grouped by person: "formados",
     * "nao_formados", or NULL when we don't know. With no
     * finished degree, a "graduação" that does not say whether it was finished
     * is "we don't know", also beside a technical course.
     */
    public static function sql(int $esteAno): string
    {
        return 'CASE WHEN ' . FichaPessoa::formadoSql($esteAno) . " = 1 THEN 'formados'
            WHEN SUM(f.nivel = 'graduacao' AND f.concluida IS NULL AND f.ano_conclusao IS NULL) > 0 THEN NULL
            WHEN COUNT(f.formacao_id) > 0 THEN 'nao_formados' END";
    }

    private function temExcecao(int $campanhaId, int $pessoaId): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor('SELECT 1 FROM voluntario_campanha_excecao WHERE campanha_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', [$campanhaId, ...$registros]) !== null;
    }
}
