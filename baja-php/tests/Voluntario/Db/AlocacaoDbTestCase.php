<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Voluntario\Alocacao\Lugar;
use Baja\Voluntario\Alocacao\Mudanca;

/**
 * Base of the tests of the allocation: who does what, on which day
 * (BAJAAPP-119).
 *
 * The competition, the users and the people are the ones of
 * SelecaoDbTestCase. Each test begins with comLugar(): people who already
 * have a place in the event, with the result published, and no work yet.
 * Then linha() asks for people somewhere, and por() puts them there.
 */
abstract class AlocacaoDbTestCase extends SelecaoDbTestCase
{
    /**
     * People with a place, by first name, and the result published.
     *
     * @param array<string, string[]|null> $quem name => the days on which they can come; null: all four
     * @return array<string, int> name => the candidacy
     */
    protected function comLugar(array $quem): array
    {
        $gente = [];
        foreach ($quem as $nome => $dias) {
            $gente[$nome] = $this->aprovada("$nome Teste", $dias);
        }
        $this->preparar(20);
        // The selection gives a place in the event only together with work on some day. This work is for everybody, and is gone afterwards.
        foreach ([self::QUA, self::QUI, self::SEX, self::SAB] as $dia) {
            $this->linha('final', $dia, count($quem));
        }
        $this->selecionarEPublicar();
        foreach ($gente as $nome => $c) {
            $this->assertSame('selecionado', $this->estado($c), $nome);
        }
        $this->banco->executar('DELETE FROM voluntario_alocacao');
        $this->banco->executar('DELETE FROM voluntario_demanda WHERE rodada_id = ?', [$this->rodada]);
        $this->esvaziarFila();
        return $gente;
    }

    protected function por(int $candidatura, int $linha): void
    {
        $this->s->alocacoes->colocar($candidatura, Lugar::linha($linha), new Mudanca($this->gerente));
    }

    /** HR sends to these people what they would read now. @return int how many it went to */
    protected function mandar(int ...$candidaturas): int
    {
        $agora = array_column($this->s->enviosAlocacao->previa($this->rodada, null, $this->rh)->itens, 'impressao', 'candidatura_id');
        return $this->s->enviosAlocacao->enviar($this->rodada, array_intersect_key($agora, array_flip($candidaturas)), $this->rh);
    }

    /** What the volunteer reads on their page. */
    protected function minha(int $candidatura): ?array
    {
        return $this->s->minhaAlocacao->ler($candidatura, $this->pessoaDe($candidatura));
    }

    protected function confirmar(int $candidatura, ?int $numero = null): void
    {
        $this->s->minhaAlocacao->confirmar($candidatura, $this->pessoaDe($candidatura), $numero ?? $this->minha($candidatura)['numero']);
    }

    /** @param string[] $dias */
    protected function naoPosso(int $candidatura, array $dias, ?string $comentario = null): void
    {
        $this->s->minhaAlocacao->naoPosso($candidatura, $this->pessoaDe($candidatura), $this->minha($candidatura)['numero'], $dias, $comentario);
    }

    /** On HR's list, where is this person? See EnviosAlocacao::SITUACOES. */
    protected function situacao(int $candidatura): string
    {
        return array_column($this->s->enviosAlocacao->previa($this->rodada, null, $this->gerente)->itens, 'situacao', 'candidatura_id')[$candidatura];
    }
}
