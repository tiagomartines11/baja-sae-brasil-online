<?php
namespace Baja\Juiz;

use Baja\Session;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;

Authorization::require(Permission::RESULTADO_EDIT, Authorization::currentEvent());

Ajuda::printHeader("Configuração de Resultado", "admin_resultados.php", [
    'visao-geral' => 'Visão geral',
    'inputs' => 'Inputs',
    'variaveis' => 'Variáveis disponíveis',
    'chaves' => 'Chaves principais',
    'colunas' => 'colunas',
    'colunas-repetidas' => 'Colunas repetidas',
    'classificacao' => 'Classificação',
    'spoilers' => 'Spoilers',
    'filter' => 'filter',
    'torneio' => 'Torneio',
    'exemplos' => 'Exemplos',
    'backups' => 'Backups',
]);

Ajuda::secao('visao-geral', 'Visão geral');
?>
<tr><td>
    <p>Um <strong>resultado</strong> é uma tabela pública no site de resultados. Ele junta os dados de uma ou mais <a href="ajuda_prova.php">provas</a>
    e define quais colunas mostrar e como classificar as equipes.</p>
    <p>A página de resultados, a cópia dos juízes, as premiações e a API seguem as mesmas regras de cálculo e de classificação,
    descritas com exemplos em <a href="https://github.com/tiagomartines11/baja-sae-brasil-online/blob/develop/docs/results-rules.md" target="_blank">Regras dos resultados</a> (em inglês).</p>
    <p><strong>Campos do formulário:</strong></p>
    <ul>
        <li><strong>ID Resultado</strong> &mdash; até 8 caracteres, <strong>único entre todos os eventos</strong>. Por convenção, o ID do evento + <code>_</code> + código:
            <code>26BR_ACE</code>, <code>26BR_GER</code>. É o ID usado no <a href="ajuda_menu.php">menu do evento</a> e na URL (<code>prova.php?id=26BR_ACE</code>). Não pode ser alterado depois de criado.</li>
        <li><strong>Título Resultado</strong> &mdash; até 45 caracteres; aparece no menu e no título da página.</li>
        <li><strong>Inputs</strong> &mdash; IDs das provas, separados por vírgula. Veja <a href="#inputs">Inputs</a>.</li>
        <li><strong>Colunas</strong> &mdash; JSON descrito nesta página.</li>
    </ul>
    <p><strong>Como a tabela é montada:</strong> uma linha por equipe que tenha dados em pelo menos uma das provas de <em>Inputs</em>
    (provas <code>"rolling"</code> geram uma linha por lançamento). As linhas aparecem em ordem de número do carro; o público pode clicar no cabeçalho para ordenar.
    Se o resultado usa uma única prova, o rodapé mostra o status dela (Parcial/Final, alterado em <a href="admin_provas.php">Administrar provas</a>) e a hora da última atualização.</p>
    <div class="aviso">Se o JSON estiver inválido, nada é salvo: a página mostra o erro e devolve o texto para correção.
    Já colunas <strong>vazias</strong> (ou <code>null</code>) são salvas e a página pública passa a mostrar o aviso de &quot;sem resultados&quot;.
    A versão anterior fica no backup <strong>-1</strong>.</div>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('inputs', 'Inputs');
?>
<tr><td>
    <p>Lista de IDs de prova (os de 3 letras, sem o prefixo do evento), separados por vírgula. Espaços são removidos.</p>
    <?= Ajuda::codigo("AVF                                   Aceleração e Velocidade usam a mesma prova\nAVF, MAN, TRA, SUS, SPP               Dinâmicas\nAVF, MAN, TRA, SUS, SPP, END, SGE, PEN    Geral (encurtado)") ?>
    <p>Os dados de todas as provas listadas são juntados por equipe. Se duas provas tiverem um campo com o mesmo <code>code</code>, vale o da prova carregada por último &mdash;
    por isso os códigos de prova devem ser distintos entre provas que entram no mesmo resultado.</p>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('variaveis', 'Variáveis disponíveis nas fórmulas', ['Variável', 'Origem', 'Descrição']);
Ajuda::opcao('$NUM', 'equipe', 'Número do carro.');
Ajuda::opcao('$EQUIPE', 'equipe', 'Nome da equipe.');
Ajuda::opcao('$ESCOLA', 'equipe', 'Nome da escola.');
Ajuda::opcao('$ESTADO', 'equipe', 'UF da equipe.');
Ajuda::opcao('$DESCLASSIFICADO', 'equipe', 'Verdadeiro se a equipe foi desclassificada.');
Ajuda::opcao('$TEAM_ID', 'equipe', 'Identificador da equipe no banco (normalmente igual a <code>$NUM</code>).');
Ajuda::opcao('$CODIGO', 'prova', 'Cada <code>code</code> dos <code>inputs</code>, cada <code>vars</code>, cada <code>min_max</code> e cada <code>pontos</code> das provas listadas.
    Os Totais (<code>$Xmax</code>, <code>$Xmin</code>) <strong>não</strong> estão disponíveis aqui.');
Ajuda::opcao('$ts', 'prova rolling', 'Hora do lançamento (timestamp Unix) de cada entrada.');
Ajuda::opcao('$Cabecalho', 'colunas anteriores', 'O valor já calculado de cada coluna anterior, pelo nome do <code>header</code> &mdash; só para cabeçalhos sem espaços, como <code>Pontos</code> ou <code>Segurança</code>.
    Funciona igual na página de resultados e nas premiações. Só colunas <strong>anteriores</strong>: uma coluna <code>Pos</code> ainda não tem valor.
    <div class="aviso">Enquanto houver spoiler, a coluna anterior pode valer <code>\'SPOILERS\'</code>.</div>');
?>
<tr><td colspan="3">As regras de escrita das fórmulas estão na <a href="ajuda_prova.php#formulas">ajuda de provas</a>. Nos resultados as fórmulas podem devolver HTML (negrito, cores, quebras de linha).</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('chaves', 'Chaves principais', ['Chave', 'Tipo', 'Descrição']);
Ajuda::opcao('colunas', 'lista', 'Colunas da tabela, na ordem em que aparecem. Veja <a href="#colunas">colunas</a>.');
Ajuda::opcao('pos', 'texto', '<code>header</code> da coluna usada para classificar (ou, se nenhuma coluna tiver esse header, o nome de uma variável). Sem <code>pos</code>, não há classificação e a coluna <code>Pos</code> mostra &ldquo;–&rdquo;. Veja <a href="#classificacao">Classificação</a>.');
Ajuda::opcao('pos_order', 'texto', '<code>"desc"</code> (padrão, maior é melhor) ou <code>"asc"</code> (menor é melhor, ex.: posição no grid). Maiúsculas ou minúsculas, tanto faz.');
Ajuda::opcao('tiebreak', 'fórmula', 'Critério de desempate quando o valor de <code>pos</code> é igual. Segue o mesmo sentido de <code>pos_order</code>. Vazio (<code>""</code>) é o mesmo que não ter; <code>"0"</code> é uma fórmula.');
Ajuda::opcao('filter', 'nome de variável', 'Só mostra as equipes em que essa variável é verdadeira/preenchida. Veja <a href="#filter">filter</a>.');
Ajuda::opcao('authorized_users', 'lista', 'Usuários que veem os valores reais enquanto a proteção de spoiler está ligada, só na visão de juiz (na página pública não tem efeito). Veja <a href="#spoilers">Spoilers</a>.');
Ajuda::opcao('type', 'texto', '<code>"tournament"</code> para mostrar um chaveamento. Veja <a href="#torneio">Torneio</a>.');
?>
<tr><td colspan="3">As premiações usam as mesmas chaves <code>pos</code>, <code>pos_order</code>, <code>tiebreak</code> e <code>filter</code> para montar os pódios.</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('colunas', 'colunas', ['Chave', 'Tipo', 'Descrição']);
Ajuda::opcao('header', 'texto, obrigatório', 'Cabeçalho da coluna. Também é o nome usado em <code>pos</code> e como variável para as colunas seguintes.
    Os cabeçalhos <code>Pos</code> (troféu) e <code>Equipe</code> (Equipe/Escola) têm desenho especial.');
Ajuda::opcao('val', 'fórmula, lista ou especial', '<ul>
        <li><code>"Pos"</code> &mdash; posição na classificação, com medalhas para 1º, 2º e 3º;</li>
        <li><code>"EquipeNum"</code> &mdash; número do carro;</li>
        <li><code>"Equipe"</code> &mdash; nome da equipe, escola e a marca &quot;Desclassificada&quot; quando for o caso;</li>
        <li>uma fórmula &mdash; ex.: <code>"ROUND($ACEPTS, 2)"</code>;</li>
        <li>uma lista de fórmulas &mdash; cada valor em uma linha da mesma célula (ex.: 1ª e 2ª tentativas).</li>
    </ul>');
Ajuda::opcao('highlight', 'fórmula', 'Somente com <code>val</code> em lista: o valor da lista igual ao resultado desta fórmula aparece em <strong>negrito</strong> (ex.: a tentativa que valeu). Sem <code>highlight</code> (ou com <code>""</code>), nada fica em negrito.');
Ajuda::opcao('repetir', 'inteiro 1&ndash;20', 'Repete <code>val</code> numa lista, trocando <code>{n}</code> por 1, 2&hellip; Veja <a href="#colunas-repetidas">Colunas repetidas</a>.');
Ajuda::opcao('val_spoilers', 'fórmula ou lista', 'Mostrado no lugar de <code>val</code> enquanto a proteção de spoiler está ativa. Veja <a href="#spoilers">Spoilers</a>.');
Ajuda::opcao('sort', 'texto', 'Como o público ordena a coluna ao clicar no cabeçalho:
    <ul>
        <li><code>"duasmenor"</code> &mdash; para células com vários valores (lista): ordena pelo menor; vazio conta como 999;</li>
        <li><code>"duasmaior"</code> &mdash; ordena pelo maior dos valores; vazio conta como 0;</li>
        <li><code>"false"</code> &mdash; desliga a ordenação da coluna;</li>
        <li>outros ordenadores do tablesorter: <code>"text"</code>, <code>"digit"</code>&hellip;</li>
    </ul>');
Ajuda::opcao('size', 'número', 'Largura do cabeçalho em pixels (opcional).');
Ajuda::opcao('hidden', 'booleano', 'Esconde apenas o <strong>cabeçalho</strong>; as células continuam aparecendo e a tabela fica desalinhada. Não usado hoje &mdash; evite.');
?>
<tr><td colspan="3">
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Pontos",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {
      "val": ["$ACE_1 ? ROUND($ACE_1, 3) : '-'", "$ACE_2 ? ROUND($ACE_2, 3) : '-'"],
      "sort": "duasmenor",
      "header": "Aceleração",
      "highlight": "$ACE ? ROUND($ACE, 3) : -1"
    },
    {"val": "ROUND($ACEPTS, 2)", "header": "Pontos"}
  ]
}
JSON, 'Exemplo: Aceleração (22BR_ACE, Inputs: AVF) — duas tentativas na mesma célula, a melhor em negrito') ?>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('colunas-repetidas', 'Colunas repetidas: repetir');
?>
<tr><td>
    <p>Para mostrar as tentativas de um <a href="ajuda_prova.php#grupos-repetidos">grupo repetido</a> (ou de quaisquer campos numerados), escreva a fórmula uma vez,
    com <code>{n}</code> no lugar do número, e diga quantas vezes repetir. A coluna vira a <strong>lista de fórmulas</strong> de sempre: um valor por linha na mesma célula.</p>
    <?= Ajuda::exemplo(<<<'JSON'
{"header": "Tentativas", "repetir": 6, "val": "$T_{n} !== null ? ROUND($T_{n}, 3) : null", "sort": "duasmenor"}
JSON, 'Exemplo: as 6 tentativas da Tração numa coluna') ?>
    <p>é o mesmo que escrever a lista à mão:</p>
    <?= Ajuda::exemplo(<<<'JSON'
{"header": "Tentativas", "sort": "duasmenor", "val": [
  "$T_1 !== null ? ROUND($T_1, 3) : null", "$T_2 !== null ? ROUND($T_2, 3) : null", "$T_3 !== null ? ROUND($T_3, 3) : null",
  "$T_4 !== null ? ROUND($T_4, 3) : null", "$T_5 !== null ? ROUND($T_5, 3) : null", "$T_6 !== null ? ROUND($T_6, 3) : null"
]}
JSON) ?>
    <p>com uma diferença: <strong>numa coluna com <code>repetir</code>, as tentativas sem resultado não aparecem</strong>.
    Uma linha cujo valor é <code>null</code> ou <code>''</code> (texto vazio) sai da célula: uma equipe que fez 3 de 6 tentativas mostra 3 linhas,
    sem linhas em branco; uma equipe sem nenhuma tentativa fica com a célula vazia. <code>0</code> e <code>'-'</code> são valores e aparecem.
    Uma lista escrita à mão (sem <code>repetir</code>) continua mostrando todas as linhas, como sempre.</p>
    <ul>
        <li>Para a tentativa vazia, termine a fórmula com <code>: null</code> (ou <code>: ''</code>), não com <code>: '-'</code>, que mostraria um &ldquo;-&rdquo; por tentativa não feita.</li>
        <li><code>highlight</code> continua uma fórmula só (a tentativa que valeu fica em <strong>negrito</strong>, entre as que aparecem), ex.: <code>"$T"</code>.</li>
        <li><code>"duasmenor"</code> e <code>"duasmaior"</code> ordenam pelas tentativas que aparecem; as vazias não contam.</li>
        <li>Na API, a coluna continua com um valor por tentativa, na ordem, com <code>null</code> nas vazias.</li>
        <li><code>val_spoilers</code> com <code>{n}</code> também é repetido (e também esconde as linhas vazias); sem <code>{n}</code> vale para a célula toda, como sempre.</li>
        <li><code>$T_lista</code> não existe nos resultados (só nas fórmulas da prova). Para a melhor tentativa, use uma var ou um min_max da prova, ex.: <code>$T</code>.</li>
    </ul>
    <div class="aviso">Não é salvo (a página mostra o motivo): <code>repetir</code> que não seja inteiro de 1 a 20; <code>val</code> que não seja uma fórmula (lista, <code>Pos</code>, <code>Equipe</code>&hellip;);
    <code>val</code> sem <code>{n}</code>.</div>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('classificacao', 'Classificação: pos, pos_order e tiebreak');
?>
<tr><td>
    <ul>
        <li><code>pos</code> aponta para o <strong>header</strong> de uma coluna (ou, se não houver, para uma variável).
            O valor é lido como número: o conteúdo riscado (<code>&lt;s&gt;</code>, <code>&lt;strike&gt;</code>, <code>&lt;del&gt;</code>) é descartado, o HTML é ignorado
            e vale o <strong>primeiro</strong> número, com vírgula ou ponto decimal
            (<code>&lt;b&gt;812.4&lt;/b&gt;</code> vale 812.4, <code>1,5 pts</code> vale 1.5, <code>&lt;b&gt;0&lt;/b&gt; &lt;s&gt;13.87&lt;/s&gt;</code> vale 0).</li>
        <li>Uma equipe sem número (célula vazia, texto, só conteúdo riscado) fica <strong>sem posição</strong>: a coluna <code>Pos</code> mostra &ldquo;–&rdquo;,
            ela aparece depois das classificadas e nunca é premiada.</li>
        <li>Números iguais empatam e a posição seguinte é pulada: 1º, 1º, 3º. Equipes ainda empatadas são listadas pelo número do carro.</li>
        <li><code>tiebreak</code> é lido do mesmo jeito e desempata no mesmo sentido de <code>pos_order</code>
            (com o padrão <code>"desc"</code>, maior tiebreak fica na frente).</li>
        <li>As premiações classificam exatamente assim. Detalhes e exemplos: <a href="https://github.com/tiagomartines11/baja-sae-brasil-online/blob/develop/docs/results-rules.md" target="_blank">Regras dos resultados</a>.</li>
    </ul>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Pontos",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "$DESCLAS=='SIM'?'<s>'.$VOLTAS.'</s><br>Desclassificado':$VOLTAS", "header": "Voltas"},
    {"val": "ROUND($ENDPTS, 2)", "header": "Pontos"}
  ],
  "tiebreak": "-$LAST"
}
JSON, 'Exemplo: Enduro (26BR_END) — empate em pontos é decidido por quem passou primeiro pela última vez (menor $LAST, por isso o sinal negativo)') ?>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Posição no Grid",
  "pos_order": "asc",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "$GRI", "header": "Posição no Grid"}
  ]
}
JSON, 'Exemplo: Grid (26BR_GRI) — menor é melhor') ?>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('spoilers', 'Spoilers: val_spoilers e authorized_users');
?>
<tr><td>
    <p>A proteção de spoiler fica ativa quando o evento está com <strong>Spoilers?</strong> marcado (no cadastro do evento ou no botão <em>Toggle</em> em Administrar provas)
    e ainda não está <strong>Finalizado</strong>. Enquanto ativa, as colunas que têm <code>val_spoilers</code> mostram esse valor no lugar de <code>val</code>.</p>
    <ul>
        <li>Colunas sem <code>val_spoilers</code> continuam mostrando o valor real.</li>
        <li>Na <strong>página pública</strong>, um resultado com pelo menos uma coluna com <code>val_spoilers</code> <strong>não classifica ninguém</strong>:
            a coluna <code>Pos</code> mostra &ldquo;–&rdquo; para todas as equipes, sem medalhas, e as linhas ficam na ordem de sempre (não na ordem da classificação).
            Assim a posição não revela o que está escondido, mesmo quando <code>pos</code> é uma variável e não uma coluna.
            Um resultado sem nenhuma coluna com <code>val_spoilers</code> não esconde nada e classifica normalmente.</li>
        <li><code>authorized_users</code> só vale na <strong>visão de juiz</strong> dos resultados: a mesma página dos resultados (link &quot;Resultados&quot; da tela do juiz),
            aberta no navegador em que se fez login na área de juiz. Para quem está logado no fórum com um nome de usuário da lista, ela mostra os valores reais e a classificação.</li>
        <li><code>authorized_users</code> <strong>não tem efeito na página pública</strong>, e isso é intencional: a página pública é a mesma para todo mundo
            (fica em cache), então lá a proteção vale para todos, inclusive para quem está na lista.</li>
        <li>Um juiz que <strong>não</strong> está na lista vê a página pública, sem a classificação. As premiações nunca escondem spoilers e classificam normalmente.</li>
    </ul>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Pontos",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {
      "val": ["$ACE_1 ? ROUND($ACE_1, 3) : '-'", "$ACE_2 ? ROUND($ACE_2, 3) : '-'"],
      "header": "Aceleração",
      "highlight": "$ACE ? ROUND($ACE, 3) : -1",
      "val_spoilers": "'SPOILERS'"
    },
    {"val": "ROUND($ACEPTS, 2)", "header": "Pontos", "val_spoilers": "'SPOILERS'"}
  ],
  "authorized_users": ["jbresolin", "RicardoXV"]
}
JSON, 'Exemplo: Aceleração com spoiler (baseado em 25SU_ACE)') ?>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('filter', 'filter');
?>
<tr><td>
    <p>Nome de uma variável (sem <code>$</code>). Equipes em que ela está vazia, é <code>0</code>, <code>false</code> ou não existe são removidas da tabela.
    Útil para mostrar só finalistas ou só quem participou de uma etapa. Não há exemplo em uso &mdash; este é inventado:</p>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Nota Final",
  "filter": "FINALISTA",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "ROUND($NOTA_FIN, 2)", "header": "Nota Final"}
  ]
}
JSON, 'Exemplo: só as equipes com FINALISTA preenchido (ex.: uma var "FINALISTA": "$FIN_PWT==\'SIM\' ? 1 : 0" na prova)') ?>
    <div class="aviso"><code>filter</code> só aceita o nome de uma variável, não uma fórmula. Se precisar de uma condição, crie uma variável em <code>vars</code> ou <code>pontos</code> na prova.</div>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('torneio', 'Torneio (type: "tournament")');
?>
<tr><td>
    <p>Para publicar o chaveamento de uma <a href="ajuda_prova.php#torneio">prova do tipo torneio</a>, use em <em>Inputs</em> o ID da prova e, em <em>Colunas</em>, apenas:</p>
    <?= Ajuda::exemplo(<<<'JSON'
{"type": "tournament"}
JSON, 'Exemplo: Super Prime (26BR_SPR, Inputs: SPR)') ?>
    <p>A página <code>prova.php</code> redireciona automaticamente para a visualização do chaveamento, que se atualiza sozinha a cada 5 segundos. Resultados de torneio não podem ser usados em premiações.</p>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('exemplos', 'Mais exemplos');
?>
<tr><td>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "colunas": [
    {"val": "(new \\DateTime('now', new \\DateTimeZone('America/Sao_Paulo')))->setTimestamp($ts)->format('H:i:s')", "header": "Hora Lançada"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "$POSTO", "header": "Onde"},
    {"val": "$PENA", "header": "Penalização"}
  ]
}
JSON, 'Penalizações Enduro (26BR_EPN, Inputs: EPN) — prova rolling, uma linha por lançamento, com a hora formatada') ?>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "colunas": [
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "$SGEPTS", "header": "Penalidades Totais"},
    {"val": "'<span style=\\'color:'.($SGE_STATUS == 'APROVADO' ? 'green' : 'red').'; font-weight:bold\\'>'.$SGE_STATUS.'</span>'", "header": "Status"}
  ]
}
JSON, 'Segurança (baseado em 26BR_SGE, Inputs: SGE) — sem classificação, status colorido com HTML') ?>
    <?= Ajuda::exemplo(<<<'JSON'
{
  "pos": "Total",
  "colunas": [
    {"val": "Pos", "header": "Pos"},
    {"val": "EquipeNum", "header": "#"},
    {"val": "Equipe", "header": "Equipe"},
    {"val": "$ESTADO", "header": "Região"},
    {"val": "ROUND($PENPTS, 2)", "header": "Penalidade"},
    {"val": "ROUND($SGEPTS, 2)", "header": "Segurança"},
    {"val": "ROUND($ACEPTS,2) + ROUND($VELPTS,2) + ROUND($SUSPTS,2) + ROUND($MANPTS,2) + ROUND($TRAPTS,2)", "header": "Dinâmicas"},
    {"val": "ROUND($ENDPTS, 2)", "header": "Enduro"},
    {"val": "'<b>'.MAX(0, ROUND($PENPTS,2) + ROUND($SGEPTS,2) + ROUND($ACEPTS,2) + ROUND($VELPTS,2) + ROUND($SUSPTS,2) + ROUND($MANPTS,2) + ROUND($TRAPTS,2) + ROUND($ENDPTS,2)).'</b>'", "header": "Total"}
  ]
}
JSON, 'Geral (simplificado a partir de 26BR_GER, Inputs: AVF, MAN, TRA, SUS, END, SGE, PEN) — o Total repete as somas; também poderia usar as colunas anteriores pelo header') ?>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::secao('backups', 'Backups');
?>
<tr><td>
    <p>Iguais aos da prova: <strong>Atualizar</strong> guarda a versão anterior das colunas em <strong>-1</strong> (até <strong>-5</strong>); os botões só carregam a versão no editor
    e é preciso clicar em <em>Atualizar</em> para aplicar; <strong>💾</strong> guarda um backup com nome e <strong>❌</strong> apaga o backup nomeado selecionado.
    Os backups cobrem apenas as Colunas, não os Inputs nem o título.</p>
</td></tr>
<?php
Ajuda::fimSecao();

Ajuda::printFooter();
