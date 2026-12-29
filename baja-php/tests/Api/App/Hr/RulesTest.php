<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use PHPUnit\Framework\Attributes\Group;

/**
 * Writing the rules of a round on the page. What each rule does to a
 * selection is tested in SelecaoTest; here, that the page's words arrive at
 * the service and come back, that a mistake is told next to its block, and
 * that nobody publishes what they did not read.
 */
#[Group('voluntarios')]
final class RulesTest extends HrApiTestCase
{
    private const EMPTY = [
        'eligibility' => [], 'newcomers_percent' => 0, 'priorities' => [], 'tie_breakers' => [],
        'settings' => ['previous_round' => null, 'report_rounds' => null, 'scarce_days' => [], 'least_days' => 1, 'certainty' => ['alocado', 'confirmado']],
    ];

    private function page(Caller $caller): array
    {
        return $this->get($caller, "manage/volunteers/round/rules?prog=ZZEXEMPLO&round={$this->rodada}")->body;
    }

    private function save(Caller $caller, array $rules, ?string $seen): Answer
    {
        return $this->manage($caller, 'round/rules', ['round' => $this->rodada, 'seen' => $seen, 'rules' => $rules + self::EMPTY]);
    }

    private function publish(Caller $caller, ?string $seen): Answer
    {
        return $this->manage($caller, 'round/rules/publish', ['round' => $this->rodada, 'seen' => $seen]);
    }

    /**
     * A bit of every kind of block goes to the server and comes back the same.
     * The service got its own words: its rules know nothing of "eligibility".
     */
    public function testEveryBlockGoesAndComesBack(): void
    {
        $rules = [
            'eligibility' => [
                ['kind' => 'formado_ha', 'years' => 2, 'public_text' => 'Quem se formou há menos de 2 anos não avalia relatórios.'],
                ['kind' => 'formula', 'name' => 'Situação', 'formula' => "\$situacao != 'suspenso'", 'public_text' => null],
            ],
            'newcomers_percent' => 10,
            'priorities' => [['name' => 'Comitê nacional', 'formula' => '$comite_nacional'], ['name' => 'Equipe local', 'formula' => '$credencial_local']],
            'tie_breakers' => [['kind' => 'encaixe'], ['kind' => 'pedido_do_chefe', 'limit' => 5], ['kind' => 'ficou_de_fora'], ['kind' => 'formula', 'name' => 'Mais eventos', 'formula' => '$eventos']],
            'settings' => ['previous_round' => 'exemplo-2098/presencial', 'report_rounds' => [], 'scarce_days' => ['2099-03-18'], 'least_days' => 2, 'certainty' => ['confirmado']],
        ];
        $manager = $this->with('volunteer_manager');
        $page = $this->page($manager);
        $this->assertSame([null, null], [$page['draft'], $page['published']]);
        $this->assertContains('exemplo-2098/presencial', array_column($page['other_rounds'], 'code'));
        $this->assertNotContains('exemplo-2099/presencial', array_column($page['other_rounds'], 'code'), 'a round is not the one before itself');
        $this->assertContains('credencial_local', array_column($page['facts'], 'code'));

        $answer = $this->save($manager, $rules, null);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertEquals($rules, $answer->body['draft']['rules']);
        $this->assertSame('formado_ha', $this->s->regras->maisNova($this->rodada)['definicao']['elegibilidade'][0]['tipo']);
    }

    /**
     * The second priority has a misspelt fact and the least number of days is
     * impossible. Each message comes with the place it belongs to, without the
     * service's name for it, and nothing is saved.
     */
    public function testAMistakeIsToldNextToItsBlock(): void
    {
        $answer = $this->save($this->hr(), [
            'priorities' => [['name' => 'Certa', 'formula' => '$comite_nacional'], ['name' => 'Errada', 'formula' => '$comite_nacinal']],
            'settings' => ['least_days' => 9] + self::EMPTY['settings'],
        ], null);
        $this->assertRefused(422, 'invalid_fields', $answer);
        $this->assertSame(['priorities.2', 'settings.least_days'], array_keys($answer->body['fields']));
        $this->assertStringStartsWith('Não conheço o fato $comite_nacinal', $answer->body['fields']['priorities.2']);
        $this->assertNull($this->page($this->hr())['draft']);

        $answer = $this->save($this->hr(), ['newcomers_percent' => 101, 'tie_breakers' => [['kind' => 'encaixe'], ['kind' => 'encaixe']]], null);
        $this->assertSame(['newcomers_percent', 'tie_breakers'], array_keys($answer->body['fields']));
        $this->assertRefused(422, 'invalid_fields', $this->save($this->hr(), ['made_up' => 1], null));
    }

    /**
     * HR has the draft open, ready to publish. A colleague changes one word and
     * saves. Publishing now would publish words HR never read: refused. The
     * same goes for saving over the colleague's words.
     */
    public function testNobodyPublishesWhatTheyDidNotRead(): void
    {
        [$hr, $manager] = [$this->hr(), $this->with('volunteer_manager')];
        $old = $this->save($hr, ['newcomers_percent' => 10], null)->body['draft']['mark'];
        $new = $this->save($manager, ['newcomers_percent' => 20], $old)->body['draft']['mark'];
        $this->assertNotSame($old, $new);
        $this->assertRefused(409, 'out_of_date', $this->publish($hr, $old));
        $this->assertRefused(409, 'out_of_date', $this->save($hr, ['newcomers_percent' => 5], $old));
        $this->assertSame(20, $this->page($hr)['draft']['rules']['newcomers_percent']);
        $this->assertNull($this->page($hr)['published']);
    }

    /**
     * Published, the version stays as it is for ever. Changing something
     * begins version 2, a draft, and version 1 still applies. A second press
     * on "publicar" does nothing.
     */
    public function testAPublishedVersionNeverChanges(): void
    {
        $hr = $this->hr();
        $this->assertRefused(409, 'not_possible_now', $this->publish($hr, null));
        $this->save($hr, ['newcomers_percent' => 10], null);
        $mark = $this->page($hr)['draft']['mark'];
        $page = $this->publish($hr, $mark)->body;
        $this->assertSame([null, 1, 10, $hr->username], [$page['draft'], $page['published']['number'], $page['published']['rules']['newcomers_percent'], $page['published']['by']]);
        $this->assertRefused(409, 'not_possible_now', $this->publish($hr, $mark));

        $page = $this->save($hr, ['newcomers_percent' => 30], $mark)->body;
        $this->assertSame([2, 30, 1, 10], [$page['draft']['number'], $page['draft']['rules']['newcomers_percent'], $page['published']['number'], $page['published']['rules']['newcomers_percent']]);
    }
}
