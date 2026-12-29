<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\CadastroBase;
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
            isset($o['gravar']) ? $con->commit() : $con->rollBack();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        $this->dizer(isset($o['gravar']) ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado.\n");
        foreach ($contagem as $o_que => $quantos) {
            $this->dizer(sprintf("  %-16s %4d\n", $o_que, $quantos));
        }
        return self::OK;
    }
}
