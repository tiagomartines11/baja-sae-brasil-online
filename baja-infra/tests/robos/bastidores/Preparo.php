<?php
declare(strict_types=1);

namespace Robos;

use Baja\Arquivo\Armazens;
use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Rbac\RbacServices;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Voluntario\CadastroBase;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Historico;
use Baja\Voluntario\Programas;
use Baja\Voluntario\Publico;
use Baja\Voluntario\Servicos;
use DateTimeImmutable;
use RuntimeException;

/**
 * What must exist before the first robot arrives: two events of our own, the
 * people "already on file", and the roles of the HR robots.
 *
 * In real life HR loads the events from a file and gives roles on a page, long
 * before sign-up opens. No volunteer does any of this on a screen, so it is
 * not the robots' work.
 */
final class Preparo
{
    private const PAPEL = 'volunteer_hr';
    /** Who has it may also read what people with a place cannot eat. Nobody has a place here, so there must be nothing to read. */
    private const PAPEL_DO_LEITOR = 'volunteer_sensitive_reader';
    /** In how many days each event is. */
    private const COMECAM = [60, 100];
    /** If a run dies, the role ends by itself. */
    private const PAPEL_DURA = '+12 hours';

    public function __construct(private Servicos $s, private RbacServices $rbac)
    {
    }

    /**
     * Only for the test stack, whose database starts with no form at all. It
     * loads the repository's example, with everything HR can turn on: a photo
     * that is required, and the question about food already at sign-up. On
     * staging this is never called: there, HR's own forms are what we want to
     * try.
     */
    public function carregarExemplo(string $pasta): void
    {
        if ($this->eventoModelo() !== null) {
            return;
        }
        $carregador = new CadastroBase($this->s);
        foreach (['cadastro-base.json', 'inscricao.json'] as $arquivo) {
            $texto = str_replace('"EXEMPLO"', '"' . Robo::PROGRAMA . '"', (string) file_get_contents("$pasta/$arquivo"));
            $dados = json_decode($texto, true, 32, JSON_THROW_ON_ERROR);
            if (isset($dados['cadastro'])) {
                $dados['cadastro']['foto'] = Programas::FOTO_OBRIGATORIA;
                $formularios = array_column($dados['formularios'], null, 'codigo');
                $formularios['inscricao']['secoes'][] = $formularios['alimentacao']['secoes'][0];
                $dados['formularios'] = array_values($formularios);
            }
            $carregador->carregar($dados, null);
        }
    }

    /**
     * @param array<string, mixed> $plano who the robots are, made by robos/planejar.ts
     * @param User|null $autor who runs it: the HR robots' role is given in their name. Null only for a plan without HR
     * @return array<string, mixed> what a robot cannot see on the pages
     */
    public function fazer(array $plano, ?User $autor): array
    {
        self::conferirPlano($plano);
        return $this->s->banco->transacao(function () use ($plano, $autor): array {
            if (array_sum(array_column((new Limpeza($this->s->banco, new Armazens()))->olhar()['tabelas'], 'robos')) > 0) {
                throw new RuntimeException('Já há robôs aqui, de uma execução anterior. Limpe antes de começar outra.');
            }
            $this->conferirCpfs(array_filter(array_column($plano['pessoas'], 'cpf')));
            $cena = $this->criarEventos($autor?->getUserId());
            foreach ($plano['pessoas'] as $p) {
                if ($p['chegada'] !== 'nova') {
                    $this->jaNoCadastro($p, $this->s->campanhas->id(Robo::EVENTO));
                }
            }
            foreach ($plano['rh'] as $conta) {
                $this->darPapeis($conta, [self::PAPEL], $autor);
            }
            if ($plano['leitor'] !== null) {
                $this->darPapeis($plano['leitor'], [self::PAPEL, self::PAPEL_DO_LEITOR], $autor);
            }
            return $cena;
        });
    }

    /** @param string[] $papeis */
    private function darPapeis(string $conta, array $papeis, User $autor): void
    {
        $usuario = $this->s->banco->inserir('user', ['username' => $conta, 'permissions' => '']);
        foreach ($papeis as $papel) {
            $this->rbac->granting->grant($autor->getUserId(), $usuario, $papel, ScopeNode::programa(Robo::PROGRAMA), new DateTimeImmutable(self::PAPEL_DURA));
        }
    }

    /** The test is over: HR robots stop being HR. @return int how many roles were taken away */
    public function tirarPapeis(User $autor): int
    {
        $papeis = $this->s->banco->coluna('SELECT r.grant_id FROM user_role r JOIN user u USING (user_id) WHERE u.username REGEXP ? AND r.revoked_at IS NULL', [Robo::NOME_SQL]);
        $this->rbac->granting->revokeMany($autor->getUserId(), array_map('intval', $papeis));
        return count($papeis);
    }

    /** A plan is a file, and somebody may have edited it. Nobody in it may be anything but a robot. */
    private static function conferirPlano(array $plano): void
    {
        foreach ($plano['pessoas'] as $p) {
            if (!Robo::ehConta($p['conta'], $p['email']) || !Robo::ehEmail($p['email_no_cadastro'] ?? $p['email'])) {
                throw new RuntimeException('O plano tem uma conta que não é de robô.');
            }
        }
        foreach (array_filter([...$plano['rh'], $plano['leitor']]) as $conta) {
            Robo::ehNome($conta) || throw new RuntimeException('O plano tem alguém do RH que não é robô.');
        }
    }

    /** The CPFs are invented, but an invented number may be somebody's. @param string[] $cpfs */
    private function conferirCpfs(array $cpfs): void
    {
        $deAlguem = count(array_filter(array_unique($cpfs), fn(string $cpf): bool => $this->s->cpf->buscar($cpf) !== null));
        if ($deAlguem > 0) {
            throw new RuntimeException("$deAlguem CPF(s) inventado(s) já são de alguém daqui. Use outra --semente.");
        }
    }

    /**
     * Two copies of the newest event that has a sign-up form: the same form,
     * the same notice, the same parts and activities. The robots then meet
     * what volunteers will meet.
     *
     * The second is on other days, because nobody may sign up for two
     * competitions on the same ones.
     *
     * @param int|null $autorId goes to every service that makes something: with
     *                          the record of changes (PR #201) each of them asks
     *                          who did it. Until then they ignore it
     * @return array<string, mixed>
     */
    private function criarEventos(?int $autorId): array
    {
        $programas = $this->s->programas;
        $modelo = $this->eventoModelo() ?? throw new RuntimeException('Não há nenhum evento com formulário de inscrição para copiar. O RH precisa carregar um antes.');
        $programas->cadastro(Robo::PROGRAMA); // Refuses when HR has not set the registration up.
        $id = $this->criarEvento($modelo, Robo::EVENTO, 'Teste com robôs (não se inscreva)', Publico::TODOS, self::COMECAM[0], $autorId);
        $this->criarEvento($modelo, Robo::SEGUNDO_EVENTO, 'Teste com robôs, só para quem não é formado (não se inscreva)', Publico::NAO_FORMADOS, self::COMECAM[1], $autorId);

        $formulario = (int) $modelo['formulario_id'];
        $perguntas = Formularios::perguntas($this->s->formularios->montar($this->s->formularios->versaoAtual($formulario), $id));
        return [
            'eventos' => ['primeiro' => Robo::EVENTO, 'segundo' => Robo::SEGUNDO_EVENTO], 'dias_entre_eventos' => self::COMECAM[1] - self::COMECAM[0], 'programa' => Robo::PROGRAMA,
            // The pages do not say what a question is for (its "fato"), and a robot needs to know which one is the phone.
            'fatos' => array_filter(array_column($perguntas, 'fato', 'codigo')),
            'pede' => [
                'foto' => $programas->foto(Robo::PROGRAMA) === Programas::FOTO_OBRIGATORIA,
                'regras' => $programas->regras(Robo::PROGRAMA) !== null,
                'comida' => in_array(true, array_map(boolval(...), array_column($perguntas, 'sensivel')), true),
            ],
        ];
    }

    /** @param array<string, mixed> $modelo @param int $comeca in how many days it is @return int its id */
    private function criarEvento(array $modelo, string $codigo, string $nome, Publico $publico, int $comeca, ?int $autorId): int
    {
        [$banco, $rodadas] = [$this->s->banco, $this->s->rodadas];
        $dia = static fn(string $quando): string => (new DateTimeImmutable($quando))->format('Y-m-d');
        $id = $rodadas->salvarCampanha(Robo::PROGRAMA, $codigo, $nome, $dia('-1 day') . ' 00:00:00', $dia('+30 days') . ' 23:59:59', $autorId);
        $banco->executar('UPDATE voluntario_campanha SET formulario_id = ?, privacidade_texto_id = ? WHERE campanha_id = ?', [$modelo['formulario_id'], $modelo['privacidade_texto_id'], $id]);
        $this->s->campanhas->gravarPublico($id, $publico, $autorId);

        $partes = $banco->linhas("SELECT * FROM voluntario_rodada WHERE campanha_id = ? AND estado <> 'rascunho' ORDER BY ordem, rodada_id", [$modelo['campanha_id']]);
        foreach ($partes as $r) {
            // As long as the original, but always in the future: nobody signs up for last year.
            $dias = (new DateTimeImmutable($r['inicio']))->diff(new DateTimeImmutable($r['fim']))->days;
            $datas = ['inicio' => $dia("+$comeca days"), 'fim' => $dia('+' . ($comeca + $dias) . ' days')];
            $rodada = $rodadas->salvarRodada($id, $r['codigo'], $datas + $r, $autorId);
            $rodadas->clonarAtividades((int) $r['rodada_id'], $rodada, $autorId);
            $this->s->campanhas->mudarEstadoDaRodada($rodada, 'aberta', $autorId);
        }
        $this->s->campanhas->mudarEstado($id, 'aberta', $autorId); // The system checks here that nothing is missing.
        return $id;
    }

    /** @return array<string, mixed>|null */
    private function eventoModelo(): ?array
    {
        return $this->s->banco->linha(
            'SELECT * FROM voluntario_campanha WHERE programa_id = ? AND codigo NOT IN (' . Banco::marcas(Robo::EVENTOS) . ') AND formulario_id IS NOT NULL AND privacidade_texto_id IS NOT NULL ORDER BY campanha_id DESC LIMIT 1',
            [Robo::PROGRAMA, ...Robo::EVENTOS]
        );
    }

    /**
     * Somebody from an old spreadsheet: approved years ago, never opened the
     * site. Their address on file may not be the one of their forum account.
     */
    private function jaNoCadastro(array $p, int $campanhaId): void
    {
        $pessoa = $this->s->pessoas->criar(['nome' => $p['nome'], 'telefone' => $p['telefone_no_cadastro'] ?? $p['telefone']], 'manual');
        $this->s->pessoas->adicionarEmail($pessoa, $p['email_no_cadastro'] ?? $p['email']);
        $this->s->registroCadastro->criar(Robo::PROGRAMA, $pessoa, EstadoCadastro::APROVADO, 'importacao');
        foreach ($p['formacoes_no_cadastro'] as $f) {
            // As an import leaves it: nobody confirmed it yet ("confirmada_em" is empty).
            $this->s->banco->inserir('pessoa_formacao', ['pessoa_id' => $pessoa, 'nivel' => $f['level'], 'curso' => $f['course'], 'escola' => $f['school'], 'concluida' => (int) $f['finished'], 'ano_conclusao' => $f['year']]);
        }
        if ($p['historico'] === 'registrado') {
            $atividade = $this->s->cadastros->catalogoEmOrdem(Robo::PROGRAMA)[0]['atividade_catalogo_id'] ?? throw new RuntimeException('Não há nenhuma atividade no catálogo. O RH precisa carregar um antes.');
            $this->s->historico->registrar($pessoa, ['atividade_catalogo_id' => (int) $atividade, 'certeza' => Historico::ALOCADO, 'evento_texto' => 'Evento Inventado', 'ano' => 2018], null);
        }
        if ($p['chegada'] === 'convidada') {
            // Not scripts/voluntarios-convidar.php: that one invites everybody on file, real people too.
            $this->s->fila->colocar("convite:$campanhaId:$pessoa", Modelos::CONVITE, Robo::PROGRAMA, $pessoa, ['campanha_id' => $campanhaId]);
        }
    }
}
