<?php
declare(strict_types=1);

namespace Baja\Voluntario\Cli;

use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\Importacao\Importador;
use Baja\Voluntario\Importacao\Json;
use Baja\Voluntario\Importacao\Relatorio;
use Baja\Voluntario\Importacao\Tabela;
use Baja\Voluntario\Servicos;

/** scripts/voluntarios-importar.php, minus the wiring. */
final class ImportarComando extends Comando
{
    public function __construct(Servicos $s, callable $saida, private string $pastaDoProjeto)
    {
        parent::__construct($s, $saida);
    }

    protected function uso(): string
    {
        return <<<'TXT'
            Uso: php scripts/voluntarios-importar.php --mapa=<json> --arquivo=<csv> --detalhes=<csv novo>
                     [--decisoes=<csv>] [--gravar --autor=<usuário>]

              --mapa       o que é cada coluna (docs/voluntarios.md, "Imports")
              --arquivo    a planilha, salva como CSV
              --detalhes   onde escrever nomes e pendências: um arquivo novo, fora da pasta do projeto,
                           que só você consegue ler. TEM DADOS PESSOAIS: apague quando terminar
              --decisoes   o arquivo de detalhes de antes, com a coluna "decisao" preenchida:
                           nova, ignorar, ou o que está na coluna "pessoas"
              --gravar     sem isto é uma simulação, e nada é gravado
              --autor      seu usuário na área de juízes, com a permissão voluntario.manage

            TXT;
    }

    protected function opcoes(): array
    {
        return ['mapa' => true, 'arquivo' => true, 'detalhes' => true, 'decisoes' => true, 'gravar' => false, 'autor' => true];
    }

    protected function executar(array $o): int
    {
        if ($this->faltam($o, ['mapa', 'arquivo', 'detalhes', ...(isset($o['gravar']) ? ['autor'] : [])])) {
            return self::USO;
        }
        $mapa = Json::ler($o['mapa']);
        $autor = null;
        if (isset($o['autor'])) {
            $autor = $this->autor($o['autor']);
            $this->exigir(Authorization::can($autor, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) ($mapa['programa'] ?? ''))));
        }
        if (file_exists($o['detalhes'])) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O arquivo de detalhes já existe: use outro nome.');
        }
        $tabela = Tabela::ler($o['arquivo'], (int) ($mapa['cabecalhos'] ?? 1));
        $importador = new Importador($this->s, $mapa, $tabela, isset($o['decisoes']) ? self::decisoes($o['decisoes']) : []);

        // The simulation comes first even when writing: the details file must be there before anything is.
        $r = $importador->importar(false, $autor?->getUserId());
        $r->gravarDetalhes($o['detalhes'], $this->pastaDoProjeto);
        if (isset($o['gravar']) && !$r->bloqueado()) {
            $r = $importador->importar(true, $autor?->getUserId());
        }

        $this->dizer(($r->gravou ? "GRAVADO.\n" : "SIMULAÇÃO: nada foi gravado.\n") . sprintf("%d linhas lidas.\n", count($tabela->linhas)) . $r->resumo());
        if ($r->bloqueado()) {
            $this->dizer("\nHá códigos que o mapa não explica. Eles estão no arquivo de detalhes: complete o mapa e rode de novo. Enquanto isso, nada pode ser gravado.\n");
            return self::FALHOU;
        }
        $exclusoes = $this->s->exclusao->resumo();
        if (!$r->gravou && $exclusoes['quantas'] > 0 && $r->linhas(Relatorio::NOVA) !== []) {
            $this->dizer(sprintf(
                "\nATENÇÃO: esta importação criaria pessoas, e o sistema já atendeu %d pedido(s) de exclusão, o último em %s. Antes de gravar, confira se a planilha não traz de volta quem pediu para sair.\n",
                $exclusoes['quantas'],
                implode('/', array_reverse(explode('-', (string) $exclusoes['ultima'])))
            ));
        }
        if ($r->linhas(Relatorio::PENDENTE) !== []) {
            $this->dizer("\nAs linhas pendentes esperam uma decisão sua: preencha a coluna \"decisao\" do arquivo de detalhes e passe-o em --decisoes.\n");
        }
        if ($r->linhas(Relatorio::E_MAIL_A_CONFERIR) !== []) {
            $this->dizer("\nHá e-mails que o cadastro da pessoa não tem, e eles não foram importados. Se forem dela, copie o código da coluna \"pessoas\" para a coluna \"decisao\" e passe o arquivo em --decisoes. O código aceita a linha inteira.\n");
        }
        $this->dizer("\nO arquivo de detalhes tem dados pessoais: apague-o quando terminar.\n");
        return self::OK;
    }

    /** @return array<string, string> */
    private static function decisoes(string $caminho): array
    {
        $tabela = Tabela::ler($caminho);
        [$chave, $decisao] = [$tabela->coluna('chave'), $tabela->coluna('decisao')];
        $decisoes = [];
        foreach ($tabela->linhas as $numero => $celulas) {
            // The details file puts a ' before what a spreadsheet program would run as a formula, and João may copy it along.
            $texto = ltrim(trim($celulas[$decisao] ?? ''), "'");
            if ($texto === '') {
                continue;
            }
            $anterior = $decisoes[$celulas[$chave]] ?? $texto;
            if ($anterior !== $texto || (!in_array($texto, ['nova', 'ignorar'], true) && preg_match('/^([A-Za-z0-9_-]{22}|L[0-9a-f]{19})$/', $texto) !== 1)) {
                throw new Recusado(Recusado::VALOR_INVALIDO, "Decisão da linha $numero do arquivo de decisões: use nova, ignorar, ou UM dos códigos da coluna \"pessoas\", e a mesma decisão para a mesma linha da planilha.");
            }
            $decisoes[$celulas[$chave]] = $texto;
        }
        return $decisoes;
    }
}
