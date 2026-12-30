<?php
declare(strict_types=1);

namespace Baja\Voluntario\Preparo;

use Baja\Model\User;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\Datas;
use Baja\Voluntario\Email\Modelos;

/**
 * How far an event is from opening, and opening and closing its sign-ups
 * (BAJAAPP-134).
 *
 * TWO LISTS for each campaign:
 *
 *     falta      without it, sign-up does not open: what the file checks too
 *                (Campanhas::faltas), and a closing date that already passed
 *     conferir   it opens anyway, and HR should look: a round where the
 *                selection would not run, a text that still says "2027"
 *
 * "sobre" says what a line is about, so that the page can lead there: datas,
 * privacidade, rodadas, formulario, emails, programa; and, only in conferir,
 * confirmacao, evento, itens, textos and orientacoes.
 *
 * OPENING IS NOT STARTING. Before abre_em, an open campaign waits for the day,
 * and starts by itself.
 */
final class Situacao
{
    public function __construct(private Banco $banco, private Clock $relogio, private Grupos $grupos, private Campanhas $campanhas, private Modelos $modelos)
    {
    }

    /**
     * @return array{nome: string, programa_id: string, evento_id: ?string, campanhas: list<array<string, mixed>>} the event as in Grupos, and in each campaign:
     *         inscritas, em_rascunho: how many people; pode_mudar: may this user change it as it is now; pode_abrir, pode_encerrar;
     *         falta: list<array{sobre: string, texto: string}>, empty once it is open or the result is out; conferir: list<array{sobre: string, texto: string, rodada_id: ?int}>
     * @throws Recusado SEM_PERMISSAO
     */
    public function ler(int $campanhaId, User $leitor): array
    {
        $grupo = $this->grupos->de($campanhaId, $leitor);
        $decide = Grupos::decide($grupo['programa_id'], $leitor);
        $grupo['campanhas'] = array_map(function (array $c) use ($leitor, $decide): array {
            $falta = $c['estado'] === 'aberta' || self::publicada($c['rodadas']) ? [] : $this->falta($c);
            $quantas = $this->quantas((int) $c['campanha_id']);
            return $c + $quantas + [
                'pode_mudar' => Grupos::podeMudar($c, $leitor), 'pode_abrir' => $decide && $c['estado'] !== 'aberta' && $falta === [] && !self::publicada($c['rodadas']), 'pode_encerrar' => $decide && $c['estado'] === 'aberta' && ($c['fecha_em'] === null || $c['fecha_em'] >= $this->relogio->now()->format('Y-m-d H:i:s')),
                'falta' => $falta, 'conferir' => $this->conferir($c),
            ];
        }, $grupo['campanhas']);
        return $grupo;
    }

    /**
     * Opens the sign-up, or opens it again. Until abre_em it only waits.
     *
     * @throws Recusado SEM_PERMISSAO without voluntario.approve; ESTADO, with what is missing
     */
    public function abrir(int $campanhaId, User $autor): void
    {
        $this->banco->transacao(function () use ($campanhaId, $autor): void {
            $c = $this->travar($campanhaId, $autor);
            if ($c['estado'] === 'aberta') {
                return;
            }
            if (self::publicada($this->banco->linhas('SELECT resultado_publicado_em FROM voluntario_rodada WHERE campanha_id = ?', [$campanhaId]))) {
                throw new Recusado(Recusado::ESTADO, 'O resultado já foi publicado, então as inscrições não podem abrir de novo. Para incluir alguém, use a alocação.');
            }
            $falta = $this->falta($c);
            if ($falta !== []) {
                throw new Recusado(Recusado::ESTADO, 'As inscrições ainda não podem abrir. ' . implode(' ', array_column($falta, 'texto')));
            }
            $this->campanhas->mudarEstado($campanhaId, 'aberta', $autor->getUserId());
        });
    }

    /** Closes it now, whatever the date. Who signed up stays; who only began cannot send any more. */
    public function encerrar(int $campanhaId, User $autor): void
    {
        $this->banco->transacao(function () use ($campanhaId, $autor): void {
            $c = $this->travar($campanhaId, $autor);
            if ($c['estado'] === 'rascunho') {
                throw new Recusado(Recusado::ESTADO, 'As inscrições ainda não foram abertas.');
            }
            $this->campanhas->mudarEstado($campanhaId, 'encerrada', $autor->getUserId());
        });
    }

    /** @throws Recusado ESTADO: a change to an open campaign left something missing. Called after the change, in the same transaction, which it undoes */
    public function exigirInteira(int $campanhaId): void
    {
        $falta = $this->campanhas->ler($campanhaId)['estado'] === 'aberta' ? $this->campanhas->oQueFalta($campanhaId) : [];
        if ($falta !== []) {
            throw new Recusado(Recusado::ESTADO, 'As inscrições já foram abertas, e esta mudança deixaria algo faltando. ' . implode(' ', $falta));
        }
    }

    /** @return array{inscritas: int, em_rascunho: int} */
    public function quantas(int $campanhaId): array
    {
        $por = array_column($this->banco->linhas('SELECT estado, COUNT(*) AS n FROM voluntario_inscricao WHERE campanha_id = ? GROUP BY estado', [$campanhaId]), 'n', 'estado');
        return ['inscritas' => (int) ($por['enviada'] ?? 0), 'em_rascunho' => (int) ($por['rascunho'] ?? 0)];
    }

    private function travar(int $campanhaId, User $autor): array
    {
        $c = $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ? FOR UPDATE', [$campanhaId]) ?? throw Grupos::recusar();
        Grupos::exigir((string) $c['programa_id'], $autor, Permission::VOLUNTARIO_APPROVE);
        return $c;
    }

    /** @return list<array{sobre: string, texto: string}> */
    private function falta(array $c): array
    {
        $falta = $this->campanhas->faltas((int) $c['campanha_id']);
        if ($c['fecha_em'] !== null && $c['fecha_em'] < $this->agora()) {
            array_unshift($falta, ['sobre' => 'datas', 'texto' => 'A data de fechar as inscrições já passou (' . Datas::hora($c['fecha_em']) . ').']);
        }
        return $falta;
    }

    /** @param array<string, mixed> $c with "rodadas" @return list<array{sobre: string, texto: string, rodada_id: ?int}> */
    private function conferir(array $c): array
    {
        $lista = [];
        $veja = static function (string $sobre, string $texto, ?array $rodada = null) use (&$lista): void {
            $lista[] = ['sobre' => $sobre, 'texto' => ($rodada === null ? '' : "{$rodada['nome']}: ") . $texto, 'rodada_id' => $rodada === null ? null : (int) $rodada['rodada_id']];
        };
        if ($c['fecha_em'] === null) {
            $veja('datas', 'As inscrições não têm data para fechar.');
        }
        foreach ($c['rodadas'] as $r) {
            if ($r['resultado_publicado_em'] !== null) {
                continue; // It is past all this.
            }
            if ($r['estado'] !== 'aberta') {
                $veja('rodadas', 'não aparece no formulário de inscrição.', $r);
            }
            $itens = $this->banco->linhas('SELECT nome, tipo, prazo FROM voluntario_item WHERE rodada_id = ? AND ativo = 1 ORDER BY ordem, item_id', [$r['rodada_id']]);
            if (!in_array('confirmacao', array_column($itens, 'tipo'), true)) {
                $veja('confirmacao', 'falta o item “Confirmar presença”. Sem ele, a seleção não roda.', $r);
            }
            if ($r['evento_id'] === null) {
                $veja('evento', 'ainda sem o evento no site. Sem ele, a seleção não roda.', $r);
            }
            if ($c['fecha_em'] !== null && $r['conclusao'] === 'presenca' && $c['fecha_em'] >= $r['inicio']) {
                $veja('datas', 'as inscrições fecham depois de começar.', $r);
            }
            foreach ($itens as $i) {
                if ($i['prazo'] !== null && ($c['fecha_em'] !== null && $i['prazo'] < $c['fecha_em'])) {
                    $veja('itens', "o prazo de “{$i['nome']}” acaba antes de as inscrições fecharem.", $r);
                }
            }
        }
        foreach (Modelos::DEPOIS_DA_INSCRICAO as $codigo) {
            try {
                $this->modelos->id((string) $c['programa_id'], $codigo, (int) $c['campanha_id']);
            } catch (Recusado) {
                $veja('emails', 'Falta o e-mail “' . Modelos::NOMES[$codigo] . '”. Sem ele, o resultado não pode ser publicado.');
            }
        }
        return [...$lista, ...($c['estado'] === 'rascunho' ? $this->anoVelho($c) : [])];
    }

    /** What still names the year of the event this one was copied from. @return list<array{sobre: string, texto: string, rodada_id: ?int}> */
    private function anoVelho(array $c): array
    {
        $id = (int) $c['campanha_id'];
        $anos = $this->banco->linha('SELECT YEAR(v.inicio) AS velho, YEAR(r.inicio) AS novo FROM voluntario_rodada r JOIN voluntario_rodada v ON v.rodada_id = r.copiada_de_id WHERE r.campanha_id = ? LIMIT 1', [$id]);
        if ($anos === null || $anos['velho'] === $anos['novo']) {
            return [];
        }
        $velho = (string) $anos['velho'];
        $fala = static fn(?string ...$textos) => preg_match("/(?<!\d)$velho(?!\d)/", implode("\n", $textos)) === 1;
        $lista = [];
        $veja = static function (string $sobre, string $de, array $nomes, ?array $rodada = null) use (&$lista, $velho): void {
            if ($nomes !== []) {
                $lista[] = ['sobre' => $sobre, 'texto' => ($rodada === null ? '' : "{$rodada['nome']}: ") . "ainda falam de $velho: $de “" . implode('”, “', $nomes) . '”.', 'rodada_id' => $rodada === null ? null : (int) $rodada['rodada_id']];
            }
        };
        $emails = [];
        foreach (Modelos::DA_CAMPANHA as $codigo) {
            try {
                $m = $this->banco->linha('SELECT assunto, corpo FROM voluntario_email_modelo WHERE modelo_id = ?', [$this->modelos->id((string) $c['programa_id'], $codigo, $id)]);
                $emails = [...$emails, ...($fala($m['assunto'], $m['corpo']) ? [Modelos::NOMES[$codigo]] : [])];
            } catch (Recusado) {
                // It is in another line that there is none.
            }
        }
        $veja('emails', 'os e-mails', $emails);
        $textos = $this->banco->linhas(
            'SELECT DISTINCT t.titulo, t.corpo FROM voluntario_texto t WHERE t.texto_id IN (
                SELECT p.texto_id FROM voluntario_pergunta p JOIN voluntario_formulario_versao v USING (versao_id) JOIN voluntario_campanha c USING (formulario_id) WHERE c.campanha_id = ? AND v.publicada_em IS NOT NULL
                    AND v.numero = (SELECT MAX(numero) FROM voluntario_formulario_versao x WHERE x.formulario_id = v.formulario_id AND x.publicada_em IS NOT NULL)
                UNION SELECT i.texto_id FROM voluntario_item i JOIN voluntario_rodada r USING (rodada_id) WHERE r.campanha_id = ? AND i.ativo = 1)',
            [$id, $id]
        );
        $veja('textos', 'os textos', array_column(array_filter($textos, static fn(array $t) => $fala($t['titulo'], $t['corpo'])), 'titulo'));
        $perguntas = $this->banco->linhas(
            'SELECT p.enunciado, p.ajuda, s.titulo, s.ajuda AS da_secao FROM voluntario_pergunta p JOIN voluntario_secao s USING (secao_id) JOIN voluntario_formulario_versao v ON v.versao_id = p.versao_id JOIN voluntario_campanha c USING (formulario_id)
             WHERE c.campanha_id = ? AND v.publicada_em IS NOT NULL AND v.numero = (SELECT MAX(numero) FROM voluntario_formulario_versao x WHERE x.formulario_id = v.formulario_id AND x.publicada_em IS NOT NULL) ORDER BY p.ordem',
            [$id]
        );
        $veja('formulario', 'as perguntas', array_column(array_filter($perguntas, static fn(array $p) => $fala(...array_values($p))), 'enunciado'));
        foreach ($c['rodadas'] as $r) {
            $itens = $this->banco->linhas('SELECT nome, ajuda FROM voluntario_item WHERE rodada_id = ? AND ativo = 1 ORDER BY ordem', [$r['rodada_id']]);
            $veja('itens', 'os itens', array_column(array_filter($itens, static fn(array $i) => $fala($i['nome'], $i['ajuda'])), 'nome'), $r);
            $recados = $this->banco->linhas('SELECT COALESCE(a.nome, k.nome) AS nome, a.orientacao FROM voluntario_atividade a JOIN atividade_catalogo k USING (atividade_catalogo_id) WHERE a.rodada_id = ?', [$r['rodada_id']]);
            $veja('orientacoes', 'os recados de', array_column(array_filter($recados, static fn(array $a) => $fala($a['orientacao'])), 'nome'), $r);
        }
        return $lista;
    }

    private static function publicada(array $rodadas): bool
    {
        return array_filter(array_column($rodadas, 'resultado_publicado_em')) !== [];
    }

    private function agora(): string
    {
        return $this->relogio->now()->format('Y-m-d H:i:s');
    }
}
