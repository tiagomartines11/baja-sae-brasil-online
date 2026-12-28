<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Perfil\Entrada;
use Baja\Perfil\Perfil;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Modelos;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * Becoming a volunteer of a program, from the profile (BAJAAPP-135): the
 * person's side. HR's side is AnaliseCadastros.
 *
 * It is done once. After HR approves, the profile may change without another
 * approval; only a changed answer about teams waits for HR again.
 */
final class Voluntariado
{
    private const MOTIVACAO = 1000;

    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private Perfil $perfil,
        private ParteVoluntarios $parte,
        private RegistroCadastro $registroCadastro,
        private HistoricoProprio $historico,
        private CpfInformado $cpf,
        private Modelos $modelos,
        private AceiteRegras $aceite,
        private Registro $registro,
    ) {
    }

    /**
     * Where the person is, and what is still missing to ask.
     *
     * @return array{
     *     estado: ?string, rotulo: ?string, mensagem: ?string, pedido_em: ?string, pede_motivacao: bool,
     *     faltas: list<array{cartao: string, campo: string, motivo: string, mensagem: string, porque: string}>,
     *     privacidade: array<string, mixed>, regras: array<string, mixed>|null, cartoes: list<array<string, mixed>>
     * } estado: EstadoCadastro, null when they never asked; mensagem: what HR wrote to them; pedido_em: empty for somebody only an import approved;
     *   pede_motivacao: they have no history, so the page may ask why they want to take part (optional);
     *   faltas: motivo is "falta", "corrigir" or "confirmar" (one tap on "Continua igual");
     *   regras: the rules for volunteers, as in AceiteRegras::ler(): nothing to tick when "aceita";
     *   privacidade, cartoes: as in Perfil::ler(), with every card a volunteer has: before they ask, Perfil shows only two of them
     */
    public function situacao(int $pessoaId, string $programaId): array
    {
        $c = $this->registroCadastro->vale($programaId, $pessoaId);
        $estado = $c === null || $c['estado'] === EstadoCadastro::RASCUNHO->value ? null : EstadoCadastro::from($c['estado']);
        return [
            'estado' => $estado?->value, 'rotulo' => $estado?->rotulo(),
            // What HR said about another state is over.
            'mensagem' => $estado === null ? null : $this->banco->valor('SELECT mensagem FROM voluntario_cadastro_mudanca WHERE cadastro_id = ? ORDER BY mudanca_id DESC LIMIT 1', [$c['cadastro_id']]),
            'pedido_em' => $estado === null ? null : $c['enviado_em'],
            'pede_motivacao' => $this->historico->ler($pessoaId, $programaId)['eventos'] === 0,
            'faltas' => $this->perfil->faltas($pessoaId, $programaId, [$this->parte]),
            'privacidade' => $this->perfil->privacidade($pessoaId, $programaId),
            'regras' => $this->aceite->ler($pessoaId, $programaId),
            'cartoes' => $this->perfil->todos($pessoaId, $programaId, [$this->parte]),
        ];
    }

    /**
     * Saves these cards and asks HR, all of it or nothing. When HR asked for
     * more information, this sends it again.
     *
     * @param array<string, array{versao: string, dados: array<string, mixed>}> $cartoes by card. Empty when nothing is missing
     * @param string|null $motivacao why they want to take part
     * @param int|null $regrasId the version of the rules they ticked; null when they ticked nothing
     * @return array{estado: string, avisos: string[]} warnings to show, in words
     * @throws RespostasInvalidas the key has the card first: "contato.telefone"; or "motivacao"; or "regras", when they have not accepted this version
     * @throws Recusado DESATUALIZADO; ESTADO when the notice or the rules changed, or HR refused them
     */
    public function pedir(int $pessoaId, string $programaId, int $privacidadeId, #[\SensitiveParameter] array $cartoes = [], #[\SensitiveParameter] ?string $motivacao = null, ?int $regrasId = null): array
    {
        return $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId, $programaId, $privacidadeId, $cartoes, $motivacao, $regrasId): array {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $c = $this->registroCadastro->vale($programaId, $pessoaId);
            self::exigirNaoRecusado($c, $this->modelos);
            $this->perfil->registrarCiencia($pessoaId, $programaId, $privacidadeId);
            $erros = $this->aceite->conferir($pessoaId, $programaId, $regrasId);
            foreach ($cartoes as $codigo => $cartao) {
                try {
                    $this->perfil->guardar($pessoaId, $programaId, (string) $codigo, is_string($cartao['versao'] ?? null) ? $cartao['versao'] : '', is_array($cartao['dados'] ?? null) ? $cartao['dados'] : [], [$this->parte]);
                } catch (RespostasInvalidas $e) {
                    foreach ($e->erros as $campo => $mensagem) {
                        $erros["$codigo.$campo"] = $mensagem;
                    }
                }
            }
            try {
                $motivacao = Entrada::texto($motivacao, 'motivacao');
                $motivacao = mb_strlen($motivacao) > self::MOTIVACAO ? throw Entrada::erro('motivacao', 'Use até ' . self::MOTIVACAO . ' letras.') : $motivacao;
            } catch (RespostasInvalidas $e) {
                $erros += $e->erros;
            }
            foreach ($this->perfil->faltas($pessoaId, $programaId, [$this->parte]) as $f) {
                $erros += ["{$f['cartao']}.{$f['campo']}" => $f['mensagem']];
            }
            if ($erros !== []) {
                throw new RespostasInvalidas($erros); // And what was saved above is undone.
            }
            $this->aceite->registrar($pessoaId, $programaId, $regrasId);
            $estado = EstadoCadastro::tryFrom((string) ($c['estado'] ?? '')) ?? EstadoCadastro::EM_ANALISE;
            $cadastroId = $c === null ? $this->registroCadastro->criar($programaId, $pessoaId, EstadoCadastro::EM_ANALISE, 'inscricao') : (int) $c['cadastro_id'];
            if (in_array($estado, [EstadoCadastro::RASCUNHO, EstadoCadastro::FALTA_INFORMACAO], true)) {
                $this->registroCadastro->mudar($cadastroId, $estado = EstadoCadastro::EM_ANALISE, 'pessoa');
            }
            $this->banco->executar('UPDATE voluntario_cadastro SET enviado_em = ?, motivacao = COALESCE(?, motivacao) WHERE cadastro_id = ?', [$this->relogio->now()->format('Y-m-d H:i:s'), $motivacao === '' ? null : $motivacao, $cadastroId]);
            return [
                'estado' => $estado->value,
                'avisos' => $this->cpf->situacao($pessoaId) === CpfInformado::NAO_GUARDADO ? ['Não conseguimos guardar o seu CPF agora. Vamos pedir de novo mais tarde.'] : [],
            ];
        });
    }

    /** @throws Recusado ESTADO */
    public static function exigirNaoRecusado(?array $cadastro, Modelos $modelos): void
    {
        if (($cadastro['estado'] ?? null) === EstadoCadastro::RECUSADO->value) {
            throw new Recusado(Recusado::ESTADO, 'O seu pedido para ser voluntário não foi aprovado.' . $modelos->escrevaPara((string) $cadastro['programa_id']));
        }
    }
}
