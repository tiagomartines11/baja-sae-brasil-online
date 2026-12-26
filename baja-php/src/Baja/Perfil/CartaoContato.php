<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Validacao\Telefone;

/** Phone and e-mail addresses (BAJAAPP-135). Addresses are changed in EmailsPessoa, because each has to be proved. */
final class CartaoContato implements Cartao
{
    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas)
    {
    }

    public function codigo(): string
    {
        return 'contato';
    }

    public function campos(): array
    {
        return ['telefone' => ['telefone', 'telefone_mostrado'], 'emails' => ['emails']];
    }

    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        $emails = [];
        foreach ($this->banco->linhas("SELECT email, confirmado_em FROM pessoa_email WHERE pessoa_id IN ($em) ORDER BY principal DESC, pessoa_id = ? DESC, email_id", [...$registros, $registros[0]]) as $e) {
            // Joined records: one main address, and each one once.
            $emails[$e['email']] ??= ['email' => $e['email'], 'principal' => $emails === [], 'confirmado' => false, 'esperando' => false];
            $emails[$e['email']]['confirmado'] = $emails[$e['email']]['confirmado'] || $e['confirmado_em'] !== null;
        }
        foreach ($this->banco->coluna("SELECT email FROM pessoa_email_pendente WHERE (expira_em IS NULL OR expira_em > ?) AND pessoa_id IN ($em) ORDER BY pendente_id", [$this->relogio->now()->format('Y-m-d H:i:s'), ...$registros]) as $email) {
            $emails[$email] ??= ['email' => $email, 'principal' => false, 'confirmado' => false, 'esperando' => true];
            $emails[$email]['esperando'] = !$emails[$email]['confirmado'];
        }
        $telefone = $this->pessoas->dados($pessoaId)['telefone'];
        $telefone = $telefone === null ? null : Telefone::validar($telefone)->guardado ?? $telefone;
        return ['telefone' => $telefone, 'telefone_mostrado' => $telefone === null ? null : Telefone::mostrar($telefone), 'emails' => array_values($emails)];
    }

    public function opcoes(string $programaId): array
    {
        return [];
    }

    public function vazio(array $dados): bool
    {
        return $dados['telefone'] === null;
    }

    public function problemas(int $pessoaId, string $programaId, array $dados): array
    {
        $erro = Telefone::validar((string) $dados['telefone'])->erro;
        return $erro === null ? [] : ['telefone' => ['motivo' => $dados['telefone'] === null ? self::FALTA : self::CORRIGIR, 'mensagem' => $erro]];
    }

    public function salvar(int $pessoaId, string $programaId, #[\SensitiveParameter] array $dados): array
    {
        if (!array_key_exists('telefone', $dados)) {
            return [];
        }
        $telefone = Entrada::texto($dados['telefone'], 'telefone');
        if ($telefone !== (string) $this->ler($pessoaId, $programaId)['telefone']) { // The same one, even if it is wrong: they did not touch it.
            $valor = Telefone::validar($telefone);
            if ($telefone !== '' && $valor->erro !== null) {
                throw Entrada::erro('telefone', $valor->erro);
            }
            $this->pessoas->definir($pessoaId, ['telefone' => $valor->guardado]);
        }
        return [];
    }
}
