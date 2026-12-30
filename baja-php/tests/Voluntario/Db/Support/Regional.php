<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db\Support;

use Baja\Voluntario\Historico;

/**
 * A regional for the tests: the program ZZSUB, under ZZEXEMPLO, with an event
 * of its own (96ZS, in 2098) and a campaign. As in real life, it keeps no
 * registrations: ZZEXEMPLO has one for each person.
 *
 * For a test that extends InscricaoDbTestCase.
 */
trait Regional
{
    protected int $doRegional;

    protected function criarRegional(): void
    {
        $this->con->exec("INSERT INTO programa (programa_id, nome, parent_id) VALUES ('ZZSUB', 'Regional de teste', 'ZZEXEMPLO')");
        $this->con->exec("INSERT INTO evento (evento_id, titulo, nome, ano, ativo, programa_id, data) VALUES ('96ZS', 'Regional 2098', 'Evento do regional', 2098, 0, 'ZZSUB', 'a definir')");
        $this->doRegional = $this->s->rodadas->salvarCampanha('ZZSUB', 'zz-regional', 'Regional', null, null, null);
    }

    /** Their sign-up to the regional's campaign, written straight to the table. $estado: rascunho, enviada or cancelada. @return int the sign-up */
    protected function noRegional(int $pessoaId, string $estado = 'enviada'): int
    {
        return $this->banco->inserir('voluntario_inscricao', [
            'campanha_id' => $this->doRegional, 'pessoa_id' => $pessoaId, 'estado' => $estado, 'origem' => 'site', 'criado_em' => '2099-01-10 10:00:00', 'enviada_em' => $estado === 'rascunho' ? null : '2099-01-10 10:00:00',
        ]);
    }

    /** We recorded that they worked at this event. The activity is of ZZEXEMPLO, as every one is. @return int the line of the history */
    protected function trabalhou(int $pessoaId, string $evento, string $atividade = 'projeto'): int
    {
        $id = (int) $this->banco->valor("SELECT atividade_catalogo_id FROM atividade_catalogo WHERE programa_id = 'ZZEXEMPLO' AND codigo = ?", [$atividade]);
        return $this->s->historico->registrar($pessoaId, ['atividade_catalogo_id' => $id, 'certeza' => Historico::ALOCADO, 'evento_id' => $evento, 'ano' => 2098], null);
    }
}
