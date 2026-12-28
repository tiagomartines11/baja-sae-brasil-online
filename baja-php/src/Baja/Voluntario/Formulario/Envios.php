<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Model\User;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Disponibilidade;
use Baja\Voluntario\SigilosasGuardadas;
use Baja\Voluntario\SigilosasPorLugar;
use Baja\Voluntario\Textos;

/**
 * Filled in forms (table voluntario_envio), and the only code that reads
 * the sensitive answers (voluntario_resposta_sigilosa, BAJAAPP-119). Others
 * only delete them: SigilosasPorLugar and Retencao.
 *
 * WHERE AN ANSWER GOES
 *   - a normal one: voluntario_resposta, readable, pointing at the question
 *     of the version it was given to;
 *   - a sensitive one: encrypted, in its own table, never in the first.
 *
 * WHY EVERY SENSITIVE QUESTION HAS A ROW, even left blank or not shown. That
 * table is not in the nightly backup, so after a restore it is empty. "Ana
 * has no restriction" and "Ana's answer was lost" must not look the same, or
 * she would be served what she cannot eat. So: no row means nobody knows, and
 * she is asked again. The exception is when the retention rule deleted the
 * answers, after the event, which is written down in the envio.
 */
final class Envios
{
    /** A sensitive answer given by fewer people than this is only counted under "outros". */
    public const RARA = 5;

    public function __construct(private Banco $banco, private Clock $relogio, private Textos $textos, private AcessoPessoa $acesso, private SigilosasGuardadas $guardadas, private SigilosasPorLugar $porLugar, private NomesCozinha $nomes)
    {
    }

    /**
     * Writes a filled in form. A draft replaces the draft before it. A sent
     * one replaces the draft, and the ones sent before stay as history,
     * without their sensitive answers.
     *
     * @param list<array<string, mixed>> $perguntas
     * @param array<string, mixed> $respostas from Respostas::conferir()
     */
    public function gravar(Dono $dono, int $versaoId, array $perguntas, #[\SensitiveParameter] array $respostas, bool $rascunho): int
    {
        return $this->banco->transacao(function () use ($dono, $versaoId, $perguntas, $respostas, $rascunho): int {
            $deQuem = array_values($dono->colunas());
            // Locked: two clicks at once must not leave two drafts.
            $pessoaId = (int) $this->banco->valor('SELECT pessoa_id FROM voluntario_inscricao WHERE inscricao_id = ? FOR UPDATE', [$dono->inscricaoId]);
            $nomeados = $rascunho ? [] : $this->nomeados($dono->inscricaoId);
            $this->banco->executar("DELETE e FROM voluntario_envio e WHERE {$dono->condicao('e')} AND e.estado = 'rascunho'", $deQuem);
            if (!$rascunho) {
                $this->banco->executar("DELETE s FROM voluntario_resposta_sigilosa s JOIN voluntario_envio e USING (envio_id) WHERE {$dono->condicao('e')}", $deQuem);
            }
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $envioId = $this->banco->inserir('voluntario_envio', [
                'versao_id' => $versaoId, ...$dono->colunas(),
                'estado' => $rascunho ? 'rascunho' : 'enviado', 'enviado_em' => $rascunho ? null : $agora, 'criado_em' => $agora, 'atualizado_em' => $agora,
            ]);
            foreach ($perguntas as $p) {
                $valor = $respostas[$p['codigo']] ?? null;
                if ($p['sensivel']) {
                    if ($valor !== null || !$rascunho) {
                        $this->guardarSigilosa($envioId, $p['pergunta_id'], $valor, $agora);
                        foreach (is_string($valor) ? $nomeados : [] as $n) {
                            if ([$n['codigo'], $n['valor']] === [$p['codigo'], $valor]) { // The same words, only confirmed: HR does not have to name them again.
                                $this->nomes->guardar($envioId, $p['pergunta_id'], $n['nomes'], $n['autor_id'], $n['criado_em']);
                            }
                        }
                    }
                    if ($valor !== null && !$rascunho) {
                        $this->textos->registrar($pessoaId, $p['texto']['texto_id'], 'consentimento', $dono->inscricaoId);
                    }
                } elseif ($valor !== null) {
                    $this->guardarResposta($envioId, $p, $valor);
                    if ($p['tipo'] === 'aceite' && !$rascunho) {
                        $this->textos->registrar($pessoaId, $p['texto']['texto_id'], 'aceite', $dono->inscricaoId);
                    }
                }
            }
            return $envioId;
        });
    }

    /** The newest sent form, or the newest of any kind when a draft will do. */
    public function ultimo(Dono $dono, bool $serveRascunho = false): ?array
    {
        return $this->banco->linha(
            'SELECT * FROM voluntario_envio e WHERE ' . Dono::condicao('e') . ($serveRascunho ? '' : " AND estado = 'enviado'") . ' ORDER BY envio_id DESC LIMIT 1',
            array_values($dono->colunas())
        );
    }

    /**
     * The forms of items these people answered. One that lost a sensitive
     * answer which nobody deleted on purpose does not count: see the class
     * comment.
     *
     * @param int[] $candidaturaIds
     * @return array<int, array<int, int>> candidacy => item => the newest form sent
     */
    public function respondidos(array $candidaturaIds): array
    {
        if ($candidaturaIds === []) {
            return [];
        }
        $respondidos = [];
        foreach ($this->banco->linhas(
            "SELECT e.candidatura_id, e.item_id, e.envio_id FROM voluntario_envio e
             JOIN (SELECT MAX(envio_id) AS envio_id FROM voluntario_envio WHERE estado = 'enviado' AND candidatura_id IN (" . Banco::marcas($candidaturaIds) . ") GROUP BY candidatura_id, item_id) u USING (envio_id)
             WHERE e.sensiveis_apagadas_em IS NOT NULL OR NOT EXISTS (
                SELECT 1 FROM voluntario_pergunta p LEFT JOIN voluntario_resposta_sigilosa s ON s.pergunta_id = p.pergunta_id AND s.envio_id = e.envio_id
                WHERE p.versao_id = e.versao_id AND p.sensivel = 1 AND s.pergunta_id IS NULL)",
            array_values($candidaturaIds)
        ) as $e) {
            $respondidos[(int) $e['candidatura_id']][(int) $e['item_id']] = (int) $e['envio_id'];
        }
        return $respondidos;
    }

    /**
     * The normal answers, with the questions as they were asked. For sensitive
     * ones, only whether there is an answer.
     *
     * @return list<array{codigo: string, tipo: string, enunciado: string, sensivel: bool, valor: mixed}>
     */
    public function ler(int $envioId): array
    {
        $itens = [];
        foreach ($this->banco->linhas('SELECT i.* FROM voluntario_resposta_item i JOIN voluntario_resposta r USING (resposta_id) WHERE r.envio_id = ? ORDER BY i.resposta_id, i.ordem', [$envioId]) as $i) {
            $itens[$i['resposta_id']][] = $i;
        }
        $linhas = $this->banco->linhas(
            'SELECT p.codigo, p.tipo, p.enunciado, p.sensivel, r.*, s.pergunta_id IS NOT NULL AS tem_sigilosa FROM voluntario_envio e
             JOIN voluntario_pergunta p ON p.versao_id = e.versao_id
             LEFT JOIN voluntario_resposta r ON r.envio_id = e.envio_id AND r.pergunta_id = p.pergunta_id
             LEFT JOIN voluntario_resposta_sigilosa s ON s.envio_id = e.envio_id AND s.pergunta_id = p.pergunta_id
             WHERE e.envio_id = ? AND (r.resposta_id IS NOT NULL OR s.pergunta_id IS NOT NULL) ORDER BY p.ordem',
            [$envioId]
        );
        return array_map(static function (array $l) use ($itens): array {
            $partes = $itens[$l['resposta_id']] ?? [];
            $opcoes = array_map(static fn(array $i) => ['codigo' => $i['codigo'], 'rotulo' => $i['rotulo']], $partes);
            return ['codigo' => $l['codigo'], 'tipo' => $l['tipo'], 'enunciado' => $l['enunciado'], 'sensivel' => (bool) $l['sensivel'], 'valor' => match (true) {
                (bool) $l['sensivel'] => null,
                $l['tipo'] === 'escolha' => $opcoes[0],
                in_array($l['tipo'], Definicao::COM_OPCOES, true) => $opcoes,
                in_array($l['tipo'], ['dias', 'disponibilidade'], true) => array_map(static fn(array $i) => ['inicio' => $i['inicio'], 'fim' => $i['fim'], 'nota' => $i['nota']], $partes),
                in_array($l['tipo'], ['sim_nao', 'aceite'], true) => (bool) $l['sim_nao'],
                $l['tipo'] === 'numero' => (float) $l['numero'] === (float) (int) $l['numero'] ? (int) $l['numero'] : (float) $l['numero'],
                $l['tipo'] === 'data' => $l['data'],
                default => $l['texto'],
            }];
        }, $linhas);
    }

    /**
     * One person's sensitive answers, by question code; null for one left
     * blank. Written down before they are handed over.
     *
     * Only of somebody with a place in a round that asks it (SigilosasPorLugar):
     * no permission opens the answer of anybody else.
     *
     * @throws Recusado SEM_PERMISSAO
     */
    public function lerSigilosas(int $envioId, ?User $leitor, string $finalidade): array
    {
        $pessoaId = $this->banco->valor('SELECT i.pessoa_id FROM voluntario_envio e JOIN voluntario_inscricao i USING (inscricao_id) WHERE e.envio_id = ?', [$envioId]);
        if ($pessoaId === null) {
            throw new Recusado(Recusado::SEM_PERMISSAO, 'Você não tem acesso a esses dados.');
        }
        $this->acesso->exigir($leitor, Permission::VOLUNTARIO_READ_SENSITIVE, (int) $pessoaId);
        $codigos = $this->porLugar->visiveis([$envioId])[$envioId] ?? [];
        if ($codigos === [] && $this->banco->valor('SELECT 1 FROM voluntario_resposta_sigilosa WHERE envio_id = ? LIMIT 1', [$envioId]) !== null) {
            throw self::semLugar();
        }
        $this->acesso->registrarLeitura((int) $pessoaId, 'resposta_sigilosa', $finalidade, $leitor);
        return array_intersect_key($this->abrir($envioId), array_flip($codigos));
    }

    /**
     * For HR's page about one person: every sensitive answer of one sign-up
     * that may be read, wherever it is now. Once the person confirms it in an
     * item, it is there and no longer in the sign-up.
     *
     * The caller has checked that the sign-up is of the person on the page.
     *
     * @return list<array{codigo: string, enunciado: string, valor: mixed, confirmada: bool}> valor: null when left blank; confirmada: answered in an item, and not only at the sign-up
     * @throws Recusado SEM_PERMISSAO, also when the person has no place
     */
    public function lerSigilosasDaInscricao(int $inscricaoId, ?User $leitor, string $finalidade): array
    {
        $respostas = [];
        foreach ($this->banco->coluna("SELECT envio_id FROM voluntario_envio WHERE inscricao_id = ? AND estado = 'enviado' ORDER BY item_id IS NULL, envio_id DESC", [$inscricaoId]) as $envioId) {
            $codigos = $this->porLugar->visiveis([(int) $envioId])[(int) $envioId] ?? [];
            if ($codigos === []) {
                continue;
            }
            $valores = $this->lerSigilosas((int) $envioId, $leitor, $finalidade);
            foreach ($this->banco->linhas('SELECT p.codigo, p.enunciado, e.item_id IS NOT NULL AS confirmada FROM voluntario_envio e JOIN voluntario_pergunta p USING (versao_id) WHERE e.envio_id = ? AND p.codigo IN (' . Banco::marcas($codigos) . ') ORDER BY p.ordem', [$envioId, ...$codigos]) as $p) {
                $respostas[$p['codigo']] ??= ['codigo' => $p['codigo'], 'enunciado' => $p['enunciado'], 'valor' => $valores[$p['codigo']], 'confirmada' => (bool) $p['confirmada']];
            }
        }
        return $respostas === [] ? throw self::semLugar() : array_values($respostas);
    }

    private static function semLugar(): Recusado
    {
        return new Recusado(Recusado::SEM_PERMISSAO, 'Só dá para ver esta resposta de quem tem lugar no evento, depois do resultado.');
    }

    /** The person's own page: their own answers, to correct them. The caller has checked that it is them. Not logged. */
    public function sigilosasDaPropriaPessoa(int $envioId): array
    {
        return $this->abrir($envioId);
    }

    /**
     * What these people said when they signed up, in the newest form each of
     * them sent to this campaign. A question left blank is no answer: at the
     * sign-up it is optional.
     *
     * For the person's own page, and for totais(). The caller has checked.
     *
     * @param int[]    $pessoaIds surviving records
     * @param string[] $codigos   of sensitive questions
     * @return array<int, array{envio_id: int, valores: array<string, mixed>}> by person; who answered none is left out
     */
    public function daInscricao(int $campanhaId, array $pessoaIds, array $codigos): array
    {
        if ($pessoaIds === [] || $codigos === []) {
            return [];
        }
        $respostas = [];
        foreach ($this->banco->linhas(
            Pessoas::donoDe($pessoaIds) . ' SELECT d.raiz, s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo FROM voluntario_envio e JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
                 JOIN voluntario_resposta_sigilosa s USING (envio_id) JOIN voluntario_pergunta p USING (pergunta_id)
             WHERE i.campanha_id = ? AND e.item_id IS NULL AND e.estado = \'enviado\' AND p.codigo IN (' . Banco::marcas($codigos) . ') ORDER BY s.envio_id DESC, p.ordem',
            [$campanhaId, ...$codigos]
        ) as $l) {
            $respostas[(int) $l['raiz']] ??= ['envio_id' => (int) $l['envio_id'], 'valores' => []];
            $valor = $respostas[(int) $l['raiz']]['envio_id'] === (int) $l['envio_id'] ? $this->decifrar($l) : null;
            if ($valor !== null) {
                $respostas[(int) $l['raiz']]['valores'][$l['codigo']] = $valor;
            }
        }
        return array_filter($respostas, static fn(array $r) => $r['valores'] !== []);
    }

    /**
     * Every sensitive answer about this round, of the people in it. For the
     * kitchen (Voluntario\Cozinha), which has checked that they have a place
     * and who is asking, and writes the reading down.
     *
     * @param array<int, int> $pessoas candidacy => person, the surviving record
     * @return array<int, array<string, array{envio_id: int, pergunta_id: int, tipo: string, enunciado: string, opcoes: list<array{codigo: string, rotulo: string, abre: ?string}>, valor: mixed, confirmada: bool}>>
     *         candidacy => question code => their answer: the item's, or else what they said when they signed up. Blanks too (valor null). opcoes: all the question has; abre: the code of the question where they write what it is, for an option such as "Outra"
     */
    public function daRodada(int $campanhaId, int $rodadaId, array $pessoas): array
    {
        if ($pessoas === []) {
            return [];
        }
        $candidaturas = array_flip($pessoas);
        $linhas = $this->banco->linhas(
            Pessoas::donoDe(array_values($pessoas)) . ' SELECT d.raiz, e.item_id, s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo, p.tipo, p.enunciado FROM voluntario_envio e JOIN voluntario_inscricao i USING (inscricao_id) JOIN dono d USING (pessoa_id)
                 JOIN voluntario_resposta_sigilosa s USING (envio_id) JOIN voluntario_pergunta p USING (pergunta_id)
             WHERE i.campanha_id = ? AND e.estado = \'enviado\' AND (e.item_id IS NULL OR e.candidatura_id IN (' . Banco::marcas($pessoas) . ')) ORDER BY e.item_id IS NULL, s.envio_id DESC, p.ordem',
            [$campanhaId, ...array_keys($pessoas)]
        );
        $serve = array_flip($this->porLugar->daRodada($campanhaId, $rodadaId, array_values(array_unique(array_column($linhas, 'codigo')))));
        $opcoes = $abre = [];
        $perguntas = array_values(array_unique(array_column($linhas, 'pergunta_id')));
        // From the form and not from the answers: with no text there, "Outra" would look like something to cook for.
        foreach ($perguntas === [] ? [] : $this->banco->linhas(
            "SELECT p.pergunta_id, t.codigo, t.so_se FROM voluntario_pergunta p JOIN voluntario_pergunta t ON t.versao_id = p.versao_id AND t.sensivel = 1 AND t.tipo IN ('texto_curto', 'texto_longo') AND JSON_UNQUOTE(JSON_EXTRACT(t.so_se, '$.pergunta')) = p.codigo
             WHERE p.pergunta_id IN (" . Banco::marcas($perguntas) . ')', $perguntas
        ) as $t) {
            $abre[(int) $t['pergunta_id']] = ($abre[(int) $t['pergunta_id']] ?? []) + array_fill_keys(json_decode($t['so_se'], true, 8, JSON_THROW_ON_ERROR)['um_de'] ?? [], $t['codigo']);
        }
        foreach ($perguntas === [] ? [] : $this->banco->linhas('SELECT pergunta_id, codigo, rotulo FROM voluntario_pergunta_opcao WHERE pergunta_id IN (' . Banco::marcas($perguntas) . ') ORDER BY ordem', $perguntas) as $o) {
            $opcoes[(int) $o['pergunta_id']][] = ['codigo' => $o['codigo'], 'rotulo' => $o['rotulo'], 'abre' => $abre[(int) $o['pergunta_id']][$o['codigo']] ?? null];
        }
        $respostas = $daInscricao = [];
        foreach ($linhas as $l) {
            $candidaturaId = $candidaturas[(int) $l['raiz']];
            $confirmada = $l['item_id'] !== null;
            $daInscricao[$candidaturaId] ??= $confirmada ? null : $l['envio_id']; // Of two sign-ups (two records joined), only the newest.
            if (isset($serve[$l['codigo']]) && !isset($respostas[$candidaturaId][$l['codigo']]) && ($confirmada || $daInscricao[$candidaturaId] === $l['envio_id'])) {
                $respostas[$candidaturaId][$l['codigo']] = [
                    'envio_id' => (int) $l['envio_id'], 'pergunta_id' => (int) $l['pergunta_id'], 'tipo' => $l['tipo'], 'enunciado' => $l['enunciado'],
                    'opcoes' => $opcoes[(int) $l['pergunta_id']] ?? [], 'valor' => $this->decifrar($l), 'confirmada' => $confirmada,
                ];
            }
        }
        return $respostas;
    }

    /** The kitchen's names of the answers of this form. For the person's copy of their data. @return array<string, list<string>> by question code */
    public function nomesDaCozinha(int $envioId): array
    {
        $nomes = $this->nomes->ler([$envioId])[$envioId] ?? [];
        $codigos = $nomes === [] ? [] : array_column($this->banco->linhas('SELECT pergunta_id, codigo FROM voluntario_pergunta WHERE pergunta_id IN (' . Banco::marcas($nomes) . ')', array_keys($nomes)), 'codigo', 'pergunta_id');
        return $nomes === [] ? [] : array_combine(array_map(static fn(int $id) => $codigos[$id], array_keys($nomes)), $nomes);
    }

    /** @return list<array{codigo: string, valor: mixed, nomes: list<string>, autor_id: ?int, criado_em: string}> the texts of this sign-up that HR gave names to */
    private function nomeados(int $inscricaoId): array
    {
        return array_map(fn(array $l) => ['codigo' => $l['codigo'], 'valor' => $this->decifrar($l), 'nomes' => $this->nomes->ler([(int) $l['envio_id']])[(int) $l['envio_id']][(int) $l['pergunta_id']], 'autor_id' => $l['autor_id'] === null ? null : (int) $l['autor_id'], 'criado_em' => $l['criado_em']], $this->banco->linhas(
            'SELECT s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo, k.autor_id, k.criado_em FROM voluntario_cozinha_nome k JOIN voluntario_resposta_sigilosa s USING (envio_id, pergunta_id) JOIN voluntario_pergunta p USING (pergunta_id)
             JOIN voluntario_envio e USING (envio_id) WHERE e.inscricao_id = ?',
            [$inscricaoId]
        ));
    }

    /**
     * What this form has that a page never gets back: the sensitive answers.
     * Only for Rascunhos, to keep them when the same person saves again.
     *
     * @return array<string, array{valor: mixed, texto_id: int}> by question code; blanks are left out
     */
    public function escondidas(int $envioId): array
    {
        $escondidas = [];
        foreach ($this->banco->linhas('SELECT s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo, p.texto_id FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE s.envio_id = ?', [$envioId]) as $l) {
            $valor = $this->decifrar($l);
            $escondidas += $valor === null ? [] : [$l['codigo'] => ['valor' => $valor, 'texto_id' => (int) $l['texto_id']]];
        }
        return $escondidas;
    }

    /**
     * How many people gave each answer, with no names. For ordering shirts
     * and food. An answer of a sensitive question given by fewer than RARA
     * people is counted as "outros", or it would point at somebody.
     * Texts are never listed, only counted.
     *
     * An answer the person has not confirmed yet counts like the others, so
     * that no allergy is missed, and "nao_confirmadas" says how many there are
     * in all. Not of which answer: one unconfirmed "sem glúten" would point at
     * whoever has the item open.
     *
     * @param int[] $envioIds
     * @param list<array<string, mixed>> $naoConfirmadas the "valores" of daInscricao(), one for each person
     * @param array<string, string> $enunciados of the questions, by code, when only unconfirmed answers have it
     * @return array<string, array{enunciado: string, respostas: array<string, int>, nao_confirmadas: int}> by question code
     */
    public function totais(array $envioIds, #[\SensitiveParameter] array $naoConfirmadas = [], array $enunciados = []): array
    {
        $em = Banco::marcas($envioIds);
        $contas = [];
        $somar = static function (array $p, mixed $valor) use (&$contas): void {
            $rotulos = match (true) {
                $valor === null => ['(em branco)'],
                is_bool($valor) => [$valor ? 'Sim' : 'Não'],
                is_array($valor) => array_column(isset($valor['codigo']) ? [$valor] : $valor, 'rotulo'),
                default => ['(texto)'],
            };
            $contas[$p['codigo']] ??= ['enunciado' => $p['enunciado'], 'sensivel' => (bool) $p['sensivel'], 'respostas' => []];
            $contas[$p['codigo']]['enunciado'] = $p['enunciado']; // Versions may word it differently: the newest one stays.
            foreach ($rotulos as $r) {
                $contas[$p['codigo']]['respostas'][$r] = ($contas[$p['codigo']]['respostas'][$r] ?? 0) + 1;
            }
        };
        $soNaInscricao = [];
        foreach ($naoConfirmadas as $valores) {
            foreach ($valores as $codigo => $valor) {
                $somar(['codigo' => $codigo, 'enunciado' => $enunciados[$codigo] ?? '', 'sensivel' => 1], $valor);
                $soNaInscricao[$codigo] = ($soNaInscricao[$codigo] ?? 0) + 1;
            }
        }
        foreach ($envioIds === [] ? [] : $this->banco->linhas("SELECT p.codigo, p.enunciado, p.sensivel, i.rotulo FROM voluntario_resposta r JOIN voluntario_pergunta p USING (pergunta_id) JOIN voluntario_resposta_item i USING (resposta_id) WHERE p.tipo IN ('escolha', 'varias') AND r.envio_id IN ($em) ORDER BY p.pergunta_id", $envioIds) as $l) {
            $somar($l, [['rotulo' => $l['rotulo']]]);
        }
        foreach ($envioIds === [] ? [] : $this->banco->linhas("SELECT p.codigo, p.enunciado, p.sensivel, r.sim_nao FROM voluntario_resposta r JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.tipo = 'sim_nao' AND r.envio_id IN ($em) ORDER BY p.pergunta_id", $envioIds) as $l) {
            $somar($l, (bool) $l['sim_nao']);
        }
        foreach ($envioIds === [] ? [] : $this->banco->linhas("SELECT s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo, p.enunciado, p.sensivel FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE s.envio_id IN ($em) ORDER BY p.pergunta_id", $envioIds) as $l) {
            $somar($l, $this->decifrar($l));
        }
        return array_combine(array_keys($contas), array_map(static function (string $codigo, array $c) use ($soNaInscricao): array {
            $comuns = $c['sensivel'] ? array_filter($c['respostas'], static fn(int $n, string $r) => $n >= self::RARA || $r === '(em branco)', ARRAY_FILTER_USE_BOTH) : $c['respostas'];
            arsort($comuns);
            $raras = array_sum($c['respostas']) - array_sum($comuns);
            return ['enunciado' => $c['enunciado'], 'respostas' => $comuns + ($raras > 0 ? ['outros' => $raras] : []), 'nao_confirmadas' => $soNaInscricao[$codigo] ?? 0];
        }, array_map(strval(...), array_keys($contas)), $contas));
    }

    /** The person takes their consent back: their answers under that text are deleted, in every form, and what was kept for the next event. */
    public function retirarConsentimento(array $pessoaIds, int $textoId): void
    {
        $this->banco->transacao(function () use ($pessoaIds, $textoId): void {
            $em = Banco::marcas($pessoaIds);
            $agora = $this->relogio->now()->format('Y-m-d H:i:s');
            $envios = $this->banco->coluna(
                "SELECT DISTINCT s.envio_id FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) JOIN voluntario_envio e ON e.envio_id = s.envio_id
                 JOIN voluntario_inscricao i USING (inscricao_id) WHERE p.texto_id = ? AND i.pessoa_id IN ($em)",
                [$textoId, ...$pessoaIds]
            );
            foreach ($envios as $envioId) {
                // An answer under another consent stays, and so does its row. These become blank.
                foreach ($this->banco->coluna('SELECT s.pergunta_id FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE s.envio_id = ? AND p.texto_id = ?', [$envioId, $textoId]) as $perguntaId) {
                    $this->guardarSigilosa((int) $envioId, (int) $perguntaId, null, $agora);
                }
            }
            $this->guardadas->semConsentimento($pessoaIds, $textoId);
            $this->banco->executar("UPDATE voluntario_aceite SET retirado_em = ? WHERE texto_id = ? AND tipo = 'consentimento' AND retirado_em IS NULL AND pessoa_id IN ($em)", [$agora, $textoId, ...$pessoaIds]);
        });
    }

    private function guardarSigilosa(int $envioId, int $perguntaId, #[\SensitiveParameter] mixed $valor, string $agora): void
    {
        $this->nomes->apagar($envioId, $perguntaId); // They were of the answer before.
        $this->banco->executar(
            'INSERT INTO voluntario_resposta_sigilosa (envio_id, pergunta_id, valor_cifrado, criado_em) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE valor_cifrado = VALUES(valor_cifrado)',
            [$envioId, $perguntaId, Cifra::fechar([$envioId, $perguntaId], $valor), $agora]
        );
    }

    private function abrir(int $envioId): array
    {
        $valores = [];
        foreach ($this->banco->linhas('SELECT s.envio_id, s.pergunta_id, s.valor_cifrado, p.codigo FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE s.envio_id = ? AND p.sensivel = 1 ORDER BY p.ordem', [$envioId]) as $l) {
            $valores[$l['codigo']] = $this->decifrar($l);
        }
        return $valores;
    }

    private function decifrar(array $linha): mixed
    {
        return Cifra::abrir([(int) $linha['envio_id'], (int) $linha['pergunta_id']], $linha['valor_cifrado']);
    }

    private function guardarResposta(int $envioId, array $p, #[\SensitiveParameter] mixed $valor): void
    {
        $respostaId = $this->banco->inserir('voluntario_resposta', ['envio_id' => $envioId, 'pergunta_id' => $p['pergunta_id']] + match (true) {
            in_array($p['tipo'], ['texto_curto', 'texto_longo'], true) => ['texto' => $valor],
            $p['tipo'] === 'numero' => ['numero' => (string) $valor],
            $p['tipo'] === 'data' => ['data' => $valor],
            in_array($p['tipo'], ['sim_nao', 'aceite'], true) => ['sim_nao' => $valor],
            default => [],
        });
        $partes = match (true) {
            $valor instanceof Disponibilidade => $valor->periodos,
            $p['tipo'] === 'escolha' => [$valor],
            in_array($p['tipo'], Definicao::COM_OPCOES, true) => $valor,
            default => [],
        };
        foreach ($partes as $i => $parte) {
            $this->banco->inserir('voluntario_resposta_item', ['resposta_id' => $respostaId, 'ordem' => $i + 1] + $parte);
        }
    }
}
