<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Authorization;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\Formularios;
use DateTimeImmutable;

/**
 * Opening and closing sign-up (BAJAAPP-119).
 *
 * A campaign receives sign-ups while its state is "aberta" AND the time is
 * between abre_em and fecha_em. So HR can prepare everything, set it to
 * "aberta", and it starts by itself on the right day.
 *
 * abrir() first checks everything a sign-up will need. A missing e-mail text
 * must be found by HR today, and not by the first volunteer.
 */
final class Campanhas
{
    private const MOTIVO = 500;

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Textos $textos, private Formularios $formularios, private Modelos $modelos, private Programas $programas, private Pessoas $pessoas, private Publicos $publicos, private Registro $registro)
    {
    }

    /** @param array<string, mixed>|null $campanha its row */
    public static function recebendo(?array $campanha, DateTimeImmutable $agora): bool
    {
        $agora = $agora->format('Y-m-d H:i:s');
        return $campanha !== null && $campanha['estado'] === 'aberta'
            && ($campanha['abre_em'] === null || $campanha['abre_em'] <= $agora) && ($campanha['fecha_em'] === null || $campanha['fecha_em'] >= $agora);
    }

    /**
     * The campaigns receiving sign-ups now, of the program and of those under
     * it, with the rounds people can choose. Nothing here is about anybody,
     * so a page may show it without a login.
     *
     * @return list<array{campanha_id: int, codigo: string, nome: string, programa_id: string, abre_em: ?string, fecha_em: ?string, publico: string, publico_rotulo: string, rodadas: list<array{rodada_id: int, codigo: string, nome: string, conclusao: string, inicio: string, fim: string, evento: ?string}>}>
     *         Without the rounds of a test event, and without a campaign that has no other.
     *         publico: Publico, with its words in publico_rotulo; conclusao: "presenca" (people go there) or "entrega" (reports); evento: the event's name, null until HR links it
     */
    public function abertas(string $programaId): array
    {
        $abertas = array_filter(
            $this->banco->linhas("SELECT * FROM voluntario_campanha WHERE estado = 'aberta' ORDER BY fecha_em IS NULL, fecha_em, campanha_id"),
            fn(array $c) => self::recebendo($c, $this->relogio->now()) && in_array($programaId, $this->cadastros->programaEAcima((string) $c['programa_id']), true)
        );
        $ids = array_column($abertas, 'campanha_id');
        $rodadas = $soDeTeste = [];
        foreach ($ids === [] ? [] : $this->banco->linhas(
            "SELECT r.campanha_id, r.rodada_id, r.codigo, r.nome, r.conclusao, r.inicio, r.fim, e.nome AS evento, COALESCE(e.teste, 0) AS teste FROM voluntario_rodada r LEFT JOIN evento e USING (evento_id)
             WHERE r.estado = 'aberta' AND r.campanha_id IN (" . Banco::marcas($ids) . ') ORDER BY r.ordem, r.rodada_id',
            $ids
        ) as $r) {
            if ($r['teste']) {
                $soDeTeste[$r['campanha_id']] = true;
                continue;
            }
            $rodadas[$r['campanha_id']][] = array_replace(array_diff_key($r, ['campanha_id' => 0, 'teste' => 0]), ['rodada_id' => (int) $r['rodada_id'], 'evento' => NomeEvento::limpo($r['evento'])]);
        }
        $abertas = array_filter($abertas, static fn(array $c): bool => isset($rodadas[$c['campanha_id']]) || !isset($soDeTeste[$c['campanha_id']]));
        return array_values(array_map(static fn(array $c) => ['campanha_id' => (int) $c['campanha_id']] + array_intersect_key($c, array_flip(['codigo', 'nome', 'programa_id', 'abre_em', 'fecha_em', 'publico']))
            + ['publico_rotulo' => Publico::from($c['publico'])->rotulo(), 'rodadas' => $rodadas[$c['campanha_id']] ?? []], $abertas));
    }

    /**
     * The open campaigns that are for this person, in the format of
     * abertas(): their audience, or HR let them in, or they already signed up.
     *
     * @return array{campanhas: list<array<string, mixed>>, falta_formacao: bool} falta_formacao: there are more, and which one is theirs depends on their education, which we don't know yet
     */
    public function paraPessoa(string $programaId, int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $enviadas = $this->banco->coluna("SELECT campanha_id FROM voluntario_inscricao WHERE estado = 'enviada' AND enviada_em IS NOT NULL AND pessoa_id IN (" . Banco::marcas($registros) . ')', $registros);
        [$dela, $falta] = [[], false];
        foreach ($this->abertas($programaId) as $c) {
            $serve = in_array($c['campanha_id'], $enviadas) ? true : $this->publicos->serve($c, $pessoaId);
            $falta = $falta || $serve === null;
            $dela = $serve === true ? [...$dela, $c] : $dela;
        }
        return ['campanhas' => $dela, 'falta_formacao' => $falta];
    }

    /** Who it is for. Needs voluntario.manage. Whoever already signed up stays. @throws Recusado SEM_PERMISSAO */
    public function definirPublico(int $campanhaId, Publico $publico, User $autor): void
    {
        $this->exigir($campanhaId, $autor);
        $this->gravarPublico($campanhaId, $publico, $autor->getUserId());
    }

    /**
     * Lets one person sign up to a campaign that is not for them. Needs
     * voluntario.manage.
     *
     * @param string $motivo for HR only
     * @throws Recusado SEM_PERMISSAO; NAO_EXISTE
     */
    public function abrirExcecao(int $campanhaId, int $pessoaId, string $motivo, User $autor): void
    {
        $this->exigir($campanhaId, $autor);
        $motivo = trim($motivo);
        if ($motivo === '' || mb_strlen($motivo) > self::MOTIVO) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'Escreva o motivo, com até ' . self::MOTIVO . ' letras.');
        }
        $this->pessoas->nome($pessoaId); // Refuses a person that does not exist.
        $pessoaId = $this->pessoas->sobrevivente($pessoaId);
        $this->registro->mudanca(Assunto::EXCECAO, [$campanhaId, $pessoaId], Quem::usuario($autor->getUserId()), fn() => $this->banco->executar(
            'INSERT INTO voluntario_campanha_excecao (campanha_id, pessoa_id, motivo, autor_id, criado_em) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE motivo = VALUES(motivo), autor_id = VALUES(autor_id), criado_em = VALUES(criado_em)',
            [$campanhaId, $pessoaId, $motivo, $autor->getUserId(), $this->relogio->now()->format('Y-m-d H:i:s')]
        ));
    }

    /** Takes it back. A sign-up already sent stays. @throws Recusado SEM_PERMISSAO */
    public function tirarExcecao(int $campanhaId, int $pessoaId, User $autor): void
    {
        $this->exigir($campanhaId, $autor);
        $this->banco->transacao(function () use ($campanhaId, $pessoaId, $autor): void {
            foreach ($this->pessoas->registros($pessoaId) as $id) {
                $this->registro->mudanca(Assunto::EXCECAO, [$campanhaId, $id], Quem::usuario($autor->getUserId()), fn() => $this->banco->executar('DELETE FROM voluntario_campanha_excecao WHERE campanha_id = ? AND pessoa_id = ?', [$campanhaId, $id]));
            }
        });
    }

    /**
     * Who HR let in, the last one first. Needs voluntario.manage.
     *
     * @return list<array{pessoa_id: int, nome: string, motivo: string, criado_em: string}>
     * @throws Recusado SEM_PERMISSAO
     */
    public function excecoes(int $campanhaId, User $leitor): array
    {
        $this->exigir($campanhaId, $leitor);
        return array_map(fn(array $e) => ['pessoa_id' => $id = $this->pessoas->sobrevivente((int) $e['pessoa_id']), 'nome' => $this->pessoas->nome($id)] + $e,
            $this->banco->linhas('SELECT pessoa_id, motivo, criado_em FROM voluntario_campanha_excecao WHERE campanha_id = ? ORDER BY criado_em DESC, pessoa_id', [$campanhaId]));
    }

    /** @return array<string, mixed> its row */
    public function ler(int $campanhaId): array
    {
        return $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$campanhaId]) ?? throw new Recusado(Recusado::NAO_EXISTE, 'Evento não encontrado.');
    }

    /** @throws Recusado NAO_EXISTE */
    public function id(string $codigo): int
    {
        return (int) ($this->banco->valor('SELECT campanha_id FROM voluntario_campanha WHERE codigo = ?', [$codigo]) ?? throw new Recusado(Recusado::NAO_EXISTE, "Não existe a campanha \"$codigo\"."));
    }

    public function configurar(int $campanhaId, ?string $formulario, ?string $privacidade, ?int $autorId): void
    {
        $programa = (string) $this->ler($campanhaId)['programa_id'];
        $valores = [$formulario === null ? null : $this->formularios->id($programa, $formulario), $privacidade === null ? null : $this->textos->id($programa, $privacidade)];
        $this->mudar($campanhaId, $autorId, 'formulario_id = ?, privacidade_texto_id = ?', $valores);
    }

    /** For the command that loads the file: it does not check who asks. */
    public function gravarPublico(int $campanhaId, Publico $publico, ?int $autorId): void
    {
        $this->mudar($campanhaId, $autorId, 'publico = ?', [$publico->value]);
    }

    /** The event it is part of, as HR calls it: campaigns of one program with the same name are shown together (Preparo\Grupos). Null: none given. Does not check who asks. */
    public function gravarNomeDoEvento(int $campanhaId, ?string $nome, ?int $autorId): void
    {
        $nome = $nome === null ? null : trim($nome);
        if ($nome === '' || mb_strlen((string) $nome) > 120) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O evento precisa de um nome, com até 120 letras.');
        }
        $this->mudar($campanhaId, $autorId, 'evento_nome = ?', [$nome]);
    }

    /** @param string $estado rascunho, aberta or encerrada */
    public function mudarEstado(int $campanhaId, string $estado, ?int $autorId): void
    {
        $this->conferirEstado($estado);
        if ($estado === 'aberta') {
            $faltas = $this->oQueFalta($campanhaId);
            if ($faltas !== []) {
                throw new Recusado(Recusado::ESTADO, "A campanha ainda não pode abrir:\n- " . implode("\n- ", $faltas));
            }
        }
        $this->mudar($campanhaId, $autorId, 'estado = ?', [$estado]);
    }

    /** Only the open rounds of a campaign are offered. */
    public function mudarEstadoDaRodada(int $rodadaId, string $estado, ?int $autorId): void
    {
        $this->conferirEstado($estado);
        $this->registro->mudanca(Assunto::RODADA, $rodadaId, Quem::usuario($autorId), fn() => $this->banco->executar('UPDATE voluntario_rodada SET estado = ? WHERE rodada_id = ?', [$estado, $rodadaId]));
    }

    /** @return string[] what HR still has to do before sign-up can open */
    public function oQueFalta(int $campanhaId): array
    {
        return array_column($this->faltas($campanhaId), 'texto');
    }

    /** The same, with where it is solved: datas, privacidade, rodadas, formulario, emails or programa. @return list<array{sobre: string, texto: string}> */
    public function faltas(int $campanhaId): array
    {
        $c = $this->ler($campanhaId);
        $faltas = [];
        $falta = static function (string $sobre, string $texto) use (&$faltas): void {
            $faltas[] = ['sobre' => $sobre, 'texto' => $texto];
        };
        $tentar = static function (string $sobre, callable $f) use ($falta): void {
            try {
                $f();
            } catch (Recusado $e) {
                $falta($sobre, $e->getMessage());
            }
        };
        if ($c['abre_em'] !== null && $c['fecha_em'] !== null && $c['fecha_em'] <= $c['abre_em']) {
            $falta('datas', 'A data de fechar é antes da de abrir.');
        }
        if ($c['privacidade_texto_id'] === null) {
            $falta('privacidade', 'Falta o aviso de privacidade ("privacidade").');
        }
        if ($this->banco->valor("SELECT 1 FROM voluntario_rodada WHERE campanha_id = ? AND estado = 'aberta' LIMIT 1", [$campanhaId]) === null) {
            $falta('rodadas', 'Nenhuma rodada está aberta.');
        }
        if ($c['formulario_id'] === null) {
            $falta('formulario', 'Falta o formulário de inscrição ("formulario").');
        } else {
            $tentar('formulario', function () use ($c, $campanhaId): void {
                // Every round the form names must exist, and offer something to choose.
                foreach (Formularios::perguntas($this->formularios->montar($this->formularios->versaoAtual((int) $c['formulario_id']), $campanhaId)) as $p) {
                    $codigos = array_column($p['opcoes'] ?? [], 'codigo');
                    if ($p['opcoes'] === [] || count(array_unique($codigos)) !== count($codigos)) {
                        throw new Recusado(Recusado::ESTADO, "A pergunta \"{$p['codigo']}\" ficou sem opções, ou com duas de mesmo código: confira as atividades da rodada.");
                    }
                }
            });
        }
        // The profile of whoever signs up needs the program's privacy notice.
        $tentar('programa', fn() => $this->programas->cadastro((string) $c['programa_id']));
        foreach (Modelos::obrigatorios() as $codigo) {
            $tentar('emails', fn() => $this->modelos->id((string) $c['programa_id'], $codigo, $campanhaId));
        }
        foreach (Modelos::codigos() as $codigo) {
            $tentar('emails', fn() => $this->modelos->conferirLinks((string) $c['programa_id'], $codigo, $campanhaId));
        }
        $tentar('programa', fn() => $this->modelos->remetente((string) $c['programa_id']));
        return $faltas;
    }

    /** @param string $atribuicoes SQL written here, never from outside */
    private function mudar(int $campanhaId, ?int $autorId, string $atribuicoes, array $valores): void
    {
        $this->registro->mudanca(Assunto::CAMPANHA, $campanhaId, Quem::usuario($autorId), fn() => $this->banco->executar("UPDATE voluntario_campanha SET $atribuicoes WHERE campanha_id = ?", [...$valores, $campanhaId]));
    }

    /** @throws Recusado SEM_PERMISSAO */
    private function exigir(int $campanhaId, User $user): void
    {
        if (!Authorization::can($user, Permission::VOLUNTARIO_MANAGE, ScopeNode::programa((string) $this->ler($campanhaId)['programa_id']))) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem permissão para isto.');
        }
    }

    private function conferirEstado(string $estado): void
    {
        if (!in_array($estado, ['rascunho', 'aberta', 'encerrada'], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O estado deve ser rascunho, aberta ou encerrada.');
        }
    }
}
