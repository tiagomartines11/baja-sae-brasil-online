<?php
declare(strict_types=1);

namespace Baja\Voluntario\Selecao;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Candidaturas;
use Baja\Voluntario\Pagina;

/**
 * The runs of the selection of a round (BAJAAPP-119).
 *
 *     rodar()   copies everything the decision needs, decides (Motor), and
 *               stores a PROPOSAL. Nobody's state changes and nothing is sent.
 *     mudar()   a person of HR disagrees about somebody, with a reason. The
 *               proposal is worked out again from the SAME copies and the same
 *               draw, so the limits still hold: a place given to one person
 *               may be another's no more, and the answer says whose.
 *     aprovar() when enough people approved, the candidates get their states
 *               and their lines. They still read "Inscrito" until HR
 *               publishes the round (Publicacao).
 *
 * AN APPROVAL COUNTS for one exact result of one exact input. Changing the
 * proposal, the demand, the rules, the limit or the hours of the round undoes
 * it, also after it took effect: until a new run is approved, the round
 * cannot be published.
 *
 * Seeing and running need voluntario.manage. Changing and approving need
 * voluntario.approve.
 */
final class Selecoes
{
    /** What a person may decide about somebody in a proposal. */
    public const DECISOES = ['selecionar', 'concorrer', 'espera', 'nao_elegivel'];

    public function __construct(private Banco $banco, private Clock $relogio, private Entrada $entrada, private Candidaturas $candidaturas)
    {
    }

    /** @return list<array{selecao_id: int, estado: string, criado_em: string, por: ?string, aprovada_em: ?string}> the newest first */
    public function daRodada(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * What is still missing before a run, in words. Empty: it can run.
     *
     * @return string[]
     */
    public function falta(int $rodadaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * @param string|null $semente of the draw; null for a new one
     * @return int selecao_id. What people changed in the last proposal of the round comes along
     * @throws Recusado ESTADO: something is missing (falta), or the result is already published
     */
    public function rodar(int $rodadaId, User $autor, ?string $semente = null): int
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * The head of a run: everything but the people.
     *
     * @return array{selecao_id: int, rodada_id: int, estado: string, criado_em: string, por: ?string, semente: string, regra_versao: int, regra_publicada: bool,
     *         contagem: array{selecionado: int, lista_de_espera: int, nao_elegivel: int, decidir: int}, limite: int, reservadas: array{lugares: int, ocupadas: int},
     *         faltas: list<array{demanda_id: int, dia: ?string, atividades: string[], quantidade: int, faltam: int}>,
     *         aprovacoes: list<array{quem: ?string, quando: string, vale: bool}>, aprovacoes_necessarias: int, aprovada_em: ?string,
     *         desatualizada: string[]}
     *         faltas: lines with places nobody fills. desatualizada: what changed since the run, in words; not empty: it cannot be approved, run again
     */
    public function ler(int $selecaoId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * The people of a run: the selected, then the waitlist in order, then the others.
     *
     * @param array{resultado?: string, texto?: string, faixa?: string, dia?: string, atividade?: string, alterado?: string, reservado?: string} $filtros
     *        resultado: selecionado, lista_de_espera, nao_elegivel or decidir; texto: part of a name, nickname or e-mail; faixa: number of the priority;
     *        dia: AAAA-MM-DD, counted on a line of that day; atividade: atividade_id, counted there or below; alterado, reservado: "sim"
     * @return Pagina each item: candidatura_id, pessoa_id, nome, apelido, resultado, ordem, faixa (numero and nome, or null), reservado, motivo, cargo,
     *         lugares (demanda_id, dia, atividades), alteracao (alteracao_id, decisao, motivo, quem, quando, or null)
     */
    public function candidatos(int $selecaoId, array $filtros, User $leitor, int $pagina = 1): Pagina
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** @return array<string, mixed> one item of candidatos(), and "fatos": what the rules read about the person (codigo, nome, valor) */
    public function candidato(int $selecaoId, int $candidaturaId, User $leitor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * Decides about one or several people at once.
     *
     * @param int[]  $candidaturaIds
     * @param string $decisao selecionar: has a place, before everybody else. concorrer: goes through the rules, and what is missing does not stop them.
     *               espera: on the waitlist. nao_elegivel: kept out by a published rule, only for one that has a public text
     * @param int|null $regra for nao_elegivel: which rule of "elegibilidade", 1 being the first
     * @return list<array{candidatura_id: int, nome: string, de: string, para: string}> everybody whose result changed, also the ones nobody decided about
     * @throws Recusado ESTADO: the run is not a proposal any more, or the registration was not approved, and then only "espera" is possible
     */
    public function mudar(int $selecaoId, array $candidaturaIds, string $decisao, string $motivo, User $autor, ?int $regra = null): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** Takes back what was decided about somebody. @return list<array{candidatura_id: int, nome: string, de: string, para: string}> as in mudar() */
    public function desfazer(int $selecaoId, int $candidaturaId, User $autor): array
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /**
     * @return bool true: it had enough approvals and took effect. False: waiting for others
     * @throws Recusado ESTADO: somebody still needs a decision, the rules are a draft, or something changed since the run. EM_USO: this user already approved it
     */
    public function aprovar(int $selecaoId, User $autor): bool
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }

    /** Does the stored run give the same result when done again? False means the code changed (algoritmo) or somebody was erased. */
    public function reproduz(int $selecaoId, User $leitor): bool
    {
        throw new \LogicException('BAJAAPP-119, stage 3: not written yet.');
    }
}
