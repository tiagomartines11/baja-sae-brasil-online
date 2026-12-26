<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\CofreCpf;
use Baja\Pessoa\Pessoas;
use Baja\Voluntario\Formulario\ValoresConhecidos;

/**
 * What we know about the person who is signed in, for their own page
 * (BAJAAPP-119). Only to read. To change something:
 *
 *     contact, education, teams    the registration form: CadastroVoluntario
 *     the kept dietary answer      SigilosasGuardadas::apagar()
 *     invitations                  Convites::pararDe(), voltarAConvidar()
 *
 * Nothing HR wrote for itself is here, nor what it decided about their
 * relations with teams.
 */
final class MeusDados
{
    public function __construct(
        private Banco $banco,
        private Pessoas $pessoas,
        private CofreCpf $cpf,
        private RegistroCadastro $registro,
        private ValoresConhecidos $conhecidos,
        private SigilosasGuardadas $guardadas,
        private RelacoesEquipe $relacoes,
    ) {
    }

    /**
     * @return array{
     *     contato: array<string, mixed>, emails: list<array{email: string, principal: bool, confirmado: bool}>,
     *     formacoes: list<array<string, mixed>>, vinculos: list<array<string, mixed>>, relacao_equipes: ?string, areas: string[],
     *     cpf: ?string, identidade_conferida: bool, recebe_convites: bool,
     *     guardadas: list<array{programa_id: string, pergunta: string, resposta: string, guardada_em: string, apaga_em: string}>
     * } relacao_equipes: what they answered about teams, in their words; cpf: masked; guardadas: see SigilosasGuardadas::mostrar()
     */
    public function ler(int $pessoaId, string $programaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        $emails = [];
        foreach ($this->banco->linhas("SELECT email, principal, confirmado_em FROM pessoa_email WHERE pessoa_id IN ($em) ORDER BY principal DESC, email", $registros) as $e) {
            $emails[$e['email']] ??= ['email' => $e['email'], 'principal' => $emails === [], 'confirmado' => $e['confirmado_em'] !== null]; // Joined records: one main address, and each once.
        }
        return [
            'contato' => array_diff_key($this->pessoas->dados($pessoaId), ['usuario_forum' => 0]),
            'emails' => array_values($emails),
            'formacoes' => $this->banco->linhas("SELECT nivel, curso, escola, ano_conclusao, concluida FROM pessoa_formacao WHERE pessoa_id IN ($em) ORDER BY formacao_id", $registros),
            'vinculos' => $this->banco->linhas("SELECT t.nome AS tipo, v.escola, v.equipe, v.inicio, v.fim FROM pessoa_vinculo v JOIN tipo_vinculo t USING (tipo_vinculo_id) WHERE v.pessoa_id IN ($em) ORDER BY v.vinculo_id", $registros),
            'relacao_equipes' => $this->relacoes->texto($pessoaId, $programaId),
            'areas' => $this->banco->coluna("SELECT DISTINCT nome FROM pessoa_area JOIN area_atuacao USING (area_id) WHERE pessoa_id IN ($em) ORDER BY nome", $registros),
            'cpf' => $this->conhecidos->cpf($pessoaId, $this->registro->vale($programaId, $pessoaId)['cpf_situacao'] ?? null),
            'identidade_conferida' => $this->cpf->identidadeConferida($pessoaId),
            'recebe_convites' => $this->banco->valor("SELECT 1 FROM pessoa WHERE sem_convites_em IS NOT NULL AND pessoa_id IN ($em) LIMIT 1", $registros) === null,
            'guardadas' => $this->guardadas->mostrar($pessoaId),
        ];
    }
}
