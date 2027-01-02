<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Url;
use Baja\Voluntario\AcessoRodada;
use Baja\Voluntario\CadastroBase;
use Baja\Voluntario\EnviosAlocacao;
use Baja\Voluntario\Importacao\Json;

/** scripts/voluntarios-cadastro-base.php, minus the wiring. */
final class CadastroBaseComando extends Comando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-cadastro-base.php --arquivo=<json> --autor=<usuário> [--gravar]

              Cria ou atualiza as listas, formulários, e-mails, campanhas e rodadas de um programa (docs/voluntarios.md).
              Sem --gravar é uma simulação, e nada é gravado.

            TXT;
    }

    protected function opcoes(): array
    {
        return ['arquivo' => true, 'autor' => true, 'gravar' => false];
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['arquivo', 'autor'])) {
            return self::USO;
        }
        $dados = Json::ler($o['arquivo']);
        $autor = $this->autor($o['autor']);
        $this->exigir(Authorization::can($autor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) ($dados['programa'] ?? ''))));
        if (isset($dados['retencao']) && !Authorization::canEverywhere($autor, Permission::VOLUNTARIO_MANAGE)) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Os prazos de retenção valem para todos os programas: só quem administra todos pode mudar.');
        }

        $con = $this->s->banco->con;
        $con->beginTransaction();
        try {
            $contagem = (new CadastroBase($this->s))->carregar($dados, $autor->getUserId(), (string) hash_file('sha256', $o['arquivo']));
            $porAvisar = $this->porAvisar((string) $dados['programa'], $autor);
            isset($o['gravar']) ? $con->commit() : $con->rollBack();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        $this->dizer(isset($o['gravar']) ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado.\n");
        foreach ($contagem as $o_que => $quantos) {
            $this->dizer(sprintf("  %-16s %4d\n", $o_que, $quantos));
        }
        foreach ($porAvisar as $linha) {
            $this->dizer("\n$linha\n");
        }
        return self::OK;
    }

    /**
     * People read the names of their activities as they were when HR told them. After a new name they have to be
     * told, and no page was open to say so. Only the rounds that are not over, and where HR already told somebody.
     *
     * @return string[] one for each round with people to tell
     */
    private function porAvisar(string $programa, User $autor): array
    {
        $programas = [$programa, ...$this->s->cadastros->programasAbaixo($programa)]; // The activities of BAJA are used by the events of BAJA_SU too.
        $linhas = [];
        foreach ($this->s->banco->linhas(
            'SELECT r.rodada_id FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.programa_id IN (' . Banco::marcas($programas) . ') AND r.resultado_publicado_em IS NOT NULL AND r.fim >= ? ORDER BY r.rodada_id',
            [...$programas, $this->s->relogio->now()->format('Y-m-d')]
        ) as ['rodada_id' => $id]) {
            $r = (array) AcessoRodada::ler($this->s->banco, (int) $id);
            $conta = AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_READ) ? $this->s->enviosAlocacao->resumo((int) $id, $autor) : ['por_avisar' => 0, 'avisadas' => 0];
            if ($conta['por_avisar'] > 0 && $conta['avisadas'] > 0) {
                $linhas[] = "{$r['campanha_nome']}, {$r['nome']}: " . ($conta['por_avisar'] === 1 ? '1 pessoa tem mudanças e ainda não foi avisada' : "{$conta['por_avisar']} pessoas têm mudanças e ainda não foram avisadas")
                    . '. O RH avisa em ' . Url::subdomain('app', EnviosAlocacao::PAGINA . "?prog={$r['programa_id']}&rodada=$id");
            }
        }
        return $linhas;
    }
}
