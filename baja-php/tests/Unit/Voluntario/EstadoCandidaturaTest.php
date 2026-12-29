<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\EstadoCandidatura;
use PHPUnit\Framework\TestCase;

/**
 * Which state may follow which (BAJAAPP-119).
 *
 * The table below is written by hand, and not read from the code, so a
 * change in the code that nobody meant is noticed. InscricoesTest checks that
 * the database side obeys it.
 */
final class EstadoCandidaturaTest extends TestCase
{
    public function testEveryStep(): void
    {
        $resultados = 'presente ausente entregue entregue_atrasado nao_entregue';
        $tabela = [
            'inscrito' => 'elegivel nao_elegivel recusado desistiu',
            'elegivel' => 'nao_elegivel selecionado lista_de_espera recusado desistiu',
            'nao_elegivel' => 'elegivel recusado desistiu',
            'selecionado' => 'confirmado lista_de_espera recusado desistiu',
            'lista_de_espera' => 'selecionado elegivel nao_elegivel recusado desistiu',
            'nao_selecionado' => 'lista_de_espera selecionado recusado desistiu', // Only imports write it: nothing leads to it.
            'confirmado' => "selecionado recusado desistiu $resultados",
            'desistiu' => 'inscrito recusado',
            'recusado' => 'inscrito desistiu',
        ];
        foreach (explode(' ', $resultados) as $r) {
            $tabela[$r] = 'confirmado ' . implode(' ', array_diff(explode(' ', $resultados), [$r])); // Correcting a result.
        }
        foreach (EstadoCandidatura::cases() as $e) {
            $this->assertEqualsCanonicalizing(explode(' ', $tabela[$e->value]), array_column($e->seguintes(), 'value'), $e->value);
        }
    }
}
