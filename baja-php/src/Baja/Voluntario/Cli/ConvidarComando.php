<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;

/** scripts/voluntarios-convidar.php, minus the wiring. */
final class ConvidarComando extends Comando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-convidar.php --campanha=<código> --autor=<usuário> [--gravar] [--com-formacao-desconhecida]

              Convida para uma campanha aberta quem já foi voluntário do programa, já se inscreveu antes,
              ou tem um cadastro de voluntário que não é rascunho nem foi recusado.
              Sem --gravar é uma simulação. Ninguém é convidado duas vezes para a mesma campanha.

              Uma campanha pode ser só para quem ainda não é formado, ou só para quem já é. Quem
              não tem a formação cadastrada não é convidado, a não ser com
              --com-formacao-desconhecida: a página pergunta a formação e mostra a inscrição certa.

            TXT;
    }

    protected function opcoes(): array
    {
        return ['campanha' => true, 'autor' => true, 'gravar' => false, 'com-formacao-desconhecida' => false];
    }

    protected function aoFalhar(): string
    {
        return 'Parte dos convites pode estar na fila. Rode de novo: ninguém é convidado duas vezes.';
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['campanha', 'autor'])) {
            return self::USO;
        }
        $campanhaId = $this->s->campanhas->id($o['campanha']);
        $this->exigir(Authorization::can($this->autor($o['autor']), Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) $this->s->campanhas->ler($campanhaId)['programa_id'])));
        $conta = $this->s->convites->convidar($campanhaId, isset($o['gravar']), isset($o['com-formacao-desconhecida']));
        $this->dizer(isset($o['gravar']) ? "NA FILA.\n" : "SIMULAÇÃO: ninguém foi convidado.\n");
        $nomes = ['convidar' => 'a convidar', 'ja_convidadas' => 'já convidadas antes', 'ja_inscritas' => 'já inscritas', 'pediram_para_parar' => 'pediram para parar', 'sem_email' => 'sem e-mail', 'suspensas' => 'suspensas', 'fora_do_publico' => 'de outro público', 'formacao_desconhecida' => 'sem formação cadastrada'];
        foreach ($conta as $o_que => $quantos) {
            $this->dizer(sprintf("  %5d  %s\n", $quantos, $nomes[$o_que]));
        }
        return self::OK;
    }
}
