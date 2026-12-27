<?php
declare(strict_types=1);

namespace Robos;

use Baja\Model\User;
use Baja\Model\UserQuery;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Servicos;
use Closure;
use RuntimeException;

/**
 * What HR does from the closed sign-up to the end of the waitlist: demand,
 * rules, selection, approval, publishing, calling.
 *
 * THIS IS THE ONLY PLACE WHERE A ROBOT DOES NOT GO THROUGH THE SITE. These
 * steps have no address in the API yet (BAJAAPP-131), so here they call the
 * system's services, as the two HR robots. When the API has them, this file
 * goes away and robos/selecao.ts, which asks for each step, sends requests.
 *
 * On the way it also tries what must NOT work, and writes down whether it was
 * refused. The rules it checks are named in robos/diario.ts.
 */
final class Selecao
{
    /** The robots' own competition: a round needs one. The table's key has 4 letters. */
    public const EVENTO = 'ROBO';
    public const TITULO = 'Teste com robôs';
    /** As in robos/cena.ts: if this ever reaches a volunteer, it is noticed. */
    private const NOTA = 'NOTA-INTERNA-DO-RH: ';
    private const CHAMADAS = 10;

    private User $uma;
    private User $outra;
    private int $rodada;
    private string $parte;
    /** @var array{checagens: list<array<string, mixed>>, feitos: array<string, int>, tempos: list<array{0: string, 1: int}>} */
    private array $notas = ['checagens' => [], 'feitos' => [], 'tempos' => []];

    /** @param Closure(list<array{0: string, 1: int, 2: int}>): list<bool> $aoMesmoTempo calls several people at the same instant: [HR's account, candidacy, line], and which ones worked. See AoMesmoTempo */
    public function __construct(private Servicos $s, private Closure $aoMesmoTempo)
    {
        [$this->uma, $this->outra] = array_map(static fn(string $conta): User => UserQuery::create()->findOneByUsername($conta) ?? throw new RuntimeException('Os robôs do RH não estão aqui.'), Robo::RH);
        $r = $s->banco->linha("SELECT r.rodada_id, r.codigo FROM voluntario_rodada r JOIN voluntario_campanha c USING (campanha_id) WHERE c.codigo = ? AND r.conclusao = 'presenca' ORDER BY r.ordem, r.rodada_id LIMIT 1", [Robo::EVENTO])
            ?? throw new RuntimeException('O evento dos robôs não tem uma parte presencial.');
        [$this->rodada, $this->parte] = [(int) $r['rodada_id'], $r['codigo']];
    }

    /**
     * @return array<string, mixed> what was checked, done and timed in this step, and where each robot is now ("estados"): the truth from inside, for the robots to compare with what each person reads
     */
    public function passo(string $qual): array
    {
        $this->notas = ['checagens' => [], 'feitos' => [], 'tempos' => []];
        match ($qual) {
            'escolher' => $this->escolher(),
            'publicar' => $this->publicar(),
            'chamar' => $this->chamar(),
        };
        return $this->notas + ['parte' => $this->parte, 'estados' => array_column($this->candidatos(), 'estado', 'robo')];
    }

    // ---- Step 1: from the demand to an approved selection. Nobody may notice ----

    private function escolher(): void
    {
        $this->vincularEvento();
        $this->s->ajustes->mudarHoras($this->rodada, Necessidade::HORAS[0], Necessidade::HORAS[1], $this->uma);
        $this->s->ajustes->mudarLimite($this->rodada, $limite = Necessidade::limite(count($this->candidatos('inscrito'))), $this->uma);
        $this->s->ajustes->mudarAprovacoes($this->rodada, 2, $this->uma);

        $opcoes = $this->s->demandas->opcoes($this->rodada, $this->uma);
        foreach (Necessidade::linhas($opcoes, $limite) as $linha) {
            $this->s->demandas->salvar($this->rodada, null, $linha, $this->uma);
            $this->fez('linhas da demanda');
        }
        $this->lider($opcoes);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, Necessidade::regras($opcoes['dias']), $this->uma), $this->outra);
        $this->pedidosDeChefes();

        $selecao = $this->rodar();
        $this->discordar($selecao);
        $this->aprovarADois($selecao);

        // The demand changes after the approval: what was approved is not what the event needs any more.
        $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$opcoes['atividades'][0]['atividade_id']], 'dia' => $opcoes['dias'][0], 'quantidade' => 1], $this->uma);
        $this->confere('aprovacao_cai', 'publicar com a aprovação velha', $this->recusa(fn() => $this->s->publicacao->publicar($this->rodada, $this->outra)), 'foi publicado');
        $this->aprovarADois($this->rodar());

        // HR does not want this one. Until the result is out, they must not notice either.
        $recusado = $this->candidatos('selecionado')[0];
        $this->s->candidatos->decidir($recusado['id'], EstadoCandidatura::RECUSADO, self::NOTA . 'recusa inventada', $this->uma);
        $this->fez('recusados na seleção');
    }

    private function vincularEvento(): void
    {
        // Not active, so it is on no public page.
        $this->s->banco->inserir('evento', ['evento_id' => self::EVENTO, 'titulo' => self::TITULO, 'nome' => self::TITULO, 'ativo' => 0, 'programa_id' => Robo::PROGRAMA]);
        $this->s->rodadas->vincularEvento($this->rodada, self::EVENTO);
    }

    /** A volunteer leads the first activity: they write its demand, and nobody else's. */
    private function lider(array $opcoes): void
    {
        $raizes = array_values(array_filter($opcoes['atividades'], static fn(array $a): bool => $a['parent_id'] === null));
        $quem = $this->candidatos('inscrito', comConta: true)[0];
        $this->s->lideres->nomear($raizes[0]['atividade_id'], $quem['pessoa'], $this->uma);
        $lider = UserQuery::create()->findOneByUsername($quem['robo']) ?? throw new RuntimeException('Quem lidera ficou sem login.');
        $linha = static fn(array $atividade): array => ['atividades' => [$atividade['atividade_id']], 'dia' => $opcoes['dias'][0], 'quantidade' => 1];
        $this->confere('lider_no_seu', 'escrever a demanda da sua atividade', !$this->recusa(fn() => $this->s->demandas->salvar($this->rodada, null, $linha($raizes[0]), $lider)), 'foi recusado', $quem['robo']);
        if (isset($raizes[1])) {
            $this->confere('lider_no_seu', 'escrever a demanda de outra atividade', $this->recusa(fn() => $this->s->demandas->salvar($this->rodada, null, $linha($raizes[1]), $lider)), 'foi aceito', $quem['robo']);
        }
        $this->fez('líderes de atividade');
    }

    /** One request more than the rules accept. */
    private function pedidosDeChefes(): void
    {
        foreach (array_slice($this->candidatos('inscrito'), 0, Necessidade::PEDIDOS + 1) as $i => $c) {
            $recusou = $this->recusa(fn() => $this->s->pedidosChefe->registrar($this->rodada, $c['pessoa'], 'Chefe inventado', self::NOTA . 'pedido inventado', $this->uma));
            $this->confere('limite_de_pedidos', 'pedido de um chefe', $recusou === ($i >= Necessidade::PEDIDOS), $recusou ? 'foi recusado, e cabia' : 'foi aceito, e passava do limite', $c['robo']);
        }
    }

    /** Runs it, and decides about everybody the system would not decide about alone. @return int selecao_id */
    private function rodar(): int
    {
        $selecao = $this->cronometrar('RH: rodar a seleção', fn(): int => $this->s->selecoes->rodar($this->rodada, $this->uma, 'robos'));
        $this->fez('seleções rodadas');
        $duvidas = $this->da($selecao, 'decidir');
        if ($duvidas !== []) {
            $this->confere('decidir_antes', 'aprovar com alguém por decidir', $this->recusa(fn() => $this->aprovar($selecao, $this->uma)), 'foi aprovada');
        }
        // Without an approved registration, or an evaluated answer about teams, nobody can give them a place: only the waitlist.
        $presos = array_filter($duvidas, static fn(array $c): bool => array_intersect($c['bloqueios'], ['cadastro', 'relacao']) !== []);
        foreach ($presos as $c) {
            foreach (['selecionar', 'concorrer'] as $decisao) {
                $this->confere('sem_atalho', "decidir \"$decisao\"", $this->recusa(fn() => $this->decidir($selecao, [$c], $decisao)), 'foi aceito', $c['robo']);
            }
        }
        $this->decidir($selecao, $presos, 'espera');
        $this->decidir($selecao, array_diff_key($duvidas, $presos), 'concorrer');
        return $selecao;
    }

    /** HR does not agree with everything: somebody comes in, somebody goes out, and a rule is set aside for a third. */
    private function discordar(int $selecao): void
    {
        $livres = array_filter($this->da($selecao, 'lista_de_espera'), static fn(array $c): bool => $c['bloqueios'] === []);
        $this->decidir($selecao, array_slice($livres, -1), 'selecionar');
        $this->decidir($selecao, array_slice($this->da($selecao, 'selecionado'), 0, 1), 'nao_elegivel', 1);
        $this->decidir($selecao, array_slice(array_filter($this->da($selecao, 'nao_elegivel'), static fn(array $c): bool => $c['bloqueios'] === ['regra']), 0, 1), 'concorrer');
    }

    private function aprovarADois(int $selecao): void
    {
        $this->confere('aprovacao_a_dois', 'primeira aprovação', !$this->aprovar($selecao, $this->uma), 'valeu com uma pessoa só');
        $this->confere('aprovacao_a_dois', 'a mesma pessoa aprovar outra vez', $this->recusa(fn() => $this->aprovar($selecao, $this->uma)), 'foi aceito');
        $this->confere('aprovacao_a_dois', 'segunda aprovação', $this->cronometrar('RH: aprovar a seleção', fn(): bool => $this->aprovar($selecao, $this->outra)), 'não valeu com duas pessoas');
        $this->confere('sorteio_repete', 'refazer a seleção', $this->s->selecoes->reproduz($selecao, $this->uma), 'deu outro resultado');
    }

    // ---- Step 2: everybody can read it --------------------------------------------

    private function publicar(): void
    {
        $previa = $this->s->publicacao->previa($this->rodada, $this->uma);
        $this->cronometrar('RH: publicar o resultado', fn() => $this->s->publicacao->publicar($this->rodada, $this->outra));
        $this->confere('publica_uma_vez', 'publicar de novo', $this->recusa(fn() => $this->s->publicacao->publicar($this->rodada, $this->uma)), 'foi aceito');
        $conta = array_count_values(array_column($this->candidatos(), 'estado')) + ['selecionado' => 0, 'lista_de_espera' => 0, 'nao_elegivel' => 0, 'recusado' => 0];
        $certa = $previa['selecionados'] === $conta['selecionado'] && $previa['lista_de_espera'] + $previa['sem_resultado'] === $conta['lista_de_espera']
            && $previa['nao_elegiveis'] === $conta['nao_elegivel'] && $previa['recusados'] === $conta['recusado'];
        $this->confere('previa_certa', 'ler a prévia e publicar', $certa, 'a prévia dizia outros números');
        foreach (['selecionado' => 'selecionados', 'lista_de_espera' => 'na lista de espera', 'nao_elegivel' => 'não elegíveis'] as $estado => $rotulo) {
            $this->fez($rotulo, $conta[$estado]);
        }
    }

    // ---- Step 3: somebody left, and the waitlist fills the places --------------------

    private function chamar(): void
    {
        $limite = (int) $this->s->ajustes->ler($this->rodada, $this->uma)['limite_pessoas'];
        $cheia = fn(): bool => count($this->candidatos('selecionado')) >= $limite;
        for ($n = 0; $n < self::CHAMADAS && !$cheia() && ($vaga = $this->vagaQueAlguemPreenche()) !== null; $n++) {
            [$demanda, $c] = $vaga;
            $this->cronometrar('RH: chamar da lista de espera', fn() => $this->s->candidatos->chamar($c['candidatura_id'], [$demanda], self::NOTA . 'chamada inventada', $this->uma, $c['confirmar']));
            $this->fez('chamados da lista de espera');
        }
        $this->oUltimoLugar();
    }

    /** @return array{0: int, 1: array<string, mixed>}|null an open line and the first on the waitlist who may have it */
    private function vagaQueAlguemPreenche(): ?array
    {
        foreach ($this->s->candidatos->vagas($this->rodada, $this->uma) as $vaga) {
            $podem = $vaga['cabem'] > 0 ? $this->livresPara($vaga['demanda_id']) : [];
            if ($podem !== []) {
                return [$vaga['demanda_id'], $podem[0]];
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> who on the waitlist fits this line, without whom nobody may call yet */
    private function livresPara(int $demanda): array
    {
        $aprovada = array_column($this->s->selecoes->daRodada($this->rodada, $this->uma), 'selecao_id', 'estado')['aprovada'];
        $daEspera = array_column($this->da($aprovada, 'lista_de_espera'), 'bloqueios', 'candidatura_id');
        return array_values(array_filter($this->s->candidatos->quemCabe($demanda, $this->uma)->itens, static fn(array $c): bool => array_intersect($daEspera[$c['candidatura_id']] ?? [], ['cadastro', 'relacao']) === []));
    }

    /** One place left, two people of HR, each calling somebody else at the same instant. Then the round is full. */
    private function oUltimoLugar(): void
    {
        $opcoes = $this->s->demandas->opcoes($this->rodada, $this->uma);
        $nova = fn(string $dia): int => $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$opcoes['atividades'][count($opcoes['atividades']) - 1]['atividade_id']], 'dia' => $dia, 'quantidade' => 1], $this->uma);
        foreach ($opcoes['dias'] as $dia) {
            $demanda = $nova($dia);
            $livres = $this->livresPara($demanda);
            if (count($livres) < 2) {
                $this->s->demandas->fechar($demanda, $this->uma);
                continue;
            }
            $this->s->ajustes->mudarLimite($this->rodada, count($this->candidatos('selecionado')) + 1, $this->uma);
            $valeram = count(array_filter(($this->aoMesmoTempo)([[Robo::RH[0], $livres[0]['candidatura_id'], $demanda], [Robo::RH[1], $livres[1]['candidatura_id'], $demanda]])));
            $this->confere('ultimo_lugar', 'chamar duas pessoas ao mesmo tempo', $valeram === 1, "valeram $valeram chamadas");
            $outra = $nova($dia);
            $sobrou = $this->livresPara($outra)[0] ?? null;
            if ($sobrou !== null) {
                $this->confere('rodada_cheia', 'chamar alguém com a rodada cheia', $this->recusa(fn() => $this->chamarUma(Robo::RH[0], $sobrou['candidatura_id'], $outra)), 'foi aceito');
            }
            return;
        }
    }

    /** One call, by one of the HR robots, of somebody in the robots' event. AoMesmoTempo runs it in a program of its own. */
    public function chamarUma(string $conta, int $candidatura, int $demanda): void
    {
        in_array($candidatura, array_column($this->candidatos(), 'id'), true) || throw new RuntimeException('Esta inscrição não é de robô.');
        $this->s->candidatos->chamar($candidatura, [$demanda], self::NOTA . 'chamada inventada', $conta === Robo::RH[0] ? $this->uma : $this->outra, true);
    }

    // ---- Help -----------------------------------------------------------------------

    private function aprovar(int $selecao, User $quem): bool
    {
        return $this->s->selecoes->aprovar($selecao, $quem, $this->s->selecoes->ler($selecao, $quem)['impressao']);
    }

    /** @param array<array<string, mixed>> $quem */
    private function decidir(int $selecao, array $quem, string $decisao, ?int $regra = null): void
    {
        if ($quem !== []) {
            $this->s->selecoes->mudar($selecao, array_values(array_column($quem, 'candidatura_id')), $decisao, self::NOTA . 'decisão inventada', $this->uma, $regra);
            $this->fez("decisões do RH na seleção: $decisao", count($quem));
        }
    }

    /** @return list<array<string, mixed>> everybody with this result in a run, from every page, with the robot they are */
    private function da(int $selecao, string $resultado): array
    {
        $robos = array_column($this->candidatos(), 'robo', 'id');
        $todos = [];
        do {
            $pagina = $this->s->selecoes->candidatos($selecao, ['resultado' => $resultado], $this->uma, ($pagina->pagina ?? 0) + 1);
            $todos = [...$todos, ...$pagina->itens];
        } while ($pagina->itens !== [] && count($todos) < $pagina->total);
        return array_map(static fn(array $c): array => $c + ['robo' => $robos[$c['candidatura_id']]], $todos);
    }

    /**
     * The robots who signed up for this part, by number. Only robots: nobody
     * else is ever in the list, so nobody else can be chosen from it.
     *
     * @return list<array{robo: string, id: int, pessoa: int, estado: string}>
     */
    private function candidatos(?string $estado = null, bool $comConta = false): array
    {
        $linhas = $this->s->banco->linhas(
            Pessoas::DONO . ", nomes AS (SELECT d.raiz, MIN(REGEXP_SUBSTR(e.email, 'robo-[0-9]{3}')) AS robo FROM pessoa_email e JOIN dono d USING (pessoa_id) WHERE e.email LIKE ? GROUP BY d.raiz)
             SELECT n.robo, c.candidatura_id, n.raiz, c.estado, p.forum_user_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id) JOIN nomes n ON n.raiz = d.raiz
             JOIN pessoa p ON p.pessoa_id = n.raiz WHERE c.rodada_id = ? ORDER BY n.robo",
            ['%' . Robo::DOMINIO, $this->rodada]
        );
        $querem = array_filter($linhas, static fn(array $l): bool => ($estado === null || $l['estado'] === $estado) && (!$comConta || $l['forum_user_id'] !== null));
        return array_map(static fn(array $l): array => ['robo' => $l['robo'], 'id' => (int) $l['candidatura_id'], 'pessoa' => (int) $l['raiz'], 'estado' => $l['estado']], array_values($querem));
    }

    /** Did the system say no? Any other error is not a "no", and stops the robots. */
    private function recusa(callable $tentar): bool
    {
        try {
            $tentar();
            return false;
        } catch (Recusado) {
            return true;
        }
    }

    private function confere(string $regra, string $passo, bool $certo, string $detalhe, string $robo = '(RH)'): void
    {
        $this->notas['checagens'][] = ['regra' => $regra, 'robo' => $robo, 'passo' => "RH: $passo", 'certo' => $certo, 'detalhe' => $detalhe];
    }

    private function fez(string $oQue, int $vezes = 1): void
    {
        $this->notas['feitos'][$oQue] = ($this->notas['feitos'][$oQue] ?? 0) + $vezes;
    }

    private function cronometrar(string $passo, callable $fazer): mixed
    {
        $inicio = hrtime(true);
        $resposta = $fazer();
        $this->notas['tempos'][] = [$passo, intdiv(hrtime(true) - $inicio, 1_000_000)];
        return $resposta;
    }
}
