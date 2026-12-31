<?php
declare(strict_types=1);

namespace Baja\Voluntario\Importacao;

use Baja\Certificado\Nome;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Gravacao;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Registro\Quem;
use Baja\Voluntario\Datas;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Historico;
use Baja\Voluntario\Papel;
use Baja\Voluntario\Servicos;
use Throwable;

/**
 * Brings one spreadsheet into the system (BAJAAPP-119). The mapping file says
 * what each column is; nothing about any spreadsheet is in the code. Its
 * format is in docs/voluntarios.md, "Imports".
 *
 * WHO IS THIS ROW ABOUT? By CPF, then e-mail, then forum username. Never by
 * name: the same name only adds the two people to the list of possible
 * duplicates. When the signs disagree (the CPF is of somebody with another
 * name), or there is only a name, the row is PENDING: nothing of it is
 * written until a person decides. The username is the weakest sign, typed by
 * hand ("não tenho" is typed by many), so it is enough only when the row says
 * nothing that disagrees.
 *
 * AN E-MAIL ADDRESS IS HOW PEOPLE LOG IN, so nobody who was already there
 * gets a new one from a spreadsheet alone. The rest of the row goes in, and
 * the address waits for a decision (E_MAIL_A_CONFERIR).
 *
 * SAFE TO REPEAT. What is already in the system is not written again, and a
 * value that is there is never replaced: if the spreadsheet says something
 * else, the row gets a warning (aviso).
 *
 * EVERYBODY GETS A REGISTRATION as a volunteer of the program: approved for
 * whoever has worked or has a rank, waiting for HR for the others
 * (RegistroCadastro::completarImportados). "Comitê" in the column of the rank
 * is not one: the mapping says which rank to suggest, and HR decides.
 *
 * A DRY RUN IS THE SAME CODE, inside a transaction that is undone at the end.
 * So what it counts is what the real run does.
 *
 * One bad row does not stop the others: it is undone alone and listed. A code
 * nobody explained does stop everything (Relatorio::bloqueado), except an area
 * of expertise: people write their own, and it goes to pessoa.outras_areas.
 */
final class Importador
{
    private const TRAVA = 'voluntarios-importar';

    /** What people type when they have no forum account. */
    private const SEM_USUARIO = ['nao', 'nao tenho', 'nao possuo', 'nao sei', 'nao lembro', 'nao me lembro', 'nenhum', 'nenhuma', 'sem', 'sem usuario', 'n/a', 'na', 'x'];

    /** The columns, ids and dates of the mapping, checked once, before any row. */
    private array $plano;
    private string $programa;
    private string $tipo;

    /** @var array<string, int> of the row being read */
    private array $gravados = [];
    /** @var list<array> what to say about the row being read, once it is known whether it stays */
    private array $notas = [];
    /** @var array<string, int> row key => the person that row is about */
    private array $pessoaDaLinha = [];
    /** @var array<int, string> person created by this run => the key of their row */
    private array $criadas = [];
    /** @var array<int, int> person whose row says "Comitê" => the rank to suggest to HR */
    private array $sugestoes = [];
    private int $linha = 0;
    private Relatorio $relatorio;

    /**
     * @param array<string, mixed>  $mapa     the mapping file
     * @param array<string, string> $decisoes row key => "nova", "ignorar", a person's code, or the key of the row that person is in
     */
    public function __construct(private Servicos $s, private array $mapa, private Tabela $tabela, private array $decisoes = [])
    {
        Json::bloco($mapa, 'mapa', ['tipo', 'programa', 'pessoa'], [
            'cabecalhos', 'ignorar_se', 'codigos', 'cargo', 'formacao', 'areas', 'vinculos', 'participacoes',
            'historico', 'resultados', 'candidatura', 'comite',
        ]);
        $this->programa = (string) $mapa['programa'];
        $this->tipo = (string) $mapa['tipo'];
        if ($this->s->banco->valor('SELECT 1 FROM programa WHERE programa_id = ?', [$this->programa]) === null) {
            throw new Recusado(Recusado::NAO_EXISTE, "Não existe o programa {$this->programa}.");
        }
        $this->plano = $this->preparar();
    }

    public function importar(bool $gravar, ?int $autorId): Relatorio
    {
        $banco = $this->s->banco;
        $this->relatorio = new Relatorio();
        $this->pessoaDaLinha = $this->criadas = $this->sugestoes = [];
        $chaves = [];
        foreach ($this->tabela->linhas as $celulas) {
            $chaves[$this->chave($celulas)] = true;
        }
        if (array_diff_key($this->decisoes, $chaves) !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Há decisões para linhas que não estão nesta planilha, ou que mudaram desde então: gere os detalhes de novo.');
        }
        if ((int) $banco->valor('SELECT GET_LOCK(?, 0)', [self::TRAVA]) !== 1) {
            throw new Recusado(Recusado::EM_USO, 'Outra importação está rodando. Tente de novo quando ela terminar.');
        }
        try {
            $banco->con->beginTransaction();
            try {
                $importacaoId = $banco->inserir('voluntario_importacao', [
                    'tipo' => $this->tipo, 'arquivo_sha256' => $this->tabela->sha256,
                    'mapa_sha256' => hash('sha256', json_encode($this->mapa, JSON_THROW_ON_ERROR)),
                    'linhas' => count($this->tabela->linhas), 'importadas' => 0, 'pendentes' => 0,
                    'autor_id' => $autorId, 'criado_em' => $this->s->relogio->now()->format('Y-m-d H:i:s'),
                ]);
                foreach ($this->tabela->linhas as $numero => $celulas) {
                    $this->umaLinha($numero, $celulas, $importacaoId, $autorId);
                }
                $r = $this->relatorio;
                $cadastros = $this->s->registroCadastro->completarImportados($this->programa, array_values($this->pessoaDaLinha), $autorId, $this->sugestoes);
                $r->somar(['cadastros aprovados' => $cadastros['aprovados'], 'cadastros em análise' => $cadastros['em_analise'], 'cargos sugeridos ao RH' => $cadastros['sugeridos']]);
                $r->gravou = $gravar && !$r->bloqueado() && $r->gravados() > 0;
                if ($r->gravou) {
                    $banco->executar('UPDATE voluntario_importacao SET importadas = ?, pendentes = ? WHERE importacao_id = ?', [
                        count($r->linhas(Relatorio::NOVA)) + count($r->linhas(Relatorio::CONHECIDA)), count($r->linhas(Relatorio::PENDENTE)), $importacaoId,
                    ]);
                    $banco->con->commit();
                } else {
                    $banco->con->rollBack();
                }
            } catch (Throwable $e) {
                $banco->con->rollBack();
                throw $e;
            }
        } finally {
            $banco->valor('SELECT RELEASE_LOCK(?)', [self::TRAVA]);
        }
        return $this->relatorio;
    }

    /** @param list<string> $celulas */
    private function umaLinha(int $numero, #[\SensitiveParameter] array $celulas, int $importacaoId, ?int $autorId): void
    {
        if (implode('', $celulas) === '') {
            return;
        }
        $this->linha = $numero;
        $this->gravados = $this->notas = [];
        $chave = $this->chave($celulas);
        $nome = $this->celula($celulas, $this->plano['pessoa']['nome']);
        $con = $this->s->banco->con;
        $pessoaId = null;
        $con->exec('SAVEPOINT linha');
        try {
            if ($this->foraDoEscopo($celulas)) {
                $this->ignorar();
            } else {
                $this->identificar($celulas, $chave, $nome, $importacaoId, $autorId, function (int $id) use (&$pessoaId, $chave, $celulas, $importacaoId, $autorId): void {
                    $this->pessoaDaLinha[$chave] = $pessoaId = $id;
                    $this->gravarFicha($id, $celulas, $autorId);
                    $this->gravarHistorico($id, $celulas, $importacaoId, $autorId);
                    $this->gravarCandidatura($id, $celulas, $autorId);
                });
            }
            $con->exec('RELEASE SAVEPOINT linha');
            $this->relatorio->somar($this->gravados);
        } catch (Recusado $e) {
            $con->exec('ROLLBACK TO SAVEPOINT linha');
            // The row did not happen: not counted, and nobody can be told to look at a person who does not exist. An unknown code still has to be explained.
            unset($this->pessoaDaLinha[$chave], $this->criadas[$pessoaId ?? 0], $this->sugestoes[$pessoaId ?? 0]);
            $this->notas = array_filter($this->notas, static fn(array $n) => $n[0] === Relatorio::DESCONHECIDO);
            $this->relatorio->anotar(Relatorio::ERRO, $numero, $e->getMessage(), $chave, $nome);
        }
        foreach ($this->notas as [$tipo, $detalhe, $codigos]) {
            $this->relatorio->anotar($tipo, $numero, $detalhe, $chave, $nome, $codigos);
        }
    }

    /**
     * Finds or creates the person, unless the row is pending or ignored.
     *
     * @param callable(int): void $gravarOResto what else the row says about them. All of it is one row in the record of every change
     */
    private function identificar(#[\SensitiveParameter] array $celulas, string $chave, #[\SensitiveParameter] string $nome, int $importacaoId, ?int $autorId, callable $gravarOResto): void
    {
        $pessoas = $this->s->pessoas;
        $dados = $this->dadosDaPessoa($celulas);
        if ($nome === '') {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'A linha não tem nome.');
        }

        $cpf = null;
        $textoCpf = $this->celula($celulas, $this->plano['cpf']);
        if ($textoCpf !== '' && ($cpf = CofreCpf::normalizar($textoCpf)) === null) {
            $this->aviso('CPF inválido: não foi importado.');
        }
        $emails = [];
        foreach ($this->plano['emails'] as $coluna) {
            $texto = $this->celula($celulas, $coluna);
            if ($texto !== '' && ($email = Pessoas::email($texto)) !== null) {
                $emails[$email] = $email;
            } elseif ($texto !== '') {
                $this->aviso('E-mail inválido: não foi importado.');
            }
        }

        $decisao = $this->decisoes[$chave] ?? '';
        if ($decisao === 'ignorar') {
            $this->ignorar();
            return;
        }
        // The row's key belongs to the person a "nova" decision created: that is how a second run finds them again.
        $chaveCompleta = hash('sha256', $this->tipo . "\n" . $chave);
        $decidida = in_array($decisao, ['', 'nova'], true) ? null : $this->pessoaDaLinha[$decisao] ?? $pessoas->porCodigo($decisao)
            ?? throw new Recusado(Recusado::NAO_EXISTE, 'A decisão aponta para uma pessoa que não existe, ou para uma linha que vem depois desta ou não foi importada.');
        $pessoaId = $pessoas->porChaveImportacao($chaveCompleta) ?? $decidida;
        $parecidas = [];
        if ($pessoaId === null) {
            $achado = $this->procurar($cpf, $emails, (string) ($dados['usuario_forum'] ?? ''), $nome);
            if (is_string($achado) && $decisao === '') {
                $this->anotar(Relatorio::PENDENTE, $achado, $this->codigos($this->candidatos));
                return;
            }
            if (is_int($achado)) {
                $pessoaId = $achado;
                if ($decisao === 'nova') {
                    $this->aviso('A decisão "nova" não foi usada: o CPF, o e-mail ou o usuário do fórum já identificam esta pessoa.', $this->codigos([$achado]));
                }
            } elseif ($decisao === '') {
                $parecidas = array_unique([...$pessoas->comNome($nome), ...$this->candidatos]);
            }
        }

        $nova = $pessoaId === null;
        $aceitarEmails = $nova || $pessoaId === $decidida;
        $this->s->registro->pessoa($pessoaId, Quem::usuario($autorId), function () use ($pessoas, $nova, $aceitarEmails, $pessoaId, $dados, $importacaoId, $decisao, $chaveCompleta, $chave, $parecidas, $emails, $cpf, $gravarOResto): int {
            if ($nova) {
                $pessoaId = $pessoas->criar($dados, 'importacao', $importacaoId, $decisao === 'nova' ? $chaveCompleta : null);
                $this->criadas[$pessoaId] = $chave;
                $this->contar('pessoas');
                foreach ($parecidas as $outraId) {
                    if ($pessoas->apontarDuplicata($pessoaId, $outraId, [in_array($outraId, $this->candidatos, true) ? 'usuario_forum' : 'nome'])) {
                        $this->contar('possíveis duplicatas');
                        $this->aviso('Pode ser a mesma pessoa que outra já cadastrada.', $this->codigos([$pessoaId, $outraId]));
                    }
                }
            } else {
                $mudanca = $pessoas->completar($pessoaId, $dados);
                $this->contar('campos preenchidos', count($mudanca['preenchidos']));
                if ($mudanca['diferentes'] !== []) {
                    $this->aviso('O cadastro já tem outro valor, que foi mantido: ' . implode(', ', $mudanca['diferentes']) . '.', $this->codigos([$pessoaId]));
                }
            }
            $this->anotar($nova ? Relatorio::NOVA : Relatorio::CONHECIDA);

            foreach ($emails as $email) {
                if ($aceitarEmails) {
                    $this->contar('e-mails', (int) $pessoas->adicionarEmail($pessoaId, $email));
                } elseif (!in_array($pessoaId, $pessoas->porEmail($email), true)) {
                    $this->anotar(Relatorio::E_MAIL_A_CONFERIR, "O cadastro não tem este e-mail, e ele não foi importado: $email.", $this->codigos([$pessoaId]));
                }
            }
            if ($cpf !== null) {
                $donos = $this->s->cpf->buscar($cpf);
                if ($donos === [] && !$this->s->cpf->tem($pessoaId)) {
                    $this->s->cpf->guardar($pessoaId, $cpf, 'importacao');
                    $this->contar('CPFs');
                } elseif (!in_array($pessoaId, $donos, true)) {
                    $this->aviso('O CPF da linha não confere com o cadastro: não foi importado.', $this->codigos([$pessoaId]));
                }
            }
            $gravarOResto($pessoaId);
            return $pessoaId;
        });
    }

    /** @var int[] who the last procurar() was in doubt about */
    private array $candidatos = [];

    /**
     * @param string[] $emails
     * @return int|string|null the person; or why a person must decide; or null for somebody new
     */
    private function procurar(#[\SensitiveParameter] ?string $cpf, #[\SensitiveParameter] array $emails, #[\SensitiveParameter] string $usuario, #[\SensitiveParameter] string $nome): int|string|null
    {
        $pessoas = $this->s->pessoas;
        $comCpf = $cpf === null ? [] : $this->s->cpf->buscar($cpf);
        $porCpf = $comCpf[0] ?? null;
        $porEmail = array_values(array_unique(array_merge(...array_map($pessoas->porEmail(...), array_values($emails)))));
        $porUsuario = $usuario === '' ? [] : $pessoas->porUsuarioForum($usuario);
        $this->candidatos = [];

        if (count($comCpf) > 1) {
            $this->candidatos = $comCpf;
            return 'Mais de uma pessoa escreveu este CPF.';
        }
        if ($porCpf !== null) {
            if ($porEmail !== [] && !in_array($porCpf, $porEmail, true)) {
                $this->candidatos = [$porCpf, ...$porEmail];
                return 'O CPF é de uma pessoa e o e-mail é de outra.';
            }
            if ($this->temONome($porCpf, $nome)) {
                return $porCpf;
            }
            $this->candidatos = [$porCpf];
            return 'O CPF é de uma pessoa com outro nome.';
        }
        $this->candidatos = $porEmail !== [] ? $porEmail : $porUsuario;
        // With a CPF or an e-mail of their own, whoever shares only a username may be anybody.
        $soUsuario = $porEmail === [] && ($cpf !== null || $emails !== []);
        if (count($this->candidatos) > 1) {
            if ($soUsuario) {
                $this->candidatos = []; // Several people typed it, so it says nothing about any of them.
                return null;
            }
            return 'Mais de uma pessoa tem este e-mail ou usuário do fórum.';
        }
        $candidato = $this->candidatos[0] ?? null;
        if ($candidato === null) {
            return $cpf === null && $emails === [] && $usuario === '' ? 'A linha só tem o nome: um nome não identifica ninguém.' : null;
        }
        $mesmoNome = $this->temONome($candidato, $nome);
        $outroCpf = $cpf !== null && $this->s->cpf->tem($candidato);
        $outroEmail = $porEmail === [] && $emails !== [] && $pessoas->emailPrincipal($candidato) !== null;
        if ($mesmoNome && !$outroCpf && !$outroEmail) {
            $this->candidatos = [];
            return $candidato;
        }
        if ($soUsuario && !$mesmoNome) {
            return null;
        }
        if ($outroEmail && !$outroCpf) {
            return 'O nome e o usuário do fórum são os de uma pessoa que tem outro e-mail.';
        }
        return $outroCpf ? 'O e-mail ou usuário do fórum é de uma pessoa com outro CPF.' : 'O e-mail ou usuário do fórum é de uma pessoa com outro nome.';
    }

    /** Whether the row's name is one of this person's, written in another way or in part. */
    private function temONome(int $pessoaId, #[\SensitiveParameter] string $nome): bool
    {
        return array_filter($this->s->pessoas->nomes($pessoaId), static fn(string $n) => Nome::matches($nome, $n) || Tabela::chave($nome) === Tabela::chave($n)) !== [];
    }

    private function gravarFicha(int $pessoaId, #[\SensitiveParameter] array $celulas, ?int $autorId): void
    {
        $ficha = $this->s->ficha;
        if (($p = $this->plano['cargo']) !== null && ($cargo = $this->traduzir($p, $this->celula($celulas, $p['coluna']))) !== null) {
            if ($cargo['sugerir']) {
                $this->sugestoes[$pessoaId] = $cargo['cargo_id'];
            } else {
                $this->resultado('cargos', $ficha->importarCargo($pessoaId, $cargo['cargo_id'], $p['inicio'], "Importação: {$this->tipo}", $autorId), $pessoaId);
            }
        }
        foreach ($this->plano['formacao'] as $p) {
            $texto = array_map(fn(?int $c) => $this->celula($celulas, $c), array_intersect_key($p, ['curso' => 0, 'escola' => 0, 'ano' => 0]));
            if (implode('', $texto) === '') {
                continue;
            }
            $ano = preg_match('/\b(19[5-9]\d|20\d\d)\b/', $texto['ano'], $m) === 1 ? (int) $m[1] : null;
            if ($ano === null && $texto['ano'] !== '') {
                $this->aviso('Ano de formatura não reconhecido.');
            }
            $concluida = $this->lerSimOuNao($celulas, $p['concluida'], 'Formação concluída');
            $this->resultado('formações', $ficha->registrarFormacao($pessoaId, $p['nivel'], ($texto['curso'] ?? '') ?: null, ($texto['escola'] ?? '') ?: null, $ano, $concluida), $pessoaId);
        }
        if (($p = $this->plano['areas']) !== null) {
            $outras = [];
            foreach (array_filter(array_map('trim', explode($p['separador'], $this->celula($celulas, $p['coluna'])))) as $area) {
                if (!array_key_exists(Tabela::chave($area), $p['valores'])) {
                    $outras[] = $area;
                } elseif (($nome = $this->traduzir($p, $area)) !== null) {
                    $this->resultado('áreas', $ficha->adicionarArea($pessoaId, $nome), $pessoaId);
                }
            }
            $this->gravarOutrasAreas($pessoaId, $outras);
        }
        foreach ($this->plano['vinculos'] as $p) {
            $escola = $this->celula($celulas, $p['escola']) ?: null;
            $equipe = $this->celula($celulas, $p['equipe']) ?: null;
            if ($escola !== null || $equipe !== null) {
                $this->resultado('vínculos', $ficha->registrarVinculo($pessoaId, $p['tipo'], $this->programa, ['escola' => $escola, 'equipe' => $equipe], 'importacao'), $pessoaId);
            }
        }
        if (($p = $this->plano['participacoes']) !== null && ($texto = $this->celula($celulas, $p['coluna'])) !== '') {
            if (preg_match('/^\d{1,3}$/', $texto) === 1) {
                $this->contar('participações', (int) $ficha->declararParticipacoes($pessoaId, $this->programa, (int) $texto, $p['em']));
            } else {
                $this->aviso('Número de participações não reconhecido.');
            }
        }
        if (($p = $this->plano['comite']) !== null) {
            $comite = $this->codigoDaLista('comite', $this->celula($celulas, $p['comite']));
            $funcao = $this->codigoDaLista('comite_funcao', $this->celula($celulas, $p['funcao']));
            $inicio = Datas::ler($this->celula($celulas, $p['inicio'])) ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Data de início inválida.');
            $textoFim = $this->celula($celulas, $p['fim']);
            $fim = $textoFim === '' ? null : Datas::ler($textoFim) ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Data de fim inválida.');
            if ($comite !== null && $funcao !== null) {
                $this->resultado('assentos em comitês', $ficha->darAssento($pessoaId, $comite, $funcao, $inicio, $fim, $autorId), $pessoaId);
            }
        }
    }

    /**
     * The areas that are not in the list, in the person's own words. What is
     * already there stays, whoever wrote it.
     *
     * @param string[] $areas
     */
    private function gravarOutrasAreas(int $pessoaId, #[\SensitiveParameter] array $areas): void
    {
        [$texto, $coube] = OutrasAreas::juntar($areas, Pessoas::CAMPOS['outras_areas']);
        $mudanca = $this->s->pessoas->completar($pessoaId, ['outras_areas' => $texto]);
        $this->contar('outras áreas', count($mudanca['preenchidos']));
        if ($mudanca['diferentes'] !== []) {
            $this->aviso('O sistema já tem outro valor, que foi mantido: outras áreas.', $this->codigos([$pessoaId]));
        } elseif ($mudanca['preenchidos'] !== [] && !$coube) {
            $this->aviso('Outras áreas: o texto passa de ' . Pessoas::CAMPOS['outras_areas'] . ' letras, e só entrou o que coube.', $this->codigos([$pessoaId]));
        }
    }

    private function gravarHistorico(int $pessoaId, array $celulas, int $importacaoId, ?int $autorId): void
    {
        foreach ($this->plano['historico'] as $p) {
            foreach ($p['colunas'] as [$coluna, $dia]) {
                foreach ($this->atividades($this->celula($celulas, $coluna)) as $atividadeId) {
                    $this->resultado('histórico', $this->s->historico->importar($pessoaId, ['atividade_catalogo_id' => $atividadeId, 'dia' => $dia] + $p['fato'], $importacaoId, $autorId), $pessoaId);
                }
            }
        }
        foreach ($this->plano['resultados'] as $p) {
            $estado = $this->traduzir($p, $this->celula($celulas, $p['coluna']));
            if ($estado === null) {
                continue; // Empty, and the mapping gives empty no meaning: this person was not assigned to that round.
            }
            $this->resultado('histórico', $this->s->historico->importar($pessoaId, $p['fato'] + ['resultado' => $estado->value], $importacaoId, $autorId), $pessoaId);
            $this->resultado('candidaturas', $this->s->candidaturas->importar($pessoaId, $p['rodada'], $estado, $autorId)[1], $pessoaId);
        }
    }

    private function gravarCandidatura(int $pessoaId, array $celulas, ?int $autorId): void
    {
        $p = $this->plano['candidatura'];
        if ($p === null) {
            return;
        }
        $estado = $p['coluna'] === null ? $p['estado'] : $this->traduzir($p, $this->celula($celulas, $p['coluna']));
        if ($estado === null) {
            if (implode('', array_map(fn(array $c) => $this->celula($celulas, $c[0]), [...$p['disponibilidade'], ...$p['preferencias']])) !== '') {
                $this->aviso('A linha tem disponibilidade ou preferência, mas não diz o estado na rodada: não foram importadas.');
            }
            return;
        }
        [$id, $gravacao] = $this->s->candidaturas->importar($pessoaId, $p['rodada'], $estado, $autorId);
        $this->resultado('candidaturas', $gravacao, $pessoaId);
        $dias = [];
        foreach ($p['disponibilidade'] as [$coluna, $dia]) {
            $texto = $this->celula($celulas, $coluna);
            $resposta = self::simOuNao($texto);
            if ($resposta === true) {
                $dias[] = $dia;
            } elseif ($resposta === null && $texto !== '') {
                $this->aviso('Disponibilidade não reconhecida: esperava 1 ou 0.');
            }
        }
        $this->resultado('disponibilidades', $this->s->candidaturas->importarDias($id, $dias), $pessoaId);
        $ordens = [];
        foreach ($p['preferencias'] as [$coluna, $atividadeId]) {
            $texto = $this->celula($celulas, $coluna);
            if (preg_match('/^[1-9]\d?$/', $texto) === 1) {
                $ordens[$atividadeId] = (int) $texto;
            } elseif ($texto !== '') {
                $this->aviso('Preferência não reconhecida: esperava um número a partir de 1.');
            }
        }
        $this->resultado('preferências', $this->s->candidaturas->importarPreferencias($id, $ordens), $pessoaId);
    }

    /**
     * What a cell like "FIN(Ges)/DIN/SPP" means: one or more activities, one
     * after the other.
     *
     * @return int[] catalogue ids; codes nobody explained are listed instead
     */
    private function atividades(string $celula): array
    {
        $ids = [];
        // The whole cell first, for a code that has a "/" of its own; then split outside brackets.
        $partes = array_key_exists(self::codigo($celula), $this->plano['codigos']) ? [$celula] : preg_split('~/(?![^(]*\))~', $celula);
        foreach (array_filter(array_map(self::codigo(...), $partes), static fn(string $p) => $p !== '') as $codigo) {
            if (!array_key_exists($codigo, $this->plano['codigos'])) {
                $this->anotar(Relatorio::DESCONHECIDO, $codigo);
            } elseif ($this->plano['codigos'][$codigo] !== null) {
                $ids[$this->plano['codigos'][$codigo]] = $this->plano['codigos'][$codigo];
            }
        }
        return array_values($ids);
    }

    /** What the block's "valores" say about this cell, which may give an empty one a meaning; null when it is empty, is to be ignored, or is unknown (and listed). */
    private function traduzir(array $bloco, string $celula): mixed
    {
        $chave = Tabela::chave($celula);
        if ($chave === '') {
            return $bloco['valores'][''] ?? null;
        }
        if (!array_key_exists($chave, $bloco['valores'])) {
            $this->anotar(Relatorio::DESCONHECIDO, $celula);
            return null;
        }
        return $bloco['valores'][$chave];
    }

    private function codigoDaLista(string $lista, string $codigo): ?int
    {
        try {
            return $this->s->cadastros->idDoCodigo($lista, $this->programa, mb_strtolower($codigo));
        } catch (Recusado) {
            $this->anotar(Relatorio::DESCONHECIDO, "$lista: $codigo");
            return null;
        }
    }

    // ------------------------------------------------------------------
    // The mapping file, turned into columns and ids
    // ------------------------------------------------------------------

    private function preparar(): array
    {
        $m = $this->mapa;
        $col = fn(?string $nome): ?int => $nome === null ? null : $this->tabela->coluna($nome);
        $atividade = fn(string $codigo): int => $this->s->cadastros->idDoCodigo('atividade_catalogo', $this->programa, $codigo);

        $pessoa = Json::bloco($m['pessoa'], 'pessoa', ['nome'], [...array_keys(Pessoas::CAMPOS), 'cpf', 'emails']);
        $plano = [
            'cpf' => $col($pessoa['cpf'] ?? null),
            'emails' => array_map($col, $pessoa['emails'] ?? []),
            'pessoa' => array_map($col, array_intersect_key($pessoa, Pessoas::CAMPOS)),
            'ignorar_se' => null, 'cargo' => null, 'areas' => null, 'participacoes' => null, 'candidatura' => null, 'comite' => null,
            'codigos' => [], 'formacao' => [], 'vinculos' => [], 'historico' => [], 'resultados' => [],
        ];
        if ($plano['cpf'] !== null && !$this->s->cpf->disponivel()) {
            // Without it, everyone already here would be taken for someone new.
            throw new Recusado(Recusado::SEM_CHAVE, 'A planilha tem CPF, mas a chave STORAGE_ENCRYPTION_KEY falta ou não é a que gravou os CPFs do banco.');
        }
        foreach ($m['codigos'] ?? [] as $codigo => $destino) {
            $plano['codigos'][self::codigo((string) $codigo)] = $destino === null ? null : $atividade($destino);
        }
        if (isset($m['ignorar_se'])) {
            $b = Json::bloco($m['ignorar_se'], 'ignorar_se', ['coluna', 'valores']);
            $plano['ignorar_se'] = ['coluna' => $col($b['coluna']), 'valores' => array_map(Tabela::chave(...), $b['valores'])];
        }
        if (isset($m['cargo'])) {
            $b = Json::bloco($m['cargo'], 'cargo', ['coluna', 'inicio', 'valores']);
            foreach ($b['valores'] as $texto => $destino) {
                if (Papel::ehComite((string) $texto) && !is_array($destino)) {
                    throw new Recusado(Recusado::VALOR_INVALIDO, "cargo: \"$texto\" não é um cargo. Diga qual cargo sugerir ao RH: \"$texto\": {\"sugerir\": \"<código do cargo>\"}.");
                }
            }
            $plano['cargo'] = ['coluna' => $col($b['coluna']), 'inicio' => self::data($b['inicio'], 'cargo')]
                + self::valores($b['valores'], fn(string|array $v) => ['sugerir' => is_array($v), 'cargo_id' => $this->s->cadastros->idDoCodigo('cargo', $this->programa, is_array($v) ? (string) Json::bloco($v, 'cargo', ['sugerir'])['sugerir'] : $v)]);
        }
        foreach ($m['formacao'] ?? [] as $b) {
            Json::bloco($b, 'formacao', ['nivel'], ['curso', 'escola', 'ano', 'concluida']);
            $plano['formacao'][] = ['nivel' => $b['nivel']] + array_map($col, array_replace(['curso' => null, 'escola' => null, 'ano' => null, 'concluida' => null], array_diff_key($b, ['nivel' => 0])));
        }
        if (isset($m['areas'])) {
            $b = Json::bloco($m['areas'], 'areas', ['coluna', 'separador', 'valores']);
            $plano['areas'] = ['coluna' => $col($b['coluna']), 'separador' => $b['separador']] + self::valores($b['valores'], static fn(string $v) => $v);
        }
        foreach ($m['vinculos'] ?? [] as $b) {
            Json::bloco($b, 'vinculos', ['tipo'], ['escola', 'equipe']);
            $plano['vinculos'][] = ['tipo' => $this->s->cadastros->idDoCodigo('tipo_vinculo', null, $b['tipo']), 'escola' => $col($b['escola'] ?? null), 'equipe' => $col($b['equipe'] ?? null)];
        }
        if (isset($m['participacoes'])) {
            $b = Json::bloco($m['participacoes'], 'participacoes', ['coluna', 'em']);
            $plano['participacoes'] = ['coluna' => $col($b['coluna']), 'em' => self::data($b['em'], 'participacoes')];
        }
        foreach ($m['historico'] ?? [] as $b) {
            Json::bloco($b, 'historico', ['certeza', 'ano'], ['evento', 'evento_texto', 'dias', 'colunas']);
            $colunas = array_map(static fn(string $c) => [$col($c), null], $b['colunas'] ?? []);
            foreach ($b['dias'] ?? [] as $nome => $dia) {
                $colunas[] = [$col($nome), self::data($dia, 'historico')];
            }
            $plano['historico'][] = ['colunas' => $colunas, 'fato' => $this->fato($b, 'historico')];
        }
        foreach ($m['resultados'] ?? [] as $b) {
            Json::bloco($b, 'resultados', ['coluna', 'rodada', 'atividade', 'certeza', 'ano', 'valores'], ['evento', 'evento_texto']);
            $rodada = $this->rodada($b['rodada']);
            $plano['resultados'][] = [
                'coluna' => $col($b['coluna']), 'rodada' => $rodada,
                'fato' => ['atividade_catalogo_id' => $atividade($b['atividade']), 'rodada_id' => $rodada] + $this->fato($b, 'resultados'),
            ] + self::valores($b['valores'], static fn(string $v) => in_array($v, Historico::RESULTADOS, true) ? EstadoCandidatura::from($v)
                : throw new Recusado(Recusado::VALOR_INVALIDO, "resultados: não conheço o resultado \"$v\"."));
        }
        if (isset($m['candidatura'])) {
            $b = Json::bloco($m['candidatura'], 'candidatura', ['rodada'], ['estado', 'coluna', 'valores', 'disponibilidade', 'preferencias']);
            if (isset($b['estado']) === isset($b['coluna'], $b['valores'])) {
                throw new Recusado(Recusado::VALOR_INVALIDO, 'candidatura: use "estado" (o mesmo para todos) ou "coluna" com "valores".');
            }
            $estado = static fn(string $v) => EstadoCandidatura::tryFrom($v) ?? throw new Recusado(Recusado::VALOR_INVALIDO, "candidatura: não conheço o estado \"$v\".");
            $rodada = $this->rodada($b['rodada']);
            $daRodada = array_column($this->s->rodadas->atividades($rodada), 'atividade_id', 'atividade_catalogo_id');
            $p = ['rodada' => $rodada, 'coluna' => $col($b['coluna'] ?? null), 'estado' => isset($b['estado']) ? $estado($b['estado']) : null, 'disponibilidade' => [], 'preferencias' => []]
                + self::valores($b['valores'] ?? [], $estado);
            foreach ($b['disponibilidade'] ?? [] as $nome => $dia) {
                $p['disponibilidade'][] = [$col($nome), self::data($dia, 'disponibilidade')];
            }
            foreach ($b['preferencias'] ?? [] as $nome => $codigo) {
                $p['preferencias'][] = [$col($nome), (int) ($daRodada[$atividade($codigo)] ?? throw new Recusado(Recusado::NAO_EXISTE, "preferencias: a rodada não tem a atividade \"$codigo\"."))];
            }
            $plano['candidatura'] = $p;
        }
        if (isset($m['comite'])) {
            $plano['comite'] = array_map($col, Json::bloco($m['comite'], 'comite', ['comite', 'funcao', 'inicio', 'fim']));
        }
        return $plano;
    }

    /** What every fact of a block has in common. */
    private function fato(array $b, string $onde): array
    {
        if (isset($b['evento']) === isset($b['evento_texto'])) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: use \"evento\" (o código) ou \"evento_texto\" (evento que não está no sistema).");
        }
        if (isset($b['evento']) && $this->s->banco->valor('SELECT 1 FROM evento WHERE evento_id = ?', [$b['evento']]) === null) {
            throw new Recusado(Recusado::NAO_EXISTE, "$onde: não existe o evento {$b['evento']}.");
        }
        if (!in_array($b['certeza'], Historico::CERTEZAS, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: a certeza é " . implode(', ', Historico::CERTEZAS) . '.');
        }
        return ['certeza' => $b['certeza'], 'ano' => $b['ano'], 'evento_id' => $b['evento'] ?? null, 'evento_texto' => $b['evento_texto'] ?? null];
    }

    private function rodada(string $referencia): int
    {
        [$campanha, $rodada] = explode('/', $referencia, 2) + [1 => ''];
        $id = $this->s->rodadas->idDaRodada($campanha, $rodada);
        // The author was checked for this program only, so nothing may be written to another one's campaign.
        if ($this->s->rodadas->rodada($id)['programa_id'] !== $this->programa) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "A rodada $referencia é de outro programa.");
        }
        return $id;
    }

    /** @return array{valores: array<string, mixed>} */
    private static function valores(array $valores, callable $traduzir): array
    {
        $prontos = [];
        foreach ($valores as $texto => $destino) {
            $prontos[Tabela::chave((string) $texto)] = $destino === null ? null : $traduzir($destino);
        }
        return ['valores' => $prontos];
    }

    private static function data(mixed $texto, string $onde): string
    {
        return is_string($texto) && Datas::valida($texto) ? $texto : throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: as datas do mapa são AAAA-MM-DD.");
    }

    /** "Fin (Neg)" and "FIN(Neg)" are the same code. "LIV" and "LIVE" are not: the table has both. */
    private static function codigo(string $texto): string
    {
        return str_replace(' ', '', Tabela::chave($texto));
    }

    // ------------------------------------------------------------------
    // Small things
    // ------------------------------------------------------------------

    /** Identifies the row in the decisions file. It changes when any cell of the row does. */
    private function chave(#[\SensitiveParameter] array $celulas): string
    {
        // The letter keeps a spreadsheet program from reading it as a number.
        return 'L' . substr(hash('sha256', json_encode(array_map('strval', $celulas), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 19);
    }

    /** @return array<string, mixed> */
    private function dadosDaPessoa(#[\SensitiveParameter] array $celulas): array
    {
        $dados = array_map(fn(int $coluna) => $this->celula($celulas, $coluna), $this->plano['pessoa']);
        if (isset($dados['sae_associado'])) {
            $dados['sae_associado'] = $this->lerSimOuNao($celulas, $this->plano['pessoa']['sae_associado'], 'Associação à SAE');
        }
        if (in_array(Tabela::chave($dados['usuario_forum'] ?? ''), self::SEM_USUARIO, true) || mb_strlen($dados['usuario_forum'] ?? '') < 3) {
            unset($dados['usuario_forum']);
        }
        return $dados;
    }

    private function foraDoEscopo(array $celulas): bool
    {
        $p = $this->plano['ignorar_se'];
        return $p !== null && in_array(Tabela::chave($this->celula($celulas, $p['coluna'])), $p['valores'], true);
    }

    private function ignorar(): void
    {
        $this->anotar(Relatorio::IGNORADA);
    }

    /** @param string[] $codigos who it is about, as codigos() gives them */
    private function anotar(string $tipo, string $detalhe = '', array $codigos = []): void
    {
        $this->notas[] = [$tipo, $detalhe, $codigos];
    }

    private function aviso(string $texto, array $codigos = []): void
    {
        $this->anotar(Relatorio::AVISO, $texto, $codigos);
    }

    /** Counts what was written; says so when the system has something else, which was kept. */
    private function resultado(string $o, Gravacao $gravacao, int $pessoaId): void
    {
        $this->contar($o, (int) $gravacao->gravou());
        if ($gravacao === Gravacao::DIFERENTE) {
            $this->aviso("O sistema já tem outro valor, que foi mantido: $o.", $this->codigos([$pessoaId]));
        }
    }

    private function lerSimOuNao(array $celulas, ?int $coluna, string $o): ?bool
    {
        $texto = $this->celula($celulas, $coluna);
        $resposta = self::simOuNao($texto);
        if ($resposta === null && $texto !== '') {
            $this->aviso("$o: resposta não reconhecida, esperava sim ou não.");
        }
        return $resposta;
    }

    private function contar(string $o, int $quantos = 1): void
    {
        $this->gravados[$o] = ($this->gravados[$o] ?? 0) + $quantos;
    }

    private function celula(#[\SensitiveParameter] array $celulas, ?int $coluna): string
    {
        return $coluna === null ? '' : trim((string) ($celulas[$coluna] ?? ''));
    }

    /**
     * How the details file names people: by code; or, for somebody this same
     * run creates, by the key of their row. A code made in a simulation
     * disappears with it, and the real run makes another.
     *
     * @param int[] $ids
     * @return string[]
     */
    private function codigos(array $ids): array
    {
        return array_map(fn(int $id) => $this->criadas[$id] ?? (string) $this->s->banco->valor('SELECT codigo FROM pessoa WHERE pessoa_id = ?', [$id]), array_values(array_unique($ids)));
    }

    private static function simOuNao(string $texto): ?bool
    {
        $chave = Tabela::chave($texto);
        return match (true) {
            // "Sim, sou associado" and "Não sou associado" are answers too.
            preg_match('/^(1|s|x|yes|true|concluid[oa]|sim\b.*)$/s', $chave) === 1 => true,
            preg_match('/^(0|n|no|false|cursando|nao\b.*)$/s', $chave) === 1 => false,
            default => null,
        };
    }
}
