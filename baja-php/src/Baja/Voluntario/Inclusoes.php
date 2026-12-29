<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Certificado\Nome;
use Baja\Model\User;
use Baja\Perfil\Entrada as Digitado;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Links;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Validacao\Cpf;
use Baja\Validacao\Email;
use Baja\Validacao\NomePessoa;
use Baja\Validacao\Telefone;
use Baja\Voluntario\Alocacao\Confirmacao;
use Baja\Voluntario\Alocacao\Desfeito;
use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use Baja\Voluntario\Selecao\Entrada;

/**
 * The day before the event, somebody who never signed up has to work
 * (BAJAAPP-119). HR finds them, or writes who they are, and gives them a
 * place in the same step.
 *
 * WHO. voluntario.include_late, a permission in a role of its own, and
 * voluntario.manage, both in the round. From when the result is published
 * until the round's last day.
 *
 * WHAT IT NEVER PASSES, with any reason: a registration or a candidacy HR
 * refused, somebody suspended, somebody HR keeps away because of a team, an
 * activity they are kept away from, and another event on the same days.
 *
 * NOTHING IS ACCEPTED IN THE PERSON'S NAME. The registration waits for HR as
 * any other. The privacy notice, the rules and what is missing are theirs to
 * do, by a link that goes only to their e-mail. Until then every list says so
 * (MarcasInclusao).
 *
 * WHAT IT MUST NOT TELL. People are shared by all programs, and the user may
 * see only some (AcessoPessoa). A record they may not see reads as "not
 * found". With its CPF and its name, the record is used all the same, because
 * a CPF never gets a second one; the ensaio then answers as for somebody new.
 * If the name is another, or that person cannot be included, it is refused
 * with NAO_DA, the same words for every reason. That still says that something
 * is there, so each search is written down, and there is a limit per minute.
 */
final class Inclusoes
{
    /** Searches, and people typed in, by one user. */
    public const POR_MINUTO = 10;
    public const TIPOS = ['cpf', 'email', 'telefone'];
    private const NAO_DA = 'Não é possível incluir esta pessoa com estes dados. Confira com ela o nome e o CPF. Se estiverem certos, fale com quem administra a plataforma.';
    private const CONFIRMAR = 'Falta a sua confirmação: %s Para incluir mesmo assim, confirme.';
    /** Called from the waitlist, and not included. */
    private const ESPERAM = [EstadoCandidatura::LISTA_DE_ESPERA, EstadoCandidatura::INSCRITO, EstadoCandidatura::ELEGIVEL, EstadoCandidatura::NAO_SELECIONADO];

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private AcessoPessoa $acesso,
        private CofreCpf $cofre,
        private CpfInformado $cpf,
        private FichaPessoa $ficha,
        private RegistroCadastro $registroCadastro,
        private RelacoesEquipe $relacoes,
        private Candidaturas $candidaturas,
        private Alocacoes $alocacoes,
        private Itens $itens,
        private Publicos $publicos,
        private Links $links,
        private Fila $fila,
        private MarcasInclusao $marcas,
        private Registro $registro,
    ) {
    }

    /**
     * Is this person here? Always asked first, so that nobody gets two records.
     *
     * @param string $tipo one of TIPOS
     * @return list<array{pessoa_id: int, nome: string, apelido: ?string, estado: string, motivo: ?string, candidatura_id: ?int, pede_equipes: bool, falta_completar: bool}> only who the user may see; empty: "não encontrada".
     *         estado: "pode_incluir"; "com_lugar", go to their line; "inscrita", call them from the waitlist (both with candidatura_id); or "nao_pode", and motivo says why, in words.
     *         pede_equipes: incluir() needs their answer about teams. falta_completar: they will get the link
     * @throws Recusado ESTADO: too many searches, or it is not the time for it. SEM_CHAVE
     * @throws RespostasInvalidas by $tipo: it is not a CPF, an e-mail or a phone
     */
    public function procurar(int $rodadaId, string $tipo, #[\SensitiveParameter] string $digitado, User $autor): array
    {
        $r = $this->aberta(AcessoRodada::exigir($this->banco, $rodadaId, $autor), $autor);
        $valor = match ($tipo) {
            'cpf' => Cpf::validar($digitado), 'email' => Email::validar($digitado), 'telefone' => Telefone::validar($digitado),
            default => throw new Recusado(Recusado::VALOR_INVALIDO, 'Procure por CPF, e-mail ou telefone.'),
        };
        $valor = $valor->guardado ?? throw Digitado::erro($tipo, (string) $valor->erro);
        $this->contarBusca($r, $tipo, $autor);
        $achadas = match ($tipo) { 'cpf' => array_filter([$this->cofre->buscar($valor)]), 'email' => $this->pessoas->porEmail($valor), 'telefone' => $this->porTelefone($valor) };
        return array_map(fn(int $id) => $this->item($r, $id), $this->queVe($achadas, $autor));
    }

    /**
     * Gives them a place, and signs them up. Everything, or nothing.
     *
     * First with $ensaio in $como, which saves nothing: show the answer, ask what "confirmar" says, and send again with its "impressao". Never call it inside a transaction: an ensaio undoes the whole of it.
     *
     * @param int|array{nome: string, telefone: string, email: string, cpf?: ?string, sem_cpf?: bool} $quem a pessoa_id of procurar(), or somebody it did not find. Of these, a cpf or sem_cpf: true
     * @param Mudanca $como the reason is always required. $semAvisar and $trabalhouAte say nothing here. $mensagens: [0 => 'text'], for this person, who may have no number yet
     * @param array{tem_vinculo: bool, texto?: ?string}|null $equipes what they said about ties with teams, as in the "equipes" card. Required for somebody typed in, and where procurar() has pede_equipes. An answer already there stays
     * @return array<string, mixed> what Alocacoes::colocar() gives, and:
     *         nova: a record is made. In an ensaio it is also true for a record the user may not see; pessoa_id is then null, and candidatura_id always is
     *         confirmar: also "passa do limite", for example; mesmoAssim says yes to all of it
     *         parecidas: people with the same e-mail or phone, as in procurar(), with "sinais" (email, telefone). Show them: it may be one of these. Only who the user may see
     *         manda_link: they get the e-mail to complete the registration. sugestoes: field => what they may have meant to type, as in a card of the profile
     *         avisos: to show after it is saved, in words
     * @throws Recusado SEM_PERMISSAO. ESTADO: it is not the time for it, or this person cannot be included. CONFIRMAR. DESATUALIZADO. VALOR_INVALIDO, EM_USO and NAO_EXISTE as in Alocacoes::colocar(); NAO_EXISTE also when the text of the e-mail is missing
     * @throws RespostasInvalidas nome, telefone, email, cpf, tem_vinculo or texto
     */
    public function incluir(int $rodadaId, #[\SensitiveParameter] int|array $quem, Lugar $para, Mudanca $como, #[\SensitiveParameter] ?array $equipes = null): array
    {
        $r = $this->aberta(AcessoRodada::exigir($this->banco, $rodadaId, $como->autor), $como->autor);
        if ($para->tipo === 'nenhum') {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escolha para onde a pessoa vai.');
        }
        if (!in_array(array_keys($como->mensagens), [[], [0]], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Há uma mensagem só, para a pessoa que entra.');
        }
        if (!$como->ensaio && trim($como->motivo) === '') {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Diga por que esta pessoa entra sem ter se inscrito.');
        }
        $dados = is_array($quem) ? self::conferir($quem, $equipes) : null;
        if ($dados !== null) {
            $this->contarBusca($r, 'cadastro', $como->autor);
        }
        $recusa = null;
        try {
            $feito = $this->tentar($rodadaId, $quem, $dados, $para, $como, $equipes, simular: false);
        } catch (Recusado $e) {
            $recusa = $e->getMessage() === self::NAO_DA ? $e : throw $e;
        }
        if ($recusa !== null || ($como->ensaio && $feito['escondida'])) {
            // About a record the user may not see, they read what they would about somebody new: also when it is the place that is full.
            $feito = $this->tentar($rodadaId, $quem, $dados, $para, new Mudanca($como->autor, $como->motivo, avisar: $como->avisar, ensaio: true, mensagens: $como->mensagens), $equipes, simular: true);
        }
        return $recusa === null ? array_diff_key($feito, ['escondida' => 0]) : throw $recusa;
    }

    /** In a transaction of its own, undone when nothing is to be saved. */
    private function tentar(int $rodadaId, int|array $quem, #[\SensitiveParameter] ?array $dados, Lugar $para, Mudanca $como, #[\SensitiveParameter] ?array $equipes, bool $simular): array
    {
        try {
            return $this->banco->transacao(function () use ($rodadaId, $quem, $dados, $para, $como, $equipes, $simular): array {
                $feito = $this->fazer($rodadaId, is_int($quem) ? $quem : null, $dados, $para, $como, $equipes, $simular);
                return $feito['salvou'] ? $feito : throw new Desfeito($feito);
            }, concorrida: true);
        } catch (Desfeito $d) {
            return $d->feito;
        }
    }

    /**
     * Another link, for somebody who did not complete their registration. The one before stops working now.
     *
     * Needs voluntario.manage, and voluntario.include_late or voluntario.approve.
     *
     * @param string|null $email the address was typed wrong: write to this one instead. Only for a record that an inclusion made, and that nobody used yet
     * @throws Recusado ESTADO: they did not enter this way, or completed it already, or one is on its way
     * @throws RespostasInvalidas email
     */
    public function reenviarLink(int $candidaturaId, User $autor, #[\SensitiveParameter] ?string $email = null): void
    {
        $rodadaId = (int) $this->banco->valor('SELECT rodada_id FROM voluntario_candidatura WHERE candidatura_id = ?', [$candidaturaId]);
        $this->banco->transacao(function () use ($rodadaId, $candidaturaId, $autor, $email): void {
            $r = AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true);
            if (!AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_INCLUDE_LATE) && !AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_APPROVE)) {
                throw AcessoRodada::recusar();
            }
            if (!($this->marcas->daRodada($r)[$candidaturaId]['falta_completar'] ?? false)) {
                throw new Recusado(Recusado::ESTADO, 'Esta pessoa se inscreveu ou já completou o cadastro: não precisa do link.');
            }
            $c = $this->banco->linha('SELECT c.estado, i.pessoa_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.candidatura_id = ?', [$candidaturaId]);
            if (!in_array(EstadoCandidatura::from($c['estado']), EstadoCandidatura::COM_LUGAR, true)) {
                throw new Recusado(Recusado::ESTADO, 'Esta pessoa não tem mais lugar nesta rodada.');
            }
            $registros = $this->pessoas->travar((int) $c['pessoa_id']);
            $naFila = array_filter($registros, fn(int $id) => $this->fila->temPendente(Modelos::INCLUSAO, $id, (int) $r['campanha_id'])) !== [];
            if ($email !== null) {
                $this->corrigirEmail($registros, $email, $autor);
            } elseif ($naFila) {
                throw new Recusado(Recusado::ESTADO, 'O link já está na fila, e sai em instantes.');
            }
            $this->registro->feito('inclusao.reenviar', Quem::usuario($autor->getUserId()), fn() => $this->links->cancelarDe($registros, Links::INCLUSAO), fn() => [['alvo' => self::alvo($r), 'pessoa' => $registros[0]]]);
            if (!$naFila) { // One that waits goes to the address there is when it leaves.
                $this->mandarLink($r, $registros[0], $candidaturaId);
            }
        }, concorrida: true);
    }

    /**
     * Everybody HR put in this round, by name. Whoever did not complete their registration must be left out of the certificates: these are made from a spreadsheet, which knows nothing of this.
     *
     * @return array{incluidas: int, falta_completar: int, pessoas: list<array{candidatura_id: int, pessoa_id: int, nome: string, apelido: ?string, telefone: ?string, estado: string, quem: ?string, quando: string, motivo: string, falta_completar: bool}>}
     *         estado: the internal one. Whoever left the round is in the list, and not in the two numbers
     */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        return $this->contar(AcessoRodada::exigir($this->banco, $rodadaId, $leitor));
    }

    /**
     * How many in each round of an event, those this user may see.
     *
     * @return array{evento_id: string, incluidas: int, falta_completar: int, rodadas: list<array{rodada_id: int, nome: string, incluidas: int, falta_completar: int}>}
     * @throws Recusado SEM_PERMISSAO, also when there is no such event, or it has no round
     */
    public function doEvento(string $eventoId, User $leitor): array
    {
        $rodadas = [];
        foreach ($this->banco->coluna('SELECT rodada_id FROM voluntario_rodada WHERE evento_id = ? ORDER BY inicio, rodada_id', [$eventoId]) as $id) {
            $r = AcessoRodada::ler($this->banco, (int) $id);
            if ($r !== null && AcessoRodada::pode($r, $leitor, Permission::VOLUNTARIO_MANAGE)) {
                $rodadas[] = ['rodada_id' => (int) $id, 'nome' => $r['nome']] + array_diff_key($this->contar($r), ['pessoas' => 0]);
            }
        }
        return $rodadas === [] ? throw AcessoRodada::recusar() : [
            'evento_id' => $eventoId, 'incluidas' => array_sum(array_column($rodadas, 'incluidas')), 'falta_completar' => array_sum(array_column($rodadas, 'falta_completar')), 'rodadas' => $rodadas,
        ];
    }

    /**
     * All of incluir(), saved or not: whoever calls it undoes it when "salvou" is false.
     *
     * @param bool $simular about a record the user may not see: what would happen if it were not there
     * @return array<string, mixed> as incluir(), and escondida: it is about such a record
     */
    private function fazer(int $rodadaId, ?int $pessoaId, #[\SensitiveParameter] ?array $dados, Lugar $para, Mudanca $como, #[\SensitiveParameter] ?array $equipes, bool $simular): array
    {
        $autor = $como->autor;
        $r = $this->aberta(AcessoRodada::exigir($this->banco, $rodadaId, $autor, travar: true), $autor); // Two people of HR take turns.
        $escondida = false;
        if ($dados === null) {
            $this->acesso->exigir($autor, Permission::VOLUNTARIO_MANAGE, $pessoaId);
        } elseif ($dados['cpf'] !== null && !$simular) {
            $pessoaId = $this->cofre->buscar($dados['cpf']);
            $escondida = $pessoaId !== null && !$this->acesso->pode($autor, Permission::VOLUNTARIO_MANAGE, $pessoaId);
            if ($pessoaId !== null && array_filter($this->pessoas->nomes($pessoaId), static fn(string $n) => Nome::matches($dados['nome'], $n)) === []) {
                throw new Recusado(Recusado::ESTADO, $escondida ? self::NAO_DA : 'Este CPF já está em um cadastro, com outro nome. Procure a pessoa pelo CPF.');
            }
        }
        $voltar = null;
        if ($pessoaId !== null) {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $s = $this->situacao($r, $pessoaId);
            if ($s['estado'] !== 'pode_incluir') {
                throw new Recusado(Recusado::ESTADO, $escondida ? self::NAO_DA : (string) $s['motivo']);
            }
            $voltar = $s['candidatura_id'];
        }
        $parecidas = $dados === null ? [] : $this->parecidas($dados, $pessoaId);
        $visiveis = array_intersect_key($parecidas, array_flip($this->queVe(array_keys($parecidas), $autor)));
        $nova = $pessoaId === null;
        [$pessoaId, $candidaturaId, $avisos] = $this->gravar($r, $pessoaId, $dados, $equipes, $voltar, $como, semCpf: $simular);
        foreach ($parecidas as $id => $sinais) {
            $this->pessoas->apontarDuplicata($pessoaId, $id, $sinais); // Whoever approves the registration sees them all.
        }

        $registros = $this->pessoas->registros($pessoaId);
        $falta = !$this->marcas->completou($registros, (string) $r['programa_id']);
        $this->mandarAviso($r, $pessoaId, $candidaturaId, $falta);
        $minhas = array_values(array_filter([
            $this->limite($r), ...$this->publico($r, $pessoaId),
            $visiveis === [] ? null : 'Já há cadastro com o mesmo ' . implode(' e o mesmo ', array_map(static fn(string $s) => ['email' => 'e-mail', 'telefone' => 'telefone'][$s], array_values(array_unique(array_merge(...array_values($visiveis)))))) . ': veja se é a mesma pessoa.',
            $this->cpf->situacao($pessoaId) === CpfInformado::EM_CONFLITO ? 'O CPF que a pessoa informou está em outro cadastro.' : null,
            $this->pessoas->emailPrincipal($pessoaId) === null ? 'Não temos o e-mail desta pessoa: ela não recebe ' . ($falta ? 'o link para completar o cadastro.' : 'o aviso.') : null,
        ]));

        $mensagens = $como->mensagens === [] ? [] : [$candidaturaId => $como->mensagens[0]];
        try {
            $previa = $this->alocacoes->colocar($candidaturaId, $para, new Mudanca($autor, $como->motivo, avisar: $como->avisar, ensaio: true, mensagens: $mensagens));
        } catch (Recusado $recusa) {
            throw $escondida && $recusa->motivo !== Recusado::BANCO ? new Recusado(Recusado::ESTADO, self::NAO_DA) : $recusa; // Kept away from that activity, for example.
        }
        $confirmar = [...$minhas, ...$previa['confirmar']];
        // Of somebody typed in, not what is about the person: the ensaio may not say that it was already here.
        $impressao = Entrada::sha([$dados === null ? [$pessoaId, $confirmar] : [$this->limite($r), $visiveis], $previa['a_mao'], array_column($previa['pessoas'], 'agora')]);
        $mais = [
            'escondida' => $escondida, 'nova' => $nova, 'confirmar' => $confirmar, 'impressao' => $impressao, 'manda_link' => $falta, 'sugestoes' => $dados['sugestoes'] ?? [], 'avisos' => [],
            'parecidas' => array_map(fn(int $id) => $this->item($r, $id) + ['sinais' => $visiveis[$id]], array_keys($visiveis)),
        ];
        if ($como->ensaio) {
            return $mais + ['pessoas' => self::semNumeros($previa['pessoas'], $nova)] + $previa;
        }
        if ($como->impressao !== null && $como->impressao !== $impressao) {
            throw new Recusado(Recusado::DESATUALIZADO, 'Algo mudou enquanto você conferia. Veja de novo antes de salvar.');
        }
        if ($escondida && !$como->mesmoAssim) {
            throw new Recusado(Recusado::CONFIRMAR, 'Falta a sua confirmação. Veja antes o que é preciso confirmar.'); // What it is would tell about them.
        }
        $this->banco->inserir('voluntario_inclusao', [
            'candidatura_id' => $candidaturaId, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->agora(),
            'motivo' => (string) Confirmacao::motivo($confirmar, $como->motivo, $como->mesmoAssim, self::CONFIRMAR),
        ]);
        $feito = $this->alocacoes->colocar($candidaturaId, $para, new Mudanca($autor, $como->motivo, mesmoAssim: true, avisar: $como->avisar, mensagens: $mensagens));
        return ['avisos' => $avisos] + $mais + ['pessoas' => $feito['salvou'] ? $feito['pessoas'] : self::semNumeros($feito['pessoas'], $nova)] + $feito;
    }

    /**
     * The person, their registration, their answer about teams and their sign-up.
     *
     * @return array{0: int, 1: int, 2: string[]} the person, the candidacy, and what to show
     */
    private function gravar(array $r, ?int $pessoaId, #[\SensitiveParameter] ?array $dados, #[\SensitiveParameter] ?array $equipes, ?int $voltar, Mudanca $como, bool $semCpf): array
    {
        $programa = (string) $r['programa_id'];
        [$autorId, $motivo] = [$como->autor->getUserId(), trim($como->motivo) === '' ? 'Ensaio' : mb_substr(trim($como->motivo), 0, 500)];
        $avisos = [];
        $candidaturaId = 0;
        $trabalho = function () use ($r, $programa, $pessoaId, $dados, $equipes, $voltar, $autorId, $motivo, $semCpf, &$avisos, &$candidaturaId): int {
            $avisos = []; // It may run again, after a deadlock.
            $id = $pessoaId ?? $this->criar($dados, $semCpf);
            if ($pessoaId !== null && $dados !== null) {
                $this->pessoas->completar($id, ['telefone' => $dados['telefone']]);
                $avisos[] = 'Já havia um cadastro com este CPF, e foi ele que entrou.';
                if (!in_array($id, $this->pessoas->porEmail($dados['email']), true)) {
                    // Never added: whoever reads that mailbox could then take the record.
                    $avisos[] = 'O e-mail digitado não foi guardado: a mensagem vai para o e-mail que já estava no cadastro.';
                }
            }
            $c = $this->registroCadastro->vale($programa, $id);
            if ($c === null) {
                $this->registroCadastro->criar($programa, $id, EstadoCadastro::EM_ANALISE, 'rh', $motivo, $autorId);
            } elseif ($c['estado'] === EstadoCadastro::RASCUNHO->value) {
                $this->registroCadastro->mudar((int) $c['cadastro_id'], EstadoCadastro::EM_ANALISE, 'rh', $motivo, null, $autorId);
            }
            if (!$this->responderEquipes($id, $programa, $equipes)) {
                $avisos[] = 'A pessoa já tinha respondido sobre equipes, e ficou a resposta dela.';
            }
            $candidaturaId = $this->inscrever($r, $id, $voltar, $motivo, $autorId);
            return $id;
        };
        $pessoaId = $this->registro->pessoa($pessoaId, Quem::usuario($autorId), $trabalho);
        $this->registro->feito('inclusao.incluir', Quem::usuario($autorId), static fn() => null, static fn() => [['alvo' => self::alvo($r), 'pessoa' => $pessoaId]]);
        return [$pessoaId, $candidaturaId, $avisos];
    }

    /** @param bool $semCpf in an ensaio about a record the user may not see: the number is on it */
    private function criar(#[\SensitiveParameter] array $dados, bool $semCpf): int
    {
        $id = $this->pessoas->criar(['nome' => $dados['nome'], 'telefone' => $dados['telefone']], 'manual');
        $this->pessoas->adicionarEmail($id, $dados['email']);
        if ($dados['cpf'] === null) {
            $this->cpf->dizerQueNaoTem($id, true);
        } elseif (!$semCpf && $this->cpf->informar($id, $dados['cpf'], 'manual') !== CpfInformado::INFORMADO) {
            // Somebody registered it a moment ago: undone, and the next try finds them.
            throw new Recusado(Recusado::DESATUALIZADO, 'Algo mudou enquanto você conferia. Veja de novo antes de salvar.');
        }
        return $id;
    }

    /** @return bool false: they had said something else before, and that stays */
    private function responderEquipes(int $pessoaId, string $programaId, #[\SensitiveParameter] ?array $equipes): bool
    {
        $tem = $this->relacoes->ler($pessoaId, $programaId);
        if ($equipes === null) {
            return $tem !== null ? true : throw Digitado::erro('tem_vinculo', 'Pergunte à pessoa se ela tem vínculo com alguma equipe.');
        }
        [$vinculo, $texto] = self::equipes($equipes);
        if ($tem === null || ($vinculo && $tem['tem_vinculo'] === false && $tem['avaliacao'] === null)) {
            $this->relacoes->declarar($pessoaId, $programaId, $vinculo, $texto);
            return true;
        }
        return $tem['tem_vinculo'] === $vinculo && $tem['texto'] === $texto;
    }

    /** @return int the candidacy, with a place in the round */
    private function inscrever(array $r, int $pessoaId, ?int $voltar, string $motivo, ?int $autorId): int
    {
        $registros = $this->pessoas->registros($pessoaId);
        $i = $voltar !== null
            ? $this->banco->linha('SELECT i.inscricao_id, i.estado FROM voluntario_inscricao i JOIN voluntario_candidatura c USING (inscricao_id) WHERE c.candidatura_id = ?', [$voltar])
            : $this->banco->linha(
                "SELECT inscricao_id, estado FROM voluntario_inscricao WHERE campanha_id = ? AND pessoa_id IN (" . Banco::marcas($registros) . ") ORDER BY FIELD(estado, 'enviada', 'rascunho', 'cancelada'), enviada_em DESC, inscricao_id LIMIT 1",
                [$r['campanha_id'], ...$registros]
            );
        // "enviada_em" stays empty: the person did not send it.
        $inscricaoId = $i['inscricao_id'] ?? $this->banco->inserir('voluntario_inscricao', ['campanha_id' => $r['campanha_id'], 'pessoa_id' => $pessoaId, 'estado' => 'enviada', 'origem' => 'manual', 'criado_em' => $this->agora()]);
        if ($i !== null && $i['estado'] !== 'enviada') {
            $this->banco->executar("UPDATE voluntario_inscricao SET estado = 'enviada' WHERE inscricao_id = ?", [$inscricaoId]);
        }
        if ($voltar === null) {
            $voltar = $this->candidaturas->inscrever((int) $inscricaoId, (int) $r['rodada_id'], 'rh', $motivo, $autorId);
        } else {
            $this->candidaturas->mudar($voltar, EstadoCandidatura::INSCRITO, 'rh', $motivo, $autorId);
        }
        foreach (Candidaturas::caminho(EstadoCandidatura::INSCRITO, EstadoCandidatura::SELECIONADO) as $estado) {
            $this->candidaturas->mudar($voltar, $estado, 'rh', $motivo, $autorId);
        }
        $this->itens->darPrazo((int) $r['rodada_id'], $voltar, $autorId);
        return $voltar;
    }

    /**
     * May they be included, and if not, why.
     *
     * @return array{estado: string, motivo: ?string, candidatura_id: ?int} candidatura_id: with "pode_incluir", the one they left
     */
    private function situacao(array $r, int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $nao = static fn(string $motivo): array => ['estado' => 'nao_pode', 'motivo' => $motivo, 'candidatura_id' => null];
        $deixou = null;
        foreach ($this->banco->linhas('SELECT c.candidatura_id, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) WHERE c.rodada_id = ? AND i.pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY c.candidatura_id FOR SHARE OF c', [$r['rodada_id'], ...$registros]) as $c) {
            $estado = EstadoCandidatura::from($c['estado']);
            $id = (int) $c['candidatura_id'];
            if (in_array($estado, EstadoCandidatura::COM_LUGAR, true) || $estado->conclusao() !== null) {
                return ['estado' => 'com_lugar', 'motivo' => 'Esta pessoa já tem lugar nesta rodada. Mude-a no quadro.', 'candidatura_id' => $id];
            }
            if ($estado === EstadoCandidatura::RECUSADO || ($estado === EstadoCandidatura::DESISTIU && $this->candidaturas->recusadaAntesDeDesistir($id))) {
                return $nao('O RH recusou esta pessoa nesta rodada.');
            }
            if ($estado === EstadoCandidatura::NAO_ELEGIVEL) {
                return $nao('Esta pessoa se inscreveu, e ficou como não elegível nesta rodada.');
            }
            $espera = $estado === EstadoCandidatura::DESISTIU ? ($espera ?? null) : $id;
            $deixou = $id;
        }
        $cadastro = $this->registroCadastro->vale((string) $r['programa_id'], $pessoaId);
        $dias = array_unique([$this->hoje(), ...($r['conclusao'] === 'presenca' ? LinhasDemanda::dias($r) : [$r['fim']])]);
        $outro = $this->candidaturas->nosMesmosDias((int) $r['campanha_id'], $registros, [(int) $r['rodada_id']]);
        return match (true) {
            ($cadastro['estado'] ?? null) === EstadoCadastro::RECUSADO->value => $nao('O cadastro de voluntário desta pessoa foi recusado.'),
            array_filter($dias, fn(string $d) => $this->ficha->situacaoEm($pessoaId, (string) $r['programa_id'], $d) === 'suspenso') !== [] => $nao('Esta pessoa está suspensa.'),
            ($this->relacoes->ler($pessoaId, (string) $r['programa_id'])['avaliacao']['resultado'] ?? null) === ResultadoRelacao::NAO_ELEGIVEL->value => $nao('O RH avaliou o vínculo com uma equipe: não elegível enquanto ele durar.'),
            $outro !== null => $nao('Esta pessoa está inscrita em outro evento, nos mesmos dias. Ela precisa sair dele antes.'),
            isset($espera) => ['estado' => 'inscrita', 'motivo' => 'Esta pessoa se inscreveu nesta rodada. Chame-a da lista de espera.', 'candidatura_id' => $espera],
            default => ['estado' => 'pode_incluir', 'motivo' => null, 'candidatura_id' => $deixou],
        };
    }

    /** One person, as procurar() gives them. The caller has checked that the user may see them. */
    private function item(array $r, int $pessoaId): array
    {
        $s = $this->situacao($r, $pessoaId);
        return ['pessoa_id' => $pessoaId, 'nome' => $this->pessoas->nome($pessoaId), 'apelido' => $this->pessoas->dados($pessoaId)['apelido'], 'estado' => $s['estado'], 'motivo' => $s['motivo']]
            + ['candidatura_id' => $s['estado'] === 'pode_incluir' ? null : $s['candidatura_id'], 'pede_equipes' => $this->relacoes->ler($pessoaId, (string) $r['programa_id']) === null]
            + ['falta_completar' => !$this->marcas->completou($this->pessoas->registros($pessoaId), (string) $r['programa_id'])];
    }

    /** @param int[] $pessoaIds @return list<int> */
    private function queVe(array $pessoaIds, User $autor): array
    {
        return array_values(array_filter($pessoaIds, fn(int $id) => $this->acesso->pode($autor, Permission::VOLUNTARIO_MANAGE, $id)));
    }

    /** @return array<int, list<string>> who else has this e-mail or this phone => which of them. Families share both, so it proves nothing */
    private function parecidas(#[\SensitiveParameter] array $dados, ?int $menos): array
    {
        $parecidas = [];
        foreach (['email' => $this->pessoas->porEmail($dados['email']), 'telefone' => $this->porTelefone($dados['telefone'])] as $sinal => $ids) {
            foreach (array_diff($ids, [$menos]) as $id) {
                $parecidas[$id][] = $sinal;
            }
        }
        ksort($parecidas);
        return $parecidas;
    }

    /** @return int[] Old spreadsheets have phones written in every way, so the last digits find them and Telefone decides. */
    private function porTelefone(#[\SensitiveParameter] string $telefone): array
    {
        $linhas = $this->banco->linhas("SELECT pessoa_id, telefone FROM pessoa WHERE telefone IS NOT NULL AND RIGHT(REGEXP_REPLACE(telefone, '[^0-9]', ''), 8) = ?", [substr($telefone, -8)]);
        $iguais = array_filter($linhas, static fn(array $l) => Telefone::validar($l['telefone'])->guardado === $telefone);
        return array_values(array_unique(array_map(fn(array $l) => $this->pessoas->sobrevivente((int) $l['pessoa_id']), $iguais)));
    }

    /** They already count: called after the sign-up is saved. */
    private function limite(array $r): ?string
    {
        $comLugar = array_column(EstadoCandidatura::COM_LUGAR, 'value');
        $quantas = (int) $this->banco->valor('SELECT COUNT(*) FROM voluntario_candidatura WHERE rodada_id = ? AND estado IN (' . Banco::marcas($comLugar) . ')', [$r['rodada_id'], ...$comLugar]);
        return $r['limite_pessoas'] === null || $quantas <= (int) $r['limite_pessoas'] ? null : 'A rodada passa de ' . ($quantas - 1) . " para $quantas pessoas, e o limite é {$r['limite_pessoas']}.";
    }

    /** @return string[] */
    private function publico(array $r, int $pessoaId): array
    {
        return match ($this->publicos->serve($this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$r['campanha_id']]), $pessoaId)) {
            true => [], false => ['Estas inscrições não eram para a formação desta pessoa.'], null => ['Não sabemos a formação da pessoa, e estas inscrições não eram para todos.'],
        };
    }

    /** What tells them that they have a place: with the link while they have to complete the registration, or the same e-mail as whoever is called from the waitlist. */
    private function mandarAviso(array $r, int $pessoaId, int $candidaturaId, bool $falta): void
    {
        if ($falta) {
            $this->mandarLink($r, $pessoaId, $candidaturaId);
            return;
        }
        $mudanca = $this->banco->valor('SELECT MAX(mudanca_id) FROM voluntario_candidatura_mudanca WHERE candidatura_id = ?', [$candidaturaId]);
        $this->fila->colocar("chamada:$mudanca", Modelos::RESULTADO_SELECIONADO, (string) $r['programa_id'], $pessoaId, ['campanha_id' => (int) $r['campanha_id'], 'candidatura_id' => $candidaturaId, 'prioridade' => Fila::URGENTE]);
    }

    private function mandarLink(array $r, int $pessoaId, int $candidaturaId): void
    {
        $qual = 1 + (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_email WHERE candidatura_id = ? AND chave LIKE 'inclusao:%'", [$candidaturaId]);
        $this->fila->colocar("inclusao:$candidaturaId:$qual", Modelos::INCLUSAO, (string) $r['programa_id'], $pessoaId, ['campanha_id' => (int) $r['campanha_id'], 'candidatura_id' => $candidaturaId]);
    }

    /** @param int[] $registros @throws Recusado ESTADO: somebody may already be using that record */
    private function corrigirEmail(array $registros, #[\SensitiveParameter] string $email, User $autor): void
    {
        $valor = Email::validar($email);
        $email = $valor->guardado ?? throw Digitado::erro('email', (string) $valor->erro);
        $soDaqui = count($registros) === 1 && $this->pessoas->contaForum($registros[0]) === null
            && $this->banco->valor("SELECT 1 FROM pessoa p WHERE p.pessoa_id = ? AND p.origem = 'manual' AND NOT EXISTS (SELECT 1 FROM pessoa_email e WHERE e.pessoa_id = p.pessoa_id AND e.confirmado_em IS NOT NULL)
                AND NOT EXISTS (SELECT 1 FROM pessoa_conta_mudanca m WHERE m.pessoa_id = p.pessoa_id)", $registros) !== null;
        if (!$soDaqui) {
            throw new Recusado(Recusado::ESTADO, 'O e-mail só pode ser corrigido aqui enquanto o cadastro é o que o RH acabou de criar. Agora, só a própria pessoa muda, no perfil dela.');
        }
        $this->registro->pessoa($registros[0], Quem::usuario($autor->getUserId()), function () use ($registros, $email): void {
            $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ? AND email <> ?', [$registros[0], $email]);
            $this->pessoas->adicionarEmail($registros[0], $email);
        });
        foreach (array_diff($this->pessoas->porEmail($email), $registros) as $id) {
            $this->pessoas->apontarDuplicata($registros[0], $id, ['email']);
        }
    }

    /** Written before looking, and outside the transaction that an ensaio undoes. @throws Recusado ESTADO */
    private function contarBusca(array $r, string $por, User $autor): void
    {
        $desde = $this->relogio->now()->modify('-1 minute')->format('Y-m-d H:i:s');
        if ((int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_registro WHERE acao = 'inclusao.procurar' AND autor_id = ? AND criado_em > ?", [$autor->getUserId(), $desde]) >= self::POR_MINUTO) {
            throw new Recusado(Recusado::ESTADO, 'Muitas buscas em pouco tempo. Espere um minuto.');
        }
        $this->registro->feito('inclusao.procurar', Quem::usuario($autor->getUserId()), static fn() => null, static fn() => [['alvo' => self::alvo($r), 'depois' => ['por' => $por]]]);
    }

    private function contar(array $r): array
    {
        $marcas = $this->marcas->daRodada($r);
        $pessoas = $marcas === [] ? [] : array_map(static fn(array $p) => ['candidatura_id' => (int) $p['candidatura_id'], 'pessoa_id' => (int) $p['pessoa_id']] + $p + $marcas[$p['candidatura_id']], $this->banco->linhas(
            Pessoas::DONO . ' SELECT c.candidatura_id, p.pessoa_id, p.nome, p.apelido, p.telefone, c.estado FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN pessoa p ON p.pessoa_id = d.raiz
             WHERE c.candidatura_id IN (' . Banco::marcas($marcas) . ') ORDER BY p.nome, c.candidatura_id',
            array_keys($marcas)
        ));
        $contam = array_filter($pessoas, static fn(array $p) => in_array($e = EstadoCandidatura::from($p['estado']), EstadoCandidatura::COM_LUGAR, true) || $e->conclusao() !== null);
        return ['incluidas' => count($contam), 'falta_completar' => count(array_filter(array_column($contam, 'falta_completar'))), 'pessoas' => $pessoas];
    }

    /** @throws Recusado SEM_PERMISSAO, or ESTADO: before the result, and after the last day */
    private function aberta(array $r, User $autor): array
    {
        return match (true) {
            !AcessoRodada::pode($r, $autor, Permission::VOLUNTARIO_INCLUDE_LATE) => throw AcessoRodada::recusar(),
            $r['resultado_publicado_em'] === null => throw new Recusado(Recusado::ESTADO, 'O resultado desta rodada ainda não foi publicado. Até lá, abra uma exceção, e a pessoa se inscreve.'),
            $r['fim'] < $this->hoje() => throw new Recusado(Recusado::ESTADO, 'Esta rodada já terminou.'),
            default => $r,
        };
    }

    /** @return array{nome: string, telefone: string, email: string, cpf: ?string, sugestoes: array<string, string>} @throws RespostasInvalidas everything that is wrong, together */
    private static function conferir(#[\SensitiveParameter] array $dados, #[\SensitiveParameter] ?array $equipes): array
    {
        $sugestoes = [];
        $ler = static function (string $campo, callable $validar) use ($dados, &$sugestoes): string {
            $valor = $validar(Digitado::texto($dados[$campo] ?? null, $campo));
            $sugestoes += $valor->sugestao === null ? [] : [$campo => $valor->sugestao];
            return $valor->guardado ?? throw Digitado::erro($campo, (string) $valor->erro);
        };
        $semCpf = ($dados['sem_cpf'] ?? false) === true;
        $temCpf = Digitado::texto($dados['cpf'] ?? null, 'cpf') !== '';
        $certos = Digitado::todas([
            'nome' => static fn() => $ler('nome', NomePessoa::validar(...)), 'telefone' => static fn() => $ler('telefone', Telefone::validar(...)), 'email' => static fn() => $ler('email', Email::validar(...)),
            'cpf' => static fn() => match (true) {
                $semCpf && $temCpf => throw Digitado::erro('cpf', 'Escreva o CPF ou marque que a pessoa não tem, e não os dois.'),
                $semCpf => null,
                !$temCpf => throw Digitado::erro('cpf', 'Escreva o CPF, ou marque que a pessoa não tem.'),
                default => $ler('cpf', Cpf::validar(...)),
            },
            'equipes' => static fn() => self::equipes($equipes ?? []),
        ]);
        return ['sugestoes' => $sugestoes] + array_diff_key($certos, ['equipes' => 0]);
    }

    /** @return array{0: bool, 1: ?string} @throws RespostasInvalidas */
    private static function equipes(#[\SensitiveParameter] array $equipes): array
    {
        [$tem, $texto] = CartaoEquipes::conferir(['tem_vinculo' => $equipes['tem_vinculo'] ?? null, 'texto' => $equipes['texto'] ?? null]);
        return $tem === null ? throw Digitado::erro('tem_vinculo', 'Escolha sim ou não.') : [$tem, $texto];
    }

    /** What was undone has no numbers to go to. */
    private static function semNumeros(array $pessoas, bool $nova): array
    {
        return array_map(static fn(array $p) => ['candidatura_id' => null] + ($nova ? ['pessoa_id' => null] : []) + $p, $pessoas);
    }

    private static function alvo(array $r): string
    {
        return "{$r['campanha']}/{$r['codigo']}";
    }

    private function hoje(): string
    {
        return $this->relogio->now()->format('Y-m-d');
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
