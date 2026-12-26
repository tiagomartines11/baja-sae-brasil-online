<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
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
    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Textos $textos, private Formularios $formularios, private Modelos $modelos, private Programas $programas)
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
     * @return list<array{campanha_id: int, codigo: string, nome: string, programa_id: string, abre_em: ?string, fecha_em: ?string, rodadas: list<array{rodada_id: int, codigo: string, nome: string, conclusao: string, inicio: string, fim: string, evento: ?string}>}>
     *         conclusao: "presenca" (people go there) or "entrega" (reports); evento: the event's name, null until HR links it
     */
    public function abertas(string $programaId): array
    {
        $abertas = array_filter(
            $this->banco->linhas("SELECT * FROM voluntario_campanha WHERE estado = 'aberta' ORDER BY fecha_em IS NULL, fecha_em, campanha_id"),
            fn(array $c) => self::recebendo($c, $this->relogio->now()) && in_array($programaId, $this->cadastros->programaEAcima((string) $c['programa_id']), true)
        );
        $ids = array_column($abertas, 'campanha_id');
        $rodadas = [];
        foreach ($ids === [] ? [] : $this->banco->linhas(
            "SELECT r.campanha_id, r.rodada_id, r.codigo, r.nome, r.conclusao, r.inicio, r.fim, e.nome AS evento FROM voluntario_rodada r LEFT JOIN evento e USING (evento_id)
             WHERE r.estado = 'aberta' AND r.campanha_id IN (" . Banco::marcas($ids) . ') ORDER BY r.ordem, r.rodada_id',
            $ids
        ) as $r) {
            $rodadas[$r['campanha_id']][] = ['rodada_id' => (int) $r['rodada_id']] + array_diff_key($r, ['campanha_id' => 0]);
        }
        return array_values(array_map(static fn(array $c) => ['campanha_id' => (int) $c['campanha_id']] + array_intersect_key($c, array_flip(['codigo', 'nome', 'programa_id', 'abre_em', 'fecha_em']))
            + ['rodadas' => $rodadas[$c['campanha_id']] ?? []], $abertas));
    }

    /**
     * The open campaigns that are for this person, in the format of
     * abertas(): their audience, or HR let them in, or they already signed up.
     *
     * @return array{campanhas: list<array<string, mixed>>, falta_formacao: bool} falta_formacao: there are more, and which one is theirs depends on their education, which we don't know yet
     */
    public function paraPessoa(string $programaId, int $pessoaId): array
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /** Who it is for. Needs voluntario.manage. Whoever already signed up stays. @throws Recusado SEM_PERMISSAO */
    public function definirPublico(int $campanhaId, Publico $publico, User $autor): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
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
        throw new \LogicException('Not built yet (BAJAAPP-135).');
    }

    /** Takes it back. A sign-up already sent stays. @throws Recusado SEM_PERMISSAO */
    public function tirarExcecao(int $campanhaId, int $pessoaId, User $autor): void
    {
        throw new \LogicException('Not built yet (BAJAAPP-135).');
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

    public function configurar(int $campanhaId, ?string $formulario, ?string $privacidade): void
    {
        $programa = (string) $this->ler($campanhaId)['programa_id'];
        $this->banco->executar('UPDATE voluntario_campanha SET formulario_id = ?, privacidade_texto_id = ? WHERE campanha_id = ?', [
            $formulario === null ? null : $this->formularios->id($programa, $formulario),
            $privacidade === null ? null : $this->textos->id($programa, $privacidade),
            $campanhaId,
        ]);
    }

    /** @param string $estado rascunho, aberta or encerrada */
    public function mudarEstado(int $campanhaId, string $estado): void
    {
        $this->conferirEstado($estado);
        if ($estado === 'aberta') {
            $faltas = $this->oQueFalta($campanhaId);
            if ($faltas !== []) {
                throw new Recusado(Recusado::ESTADO, "A campanha ainda não pode abrir:\n- " . implode("\n- ", $faltas));
            }
        }
        $this->banco->executar('UPDATE voluntario_campanha SET estado = ? WHERE campanha_id = ?', [$estado, $campanhaId]);
    }

    /** Only the open rounds of a campaign are offered. */
    public function mudarEstadoDaRodada(int $rodadaId, string $estado): void
    {
        $this->conferirEstado($estado);
        $this->banco->executar('UPDATE voluntario_rodada SET estado = ? WHERE rodada_id = ?', [$estado, $rodadaId]);
    }

    /** @return string[] what HR still has to do before sign-up can open */
    public function oQueFalta(int $campanhaId): array
    {
        $c = $this->ler($campanhaId);
        $faltas = [];
        $tentar = static function (callable $f) use (&$faltas): void {
            try {
                $f();
            } catch (Recusado $e) {
                $faltas[] = $e->getMessage();
            }
        };
        if ($c['abre_em'] !== null && $c['fecha_em'] !== null && $c['fecha_em'] <= $c['abre_em']) {
            $faltas[] = 'A data de fechar é antes da de abrir.';
        }
        if ($c['privacidade_texto_id'] === null) {
            $faltas[] = 'Falta o aviso de privacidade ("privacidade").';
        }
        if ($this->banco->valor("SELECT 1 FROM voluntario_rodada WHERE campanha_id = ? AND estado = 'aberta' LIMIT 1", [$campanhaId]) === null) {
            $faltas[] = 'Nenhuma rodada está aberta.';
        }
        if ($c['formulario_id'] === null) {
            $faltas[] = 'Falta o formulário de inscrição ("formulario").';
        } else {
            $tentar(function () use ($c, $campanhaId): void {
                // Every round the form names must exist, and offer something to choose.
                foreach (Formularios::perguntas($this->formularios->montar($this->formularios->versaoAtual((int) $c['formulario_id']), $campanhaId)) as $p) {
                    $codigos = array_column($p['opcoes'] ?? [], 'codigo');
                    if ($p['opcoes'] === [] || count(array_unique($codigos)) !== count($codigos)) {
                        throw new Recusado(Recusado::ESTADO, "A pergunta \"{$p['codigo']}\" ficou sem opções, ou com duas de mesmo código: confira as atividades da rodada.");
                    }
                }
            });
        }
        // Nobody can sign up without a registration.
        $tentar(fn() => $this->programas->conferirFormulario((int) $this->programas->cadastro((string) $c['programa_id'])['formulario_id']));
        foreach (Modelos::codigos() as $codigo) {
            $tentar(fn() => $this->modelos->id((string) $c['programa_id'], $codigo));
        }
        $tentar(fn() => $this->modelos->remetente((string) $c['programa_id']));
        return $faltas;
    }

    private function conferirEstado(string $estado): void
    {
        if (!in_array($estado, ['rascunho', 'aberta', 'encerrada'], true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O estado deve ser rascunho, aberta ou encerrada.');
        }
    }
}
