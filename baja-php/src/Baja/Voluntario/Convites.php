<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\FichaPessoa;
use Baja\Pessoa\Links;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Email\Fila;
use Baja\Voluntario\Email\Modelos;

/**
 * Inviting people we already know to a campaign, and people asking not to be
 * invited (BAJAAPP-119).
 *
 * WHO is invited: whoever has history in the campaign's program, or signed up
 * to an earlier campaign of it. Programs above and below count: BAJA_SU
 * invites who worked in BAJA. And whoever has a registration as a volunteer
 * of the program, sent and not refused: a spreadsheet brings people who never
 * worked and did not sign up, because that year they could not come.
 *
 * Not invited: who asked to stop, has no address, is suspended today, or
 * already sent the form of this one. Somebody who is in it only because a
 * report round was imported is invited.
 *
 * A campaign may be only for people with a finished degree, or without (Publico).
 * Somebody whose education we don't know is not invited unless HR asks for
 * it: then the page asks for their education, and shows the right sign-up.
 *
 * Importing never invites anybody. Only the command does, when somebody runs it.
 */
final class Convites
{
    public function __construct(
        private Banco $banco,
        private Clock $relogio,
        private Pessoas $pessoas,
        private FichaPessoa $ficha,
        private Cadastros $cadastros,
        private Campanhas $campanhas,
        private Links $links,
        private Fila $fila,
        private Publicos $publicos,
        private Registro $registro,
        private RegistroCadastro $registroCadastro,
    ) {
    }

    /**
     * @param bool $gravar false only counts
     * @param bool $comFormacaoDesconhecida invites also those whose education we don't know
     * @return array{convidar: int, ja_convidadas: int, ja_inscritas: int, pediram_para_parar: int, sem_email: int, suspensas: int, fora_do_publico: int, formacao_desconhecida: int} formacao_desconhecida: not invited because of it
     */
    public function convidar(int $campanhaId, bool $gravar, bool $comFormacaoDesconhecida = false): array
    {
        $c = $this->campanhas->ler($campanhaId);
        if (!Campanhas::recebendo($c, $this->relogio->now())) {
            throw new Recusado(Recusado::FECHADA, 'As inscrições para este evento não estão abertas.');
        }
        $conta = ['convidar' => 0, 'ja_convidadas' => 0, 'ja_inscritas' => 0, 'pediram_para_parar' => 0, 'sem_email' => 0, 'suspensas' => 0, 'fora_do_publico' => 0, 'formacao_desconhecida' => 0];
        foreach ($this->conhecidas((string) $c['programa_id'], $campanhaId) as $pessoaId) {
            $registros = $this->pessoas->registros($pessoaId);
            $em = Banco::marcas($registros);
            $motivo = match (true) {
                $this->banco->valor("SELECT 1 FROM voluntario_inscricao WHERE campanha_id = ? AND enviada_em IS NOT NULL AND pessoa_id IN ($em) LIMIT 1", [$campanhaId, ...$registros]) !== null => 'ja_inscritas',
                $this->banco->valor("SELECT 1 FROM pessoa WHERE sem_convites_em IS NOT NULL AND pessoa_id IN ($em) LIMIT 1", $registros) !== null => 'pediram_para_parar',
                $this->ficha->situacaoEm($pessoaId, (string) $c['programa_id'], $this->relogio->now()->format('Y-m-d')) === 'suspenso' => 'suspensas',
                $this->pessoas->emailPrincipal($pessoaId) === null => 'sem_email',
                default => null,
            };
            $chaves = array_map(static fn(int $id) => "convite:$campanhaId:$id", $registros);
            if ($motivo === null) {
                $motivo = $this->banco->valor("SELECT 1 FROM voluntario_email WHERE chave IN ($em) LIMIT 1", $chaves) !== null ? 'ja_convidadas' : match ($this->publicos->serve($c, $pessoaId)) {
                    true => 'convidar',
                    false => 'fora_do_publico',
                    null => $comFormacaoDesconhecida ? 'convidar' : 'formacao_desconhecida',
                };
            }
            if ($motivo === 'convidar' && $gravar) {
                $this->fila->colocar($chaves[0], Modelos::CONVITE, (string) $c['programa_id'], $pessoaId, ['campanha_id' => $campanhaId]);
            }
            $conta[$motivo]++;
        }
        return $conta;
    }

    /**
     * "Stop inviting me", from the link in an invitation. Works with an old
     * link too: nobody should have to ask for a new one to be left alone.
     * E-mails about a place they hold still go. Says nothing about whose link
     * it is.
     */
    public function parar(#[\SensitiveParameter] string $segredo): void
    {
        $link = $this->links->ler($segredo);
        if ($link === null || $link['finalidade'] !== Links::CONVITE) {
            throw new Recusado(Recusado::LINK_INVALIDO, 'Este link não existe. Confira se o endereço está completo.');
        }
        $this->pararDe((int) $link['pessoa_id']);
    }

    /** From the person's own page. */
    public function pararDe(int $pessoaId): void
    {
        $this->registro->pessoa($pessoaId, Quem::pessoa(), fn() => $this->banco->executar('UPDATE pessoa SET sem_convites_em = ? WHERE pessoa_id = ? AND sem_convites_em IS NULL', [$this->relogio->now()->format('Y-m-d H:i:s'), $this->pessoas->sobrevivente($pessoaId)]));
    }

    public function voltarAConvidar(int $pessoaId): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $this->registro->pessoa($pessoaId, Quem::pessoa(), fn() => $this->banco->executar('UPDATE pessoa SET sem_convites_em = NULL WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros));
    }

    /** @return int[] */
    private function conhecidas(string $programaId, int $campanhaId): array
    {
        $programas = [...$this->cadastros->programaEAcima($programaId), ...$this->cadastros->programasAbaixo($programaId)];
        $em = Banco::marcas($programas);
        $ids = $this->banco->coluna(
            "SELECT h.pessoa_id FROM voluntario_historico h JOIN atividade_catalogo a USING (atividade_catalogo_id) WHERE a.programa_id IN ($em)
             UNION SELECT i.pessoa_id FROM voluntario_inscricao i JOIN voluntario_campanha c USING (campanha_id) WHERE i.estado = 'enviada' AND c.campanha_id <> ? AND c.programa_id IN ($em)",
            [...$programas, $campanhaId, ...$programas]
        );
        $finais = array_unique(array_map(fn($id) => $this->pessoas->sobrevivente((int) $id), [...$ids, ...$this->registroCadastro->pessoas($programaId)]));
        sort($finais);
        return $finais;
    }
}
