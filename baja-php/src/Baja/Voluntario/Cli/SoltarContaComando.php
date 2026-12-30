<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

/**
 * scripts/pessoa-soltar-conta.php, minus the wiring. The reason is asked on
 * the terminal too: it is about a person.
 */
final class SoltarContaComando extends PessoaComando
{
    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/pessoa-soltar-conta.php --autor=<usuário> [--gravar]

              Tira a conta do fórum de um cadastro que não é da pessoa que usa a conta. Ela não volta a se ligar
              a este cadastro. Pergunta quem é a pessoa do cadastro (CPF, e-mail ou código) e o motivo.
              Sem --gravar só mostra o que mudaria.

              --autor    seu usuário, que precisa administrar a plataforma
              --gravar   sem isto é uma simulação, e nada é gravado

            TXT;
    }

    protected function opcoes(): array
    {
        return ['autor' => true, 'gravar' => false];
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['autor'])) {
            return self::USO;
        }
        $autor = $this->autor($o['autor']);
        $pessoaId = $this->perguntarQuem();
        $this->apresentar($pessoaId);
        $motivo = $this->perguntar('Motivo, sem dados pessoais: ');

        $con = $this->s->banco->con;
        $con->beginTransaction();
        try {
            $feito = $this->s->soltarConta->soltar($pessoaId, $motivo, $autor);
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }
        isset($o['gravar']) ? $con->commit() : $con->rollBack();

        $this->dizer(isset($o['gravar']) ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado. Para gravar, repita com --gravar.\n");
        $this->dizer("A conta número {$feito['conta']} do fórum sai deste cadastro, e não volta a se ligar a ele.\n");
        $this->dizer($feito['papeis'] === [] ? "Papéis na área de juízes que vieram deste cadastro: nenhum.\n" : "Papéis na área de juízes que vieram deste cadastro, e terminam:\n");
        foreach ($feito['papeis'] as $p) {
            $this->dizer("  {$p['papel']}, em {$p['onde']}, do login {$p['login']}\n");
        }
        $this->dizer("E-mails que a conta trouxe, e saem do cadastro: {$feito['emails']}.\n");
        $this->dizer("Respostas sobre alimentação e outras reservadas, apagadas: {$feito['respostas']}. Guardadas para o próximo evento: " . ($feito['guardadas'] ? "havia, e também foram apagadas.\n" : "não havia.\n"));
        $this->dizer("\nConfira com a pessoa certa, porque isto não é desfeito aqui: nome, telefone, CPF, foto, formação, vínculo com equipes, histórico e inscrições.\n");
        $this->dizer($feito['tem_email']
            ? "Para ligar a conta dela, a pessoa entra em Voluntários, escolhe “Já fui voluntário” e recebe um link no e-mail do cadastro.\n"
            : "O cadastro ficou sem e-mail. O RH coloca um na página da pessoa, em “Corrigir o e-mail”, e o link vai para ele.\n");
        return self::OK;
    }
}
