<?php
declare(strict_types=1);

namespace Baja\Voluntario\Email;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Cadastros;

/**
 * The texts of the e-mails (table voluntario_email_modelo, BAJAAPP-119).
 * They are data: HR changes them without a new version of the system.
 *
 * WHICH e-mails exist is in the code, because the code decides when each one
 * goes. So is what may be written between braces in each one: a text with
 * {nmoe} is refused when it is saved, not when it reaches somebody.
 */
final class Modelos
{
    public const CONVITE = 'convite';
    public const LINK_CONTA = 'link_conta';
    public const CONTA_LIGADA = 'conta_ligada';
    /** HR decided, or asked for something. It says only that there is news: the text is on the person's page. */
    public const CADASTRO = 'cadastro_novidade';
    public const INSCRICAO_RECEBIDA = 'inscricao_recebida';
    public const LEMBRETE = 'lembrete';
    /** The person has a place: when the round is published, or when they are called from the waitlist. */
    public const RESULTADO_SELECIONADO = 'resultado_selecionado';
    /** To everybody else in the round: only that the result is out. No e-mail says that somebody was not chosen. */
    public const RESULTADO_PUBLICADO = 'resultado_publicado';
    /** HR sent them their activities, or sent them again because something changed. What they are is on the person's page. */
    public const ALOCACAO = 'alocacao';
    /** Needed for publishing a result or for what comes after it, not for opening a campaign. */
    public const DEPOIS_DA_INSCRICAO = [self::RESULTADO_SELECIONADO, self::RESULTADO_PUBLICADO, self::ALOCACAO];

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
        self::ALOCACAO => ['nome' => ['Maria Exemplo'], 'campanha' => ['Nacional 2099'], 'rodada' => ['Competição'], 'link' => ['https://app.exemplo.invalid/voluntarios', true]],
    ];

    public function __construct(private Banco $banco, private Clock $relogio, private Cadastros $cadastros)
    {
    }

    /** @return string[] */
    public static function codigos(): array
    {
        return array_keys(self::CAMPOS);
    }

    public function salvar(string $programaId, string $codigo, string $assunto, string $corpo, ?int $autorId): void
    {
        $campos = self::CAMPOS[$codigo] ?? throw new Recusado(Recusado::VALOR_INVALIDO, 'Não existe esse e-mail. Os que existem: ' . implode(', ', self::codigos()) . '.');
        $assunto = trim($assunto);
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
        $valores = ['assunto' => $assunto, 'corpo' => $corpo, 'autor_id' => $autorId, 'atualizado_em' => $this->relogio->now()->format('Y-m-d H:i:s')];
        $atual = $this->banco->linha('SELECT modelo_id, assunto, corpo FROM voluntario_email_modelo WHERE programa_id = ? AND codigo = ?', [$programaId, $codigo]);
        if ($atual === null) {
            $this->banco->inserir('voluntario_email_modelo', ['programa_id' => $programaId, 'codigo' => $codigo] + $valores);
        } elseif ($atual['assunto'] !== $assunto || $atual['corpo'] !== $corpo) {
            $this->banco->executar('UPDATE voluntario_email_modelo SET assunto = ?, corpo = ?, autor_id = ?, atualizado_em = ? WHERE modelo_id = ?', [...array_values($valores), $atual['modelo_id']]);
        }
    }

    /** The program's own text, or the nearest one above it. */
    public function id(string $programaId, string $codigo): int
    {
        foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
            $id = $this->banco->valor('SELECT modelo_id FROM voluntario_email_modelo WHERE programa_id = ? AND codigo = ?', [$programa, $codigo]);
            if ($id !== null) {
                return (int) $id;
            }
        }
        throw new Recusado(Recusado::NAO_EXISTE, "Falta o texto do e-mail $codigo no programa $programaId.");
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

    public function salvarRemetente(string $programaId, string $nome, string $responderA): void
    {
        $nome = trim($nome);
        if ($nome === '' || mb_strlen($nome) > 120 || preg_match('/[\r\n]/', $nome) === 1 || !\Baja\Util\Mailer::enderecoValido($responderA)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, 'O remetente precisa de nome (até 120 caracteres) e de um endereço de resposta válido.');
        }
        $this->banco->executar(
            'INSERT INTO voluntario_remetente (programa_id, nome, responder_a) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE nome = VALUES(nome), responder_a = VALUES(responder_a)',
            [$programaId, $nome, $responderA]
        );
    }

    /** @return array{assunto: string, corpo: string} the e-mail as it would arrive, with invented values */
    public function previa(string $programaId, string $codigo): array
    {
        return $this->preencher($this->id($programaId, $codigo), array_map(static fn(array $c) => $c[0], self::CAMPOS[$codigo]));
    }

    /**
     * @param array<string, string> $valores
     * @return array{assunto: string, corpo: string}
     */
    public function preencher(int $modeloId, #[\SensitiveParameter] array $valores): array
    {
        $modelo = $this->banco->linha('SELECT assunto, corpo FROM voluntario_email_modelo WHERE modelo_id = ?', [$modeloId]);
        $trocas = [];
        foreach ($valores as $campo => $valor) {
            $trocas['{' . $campo . '}'] = $valor;
        }
        // strtr goes over the text once: a person called "{link}" stays "{link}".
        return ['assunto' => strtr($modelo['assunto'], $trocas), 'corpo' => strtr($modelo['corpo'], $trocas)];
    }
}
