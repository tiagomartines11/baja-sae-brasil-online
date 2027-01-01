<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Model\User;
use Baja\Pessoa\Duplicatas;
use Baja\Pessoa\ExportacaoPessoa;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use Baja\Voluntario\Cli\CadastroBaseComando;
use Baja\Voluntario\Cli\Comando;
use Baja\Voluntario\Publico;
use PHPUnit\Framework\Attributes\Group;

/**
 * The record of every change: who, when and what (BAJAAPP-141).
 *
 * WHY IT MATTERS
 *
 * "Who closed the sign-up?" "Did HR change my phone, or did I?" The answer is
 * a row of the table voluntario_registro. These tests make a change, then
 * read the row. Two things are asked again and again:
 *
 *   - is everything there: who, when, which one, and what was different;
 *   - is nothing there that must not be. Anybody of HR will read this table
 *     one day, so it never has a CPF, a food answer or a secret link, and of
 *     a person's profile it says "the phone changed" and not the phone.
 *
 * RegistroCompletoTest is the other half: it reads the code, and finds the
 * services that change something and write nothing here.
 *
 * WHO IS WHO. "Rosa" works in HR. Ana is a volunteer. Both are invented. The
 * campaign is the example one (InscricaoDbTestCase), and the clock says
 * 10 January 2099, 10:00.
 */
#[Group('voluntarios')]
final class RegistroTest extends InscricaoDbTestCase
{
    use PessoaCompleta;

    private User $rosa;
    /** Rows up to this one were there before the change being looked at. */
    private int $ate = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rosa = $this->usuarioCom('rosa', 'platform_admin', ScopeNode::platform());
        $this->lidas();
    }

    /** From here on, novas() has only what comes next. */
    private function lidas(): void
    {
        $this->ate = (int) $this->banco->valor('SELECT COALESCE(MAX(registro_id), 0) FROM voluntario_registro');
    }

    /** @return list<array<string, mixed>> the rows written since the last time this was asked, with their JSON already read */
    private function novas(): array
    {
        $linhas = $this->banco->linhas('SELECT * FROM voluntario_registro WHERE registro_id > ? ORDER BY registro_id', [$this->ate]);
        $this->lidas();
        return array_map(static function (array $l): array {
            foreach (['campos', 'antes', 'depois'] as $c) {
                $l[$c] = $l[$c] === null ? null : json_decode($l[$c], true, 8, JSON_THROW_ON_ERROR);
                is_array($l[$c]) && ksort($l[$c]); // MySQL keeps them in an order of its own.
            }
            return $l;
        }, $linhas);
    }

    /** What was done and to which one, a line each: "rodada.mudar exemplo-2099/presencial: estado". */
    private function resumo(): array
    {
        return array_map(static fn(array $l) => rtrim("$l[acao] $l[alvo]: " . implode(', ', array_keys($l['campos'])), ': '), $this->novas());
    }

    private function rosaId(): int
    {
        return (int) $this->rosa->getUserId();
    }

    /**
     * Rosa closes the sign-up.
     *
     *     who       Rosa (her login), from a page
     *     when      10 January 2099, 10:00
     *     what      campanha.mudar, exemplo-2099
     *     changed   estado: aberta -> encerrada
     */
    public function testWhoWhenAndWhat(): void
    {
        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', $this->rosaId());

        [$linha] = $this->novas();
        unset($linha['registro_id']);
        $this->assertEquals([
            'criado_em' => self::ABERTA, 'dentro_de_id' => null, 'quem' => 'usuario', 'autor_id' => $this->rosaId(), 'comando' => null,
            'acao' => 'campanha.mudar', 'alvo' => 'exemplo-2099', 'programa_id' => 'ZZEXEMPLO', 'pessoa_id' => null,
            'campos' => ['estado' => 'mudou'], 'antes' => ['estado' => 'aberta'], 'depois' => ['estado' => 'encerrada'],
        ], $linha);
    }

    /**
     * The same change, and nobody says who made it:
     *
     *     from a page                      desconhecido: a mistake in our code,
     *                                      that must not look like something normal
     *     from a command without --autor   sistema, and which command
     *     what runs by itself every day    sistema
     *
     * With an author, a command says "usuario", as a page does.
     */
    public function testWhenNobodySaysWho(): void
    {
        $registro = $this->s->registro;
        $nome = fn(string $novo, Quem $quem) => $registro->mudanca(Assunto::CAMPANHA, $this->campanha, $quem,
            fn() => $this->banco->executar('UPDATE voluntario_campanha SET nome = ? WHERE campanha_id = ?', [$novo, $this->campanha]));

        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', null);
        $nome('Um', Quem::sistema());
        $registro->comando('cadastro-base');
        try {
            $nome('Dois', Quem::usuario(null));
            $nome('Três', Quem::usuario($this->rosaId()));
            $nome('Quatro', Quem::pessoa());
        } finally {
            $registro->comando(null);
        }
        $nome('Cinco', Quem::usuario(null));

        $this->assertSame([
            ['desconhecido', null, null],
            ['sistema', null, null],
            ['sistema', null, 'cadastro-base'],
            ['usuario', $this->rosaId(), 'cadastro-base'],
            ['pessoa', null, 'cadastro-base'],
            ['desconhecido', null, null],
        ], array_map(static fn(array $l) => [$l['quem'], $l['autor_id'] === null ? null : (int) $l['autor_id'], $l['comando']], $this->novas()));
    }

    /** One change of each kind of setting. Every one leaves one row, that says which one it was, in codes people know. */
    public function testEverySetting(): void
    {
        [$s, $rosa, $programa] = [$this->s, $this->rosaId(), 'ZZEXEMPLO'];
        $catalogo = $s->cadastros->salvar('atividade_catalogo', $programa, 'zz-nova', ['nome' => 'Nova'], null);
        $this->lidas();
        $casos = [
            'campanha.mudar exemplo-2099: abre_em, fecha_em' => fn() => $s->rodadas->salvarCampanha($programa, 'exemplo-2099', (string) $s->campanhas->ler($this->campanha)['nome'], '2099-01-09 08:00:00', '2099-01-30 23:59:59', $rosa),
            'campanha.mudar exemplo-2099: publico' => fn() => $s->campanhas->definirPublico($this->campanha, Publico::FORMADOS, $this->rosa),
            'rodada.mudar exemplo-2099/presencial: estado' => fn() => $s->campanhas->mudarEstadoDaRodada($this->rodada, 'encerrada', $rosa),
            'rodada.criar exemplo-2099/outra: aprovacoes_necessarias, conclusao, estado, fim, inicio, nome, ordem' => fn() => $s->rodadas->salvarRodada($this->campanha, 'outra', ['nome' => 'Outra', 'conclusao' => 'presenca', 'inicio' => '2099-04-01', 'fim' => '2099-04-02'], $rosa),
            'atividade.criar exemplo-2099/presencial/zz-nova: avalia_equipes, mostrar_ao_voluntario, ordem' => fn() => $s->rodadas->salvarAtividade($this->rodada, $catalogo, [], $rosa),
            'item.mudar exemplo-2099/presencial/camiseta: prazo' => fn() => $s->itens->salvar($this->rodada, 'camiseta', ['prazo' => '2099-02-21 23:59:59'] + $this->itemComoEsta('camiseta'), $rosa),
            'email.mudar lembrete: assunto' => fn() => $s->modelos->salvar($programa, 'lembrete', 'Outro assunto: {campanha}', (string) $this->banco->valor("SELECT corpo FROM voluntario_email_modelo WHERE programa_id = 'ZZEXEMPLO' AND codigo = 'lembrete'"), $rosa),
            'remetente.mudar ZZEXEMPLO: responder_a' => fn() => $s->modelos->salvarRemetente($programa, (string) $s->modelos->remetente($programa)['nome'], 'rh2@exemplo.invalid', $rosa),
            'programa.mudar ZZEXEMPLO: contas_confirmadas_desde' => fn() => $this->programaComData('2099-01-05'),
            'retencao.criar mensagens: dias' => fn() => $s->retencao->definir('mensagens', 90, $rosa),
            'retencao.mudar mensagens: dias' => fn() => $s->retencao->definir('mensagens', 91, $rosa),
            'cargo.criar zz-cargo: ativo, nome, ordem' => fn() => $s->cadastros->salvar('cargo', $programa, 'zz-cargo', ['nome' => 'Cargo'], $rosa),
        ];
        foreach ($casos as $esperado => $mudar) {
            $mudar();
            $this->assertSame([$esperado], $this->resumo());
            // The same again changes nothing, and nothing is written.
            $mudar();
            $this->assertSame([], $this->resumo(), "Again: $esperado");
        }
        $this->assertSame(count($casos), $this->quantas('voluntario_registro', "autor_id = $rosa"), 'All of them by Rosa.');
    }

    /** @return array<string, mixed> what salvar() needs to leave the item as it is */
    private function itemComoEsta(string $codigo): array
    {
        $exemplo = self::exemplo('inscricao.json');
        foreach ($exemplo['campanhas'][0]['rodadas'][0]['itens'] as $i) {
            if ($i['codigo'] === $codigo) {
                return array_diff_key($i, ['codigo' => 0]);
            }
        }
        $this->fail("No item $codigo in the example.");
    }

    private function programaComData(string $desde): void
    {
        $exemplo = self::exemplo('inscricao.json')['cadastro'];
        $this->s->programas->configurar('ZZEXEMPLO', $exemplo['privacidade'], $desde, $this->rosaId(), $exemplo['regras'] ?? null, $exemplo['foto'] ?? null);
    }

    /** A form: each new version of its questions, and which one people see. Not the questions, which each version keeps. */
    public function testAForm(): void
    {
        $secoes = static fn(string $enunciado): array => [['titulo' => 'S', 'perguntas' => [['codigo' => 'a', 'tipo' => 'texto_curto', 'enunciado' => $enunciado]]]];
        $versao = $this->s->formularios->salvar('ZZEXEMPLO', 'zz-form', 'F', $secoes('Uma?'), $this->rosaId());
        $this->s->formularios->publicar($versao, $this->rosaId());
        $this->s->formularios->salvar('ZZEXEMPLO', 'zz-form', 'F', $secoes('Outra?'), $this->rosaId());

        $linhas = $this->novas();
        $this->assertSame([
            ['formulario.criar', ['conteudo', 'nome', 'ultima_versao']],
            ['formulario.mudar', ['versao_publicada']],
            ['formulario.mudar', ['conteudo', 'ultima_versao']],
        ], array_map(static fn(array $l) => [$l['acao'], array_keys($l['campos'])], $linhas));
        $this->assertStringNotContainsString('Uma?', json_encode($linhas));
    }

    /** Ana becomes a leader, and then is not one any more. Both days are there, with who did it: the table of leaders only has who is one now. */
    public function testLeadersComeAndGo(): void
    {
        $ana = $this->novata('Ana Teste');
        $atividade = (int) array_key_first(array_column($this->s->rodadas->atividades($this->rodada), null, 'atividade_id'));
        $antes = $this->s->rodadas->lideres($atividade);
        $this->lidas();
        $this->s->rodadas->definirLideres($atividade, [...$antes, $ana], $this->rosaId());
        $this->s->rodadas->definirLideres($atividade, $antes, $this->rosaId());

        $linhas = $this->novas();
        $this->assertSame(['lider.criar', 'lider.apagar'], array_column($linhas, 'acao'));
        foreach ($linhas as $l) {
            $this->assertStringStartsWith('exemplo-2099/presencial/', $l['alvo']);
            $this->assertSame([$ana, $this->rosaId()], [(int) $l['pessoa_id'], (int) $l['autor_id']]);
        }
    }

    /** Rosa opens the campaign to Ana, who is not in its audience, and then takes that back. The reason is about Ana, so it is not here. */
    public function testAnExceptionThatWasTakenBack(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->lidas();
        $this->s->campanhas->abrirExcecao($this->campanha, $ana, 'Pediu por telefone', $this->rosa);
        $this->s->campanhas->tirarExcecao($this->campanha, $ana, $this->rosa);

        $linhas = $this->novas();
        $this->assertSame(['excecao.criar', 'excecao.apagar'], array_column($linhas, 'acao'));
        $this->assertSame([['motivo' => 'entrou'], ['motivo' => 'saiu']], array_column($linhas, 'campos'));
        $this->assertSame([$ana, $ana], array_map('intval', array_column($linhas, 'pessoa_id')));
        $this->assertStringNotContainsString('Pediu', json_encode($linhas));
    }

    /** HR marks that Ana's document was sent. That it has an address is written, and not the address: whoever has it can open her document. */
    public function testADocumentsAddressIsNotWritten(): void
    {
        $candidatura = $this->selecionada('Ana Teste');
        $item = (int) $this->banco->valor("SELECT item_id FROM voluntario_item WHERE rodada_id = ? AND tipo = 'documento'", [$this->rodada]);
        $this->lidas();
        $this->s->itens->documento($item, $candidatura, 'enviado', 'https://assina.invalid/segredo123', null, $this->rosaId());

        [$linha] = $this->novas();
        $this->assertSame(['endereco' => 'entrou', 'estado' => 'entrou'], $linha['campos']);
        $this->assertSame(['estado' => 'enviado'], $linha['depois']);
        $this->assertSame($this->pessoaDe($candidatura), (int) $linha['pessoa_id']);
    }

    private function pessoaDe(int $candidaturaId): int
    {
        return (int) $this->banco->valor('SELECT i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
    }

    /**
     * Ana changes her phone, and then saves the same phone again.
     *
     *     written        who (Ana), when, and "telefone: mudou"
     *     never          the phone, before or after
     */
    public function testOfAPersonOnlyWhichFields(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->salvarCartao($ana, 'contato', ['telefone' => '(21) 98888-7777']);
        $this->lidas();
        $this->salvarCartao($ana, 'contato', ['telefone' => '(21) 96666-5555']);
        $this->salvarCartao($ana, 'contato', ['telefone' => '(21) 96666-5555']);

        $linhas = $this->novas();
        $this->assertCount(1, $linhas);
        $this->assertSame(['pessoa', null, 'pessoa.mudar', $ana], [$linhas[0]['quem'], $linhas[0]['autor_id'], $linhas[0]['acao'], (int) $linhas[0]['pessoa_id']]);
        $this->assertSame([['telefone' => 'mudou'], null, null], [$linhas[0]['campos'], $linhas[0]['antes'], $linhas[0]['depois']]);
    }

    /** The areas in her own words are kept like the company: that they came, changed and went, and never which. */
    public function testTheAreasInHerOwnWords(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->pedirParaSer($ana);
        $this->salvarCartao($ana, 'trabalho', ['empresa' => null, 'outras_areas' => null]);
        $this->lidas();
        foreach (['Solda', 'Solda, pintura', null] as $areas) {
            $this->salvarCartao($ana, 'trabalho', ['empresa' => $areas === null ? null : "Oficina $areas", 'outras_areas' => $areas]);
        }
        $linhas = $this->novas();
        $this->assertSame(array_map(static fn(string $o) => ['empresa' => $o, 'outras_areas' => $o], ['entrou', 'mudou', 'saiu']), array_column($linhas, 'campos'));
        $this->assertSame([null, null, null], array_column($linhas, 'depois'));
        $this->assertSame([null, null, null], array_column($linhas, 'antes'));
    }

    /**
     * Ana does everything a person can: asks to volunteer with a CPF, signs
     * up, sends a photo, answers about food. HR checks who she is. Nothing
     * she told us is anywhere in the table.
     */
    public function testNothingAPersonToldUsIsEverThere(): void
    {
        $ana = $this->novata('Ana Teste');
        $cpf = self::cpf('123123123');
        $this->pedirParaSer($ana, ['identificacao' => ['cpf' => $cpf]], 'Gosto de motores');
        $this->s->fotos->salvar($ana, FotoTeste::lisa(300, 300));
        $id = $this->comTudo('Bia Teste', '231231231');
        $this->s->cpf->conferirIdentidade($id, 'gov.br', $this->rosaId());

        $campos = array_merge(...array_column(array_filter($this->novas(), static fn(array $l) => (int) $l['pessoa_id'] === $ana), 'campos'));
        foreach (['cpf', 'telefone', 'formacao', 'pedido', 'motivacao', 'foto'] as $campo) {
            $this->assertArrayHasKey($campo, $campos);
        }
        $tudo = json_encode($this->banco->linhas('SELECT alvo, campos, antes, depois FROM voluntario_registro'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([$cpf, self::cpf('231231231'), substr($cpf, 0, 9), '91111', 'exemplo.invalid", "p', 'p231231231', 'Ana Teste', 'Bia', 'Gosto de motores', 'Universidade Exemplo', 'Equipe Inventada', 'segredo', 'guardado'] as $dela) {
            $this->assertStringNotContainsString($dela, $tudo);
        }
        foreach ($this->banco->coluna('SELECT cpf_indice FROM pessoa_documento UNION SELECT codigo FROM pessoa_foto UNION SELECT token_hash FROM pessoa_link') as $codigo) {
            $this->assertStringNotContainsString($codigo, $tudo);
        }
    }

    /**
     * HR changes the photo Ana sent. The record says that her photo changed,
     * and that it was Rosa. It never has the picture, the code that is its
     * address, nor the reason: that one is beside the photo, for Ana to read.
     */
    public function testHrChangesAPhoto(): void
    {
        $ana = $this->pronta('Ana Teste');
        $this->carregar(['programa' => 'ZZEXEMPLO', 'cadastro' => ['privacidade' => 'privacidade', 'foto' => 'opcional']]);
        $antes = $this->s->fotos->salvar($ana, FotoTeste::lisa(300, 300))['codigo'];
        $rh = $this->usuarioCom('rh-da-foto', 'volunteer_hr', ScopeNode::programa('ZZEXEMPLO'));
        $this->lidas();
        $this->s->fotos->trocar($ana, FotoTeste::lisa(300, 300), 'Estava escura', $antes, $rh, 'ZZEXEMPLO');

        $linhas = $this->novas();
        $this->assertSame([['foto' => 'mudou']], array_column($linhas, 'campos'));
        $this->assertSame([$ana, 'usuario', $rh->getUserId(), null, null], [(int) $linhas[0]['pessoa_id'], $linhas[0]['quem'], (int) $linhas[0]['autor_id'], $linhas[0]['antes'], $linhas[0]['depois']]);
        foreach ([$antes, $this->s->fotos->ler($ana)['codigo'], 'escura'] as $nunca) {
            $this->assertStringNotContainsString($nunca, (string) json_encode($linhas));
        }
    }

    /** Ana sends her sign-up again, first as it was and then with fewer days. The second time, the record says that the days changed, and not which. */
    public function testASignUpSentAgain(): void
    {
        $ana = $this->novata('Ana Teste');
        $this->inscrever($ana);
        $this->lidas();
        $this->clock->moveTo('2099-01-11 10:00:00');
        $this->inscrever($ana);
        $this->clock->moveTo('2099-01-12 10:00:00');
        $this->inscrever($ana, ['quando' => ['periodos' => [['inicio' => '2099-03-21 00:00', 'fim' => '2099-03-21 12:00']]]]);

        $linhas = $this->novas();
        $this->assertSame([['inscricoes'], ['dias', 'inscricoes']], array_map(static fn(array $l) => array_keys($l['campos']), $linhas));
        $this->assertSame([null, null], array_column($linhas, 'depois'));
    }

    /** What is sent again after the sign-up is a change too, even when it is only an answer. */
    public function testAnswersSentLater(): void
    {
        $candidatura = $this->selecionada('Ana Teste');
        $item = $this->item('alimentacao');
        $this->clock->moveTo('2099-02-01 10:00:00');
        $responder = fn(string $valor) => $this->s->itens->responder($item, $candidatura, $this->s->itens->formulario($item, $candidatura)['versao_id'], ['restricao' => ['valor' => [$valor], 'consentimento' => true]]);
        $this->lidas();
        $responder('gluten');
        $this->clock->moveTo('2099-02-02 10:00:00');
        $responder('lactose');

        $linhas = $this->novas();
        $this->assertSame([['itens' => 'entrou'], ['itens' => 'mudou']], array_column($linhas, 'campos'));
        $this->assertStringNotContainsStringIgnoringCase('gluten', json_encode($linhas));
    }

    /** The person's copy of their data tells every change in words. A new field without words would break the copy, on the day somebody asks for theirs. */
    public function testEveryFieldHasWords(): void
    {
        $palavras = (new \ReflectionClassConstant(ExportacaoPessoa::class, 'CAMPOS'))->getValue();
        $retrato = (new \ReflectionMethod(Registro::class, 'retrato'))->invoke($this->s->registro, [$this->comTudo('Bia Teste', '231231231')]);
        $campos = array_keys($retrato + Assunto::ITEM_PESSOA->campos() + Assunto::EXCECAO->campos() + Assunto::LIDER->campos() + Assunto::PRESENCA->campos());
        $this->assertEqualsCanonicalizing($campos, array_keys($palavras));
    }

    /** What failed did not happen, and a simulation did not either. */
    public function testWhatWasUndoneLeavesNoRow(): void
    {
        $this->recusa(Recusado::ESTADO, fn() => $this->s->registro->mudanca(Assunto::CAMPANHA, $this->campanha, Quem::sistema(), function (): void {
            $this->banco->executar("UPDATE voluntario_campanha SET nome = 'Outro' WHERE campanha_id = ?", [$this->campanha]);
            throw new Recusado(Recusado::ESTADO, 'Não dá.');
        }));
        $this->assertSame([], $this->novas());
        $this->s->retencao->definir('mensagens', 1, null);
        $this->lidas();
        $this->s->retencao->aplicar(false);
        $this->assertSame([], $this->novas());
    }

    /** Asked to change the campaign, a service calls another one that also changes it. It is one change, by whoever asked. */
    public function testOneInsideAnotherIsOneRow(): void
    {
        $this->s->registro->mudanca(Assunto::CAMPANHA, $this->campanha, Quem::usuario($this->rosaId()), function (): void {
            $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', null);
            $this->s->campanhas->gravarPublico($this->campanha, Publico::FORMADOS, null);
        });
        $linhas = $this->novas();
        $this->assertCount(1, $linhas);
        $this->assertSame([['estado', 'publico'], $this->rosaId()], [array_keys($linhas[0]['campos']), (int) $linhas[0]['autor_id']]);
    }

    /**
     * Rosa loads a file with the command, twice.
     *
     *     1st    a row for the file (its fingerprint), and one for each thing
     *            it changed, pointing at that row
     *     2nd    only the row for the file: she did load it, and nothing changed
     *
     * Trying it out, without --gravar, writes nothing.
     */
    public function testAFile(): void
    {
        $dados = self::exemplo('cadastro-base.json');
        $dados['cargos'][0]['nome'] = 'Nome novo';
        $arquivo = (string) tempnam(sys_get_temp_dir(), 'cadastro');
        try {
            file_put_contents($arquivo, json_encode($dados));
            $carregar = fn(string ...$mais): int => (new CadastroBaseComando($this->s, static fn() => null))->rodar(["--arquivo=$arquivo", '--autor=' . $this->rosa->getUsername(), ...$mais]);
            $this->assertSame(Comando::OK, $carregar());
            $this->assertSame([], $this->novas());

            $this->assertSame(Comando::OK, $carregar('--gravar'));
            $linhas = $this->novas();
            $this->assertSame(['arquivo.carregar', 'cargo.mudar'], array_column($linhas, 'acao'));
            $this->assertSame(['sha256' => hash_file('sha256', $arquivo)], $linhas[0]['depois']);
            $this->assertSame($linhas[0]['registro_id'], $linhas[1]['dentro_de_id']);
            $this->assertSame(['Nome novo', 'cadastro-base', $this->rosaId()], [$linhas[1]['depois']['nome'], $linhas[1]['comando'], (int) $linhas[1]['autor_id']]);

            $this->assertSame(Comando::OK, $carregar('--gravar'));
            $this->assertSame(['arquivo.carregar'], array_column($this->novas(), 'acao'));
        } finally {
            unlink($arquivo);
        }
        // The command is over: the next change is not its.
        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', $this->rosaId());
        $this->assertSame([[null, null]], array_map(static fn(array $l) => [$l['comando'], $l['dentro_de_id']], $this->novas()));
    }

    /** Nobody corrects the past, not even by mistake: MySQL itself refuses. */
    public function testARowNeverChanges(): void
    {
        $this->s->campanhas->mudarEstado($this->campanha, 'encerrada', $this->rosaId());
        $this->recusa(Recusado::BANCO, fn() => $this->banco->executar('UPDATE voluntario_registro SET autor_id = NULL WHERE registro_id > ?', [$this->ate]));
        $this->assertSame($this->rosaId(), (int) $this->novas()[0]['autor_id']);
    }

    /**
     * What goes, and what stays:
     *
     *     Ana asks to be erased       her rows go with her
     *     the period SAE sets ends    rows about people go; settings stay,
     *                                 and so does that it was cleaned
     *     Rosa's login is deleted     the row stays, "somebody of the staff"
     */
    public function testWhatGoesAndWhatStays(): void
    {
        [$ana, $bia] = [$this->novata('Ana Teste'), $this->novata('Bia Teste')];
        $this->s->retencao->definir('registro', 30, $this->rosaId());
        $this->banco->executar('DELETE FROM pessoa WHERE pessoa_id = ?', [$ana]);
        $this->assertSame([[$bia, 'pessoa.criar'], [0, 'retencao.criar']], array_map(static fn(array $l) => [(int) $l['pessoa_id'], $l['acao']], $this->novas()));

        $antes = $this->quantas('voluntario_registro', 'pessoa_id IS NULL');
        $this->clock->moveTo('2099-02-20 10:00:00');
        $this->assertSame(1, $this->s->retencao->aplicar(true)['registro']['linhas']);
        $this->assertSame(0, $this->quantas('voluntario_registro', 'pessoa_id IS NOT NULL'));
        $this->assertSame($antes + 1, $this->quantas('voluntario_registro', 'pessoa_id IS NULL'));
        [$limpeza] = $this->novas();
        $this->assertSame(['retencao.aplicar', 'registro', 'sistema', ['linhas' => 1]], [$limpeza['acao'], $limpeza['alvo'], $limpeza['quem'], $limpeza['depois']]);
    }

    /** Two records of the same person joined, then told apart. The record of each says so, and the copy Ana gets says only that her two became one. */
    public function testJoinedRecords(): void
    {
        [$ana, $repetida] = [$this->pessoa('Ana Teste'), $this->pessoa('Ana Teste')];
        $this->s->pessoas->apontarDuplicata($ana, $repetida, ['nome']);
        [$codigoAna, $codigoOutra] = array_map(fn(int $id) => (string) $this->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$id]), [$ana, $repetida]);
        $par = (int) $this->banco->valor('SELECT duplicata_id FROM pessoa_duplicata WHERE ? IN (pessoa_a_id, pessoa_b_id)', [$ana]);
        $this->lidas();
        $this->s->duplicatas->decidir([['par' => $par, 'decisao' => Duplicatas::MESMA, 'fica' => $codigoAna]], $this->rosa, true);
        $linhas = array_values(array_filter($this->novas(), static fn(array $l) => $l['acao'] !== 'pessoa.mudar'));
        $this->assertSame([['pessoa.unir', $codigoAna, $repetida]], array_map(static fn(array $l) => [$l['acao'], $l['alvo'], (int) $l['pessoa_id']], $linhas));
        $this->assertContains('Dois cadastros seus viraram um', array_column($this->s->exportacao->montar($ana, $this->rosa, 'LGPD-1')['Mudanças no seu cadastro'], 'O quê'));

        $this->lidas();
        $this->s->duplicatas->separar($codigoOutra, $this->rosa);
        $this->assertContains('pessoa.separar', array_column($this->novas(), 'acao'));
        foreach ([$ana, $repetida] as $uma) {
            $this->assertArrayNotHasKey('Mudanças no seu cadastro', $this->s->exportacao->montar($uma, $this->rosa, 'LGPD-1'), 'It was a mistake: the other one is somebody else, and neither hears of it.');
        }
    }
}
