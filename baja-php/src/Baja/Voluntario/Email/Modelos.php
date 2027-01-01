<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Assunto;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Cadastros;

/**
 * The texts of the e-mails (table voluntario_email_modelo, BAJAAPP-119).
 * They are data: HR changes them without a new version of the system.
 *
 * WHICH e-mails exist is in the code, because the code decides when each one
 * goes. A campaign may have its own text for the ones about it (DA_CAMPANHA);
 * without one, it uses the program's. In the code is also what may be written between braces: a text with
 * {nmoe} is refused when it is saved, not when it reaches somebody.
 */
final class Modelos
{
    public const CONVITE = 'convite';
    public const LINK_CONTA = 'link_conta';
    public const CONTA_LIGADA = 'conta_ligada';
    /** HR decided, or asked for something, or changed their photo (AvisoFoto), or the person is asked for their CPF again (AvisoCpf). It says only that there is news: the text is on the person's page. */
    public const CADASTRO = 'cadastro_novidade';
    public const INSCRICAO_RECEBIDA = 'inscricao_recebida';
    public const LEMBRETE = 'lembrete';
    /** The person has a place: when the round is published, or when they are called from the waitlist. */
    public const RESULTADO_SELECIONADO = 'resultado_selecionado';
    /** To everybody else in the round: only that the result is out. No e-mail says that somebody was not chosen. */
    public const RESULTADO_PUBLICADO = 'resultado_publicado';
    /** HR sent them their activities, or sent them again because something changed. What they are is on the person's page. It has HR's message to the person, when there is one. */
    public const ALOCACAO = 'alocacao';
    /** HR put them in a round without a sign-up: the link to connect an account and complete the registration. */
    public const INCLUSAO = 'inclusao';
    /** To HR and to who leads an activity: somebody else changed the allocation (AvisosMudanca). How many changes and where, and nobody's name. */
    public const MUDANCAS = 'mudancas_alocacao';
    /** Needed for publishing a result or for what comes after it, not for opening a campaign. */
    public const DEPOIS_DA_INSCRICAO = [self::RESULTADO_SELECIONADO, self::RESULTADO_PUBLICADO, self::ALOCACAO];
    /** To an address somebody typed on their profile. It may be a stranger's: the text cannot say who asked. */
    public const CONFIRMAR_EMAIL = 'confirmar_email';
    /** To the address that was on a record, when HR corrected it (CorrecaoEmail). It may be a stranger's, so it has no name, and it never says which is the new one. */
    public const EMAIL_CORRIGIDO = 'email_corrigido';
    /** Without the text of CONFIRMAR_EMAIL only one button of the profile does not work, and without that of EMAIL_CORRIGIDO only one of HR's. Without those that come after the sign-up, no result can be published and no allocation sent. Without INCLUSAO, nobody can be included. Without MUDANCAS, the changes are only in the list on the page. Any other one stops a campaign from opening. */
    private const OPCIONAIS = [self::CONFIRMAR_EMAIL, self::EMAIL_CORRIGIDO, self::INCLUSAO, self::MUDANCAS, ...self::DEPOIS_DA_INSCRICAO];

    /** What HR calls each one. */
    public const NOMES = [
        self::CONVITE => 'Convite', self::INSCRICAO_RECEBIDA => 'Inscrição recebida', self::LEMBRETE => 'Lembrete', self::RESULTADO_SELECIONADO => 'Resultado: quem tem lugar', self::RESULTADO_PUBLICADO => 'Resultado: os demais',
        self::ALOCACAO => 'O que vai fazer', self::INCLUSAO => 'Incluída pelo RH', self::MUDANCAS => 'Mudanças na alocação (para o RH e os líderes)', self::LINK_CONTA => 'Link para entrar', self::CONTA_LIGADA => 'Conta ligada ao cadastro', self::CADASTRO => 'Novidade no cadastro', self::CONFIRMAR_EMAIL => 'Confirmar outro e-mail', self::EMAIL_CORRIGIDO => 'E-mail do cadastro mudado',
    ];

    /** The ones that are about one campaign. */
    public const DA_CAMPANHA = [self::CONVITE, self::INSCRICAO_RECEBIDA, self::LEMBRETE, self::INCLUSAO, self::MUDANCAS, ...self::DEPOIS_DA_INSCRICAO];

    /** @var array<string, array<string, array{0: string, 1?: bool}>> e-mail => what it may have: an example, and whether it must be there */
    private const CAMPOS = [
        self::CONVITE => [
            'nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'fecha_em' => ['20/01/2099'],
            'link' => ['https://app.exemplo.invalid/voluntarios/entrar#exemplo', true], 'link_parar' => ['https://app.exemplo.invalid/voluntarios/parar#exemplo', true],
        ],
        self::LINK_CONTA => ['link' => ['https://app.exemplo.invalid/voluntarios/entrar#exemplo', true], 'validade' => ['03/01/2099 10:00', true]],
        self::CONTA_LIGADA => ['nome' => ['Maria Exemplo']],
        self::CADASTRO => ['nome' => ['Maria Exemplo'], 'link' => ['https://app.exemplo.invalid/voluntarios', true]],
        self::INSCRICAO_RECEBIDA => ['nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodadas' => ["- Relatórios\n- Competição"], 'link' => ['https://app.exemplo.invalid/voluntarios']],
        self::LEMBRETE => [
            'nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'itens' => ["- Restrições alimentares: até 01/03/2099 18:00\n- Tamanho da camiseta: até 05/03/2099 23:59", true],
            'link' => ['https://app.exemplo.invalid/voluntarios', true],
        ],
        self::RESULTADO_SELECIONADO => ['nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'], 'link' => ['https://app.exemplo.invalid/voluntarios', true]],
        self::RESULTADO_PUBLICADO => ['nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'], 'link' => ['https://app.exemplo.invalid/voluntarios', true]],
        self::ALOCACAO => ['nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'], 'mensagem' => ['Venha de sapato fechado.', true], 'link' => ['https://app.exemplo.invalid/voluntarios', true]],
        self::INCLUSAO => [
            'nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'],
            'link' => ['https://app.exemplo.invalid/voluntarios/entrar#exemplo', true], 'validade' => ['03/02/2099 10:00', true],
        ],
        self::MUDANCAS => [
            'nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'], 'quantas' => ['3 mudanças', true], 'atividades' => ["- Tenda 1: 2\n- Tenda 2: 1", true],
            'link' => ['https://app.exemplo.invalid/voluntarios/lideranca', true],
        ],
        self::CONFIRMAR_EMAIL => ['link' => ['https://app.exemplo.invalid/perfil/email#exemplo', true], 'validade' => ['03/01/2099 10:00', true]],
        self::EMAIL_CORRIGIDO => ['contato' => ['voluntarios@exemplo.invalid', true]],
    ];

    private const LINK_SOZINHO = 'Deixe cada link sozinho: antes dele, um espaço ou o começo da linha; depois dele, um espaço ou o fim da linha. Um ponto colado no link faz com que ele não abra.';

    /** The ones a campaign cannot open without. @return string[] */
    public static function obrigatorios(): array
    {
        return array_values(array_diff(self::codigos(), self::OPCIONAIS));
    }

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros, private Registro $registro)
    {
    }

    /** @return string[] */
    public static function codigos(): array
    {
        return array_keys(self::CAMPOS);
    }

    /** @return list<array{nome: string, exemplo: string, obrigatorio: bool}> what may be written between braces in this e-mail */
    public static function campos(string $codigo): array
    {
        $campos = self::CAMPOS[$codigo] ?? [];
        return array_map(static fn(string $nome, array $c) => ['nome' => $nome, 'exemplo' => $c[0], 'obrigatorio' => $c[1] ?? false], array_keys($campos), $campos);
    }

    /**
     * Whether every link of a text stands alone: a space or the start of the
     * line before it, a space or the end of the line after it.
     *
     * An e-mail is plain text, and the program that shows it decides where a
     * link begins and ends. With "{link}." some take the full stop as part of
     * the address, and the link does not open.
     */
    private static function linksSozinhos(string $corpo): bool
    {
        return preg_match('/(?<![ \r\n])(?<!\A)\{link[a-z_]*\}|\{link[a-z_]*\}(?![ \r\n]|\z)/', $corpo) !== 1;
    }

    /** @throws Recusado ESTADO when this e-mail, as saved, has a link that does not stand alone: it was written before that was asked */
    public function conferirLinks(string $programaId, string $codigo, int $campanhaId): void
    {
        try {
            $id = $this->id($programaId, $codigo, $campanhaId);
        } catch (Recusado) {
            return; // There is no text: whether it is needed is another question.
        }
        if (!self::linksSozinhos((string) $this->banco->valor('SELECT corpo FROM voluntario_email_modelo WHERE modelo_id = ?', [$id]))) {
            throw new Recusado(Recusado::ESTADO, 'Corrija o texto do e-mail "' . self::NOMES[$codigo] . "\" ($codigo). " . self::LINK_SOZINHO);
        }
    }

    /** @throws Recusado VALOR_INVALIDO, with what to correct in this text */
    private static function conferir(string $codigo, string $assunto, string $corpo, bool $copia = false): void
    {
        $campos = self::CAMPOS[$codigo] ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Não existe esse e-mail. Os que existem: ' . implode(', ', self::codigos()) . '.');
        if ($assunto === '' || trim($corpo) === '' || mb_strlen($assunto) > 200 || preg_match('/[\r\n]/', $assunto) === 1 || strlen($corpo) > 60000) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "O e-mail $codigo precisa de assunto (uma linha, até 200 caracteres) e corpo.");
        }
        preg_match_all('/\{([^{}\n]*)\}/', $assunto . $corpo, $usados);
        $estranhos = array_diff($usados[1], array_keys($campos));
        $faltam = array_filter(array_keys($campos), static fn(string $c) => ($campos[$c][1] ?? false) && !str_contains($corpo, '{' . $c . '}'));
        if ($estranhos !== [] || $faltam !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "E-mail $codigo:"
                . ($estranhos === [] ? '' : ' não conheço {' . implode('}, {', $estranhos) . '}; os possíveis são {' . implode('}, {', array_keys($campos)) . '}.')
                . ($faltam === [] ? '' : ' o corpo precisa ter {' . implode('} e {', $faltam) . '}.'));
        }
        if (preg_match('/\{link[a-z_]*\}/', $assunto) === 1) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "E-mail $codigo: um link não pode ir no assunto.");
        }
        if (!$copia && !self::linksSozinhos($corpo)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "E-mail $codigo. " . self::LINK_SOZINHO);
        }
        if (str_contains($assunto, '{mensagem}')) { // It may have several lines.
            throw new Recusado(Recusado::VALOR_INVALIDO, "E-mail $codigo: a mensagem não pode ir no assunto.");
        }
    }

    /**
     * @param int|null $campanhaId the text of this campaign only; null: the program's
     * @param bool $copia it is a copy of a text already saved. An old one may have a link that does not stand alone: it is copied as it is, and conferirLinks() says so before the sign-up opens
     */
    public function salvar(string $programaId, string $codigo, string $assunto, string $corpo, ?int $autorId, ?int $campanhaId = null, bool $copia = false): void
    {
        $assunto = trim($assunto);
        self::conferir($codigo, $assunto, $corpo, $copia);
        if ($campanhaId !== null && !in_array($codigo, self::DA_CAMPANHA, true)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "O e-mail $codigo não é sobre uma campanha. Os que ela pode ter: " . implode(', ', self::DA_CAMPANHA) . '.');
        }
        $valores = ['assunto' => $assunto, 'corpo' => $corpo, 'autor_id' => $autorId, 'atualizado_em' => $this->relogio->now()->format('Y-m-d H:i:s')];
        $atual = $this->banco->linha('SELECT modelo_id, assunto, corpo FROM voluntario_email_modelo WHERE programa_id = ? AND codigo = ? AND campanha_id <=> ?', [$programaId, $codigo, $campanhaId]);
        if ($atual === null || $atual['assunto'] !== $assunto || $atual['corpo'] !== $corpo) {
            $this->registro->mudanca(Assunto::EMAIL, $atual['modelo_id'] ?? null, Quem::usuario($autorId), fn(): int => $atual === null
                ? $this->banco->inserir('voluntario_email_modelo', ['programa_id' => $programaId, 'codigo' => $codigo, 'campanha_id' => $campanhaId] + $valores)
                : $this->banco->executar('UPDATE voluntario_email_modelo SET assunto = ?, corpo = ?, autor_id = ?, atualizado_em = ? WHERE modelo_id = ?', [...array_values($valores), $atual['modelo_id']]));
        }
    }

    /** The campaign's own text; without one, the program's, or the nearest one above it. */
    public function id(string $programaId, string $codigo, ?int $campanhaId = null): int
    {
        $daCampanha = $campanhaId === null ? null : $this->banco->valor('SELECT modelo_id FROM voluntario_email_modelo WHERE campanha_id = ? AND codigo = ?', [$campanhaId, $codigo]);
        if ($daCampanha !== null) {
            return (int) $daCampanha;
        }
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor('SELECT modelo_id FROM voluntario_email_modelo WHERE programa_id = ? AND codigo = ? AND campanha_id IS NULL', [$programa, $codigo]);
            if ($id !== null) {
                return (int) $id;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Falta o texto do e-mail $codigo no programa $programaId.");
    }

    /** Is there a text for it, of this campaign, in this program or in one above? */
    public function existe(string $programaId, string $codigo, ?int $campanhaId = null): bool
    {
        try {
            $this->id($programaId, $codigo, $campanhaId);
            return true;
        } catch (Recusado) {
            return false;
        }
    }

    /** @return array{nome: string, responder_a: string} who the program's e-mails come from */
    public function remetente(string $programaId): array
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $linha = $this->banco->linha('SELECT nome, responder_a FROM voluntario_remetente WHERE programa_id = ?', [$programa]);
            if ($linha !== null) {
                return $linha;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Falta o remetente dos e-mails do programa $programaId.");
    }

    /** Where the person writes to when they have a question, in words; empty while the program has no address. */
    public function escrevaPara(string $programaId, string $quando = 'Se tiver dúvidas'): string
    {
        try {
            return " $quando, escreva para {$this->remetente($programaId)['responder_a']}.";
        } catch (Recusado) {
            return '';
        }
    }

    public function salvarRemetente(string $programaId, string $nome, string $responderA, ?int $autorId): void
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 120 || preg_match('/[\r\n]/', $nome) === 1 || !\Baja\Util\Mailer::enderecoValido($responderA)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O remetente precisa de nome (até 120 caracteres) e de um endereço de resposta válido.');
        }
        $this->registro->mudanca(Assunto::REMETENTE, $programaId, Quem::usuario($autorId), fn() => $this->banco->executar(
            'INSERT INTO voluntario_remetente (programa_id, nome, responder_a) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE nome = VALUES(nome), responder_a = VALUES(responder_a)',
            [$programaId, $nome, $responderA]
        ));
    }

    /** @return array{assunto: string, corpo: string} the e-mail as it would arrive, with invented values */
    public function previa(string $programaId, string $codigo, ?int $campanhaId = null): array
    {
        return $this->preencher($this->id($programaId, $codigo, $campanhaId), array_map(static fn(array $c) => $c[0], self::CAMPOS[$codigo]));
    }

    /**
     * The same, for a text somebody is still writing.
     *
     * @param array<string, string> $valores instead of the examples
     * @return array{assunto: string, corpo: string}
     * @throws Recusado VALOR_INVALIDO, as in salvar()
     */
    public static function previaDe(string $codigo, string $assunto, string $corpo, array $valores = []): array
    {
        self::conferir($codigo, trim($assunto), $corpo);
        return self::trocar(['assunto' => trim($assunto), 'corpo' => $corpo], array_intersect_key($valores, self::CAMPOS[$codigo]) + array_map(static fn(array $c) => $c[0], self::CAMPOS[$codigo]));
    }

    /**
     * @param array<string, string> $valores
     * @return array{assunto: string, corpo: string}
     */
    public function preencher(int $modeloId, #[\SensitiveParameter] array $valores): array
    {
        return self::trocar($this->banco->linha('SELECT assunto, corpo FROM voluntario_email_modelo WHERE modelo_id = ?', [$modeloId]), $valores);
    }

    /** @param array{assunto: string, corpo: string} $modelo @param array<string, string> $valores @return array{assunto: string, corpo: string} */
    private static function trocar(array $modelo, #[\SensitiveParameter] array $valores): array
    {
        $trocas = [];
        foreach ($valores as $campo => $valor) {
            if ($valor === '') { // Alone on its line and with nothing to say: the line goes too, and the empty one after it.
                $modelo['corpo'] = (string) preg_replace('/^\{' . $campo . '\}(?:\R\R?|\z)/mu', '', $modelo['corpo']);
            }
            $trocas['{' . $campo . '}'] = $valor;
        }
        // strtr goes over the text once: a person called "{link}" stays "{link}".
        return ['assunto' => strtr($modelo['assunto'], $trocas), 'corpo' => strtr($modelo['corpo'], $trocas)];
    }
}
