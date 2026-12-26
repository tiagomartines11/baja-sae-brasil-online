<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Voluntario;

use Baja\Voluntario\EstadoCandidatura;
use Baja\Voluntario\EstadoPublico;
use PHPUnit\Framework\TestCase;

/**
 * What a volunteer reads about a round, for each internal state (BAJAAPP-119).
 *
 * WHY IT MATTERS: on 25 January HR selects 160 of 300 people, and publishes
 * the result on the 30th. In between, a page that says "selecionado" to one
 * person starts a rumour, and HR may still change its mind.
 *
 * The table is written by hand, so that a new internal state cannot slip in
 * without somebody deciding what people read.
 */
final class EstadoPublicoTest extends TestCase
{
    private const TABELA = [
        // internal state => [before publishing, after]
        'inscrito' => ['Inscrito', 'Lista de espera'],
        'elegivel' => ['Inscrito', 'Lista de espera'],
        'lista_de_espera' => ['Inscrito', 'Lista de espera'],
        'nao_selecionado' => ['Inscrito', 'Lista de espera'],
        'nao_elegivel' => ['Inscrito', 'Não elegível'],
        'selecionado' => ['Inscrito', 'Selecionado'],
        'recusado' => ['Inscrito', 'Recusado'],
        'confirmado' => ['Inscrito', 'Confirmado'],
        // The person did this themselves: no reason to hide it from them.
        'desistiu' => ['Desistiu', 'Desistiu'],
        // The round is over. "You were recorded as absent" is not something to learn from a label.
        'presente' => ['Confirmado', 'Confirmado'],
        'ausente' => ['Confirmado', 'Confirmado'],
        'entregue' => ['Confirmado', 'Confirmado'],
        'entregue_atrasado' => ['Confirmado', 'Confirmado'],
        'nao_entregue' => ['Confirmado', 'Confirmado'],
    ];

    public function testEveryState(): void
    {
        $this->assertCount(count(self::TABELA), EstadoCandidatura::cases());
        foreach (EstadoCandidatura::cases() as $e) {
            $this->assertSame(self::TABELA[$e->value], [EstadoPublico::de($e, false)->rotulo(), EstadoPublico::de($e, true)->rotulo()], $e->value);
        }
    }
}
