<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Certificado\Insercao\Texto;
use Baja\Certificado\Nome;
use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\CpfInformado;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Validacao\Cpf;
use Baja\Validacao\NomePessoa;

/**
 * Name and CPF (BAJAAPP-135).
 *
 * A name changed after somebody checked the person's identity goes to HR,
 * with the name before and after. The check stays until HR decides
 * (AnaliseCadastros::conferirNome).
 */
final class CartaoIdentificacao implements Cartao
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private CofreCpf $cofre, private CpfInformado $cpf)
    {
    }

    public function codigo(): string
    {
        return 'identificacao';
    }

    public function campos(): array
    {
        return ['nome' => ['nome'], 'apelido' => ['apelido'], 'cpf' => ['cpf', 'sem_cpf', 'identidade_conferida']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $d = $this->pessoas->dados($pessoaId);
        $cpf = $this->cpf->mascarado($pessoaId);
        return [
            'nome' => $d['nome'], 'apelido' => $d['apelido'], 'cpf' => $cpf,
            'sem_cpf' => $cpf === null && $this->cpf->situacao($pessoaId) === CpfInformado::NAO_TEM, 'identidade_conferida' => $this->cofre->identidadeConferida($pessoaId),
        ];
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return false; // Nobody is here without a name.
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        $problemas = [];
        $erro = NomePessoa::validar((string) $dados['nome'])->erro;
        if ($erro !== null) {
            $problemas['nome'] = ['motivo' => self::CORRIGIR, 'mensagem' => $erro];
        }
        if ($dados['cpf'] === null && !$dados['sem_cpf']) {
            $problemas['cpf'] = match ($this->cpf->situacao($pessoaId)) {
                CpfInformado::NAO_GUARDADO => ['motivo' => self::AVISO, 'mensagem' => 'Não conseguimos guardar o seu CPF. Escreva de novo mais tarde.'],
                CpfInformado::DE_NOVO => ['motivo' => self::CORRIGIR, 'mensagem' => 'Confira o número no documento e escreva o seu CPF de novo.'],
                default => ['motivo' => self::FALTA, 'mensagem' => 'Escreva o seu CPF, ou marque que você não tem.'],
            };
        }
        return $problemas;
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        $atual = $this->ler($pessoaId, $programaId);
        $v = Entrada::todas([
            'nome' => fn(): ?\Baja\Validacao\Valor => self::nome($dados, $atual),
            'apelido' => fn(): ?string => Entrada::linha(array_key_exists('apelido', $dados) ? $dados['apelido'] : $atual['apelido'], 'apelido', Pessoas::CAMPOS['apelido']),
            'cpf' => fn(): string|bool|null => self::cpf($dados, $atual),
        ]);
        if (array_key_exists('apelido', $dados) && $v['apelido'] !== $atual['apelido']) {
            $this->pessoas->definir($pessoaId, ['apelido' => $v['apelido']]);
        }
        if ($v['nome'] !== null) {
            $this->pessoas->definir($pessoaId, ['nome' => $v['nome']->guardado]);
            // Another CPF undoes the check anyway: then there is nothing for HR to decide.
            if ($atual['identidade_conferida'] && !self::mesmoNome((string) $atual['nome'], (string) $v['nome']->guardado)) {
                $this->avisarRh($pessoaId, (string) $atual['nome'], (string) $v['nome']->guardado);
            }
        }
        if (is_string($v['cpf'])) {
            $this->cpf->informar($pessoaId, $v['cpf']);
        } elseif ($v['cpf'] !== null) {
            $this->cpf->dizerQueNaoTem($pessoaId, $v['cpf']);
        }
        return $v['nome']?->sugestao === null ? [] : ['nome' => $v['nome']->sugestao];
    }

    /** @return \Baja\Validacao\Valor|null null when it was not touched */
    private static function nome(#[\SensitiveParameter] array $dados, #[\SensitiveParameter] array $atual): ?\Baja\Validacao\Valor
    {
        if (!array_key_exists('nome', $dados) || Entrada::texto($dados['nome'], 'nome') === $atual['nome']) {
            return null;
        }
        $valor = NomePessoa::validar(Entrada::texto($dados['nome'], 'nome'));
        return $valor->erro === null ? $valor : throw Entrada::erro('nome', $valor->erro);
    }

    /** @return string|bool|null the number; whether they say they have none; null when it was not touched */
    private static function cpf(#[\SensitiveParameter] array $dados, #[\SensitiveParameter] array $atual): string|bool|null
    {
        $digitado = Entrada::texto($dados['cpf'] ?? null, 'cpf');
        $naoTem = array_key_exists('sem_cpf', $dados) ? Entrada::simNao($dados['sem_cpf'], 'cpf') : null;
        if ($digitado === '' || $digitado === $atual['cpf']) { // Sent back as it was shown.
            if ($naoTem === true && $atual['cpf'] !== null) {
                // The same words whether it is stored or on another record.
                throw Entrada::erro('cpf', 'Já temos um CPF seu. Se ele está errado, escreva o certo.');
            }
            return $naoTem === $atual['sem_cpf'] ? null : ($atual['cpf'] === null ? $naoTem : null);
        }
        if ($naoTem === true) {
            throw Entrada::erro('cpf', 'Escreva o CPF ou marque que você não tem, e não os dois.');
        }
        $valor = Cpf::validar($digitado);
        return $valor->guardado ?? throw Entrada::erro('cpf', (string) $valor->erro);
    }

    /** Accents, capitals and spaces are ways to write a name, and not another name. */
    private static function mesmoNome(#[\SensitiveParameter] string $um, #[\SensitiveParameter] string $outro): bool
    {
        return trim(Texto::normalizarEspacos(Nome::fold($um))) === trim(Texto::normalizarEspacos(Nome::fold($outro)));
    }

    /** One line for HR, however many times the name changed since the last decision. */
    private function avisarRh(int $pessoaId, #[\SensitiveParameter] string $antes, #[\SensitiveParameter] string $depois): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $aberta = $this->banco->linha('SELECT mudanca_id, nome_antes FROM pessoa_nome_mudanca WHERE decidido_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY mudanca_id LIMIT 1', $registros);
        $agora = $this->relogio->now()->format('Y-m-d H:i:s');
        if ($aberta === null) {
            $this->banco->inserir('pessoa_nome_mudanca', ['pessoa_id' => $registros[0], 'nome_antes' => $antes, 'nome_depois' => $depois, 'criado_em' => $agora]);
        } elseif (self::mesmoNome((string) $aberta['nome_antes'], $depois)) {
            $this->banco->executar('DELETE FROM pessoa_nome_mudanca WHERE mudanca_id = ?', [$aberta['mudanca_id']]); // Back to the name that was checked.
        } else {
            $this->banco->executar('UPDATE pessoa_nome_mudanca SET nome_depois = ?, criado_em = ? WHERE mudanca_id = ?', [$depois, $agora, $aberta['mudanca_id']]);
        }
    }
}
