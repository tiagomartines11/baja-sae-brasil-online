<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Rbac\Scope\ScopeNode;
use PHPUnit\Framework\Attributes\Group;

/**
 * The kitchen's endpoints: the caterer's list, and giving names to what
 * people wrote.
 *
 * How people are counted is tested in CozinhaTest. Here: WHO GETS WHAT. It is
 * health data, and these addresses ask only for a login, so nothing but the
 * service stands between them and everybody. That is why WhoMayTest, which
 * goes through HR's endpoints, leaves them to this file.
 *
 *     role                          on           list   people, name
 *     none, or HR's                 anywhere     no     no
 *     volunteer_kitchen_reader      this event   yes    no
 *     volunteer_kitchen_reader      elsewhere    no     no
 *     volunteer_sensitive_reader    the program  yes    yes
 */
#[Group('voluntarios')]
final class KitchenTest extends HrApiTestCase
{
    private Caller $caterer;
    private Caller $reader;
    private int $ana;
    private int $bia;

    /** Ana is vegan, and wrote "amendoim". Bia said nothing. Both have a place, and the result is out. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->caterer = $this->caller('cozinha', 'volunteer_kitchen_reader', ScopeNode::evento('96ZX'));
        $this->reader = $this->with('volunteer_sensitive_reader');
        $this->ana = $this->selecionada('Ana Teste');
        $this->bia = $this->selecionada('Bia Teste');
        $this->answers($this->ana, 'amendoim');
    }

    private function caller(string $name, string $role, ScopeNode $where): Caller
    {
        $user = $this->usuarioCom($name, $role, $where);
        return new Caller(800000 + (int) $user->getUserId(), $name, $user);
    }

    private function answers(int $candidacy, string $text): void
    {
        $item = $this->item('alimentacao');
        $this->s->itens->responder($item, $candidacy, $this->s->itens->formulario($item, $candidacy)['versao_id'], [
            'restricao' => ['valor' => ['vegana', 'outra'], 'consentimento' => true], 'restricao-outra' => ['valor' => $text, 'consentimento' => true],
        ]);
    }

    private function rounds(?Caller $who): Answer
    {
        return $this->get($who, 'manage/volunteers/kitchen');
    }

    private function list(?Caller $who, ?int $round = null): Answer
    {
        return $this->get($who, 'manage/volunteers/kitchen/list?round=' . ($round ?? $this->rodada));
    }

    private function people(?Caller $who, array $change = []): Answer
    {
        return $this->post($who, 'manage/volunteers/kitchen/people', $change + ['round' => $this->rodada, 'purpose' => 'Lista do bufê', 'only_unnamed' => false]);
    }

    private function giveNames(?Caller $who, array $names, array $change = []): Answer
    {
        [$form, $question] = array_values($this->banco->linhas("SELECT s.envio_id, s.pergunta_id FROM voluntario_resposta_sigilosa s JOIN voluntario_pergunta p USING (pergunta_id) WHERE p.codigo = 'restricao-outra'")[0]);
        return $this->post($who, 'manage/volunteers/kitchen/name', $change + ['round' => $this->rodada, 'form' => (int) $form, 'question' => (int) $question, 'names' => $names]);
    }

    /** @return array<string, int> what the caterer reads: restriction => people */
    private function restrictions(): array
    {
        return array_map(static fn(array $c): int => $c['people'], array_column($this->list($this->caterer)->body['restrictions'], 'count', 'name'));
    }

    // ---- Tests -------------------------------------------------------------

    /** The caterer finds the event without knowing its number, and reads how many, never who. What Ana wrote is counted as "nobody read it yet". */
    public function testWhatTheCatererGets(): void
    {
        $rounds = $this->rounds($this->caterer)->body['rounds'];
        $this->assertSame([[$this->rodada, false]], array_map(static fn(array $r): array => [$r['id'], $r['may_name']], $rounds));
        $answer = $this->list($this->caterer);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame([2, 1, 0, 1], array_map(static fn(string $k): int => $answer->body[$k]['people'], ['everybody', 'unnamed', 'untold', 'silent']));
        $this->assertSame(['Vegana' => 1], $this->restrictions());
        $this->assertCount(count($answer->body['days']), $answer->body['everybody']['days'], 'one number for each day');
        $all = (string) json_encode($answer->body, JSON_UNESCAPED_UNICODE);
        foreach (['Ana Teste', 'Bia Teste', 'amendoim'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $all);
        }
    }

    /** Whoever may read the answers sees who, and what each one wrote. Why is written down, once for each person who answered. */
    public function testWhoWroteWhat(): void
    {
        $answer = $this->people($this->reader);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        $this->assertSame(['Ana Teste'], array_column($answer->body['people'], 'name'), 'Bia said nothing');
        [$text] = $answer->body['people'][0]['texts'];
        $this->assertSame(['amendoim', [], []], [$text['text'], $text['names'], $text['suggestion']]);
        $this->assertNotContains('Outra', $answer->body['names'], 'it tells a cook nothing');
        $this->assertSame(['Lista do bufê'], $this->banco->coluna('SELECT finalidade FROM pessoa_acesso_restrito'));
    }

    /** Ana's text gets a name, and the caterer counts it at once. What she wrote is still what she wrote. Without names it waits again. */
    public function testNaming(): void
    {
        $this->assertSame(['names' => ['Alergia a amendoim']], $this->giveNames($this->reader, [' Alergia a  amendoim '])->body);
        $this->assertSame(['Alergia a amendoim' => 1, 'Vegana' => 1], $this->restrictions());
        $this->assertSame([], $this->people($this->reader, ['only_unnamed' => true])->body['people'], 'nobody is waiting');
        [$text] = $this->people($this->reader)->body['people'][0]['texts'];
        $this->assertSame(['amendoim', ['Alergia a amendoim']], [$text['text'], $text['names']]);

        $this->assertSame(['names' => []], $this->giveNames($this->reader, [])->body);
        $this->assertSame(['Vegana' => 1], $this->restrictions());
    }

    /** The same text of somebody else is only suggested. Until a person confirms it, the caterer reads that something is missing. */
    public function testASuggestionIsNotAName(): void
    {
        $this->giveNames($this->reader, ['Alergia a amendoim']);
        $this->answers($this->bia, 'Amendoim');
        $texts = array_column($this->people($this->reader)->body['people'], 'texts', 'name');
        $this->assertSame([[], ['Alergia a amendoim']], [$texts['Bia Teste'][0]['names'], $texts['Bia Teste'][0]['suggestion']]);
        $this->assertSame([1, 1], [$this->restrictions()['Alergia a amendoim'], $this->list($this->caterer)->body['unnamed']['people']]);
    }

    /** Everybody who may not: a visitor, a volunteer, HR, and the same role somewhere else. A round of others answers like one that does not exist. */
    public function testWhoMayNot(): void
    {
        foreach ([$this->rounds(null), $this->list(null), $this->people(null), $this->giveNames(null, ['X'])] as $answer) {
            $this->assertRefused(401, 'not_logged_in', $answer);
        }
        $elsewhere = $this->caller('vizinha', 'volunteer_kitchen_reader', ScopeNode::programa('AERO'));
        $sensitiveElsewhere = $this->caller('vizinha2', 'volunteer_sensitive_reader', ScopeNode::programa('AERO'));
        foreach (['a volunteer' => $this->newcomer('Caio Teste'), 'HR' => $this->hr(), 'another program' => $elsewhere, 'another program, everything' => $sensitiveElsewhere] as $who => $caller) {
            $this->assertSame(['rounds' => []], $this->rounds($caller)->body, $who);
            foreach ([$this->list($caller), $this->people($caller), $this->giveNames($caller, ['X'])] as $answer) {
                $this->assertRefused(403, 'forbidden', $answer);
            }
            $this->assertSame($this->list($caller, 999999999)->body, $this->list($caller)->body, $who);
        }
        // The caterer may read how many, and nothing about who.
        $this->assertRefused(403, 'forbidden', $this->people($this->caterer));
        $this->assertRefused(403, 'forbidden', $this->giveNames($this->caterer, ['X']));
        $this->assertSame([0, 0], [$this->quantas('pessoa_acesso_restrito'), $this->quantas('voluntario_cozinha_nome')], 'nothing was read, and nothing was named');
    }

    /** What the page did not fill in, said by field. Nobody reads an answer without saying what for. */
    public function testWhatIsMissing(): void
    {
        foreach ([
            'purpose' => $this->people($this->reader, ['purpose' => '  ']),
            'only_unnamed' => $this->people($this->reader, ['only_unnamed' => null]),
            'names' => $this->giveNames($this->reader, [['Amendoim']]),
            'form' => $this->giveNames($this->reader, ['Amendoim'], ['form' => null]),
        ] as $field => $answer) {
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame([$field], array_keys($answer->body['fields']));
        }
        $this->assertRefused(403, 'forbidden', $this->people($this->reader, ['round' => null]));
        $this->assertSame(0, $this->quantas('pessoa_acesso_restrito'));
        // "Outra" is an option of the form that says nothing to a cook. The other one is too long for the caterer's table.
        foreach (['outra', str_repeat('a', 61)] as $bad) {
            $answer = $this->giveNames($this->reader, [$bad]);
            $this->assertRefused(422, 'invalid_fields', $answer);
            $this->assertSame(['names'], array_keys($answer->body['fields']));
        }
        // Ana sent another answer meanwhile, or the text is somebody else's.
        $this->assertRefused(409, 'out_of_date', $this->giveNames($this->reader, ['Amendoim'], ['form' => 999999999]));
    }

    /** "Ver totais" of the food leads HR to this list, because it hides what few people answered. The shirts have nothing to do with it. */
    public function testTheTotalsSayThatThereIsAnotherList(): void
    {
        $totals = fn(string $item): bool => $this->get($this->hr(), "manage/volunteers/round/items/totals?prog=ZZEXEMPLO&round={$this->rodada}&item={$this->item($item)}")->body['is_for_kitchen'];
        $this->assertSame([true, false], [$totals('alimentacao'), $totals('camiseta')]);
    }
}
