<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\AvisoCpf;
use Baja\Pessoa\Banco;
use Baja\Pessoa\ConfirmacaoUniao;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\EmailsPessoa;
use Baja\Pessoa\Links;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Url;
use Baja\Voluntario\AvisoFoto;
use Baja\Voluntario\AvisosMudanca;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\Itens;
use Baja\Voluntario\MarcasInclusao;
use Baja\Voluntario\Publicos;

/**
 * Turns a row of the queue into an e-mail, at the moment it is sent
 * (BAJAAPP-119).
 *
 * That is also the last chance to ask "does this still make sense?". Somebody
 * who signed up this morning does not get the invitation queued last night,
 * and somebody who answered does not get the reminder.
 *
 * LINKS. The secret goes after a "#". Browsers do not send that part to the
 * server, so it stays out of access logs and of what other sites are told.
 * The page reads it and sends it in the body of a request (BAJAAPP-120).
 */
final class Mensagens
{
    public const NAO_PERMITIDO = 'nao_permitido';
    /** They signed up and left before the message went. If they come back, it goes after all (Fila::colocar). */
    public const DESISTIU = 'desistiu';
    /** Where the pages will be. They are made in BAJAAPP-120, and must be at these addresses. */
    public const PAGINA_ENTRAR = '/voluntarios/entrar';
    public const PAGINA_PARAR = '/voluntarios/parar';
    public const PAGINA_INICIAL = '/voluntarios';
    public const PAGINA_EMAIL = '/perfil/email';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Links $links, private Modelos $modelos, private Itens $itens, private Publicos $publicos, private MarcasInclusao $marcas, private ConfirmacaoUniao $confirmacao, private CpfInformado $cpf, private AvisosMudanca $mudancas)
    {
    }

    /**
     * @param array<string, mixed> $linha of voluntario_email
     * @return array{para: string, assunto: string, corpo: string, remetente: array{nome: string, responder_a: string}, link_id: int|null, pendente_id: int|null}|string why it must not go, as a code
     */
    public function montar(array $linha): array|string
    {
        $registros = $this->pessoas->registros((int) $linha['pessoa_id']);
        $pessoaId = $registros[0];
        $modelo = $this->banco->linha('SELECT codigo, programa_id FROM voluntario_email_modelo WHERE modelo_id = ?', [$linha['modelo_id']]);
        // A link about two records that may be one: the pair says where it goes now, if it still waits.
        $doPar = $this->confirmacao->destino($linha['chave']);
        if ($doPar === null) {
            return 'par_nao_espera';
        }
        // The address must still be this person's: two records joined by mistake may have been separated since.
        $email = match (true) {
            $doPar !== false => $doPar,
            // It was this person's until HR corrected it, and the message is about that. The queue's key says which correction.
            $modelo['codigo'] === Modelos::EMAIL_CORRIGIDO => $this->banco->linha(
                'SELECT NULL AS email_id, email_antigo AS email FROM pessoa_email_correcao WHERE correcao_id = ? AND email_antigo IS NOT NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')',
                [(int) substr($linha['chave'], strlen(Modelos::EMAIL_CORRIGIDO . ':')), ...$registros]
            ),
            $linha['pendente_id'] !== null => $this->banco->linha(
                'SELECT NULL AS email_id, email FROM pessoa_email_pendente WHERE pendente_id = ? AND (expira_em IS NULL OR expira_em > ?) AND pessoa_id IN (' . Banco::marcas($registros) . ')',
                [$linha['pendente_id'], $this->relogio->now()->format('Y-m-d H:i:s'), ...$registros]
            ),
            $linha['email_id'] !== null => $this->banco->linha('SELECT email_id, email FROM pessoa_email WHERE email_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$linha['email_id'], ...$registros]),
            default => $this->pessoas->emailPrincipal($pessoaId),
        };
        if ($email === null) {
            return 'sem_endereco';
        }
        $campanha = $linha['campanha_id'] === null ? null : $this->banco->linha('SELECT * FROM voluntario_campanha WHERE campanha_id = ?', [$linha['campanha_id']]);
        if (!Permitidos::pode($email['email'])) {
            return self::NAO_PERMITIDO; // Before the link: a blocked message leaves none behind.
        }
        $remetente = $this->modelos->remetente((string) ($campanha['programa_id'] ?? $modelo['programa_id']));
        $valores = ['nome' => self::umaLinha($this->pessoas->nome($pessoaId)), 'campanha' => (string) ($campanha['nome'] ?? ''), 'link' => Url::subdomain('app', self::PAGINA_INICIAL)];
        $linkId = null;
        switch ($modelo['codigo']) {
            case Modelos::CONVITE:
                if (!Campanhas::recebendo($campanha, $this->relogio->now())) {
                    return 'campanha_fechada';
                }
                $em = Banco::marcas($registros);
                if ($this->banco->valor("SELECT 1 FROM pessoa WHERE sem_convites_em IS NOT NULL AND pessoa_id IN ($em) LIMIT 1", $registros) !== null) {
                    return 'pediu_para_parar';
                }
                if ($this->banco->valor("SELECT 1 FROM voluntario_inscricao WHERE campanha_id = ? AND enviada_em IS NOT NULL AND pessoa_id IN ($em) LIMIT 1", [$linha['campanha_id'], ...$registros]) !== null) {
                    return 'ja_inscrita';
                }
                if ($this->publicos->serve($campanha, $pessoaId) === false) {
                    return 'fora_do_publico'; // They graduated since, or HR changed who it is for.
                }
                $link = $this->links->criar($pessoaId, (int) $email['email_id'], Links::CONVITE, (int) $linha['campanha_id']);
                $linkId = $link['link_id'];
                $valores['link'] = self::comSegredo(self::PAGINA_ENTRAR, $link['segredo']);
                $valores['link_parar'] = self::comSegredo(self::PAGINA_PARAR, $link['segredo']);
                $valores['fecha_em'] = $campanha['fecha_em'] === null ? '' : date('d/m/Y', strtotime($campanha['fecha_em']));
                break;
            case Modelos::LINK_CONTA:
                if ($doPar === false && $this->pessoas->contaForum($pessoaId) !== null) {
                    return 'ja_tem_conta';
                }
                $this->links->cancelarDe($registros, Links::CONTA); // Only the newest one works.
                $link = $this->links->criar($pessoaId, (int) $email['email_id'], Links::CONTA, $linha['campanha_id'] === null ? null : (int) $linha['campanha_id']);
                $linkId = $link['link_id'];
                $valores = ['link' => self::comSegredo(self::PAGINA_ENTRAR, $link['segredo']), 'validade' => $link['expira_em']->format('d/m/Y H:i')];
                break;
            case Modelos::CADASTRO:
                if (str_starts_with($linha['chave'], AvisoCpf::CHAVE) && !$this->cpf->pedidoDeNovo($pessoaId)) {
                    return 'nada_pendente'; // They wrote it before this message went.
                }
                if (AvisoFoto::passou($this->banco, $linha['chave'])) {
                    return 'nada_pendente';
                }
                break;
            case Modelos::EMAIL_CORRIGIDO:
                $valores = ['contato' => $remetente['responder_a']];
                break;
            case Modelos::CONFIRMAR_EMAIL:
                $link = EmailsPessoa::criarLink($this->banco, $this->relogio->now(), (int) $linha['pendente_id']);
                if ($link === null) {
                    return 'sem_endereco';
                }
                $valores = ['link' => self::comSegredo(self::PAGINA_EMAIL, $link['segredo']), 'validade' => $link['expira_em']->format('d/m/Y H:i')];
                break;
            case Modelos::INSCRICAO_RECEBIDA:
                $rodadas = $this->banco->coluna(
                    "SELECT r.nome FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
                     WHERE i.campanha_id = ? AND c.estado <> 'desistiu' AND i.pessoa_id IN (" . Banco::marcas($registros) . ') ORDER BY r.ordem, r.rodada_id',
                    [$linha['campanha_id'], ...$registros]
                );
                if ($rodadas === []) {
                    return self::DESISTIU;
                }
                $valores['rodadas'] = implode("\n", array_map(static fn(string $nome) => '- ' . $nome, $rodadas));
                break;
            case Modelos::LEMBRETE:
                $pendentes = $this->itens->aLembrar($pessoaId, (int) $linha['campanha_id']);
                if ($pendentes === []) {
                    return 'nada_pendente';
                }
                $valores['itens'] = implode("\n", array_map(static fn(array $i) => "- {$i['nome']}: até " . date('d/m/Y H:i', strtotime($i['prazo'])), $pendentes));
                break;
            case Modelos::MUDANCAS:
                $ditas = $this->mudancas->valores($linha['chave'], $pessoaId);
                if (is_string($ditas)) {
                    return $ditas;
                }
                $valores = $ditas + $valores;
                break;
            case Modelos::RESULTADO_SELECIONADO:
            case Modelos::RESULTADO_PUBLICADO:
            case Modelos::ALOCACAO:
            case Modelos::INCLUSAO:
                $c = $this->banco->linha('SELECT c.estado, r.nome FROM voluntario_candidatura c JOIN voluntario_rodada r USING (rodada_id) WHERE c.candidatura_id = ?', [$linha['candidatura_id']]);
                $estado = EstadoCandidatura::tryFrom((string) ($c['estado'] ?? ''));
                if ($estado === null || $estado === EstadoCandidatura::DESISTIU) {
                    return 'saiu_da_rodada';
                }
                // Between the queue and now, they were called from the waitlist, or lost the place.
                if (in_array($estado, EstadoCandidatura::COM_LUGAR, true) !== ($modelo['codigo'] !== Modelos::RESULTADO_PUBLICADO)) {
                    return 'resultado_mudou';
                }
                if ($modelo['codigo'] === Modelos::ALOCACAO) {
                    $valores['mensagem'] = $this->mensagemDoRh($linha);
                    if ($valores['mensagem'] === '' && $this->banco->valor("SELECT 1 FROM voluntario_email WHERE modelo_id = ? AND candidatura_id = ? AND email_fila_id > ? LIMIT 1", [$linha['modelo_id'], $linha['candidatura_id'], $linha['email_fila_id']]) !== null) {
                        return 'ha_outro_mais_novo'; // HR sent twice in a few minutes: the page only shows the last one. With words of HR in it, this one goes too.
                    }
                }
                $valores['rodada'] = $c['nome'];
                if ($modelo['codigo'] === Modelos::INCLUSAO) {
                    if ($this->marcas->completou($registros, (string) $campanha['programa_id'])) {
                        return 'ja_completou';
                    }
                    $link = $this->links->criar($pessoaId, (int) $email['email_id'], Links::INCLUSAO, (int) $linha['campanha_id']);
                    $linkId = $link['link_id'];
                    $valores['link'] = self::comSegredo(self::PAGINA_ENTRAR, $link['segredo']);
                    $valores['validade'] = $link['expira_em']->format('d/m/Y H:i');
                }
                break;
        }
        return ['para' => $email['email'], 'remetente' => $remetente, 'link_id' => $linkId, 'pendente_id' => $linha['pendente_id'] === null ? null : (int) $linha['pendente_id']] + $this->modelos->preencher((int) $linha['modelo_id'], $valores);
    }

    /** What HR wrote to the person with the version this e-mail is about, or ''. The queue's key says which version (EnviosAlocacao::mandar). Never the reason of the change, which is somewhere else and only for HR. */
    private function mensagemDoRh(array $linha): string
    {
        return (string) $this->banco->valor('SELECT mensagem FROM voluntario_alocacao_envio WHERE envio_id = ? AND candidatura_id = ?', [(int) substr($linha['chave'], strlen('alocacao:')), $linha['candidatura_id']]);
    }

    /** The message did not go: the link in it opens nothing. */
    public function desfazer(array $mensagem): void
    {
        if ($mensagem['link_id'] !== null) {
            $this->links->cancelar($mensagem['link_id']);
        }
        if ($mensagem['pendente_id'] !== null) {
            EmailsPessoa::desfazerLink($this->banco, (int) $mensagem['pendente_id']);
        }
    }

    private static function comSegredo(string $pagina, #[\SensitiveParameter] string $segredo): string
    {
        return Url::subdomain('app', $pagina) . '#' . $segredo;
    }

    private static function umaLinha(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto));
    }
}
