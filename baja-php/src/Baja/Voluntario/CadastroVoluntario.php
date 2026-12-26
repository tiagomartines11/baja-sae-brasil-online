<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Voluntario\Formulario\Dono;
use Baja\Voluntario\Formulario\Envios;
use Baja\Voluntario\Formulario\Fatos;
use Baja\Voluntario\Formulario\Formularios;
use Baja\Voluntario\Formulario\Rascunhos;
use Baja\Voluntario\Formulario\Respostas;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use Baja\Voluntario\Formulario\ValoresConhecidos;

/**
 * Registering as a volunteer of a program (BAJAAPP-119): the person's side.
 * HR's side is AnaliseCadastros.
 *
 * It comes before signing up to an event, and is done once. It asks who the
 * person is; the campaign's form only asks about the event. Both use the same
 * form engine, and the answers have the format described in Respostas.
 *
 * Every function takes the person who is signed in, and works only on what is
 * theirs. $programaId may be a program under the one that keeps the
 * registration: BAJA's also serves BAJA_SU.
 *
 * A CPF THAT IS ON ANOTHER RECORD does not stop the person, who is not told:
 * they could be typing somebody else's to learn who is here. It stops the
 * approval, and HR sees the conflict.
 */
final class CadastroVoluntario
{
    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private CofreCpf $cpf,
        private Programas $programas,
        private RegistroCadastro $registro,
        private Formularios $formularios,
        private Envios $envios,
        private Fatos $fatos,
        private ValoresConhecidos $conhecidos,
        private Textos $textos,
        private Rascunhos $rascunhos,
        private CpfInformado $cpfInformado,
    ) {
    }

    /**
     * Everything to show. "valores" is what we already know, by question
     * code, in the format enviar() takes; the CPF is only in "cpf", masked.
     * When "cpf" is not null, that question may be left blank.
     *
     * "salvo" is the last form saved or sent: give its envio_id to
     * salvarRascunho(). "guardadas" are the questions with a saved answer
     * that is not in "valores", because it never goes back to a page. See
     * Rascunhos.
     *
     * @return array{programa_id: string, formulario: array, privacidade: array<string, mixed>, valores: array<string, mixed>, cpf: ?string, salvo: array{envio_id: int, estado: string, em: string}|null, guardadas: string[]}
     * @throws Recusado ESTADO when the program has no registration form yet
     */
    public function formulario(string $programaId, int $pessoaId): array
    {
        $config = $this->programas->cadastro($programaId);
        $formulario = $this->formularios->montar($this->formularios->versaoAtual((int) $config['formulario_id']));
        $c = $this->registro->vale($programaId, $pessoaId);
        $envio = $c === null ? null : $this->envios->ultimo(Dono::cadastro((int) $c['cadastro_id']), serveRascunho: true);
        return [
            'programa_id' => $config['programa_id'],
            'formulario' => $formulario,
            'privacidade' => $this->textos->ler((int) $config['privacidade_texto_id']),
            'valores' => $this->conhecidos->para(Formularios::perguntas($formulario), $pessoaId, $config['programa_id'], $envio),
            'cpf' => $this->conhecidos->cpf($pessoaId, $c['cpf_situacao'] ?? null),
        ] + $this->rascunhos->tela($envio, Formularios::perguntas($formulario));
    }

    /**
     * As they type; nothing is required yet. A wrong answer is left out and
     * named in "erros", and the others are saved.
     *
     * @param array<string, mixed> $entrada see Respostas
     * @param int|null $anterior the envio_id the page started from: of "salvo" in formulario(), or of the last save. Null when there was none
     * @return array{envio_id: int, em: string, erros: array<string, string>} em: when it was saved
     * @throws Recusado DESATUALIZADO when something newer was saved on another device; ESTADO when the registration was refused
     */
    public function salvarRascunho(string $programaId, int $pessoaId, #[\SensitiveParameter] array $entrada, ?int $anterior): array
    {
        $this->exigirNaoRecusado($this->registro->vale($programaId, $pessoaId));
        $formulario = $this->formularios->montar($this->formularios->versaoAtual((int) $this->programas->cadastro($programaId)['formulario_id']));
        return $this->banco->transacao(fn() => $this->rascunhos->salvar(Dono::cadastro((int) $this->meu($programaId, $pessoaId)['cadastro_id']), $formulario['versao_id'], Formularios::perguntas($formulario), $entrada, $anterior), concorrida: true);
    }

    /**
     * Sends it to HR, or corrects it. An approved one stays approved.
     *
     * @param int $versaoId      the version of the form the person had on screen
     * @param int $privacidadeId the version of the privacy notice they were shown
     * @return array{cadastro_id: int, estado: string, avisos: string[]} warnings to show, in words
     * @throws Recusado ESTADO when the form changed meanwhile, or the registration was refused
     * @throws RespostasInvalidas
     */
    public function enviar(string $programaId, int $pessoaId, int $versaoId, int $privacidadeId, #[\SensitiveParameter] array $entrada): array
    {
        $config = $this->programas->cadastro($programaId);
        $formulario = $this->formularios->montar($this->formularios->versaoAtual((int) $config['formulario_id']));
        if ($formulario['versao_id'] !== $versaoId || (int) $config['privacidade_texto_id'] !== $privacidadeId) {
            throw new Recusado(Recusado::ESTADO, 'O formulário ou o aviso de privacidade mudou enquanto você respondia. Recarregue a página e confira suas respostas.');
        }
        $perguntas = Formularios::perguntas($formulario);
        $doCpf = array_column($perguntas, 'codigo', 'fato')['pessoa.cpf'];
        $atual = $this->registro->vale($programaId, $pessoaId);
        $jaDeu = $this->cpf->tem($pessoaId) || ($atual['cpf_situacao'] ?? null) === 'em_conflito';
        $entrada = $this->rascunhos->completar($atual === null ? null : $this->envios->ultimo(Dono::cadastro((int) $atual['cadastro_id']), serveRascunho: true), $perguntas, $entrada);
        $respostas = Respostas::conferir($perguntas, $entrada, jaSabidas: $jaDeu ? [$doCpf] : []);

        return $this->banco->transacao(function () use ($programaId, $config, $pessoaId, $versaoId, $privacidadeId, $perguntas, $respostas): array {
            $c = $this->meu($programaId, $pessoaId);
            $this->exigirNaoRecusado($c);
            $pessoaId = $this->pessoas->sobrevivente($pessoaId);
            $this->envios->gravar(Dono::cadastro((int) $c['cadastro_id']), $versaoId, $perguntas, $respostas, rascunho: false);
            $this->textos->registrar($pessoaId, $privacidadeId, 'ciencia', null);
            $fatos = $this->fatos->gravar($pessoaId, $config['programa_id'], $perguntas, $respostas);
            $temCpf = $respostas[array_column($perguntas, 'codigo', 'fato')['pessoa.tem_cpf'] ?? ''] ?? null;
            $situacao = match (true) {
                $fatos['cpf'] !== null => $fatos['cpf'],
                $this->cpf->tem($pessoaId) => $c['cpf_situacao'] === 'em_conflito' ? 'em_conflito' : 'informado',
                $temCpf !== false && $c['cpf_situacao'] !== null => $c['cpf_situacao'], // Left blank: they gave it before.
                default => 'nao_tem',
            };
            $this->banco->executar('UPDATE voluntario_cadastro SET enviado_em = ?, cpf_situacao = ? WHERE cadastro_id = ?', [$this->relogio->now()->format('Y-m-d H:i:s'), $situacao, $c['cadastro_id']]);
            if ($fatos['cpf'] === null && $situacao !== $c['cpf_situacao']) {
                $this->cpfInformado->dizerQueNaoTem($pessoaId, $situacao === 'nao_tem');
            }
            $estado = EstadoCadastro::from($c['estado']);
            if (in_array($estado, [EstadoCadastro::RASCUNHO, EstadoCadastro::FALTA_INFORMACAO], true)) {
                $this->registro->mudar((int) $c['cadastro_id'], $estado = EstadoCadastro::EM_ANALISE, 'pessoa');
            }
            return ['cadastro_id' => (int) $c['cadastro_id'], 'estado' => $estado->value, 'avisos' => $fatos['avisos']];
        }, concorrida: true);
    }

    /**
     * The person's registration; null when there is none. "mensagem" is what
     * HR wrote to them. "enviado_em" is empty while they never sent the form:
     * somebody from the old spreadsheets may be approved and still have to
     * confirm their data once.
     *
     * @return array{cadastro_id: int, programa_id: string, estado: string, rotulo: string, enviado_em: ?string, mensagem: ?string}|null
     */
    public function ler(string $programaId, int $pessoaId): ?array
    {
        $c = $this->registro->vale($programaId, $pessoaId);
        if ($c === null) {
            return null;
        }
        // What HR said about another state is over.
        $mensagem = $this->banco->linha('SELECT para, mensagem FROM voluntario_cadastro_mudanca WHERE cadastro_id = ? ORDER BY mudanca_id DESC LIMIT 1', [$c['cadastro_id']]);
        return [
            'cadastro_id' => (int) $c['cadastro_id'], 'programa_id' => $c['programa_id'], 'estado' => $c['estado'], 'rotulo' => EstadoCadastro::from($c['estado'])->rotulo(),
            'enviado_em' => $c['enviado_em'], 'mensagem' => $mensagem['mensagem'] ?? null,
        ];
    }

    /**
     * May this person sign up to an event? They need to have sent the
     * registration. It does not have to be approved yet.
     *
     * @throws Recusado ESTADO
     */
    public function exigirEnviado(string $programaId, int $pessoaId): void
    {
        $c = $this->registro->vale($programaId, $pessoaId);
        $this->exigirNaoRecusado($c);
        if (($c['enviado_em'] ?? null) === null) {
            throw new Recusado(Recusado::ESTADO, 'Antes de se inscrever, preencha o seu cadastro de voluntário.');
        }
    }

    private function exigirNaoRecusado(?array $cadastro): void
    {
        if (($cadastro['estado'] ?? null) === EstadoCadastro::RECUSADO->value) {
            throw new Recusado(Recusado::ESTADO, 'O seu cadastro de voluntário não foi aprovado. Se tiver dúvidas, escreva para o RH.');
        }
    }

    /** Their registration, created as a draft on the first use. */
    private function meu(string $programaId, int $pessoaId): array
    {
        $registros = $this->pessoas->travar($pessoaId);
        if ($this->registro->vale($programaId, $registros[0]) === null) {
            $this->registro->criar($programaId, $registros[0], EstadoCadastro::RASCUNHO, 'inscricao');
        }
        return $this->registro->vale($programaId, $registros[0]);
    }
}
