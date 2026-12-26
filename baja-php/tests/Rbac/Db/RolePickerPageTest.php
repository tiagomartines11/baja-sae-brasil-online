<?php
declare(strict_types=1);

namespace Baja\Tests\Rbac\Db;

use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\Group;

/**
 * The step-by-step place picker of juiz/admin_usuario.php, through the
 * real page (BAJAAPP-116).
 *
 * A REMINDER FOR SOMEONE NEW TO THIS
 *
 * "Dar um papel" on a user's page gives that user a role (judge, event
 * manager...) on one or more places. The places are picked in steps: the
 * role, then the program, then the event, then the provas. Two ways to
 * use it:
 *
 *   WITHOUT JAVASCRIPT: each step has a "continuar" button that sends the
 *   form back to the page (with no "act", so nothing is given), and the
 *   page answers with the next step filled in. These tests do exactly
 *   that: read the page, change a field as a person would, send it back.
 *
 *   WITH JAVASCRIPT: the page's script asks admin_usuario.php?lugares=1
 *   with the form's fields and gets the next step as JSON. These tests ask
 *   it too, as different people, and check it offers nothing they may not
 *   give roles on.
 *
 * Either way, giving goes through RoleGranting::grantOnMany, all or
 * nothing: the picker only offers, the core judges.
 *
 * The world is RbacDbTestCase's: 96BR (BAJA, 10 to 12 March 2099, provas
 * ZZA and ZZB, queues 1 and 2), 96SU (BAJA_SU, same dates), 96SE
 * (BAJA_SE, no dates), 96AR (AERO), 96FA (AERO_FORUM). The pages use the
 * real clock (today), so 96BR and 96SU are "still to come".
 */
#[Group('rbac')]
final class RolePickerPageTest extends RbacPageTestCase
{
    // --- Helpers --------------------------------------------------------------------------

    /** Asks the picker's JSON endpoint as $user, with the form's fields. */
    private function ask(string $user, array $fields): array
    {
        $answer = $this->openAs($user, '96BR', 'admin_usuario.php', ['lugares' => '1'] + $fields);
        $json = json_decode($answer['body'], true);
        $this->assertIsArray($json, 'the endpoint answered JSON; it printed: ' . substr($answer['body'], 0, 300));
        return $json;
    }

    /** @return string[] the values of one level's options in row 0 of an answer */
    private static function optionsOf(array $answer, string $level): array
    {
        return array_column($answer['linhas']['0'][$level]['opcoes'], 'valor');
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        // HTML5 tags (<template>) make this old parser warn; the warnings mean nothing here.
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        return new DOMXPath($doc);
    }

    /**
     * What a browser would send if "Dar papel" or "continuar" were pressed
     * on this page as it is, as PHP would read it: every field of the
     * "Dar um papel" form with its current value (hidden inputs, the
     * chosen option of each select, the ticked checkboxes). The model row
     * inside <template> is not part of the form.
     *
     * @param array<string, string> $change fields to set first, as a person would ("linhas[0][programa]" => "BAJA_SU")
     * @param string[] $tick checkboxes to tick, by value ("prova:96SU/ZZA")
     */
    private function formAsSent(string $html, array $change = [], array $tick = []): array
    {
        $xpath = $this->xpath($html);
        $pairs = [];
        foreach ($xpath->query("//form[@id='form-dar']//*[@name][not(ancestor::template)]") as $field) {
            /** @var DOMElement $field */
            $name = $field->getAttribute('name');
            if ($field->nodeName === 'button' || $name === '_csrf') {
                continue;
            }
            if ($field->nodeName === 'select') {
                $chosen = $xpath->query('./option[@selected]', $field)->item(0) ?? $xpath->query('./option', $field)->item(0);
                $pairs[] = [$name, $chosen === null ? '' : $chosen->getAttribute('value')];
            } elseif ($field->getAttribute('type') === 'checkbox') {
                if ($field->hasAttribute('checked') || in_array($field->getAttribute('value'), $tick, true)) {
                    $pairs[] = [$name, $field->getAttribute('value')];
                }
            } else {
                $pairs[] = [$name, $field->getAttribute('value')];
            }
        }
        foreach ($change as $name => $value) {
            $pairs = array_values(array_filter($pairs, fn(array $pair) => $pair[0] !== $name));
            $pairs[] = [$name, $value];
        }
        // PHP's own reading of a form body: "linhas[0][programa]=BAJA" becomes nested arrays.
        parse_str(implode('&', array_map(fn(array $pair) => urlencode($pair[0]) . '=' . urlencode($pair[1]), $pairs)), $fields);
        return $fields;
    }

    /** "continuar" (no JavaScript): the form sent back to the page, without act. */
    private function continueAs(string $user, string $target, array $fields): array
    {
        $page = $this->submitAs($user, '96BR', 'admin_usuario.php', ['id' => (string) $this->user($target)], $fields);
        $this->assertSame(200, $page['status'], 'continuar only shows the form again');
        return $page;
    }

    /** "Dar papel": the form sent to act=grant. */
    private function giveAs(string $user, string $target, array $fields): array
    {
        return $this->submitAs($user, '96BR', 'admin_usuario.php', ['id' => (string) $this->user($target), 'act' => 'grant'], $fields);
    }

    /** @return string[] "type:id" of the user's grants not revoked */
    private function placesOf(string $user): array
    {
        return array_map(fn(array $g) => $g['scope_type'] . ':' . $g['scope_id'], array_values(array_filter($this->grantRows($user), fn(array $g) => $g['revoked_at'] === null)));
    }

    /** A date relative to today, as the pages use the real clock. */
    private static function daysFromToday(int $days): string
    {
        return date('Y-m-d', strtotime("$days days"));
    }

    // --- Only what the person may give (the JSON endpoint) -----------------------------------

    /**
     * SITUATION: "hj" is head judge of 96BR/ZZA only, and asks the
     * endpoint for the judge role with nothing chosen.
     * EXPECTED: one program (BAJA), one event (96BR), one prova (ZZA),
     * each chosen for them. Nothing about 96SU, 96SE or ZZB.
     */
    public function testAHeadJudgeIsOfferedOnlyTheirProva(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'));

        $answer = $this->ask('hj', ['role' => 'judge']);

        $this->assertSame('provas', $answer['profundidade']);
        $this->assertSame(['BAJA'], self::optionsOf($answer, 'programa'));
        $this->assertSame(['96BR'], self::optionsOf($answer, 'evento'));
        $this->assertSame('96BR', $answer['linhas']['0']['evento']['escolhido']);
        $this->assertSame(['prova:96BR/ZZA'], array_column($answer['linhas']['0']['itens']['provas'], 'valor'));
        $body = json_encode($answer);
        foreach (['96SU', '96SE', 'ZZB', 'BAJA_SU'] as $notTheirs) {
            $this->assertStringNotContainsString($notTheirs, $body, "$notTheirs is not offered");
        }
    }

    /**
     * SITUATION: a program manager of Baja Sul (BAJA_SU) asks for the judge role.
     * EXPECTED: only Baja Sul, chosen for them, and only its events that
     * are coming up (96SU; the seed's old Baja Sul events are "anteriores").
     */
    public function testAManagerOfBajaSulIsOfferedOnlyBajaSulAndItsEvents(): void
    {
        $this->giveDirectly($this->user('sul'), 'program_manager', ScopeNode::programa('BAJA_SU'));

        $answer = $this->ask('sul', ['role' => 'judge']);

        $this->assertSame(['BAJA_SU'], self::optionsOf($answer, 'programa'));
        $this->assertSame(['96SU'], self::optionsOf($answer, 'evento'));
        $older = $this->ask('sul', ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA_SU', 'anteriores' => '1']]]);
        foreach (self::optionsOf($older, 'evento') as $evento) {
            $this->assertSame('BAJA_SU', $this->value('SELECT programa_id FROM evento WHERE evento_id = ?', [$evento]), "$evento is a Baja Sul event");
        }
    }

    /**
     * SITUATION: a platform admin asks for the certificate manager role,
     * which is given on programs.
     * EXPECTED: "todos os programas de topo" first, then the programs as a
     * tree: Baja SAE BRASIL with its regions indented under it, AeroDesign
     * with its forum, the others; Fórmula Drone (inactive) last, marked.
     */
    public function testAPlatformAdminGetsTheProgramTree(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());

        $answer = $this->ask('admin', ['role' => 'certificate_manager']);

        $this->assertSame('programa', $answer['profundidade']);
        $this->assertSame(
            ['topo', 'BAJA', 'BAJA_SU', 'BAJA_SE', 'BAJA_NE', 'AERO', 'AERO_FORUM', 'FORMULA', 'ELETROQUAD', 'H2', 'DRONE'],
            self::optionsOf($answer, 'programa')
        );
        $labels = array_column($answer['linhas']['0']['programa']['opcoes'], 'rotulo', 'valor');
        $this->assertStringStartsWith("\u{00A0}", $labels['BAJA_SU'], 'Baja Sul is indented under Baja SAE BRASIL');
        $this->assertStringEndsWith('(inativo)', $labels['DRONE']);
    }

    /** The endpoint is for people who may give roles: a judge alone gets the usual refusal, no JSON. */
    public function testTheEndpointNeedsSomeoneWhoMayGiveRoles(): void
    {
        $this->giveDirectly($this->user('judge'), 'judge', ScopeNode::prova('96BR', 'ZZA'));

        $answer = $this->openAs('judge', '96BR', 'admin_usuario.php', ['lugares' => '1', 'role' => 'judge']);

        $this->assertStringContainsString(Authorization::REFUSAL, $answer['body']);
        $this->assertNull(json_decode($answer['body'], true));
    }

    /**
     * SITUATION: 96SU ended 60 days ago.
     * EXPECTED: listing Baja Sul's events, 96SU is not shown at first;
     * "mostrar eventos anteriores" is offered, and with it 96SU is listed.
     */
    public function testOlderEventsAreListedOnlyWhenAsked(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->con->prepare("UPDATE evento SET data_inicio = ?, data_fim = ? WHERE evento_id = '96SU'")
            ->execute([self::daysFromToday(-62), self::daysFromToday(-60)]);

        $recent = $this->ask('admin', ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA_SU']]]);
        $older = $this->ask('admin', ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA_SU', 'anteriores' => '1']]]);

        $this->assertNotContains('96SU', self::optionsOf($recent, 'evento'));
        $this->assertTrue($recent['linhas']['0']['evento']['anteriores'], '"mostrar eventos anteriores" is offered');
        $this->assertContains('96SU', self::optionsOf($older, 'evento'));
    }

    // --- Without JavaScript, step by step -------------------------------------------------------

    /**
     * SITUATION: a platform admin, with JavaScript off, makes Joana a judge
     * of 96SU's prova ZZA: choose the role, "continuar", choose Baja Sul,
     * "continuar", tick ZZA, "Dar papel".
     * EXPECTED: each step shows the next; the grant ends on 96SU's last
     * day (12 March 2099) at 23:59:59, and the page said so beforehand.
     */
    public function testTheStepByStepFlowWithoutJavaScriptGivesTheRole(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $user = (string) $this->user('joana');

        $page = $this->openAs('admin', '96BR', 'admin_usuario.php', ['id' => $user])['body'];
        $this->assertStringContainsString('data-profundidade="nenhum"', $page, 'no role yet');
        $this->assertStringContainsString('Escolha o papel primeiro.', $page);

        // Step 1: the role.
        $page = $this->continueAs('admin', 'joana', $this->formAsSent($page, ['role' => 'judge']))['body'];
        $this->assertStringContainsString('data-profundidade="provas"', $page);
        $this->assertSame(1, $this->xpath($page)->query("//select[@name='linhas[0][programa]']/option[@value='BAJA_SU']")->length, 'the programs are listed');

        // Step 2: the program. Baja Sul has one recent event, 96SU: chosen for you, its provas listed.
        $page = $this->continueAs('admin', 'joana', $this->formAsSent($page, ['linhas[0][programa]' => 'BAJA_SU']))['body'];
        $xpath = $this->xpath($page);
        $this->assertSame(1, $xpath->query("//select[@name='linhas[0][evento]']/option[@value='96SU'][@selected]")->length);
        $this->assertSame(1, $xpath->query("//input[@type='checkbox'][@name='nodes[]'][@value='prova:96SU/ZZA']")->length);

        // Step 3: tick ZZA. The summary and the end note, as the page shows them before "Dar papel".
        $page = $this->continueAs('admin', 'joana', $this->formAsSent($page, [], ['prova:96SU/ZZA']))['body'];
        $xpath = $this->xpath($page);
        $this->assertSame('Juiz em 96SU · Prova de teste', trim($xpath->query("//div[@id='resumo']")->item(0)->textContent));
        $this->assertSame('Termina em 12/03/2099 às 23:59.', trim($xpath->query("//div[@id='fim-nota']")->item(0)->textContent));

        // "Dar papel".
        $given = $this->giveAs('admin', 'joana', $this->formAsSent($page) + ['_csrf' => self::formToken()]);
        $this->assertSame(302, $given['status'], 'given; the page sends you back to the list');
        $this->assertSame(['prova:96SU/ZZA'], $this->placesOf('joana'));
        $this->assertSame('2099-03-12 23:59:59', $this->grantRows('joana')[0]['valid_until'], 'the event\'s last day, at 23:59:59');
    }

    /**
     * SITUATION: without JavaScript, the admin chose 96BR, ticked ZZA, then
     * changed the event to 96SU and pressed "Dar papel" without
     * "continuar". The ticked box is still 96BR's.
     * EXPECTED: nothing given; the page asks to check and send again.
     */
    public function testAChangeBeforeContinuarGivesNothing(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $start = ['role' => 'judge', 'papel_visto' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA', 'evento' => '96BR', 'visto' => '']]];
        $page = $this->continueAs('admin', 'joana', $start)['body'];

        $fields = $this->formAsSent($page, ['linhas[0][evento]' => '96SU'], ['prova:96BR/ZZA']);
        $refused = $this->giveAs('admin', 'joana', $fields + ['_csrf' => self::formToken()]);

        $this->assertSame(200, $refused['status']);
        $this->assertStringContainsString('A escolha mudou antes de', $refused['body']);
        $this->assertSame([], $this->grantRows('joana'));
    }

    // --- What is given ---------------------------------------------------------------------------

    /**
     * SITUATION: a role allowed on an event and on its provas; the admin
     * ticks "o evento inteiro" on 96BR.
     * EXPECTED: ONE grant, on the event (it reaches every prova, those
     * created later too), not one per prova.
     */
    public function testTheWholeEventIsGivenOnTheEvent(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->createRole('zz_evento_ou_prova', [ScopeType::EVENTO, ScopeType::PROVA], [Permission::PROVA_ENTER_SCORES]);
        $page = $this->continueAs('admin', 'joana', ['role' => 'zz_evento_ou_prova', 'linhas' => [0 => ['programa' => 'BAJA', 'evento' => '96BR']]])['body'];
        $this->assertSame(1, $this->xpath($page)->query("//input[@name='nodes[]'][@value='evento:96BR'][@data-inteiro]")->length, '"o evento inteiro" is offered');

        $given = $this->giveAs('admin', 'joana', $this->formAsSent($page, [], ['evento:96BR']) + ['_csrf' => self::formToken()]);

        $this->assertSame(302, $given['status']);
        $this->assertSame(['evento:96BR'], $this->placesOf('joana'));
    }

    /**
     * SITUATION: "+ outro lugar": judge on 96BR/ZZA in the first row and
     * on 96SU/ZZA in the second.
     * EXPECTED: both given by one press; and if one place of the batch is
     * refused (96SE has no end date), NEITHER is given.
     */
    public function testAnotherPlaceAcrossEventsIsOneAllOrNothingBatch(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $twoRows = ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA', 'evento' => '96BR'], 1 => ['programa' => 'BAJA_SU', 'evento' => '96SU']]];

        // "+ outro lugar" without JavaScript: the page comes back with a second row.
        $page = $this->continueAs('admin', 'joana', ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA', 'evento' => '96BR']], 'mais_linha' => '1'])['body'];
        $this->assertSame(1, $this->xpath($page)->query("//select[@name='linhas[1][programa]']")->length, 'a second row');

        $page = $this->continueAs('admin', 'joana', $twoRows + ['nodes' => ['prova:96BR/ZZA', 'prova:96SU/ZZA']])['body'];
        $this->assertStringContainsString('Juiz em 2 lugares: 96BR · Prova de teste; 96SU · Prova de teste', $page);
        $given = $this->giveAs('admin', 'joana', $this->formAsSent($page) + ['_csrf' => self::formToken()]);
        $this->assertSame(302, $given['status']);
        $this->assertSame(['prova:96BR/ZZA', 'prova:96SU/ZZA'], $this->placesOf('joana'));

        // The same with 96SE, which has no end date: refused, and so is 96BR.
        $page = $this->continueAs('admin', 'lia', ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA', 'evento' => '96BR'], 1 => ['programa' => 'BAJA_SE', 'evento' => '96SE', 'anteriores' => '1']]])['body'];
        $refused = $this->giveAs('admin', 'lia', $this->formAsSent($page, [], ['prova:96BR/ZZA', 'prova:96SE/ZZA']) + ['_csrf' => self::formToken()]);
        $this->assertSame(200, $refused['status']);
        $this->assertSame([], $this->grantRows('lia'), 'nothing given: all or nothing');
        $this->assertStringContainsString('96SE · prova ZZA — Prova de teste: O evento não tem data de término', $refused['body']);
    }

    /**
     * SITUATION: a form sent the way the page sent it before BAJAAPP-116 (and
     * the HTTP tests and scripts still do): the role and plain nodes[], no
     * picker rows. A judge cannot be given on a queue.
     * EXPECTED: judged by the core like any other: refused as a whole, the
     * queue named with the reason, and both places still ticked on the page
     * that comes back ("Também marcados"); without the queue it is given.
     */
    public function testPlacesSentAsPlainNodesAreJudgedAndKept(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());

        $refused = $this->giveAs('admin', 'joana', ['role' => 'judge', 'nodes' => ['prova:96BR/ZZA', 'fila:96BR/1'], '_csrf' => self::formToken()]);

        $this->assertSame(200, $refused['status']);
        $this->assertSame([], $this->grantRows('joana'));
        $xpath = $this->xpath($refused['body']);
        $listed = array_map(fn($li) => trim($li->textContent), iterator_to_array($xpath->query("//ul[@id='recusados']/li")));
        $this->assertSame(['96BR · fila 1 — Fila de teste: Esse papel não pode ser dado nesse tipo de lugar.'], $listed);
        foreach (['prova:96BR/ZZA', 'fila:96BR/1'] as $place) {
            $this->assertSame(1, $xpath->query("//div[@id='outros-marcados']//input[@name='nodes[]'][@value='$place'][@checked]")->length, "$place still ticked");
        }

        $given = $this->giveAs('admin', 'joana', ['role' => 'judge', 'nodes' => ['prova:96BR/ZZA'], '_csrf' => self::formToken()]);
        $this->assertSame(302, $given['status']);
        $this->assertSame(['prova:96BR/ZZA'], $this->placesOf('joana'));
    }

    // --- The end date -----------------------------------------------------------------------------

    /**
     * SITUATION: 96SU ended 60 days ago. The admin gives a judge role on
     * its prova without a date.
     * EXPECTED: the page says beforehand, in red, that the end has passed;
     * pressing the button is refused with the same words; nothing given.
     * With a date in the future it works, ending that day at 23:59:59.
     */
    public function testAPastDefaultEndIsRefusedAndADateFixesIt(): void
    {
        $this->giveDirectly($this->user('admin'), 'platform_admin', ScopeNode::platform());
        $this->con->prepare("UPDATE evento SET data_inicio = ?, data_fim = ? WHERE evento_id = '96SU'")
            ->execute([self::daysFromToday(-62), self::daysFromToday(-60)]);
        $form = ['role' => 'judge', 'linhas' => [0 => ['programa' => 'BAJA_SU', 'evento' => '96SU', 'anteriores' => '1']], 'nodes' => ['prova:96SU/ZZA']];

        $page = $this->continueAs('admin', 'joana', $form)['body'];
        $note = $this->xpath($page)->query("//div[@id='fim-nota']")->item(0);
        $this->assertSame('Já passou: escolha uma data.', trim($note->textContent));
        $this->assertStringContainsString('fim-erro', $note->getAttribute('class'), 'in red');

        $refused = $this->giveAs('admin', 'joana', $this->formAsSent($page) + ['_csrf' => self::formToken()]);
        $this->assertSame(200, $refused['status']);
        $this->assertStringContainsString('Já passou: escolha uma data.', $this->xpath($refused['body'])->query("//td[@id='erro']")->item(0)->textContent);
        $this->assertSame([], $this->grantRows('joana'));

        $date = self::daysFromToday(10);
        $given = $this->giveAs('admin', 'joana', $this->formAsSent($page, ['valid_until' => $date]) + ['_csrf' => self::formToken()]);
        $this->assertSame(302, $given['status']);
        $this->assertSame("$date 23:59:59", $this->grantRows('joana')[0]['valid_until']);
    }

    /**
     * SITUATION: "hj" is head judge of 96BR/ZZA only until 5 March 2099,
     * 18:00.
     * EXPECTED: the note says the role will end then (their own end, not
     * the event's); a date after it is refused, saying until when; a date
     * before it is given as asked.
     */
    public function testTheEndIsCappedByTheGrantersOwnEnd(): void
    {
        $this->giveDirectly($this->user('hj'), 'head_judge', ScopeNode::prova('96BR', 'ZZA'), '2099-03-05 18:00:00');
        $form = ['role' => 'judge', 'nodes' => ['prova:96BR/ZZA']];

        $answer = $this->ask('hj', $form);
        $this->assertSame(['texto' => 'Termina em 05/03/2099 às 18:00.', 'erro' => false], $answer['fim']);

        $page = $this->continueAs('hj', 'joana', $form)['body'];
        $tooLate = $this->giveAs('hj', 'joana', $this->formAsSent($page, ['valid_until' => '2099-03-10']) + ['_csrf' => self::formToken()]);
        $this->assertSame(200, $tooLate['status']);
        // In Portuguese, with their own end (BAJAAPP-116). The time zone
        // side of this is tests/Unit/Rbac/TimezoneOrderTest.php: this
        // harness sets São Paulo's zone itself before running the page.
        $this->assertStringContainsString('Você só pode dar papéis aqui até 05/03/2099 às 18:00', $tooLate['body']);
        $this->assertStringNotContainsString('The granter', $tooLate['body'], 'no English');
        $this->assertSame([], $this->grantRows('joana'));

        $given = $this->giveAs('hj', 'joana', $this->formAsSent($page, ['valid_until' => '2099-03-04']) + ['_csrf' => self::formToken()]);
        $this->assertSame(302, $given['status']);
        $this->assertSame('2099-03-04 23:59:59', $this->grantRows('joana')[0]['valid_until']);
    }
}
