<?php
declare(strict_types=1);

namespace Baja\Tests\Api\App\Hr;

use Baja\Api\App\Answer;
use Baja\Api\App\Caller;
use Baja\Tests\Unit\Arquivo\FotoTeste;
use PHPUnit\Framework\Attributes\Group;

/**
 * After the result is out: calling somebody from the waitlist, refusing, and
 * writing down what people told HR.
 *
 * Who fits a place is tested in ResultadoTest. Here: what the page gets, and
 * that nobody is called with something against them that HR did not read.
 */
#[Group('voluntarios')]
final class WaitlistTest extends HrApiTestCase
{
    private const RULE = ['tipo' => 'formado_ha', 'anos' => 2, 'texto_publico' => 'Quem se formou há menos de 2 anos não participa.'];

    private Caller $rh;
    /** @var array<string, Caller> */
    private array $callers = [];
    /** @var array<string, int> first name => their candidacy */
    private array $people = [];

    /** One place in Projeto on Friday, and Ana and Bia want it. The result is out: one has it, the other waits. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->rh = $this->hr();
        $user = $this->rh->user;
        $this->approved('Ana Teste');
        $this->approved('Bia Teste');
        $this->s->ajustes->mudarHoras($this->rodada, '14:00', '17:00', $user);
        $this->s->ajustes->mudarLimite($this->rodada, 2, $user);
        $this->s->regras->publicar($this->s->regras->salvar($this->rodada, ['elegibilidade' => [self::RULE]], $user), $user);
        $this->line('projeto');
        $run = $this->s->selecoes->rodar($this->rodada, $user);
        $this->s->selecoes->aprovar($run, $user, $this->s->selecoes->ler($run, $user)['impressao']);
        $this->assertSame([], $this->read()['open'], 'nobody is called before the result is out');
        $this->publicar();
    }

    private function approved(string $name): void
    {
        $first = explode(' ', $name)[0];
        $this->callers[$first] = $this->signedUp($name);
        $registration = $this->registrationOf($this->callers[$first]);
        $this->s->analiseCadastros->aprovar($registration, $this->rank('assessor'), $this->rh->user, semCpf: true);
        $this->people[$first] = $this->candidatura($this->personOf($registration));
    }

    private function line(string $activity): int
    {
        $id = (int) $this->banco->valor('SELECT a.atividade_id FROM voluntario_atividade a JOIN atividade_catalogo c USING (atividade_catalogo_id) WHERE a.rodada_id = ? AND c.codigo = ?', [$this->rodada, $activity]);
        return $this->s->demandas->salvar($this->rodada, null, ['atividades' => [$id], 'dia' => '2099-03-20', 'quantidade' => 1], $this->rh->user);
    }

    private function read(): array
    {
        return $this->get($this->rh, "manage/volunteers/round/waitlist?prog=ZZEXEMPLO&round={$this->rodada}")->body;
    }

    private function press(string $what, array $body, ?Caller $who = null): Answer
    {
        return $this->manage($who ?? $this->rh, "round/$what", ['round' => $this->rodada] + $body);
    }

    /** @return array<string, array<string, mixed>> first name => who fits this place */
    private function whoFits(int $line): array
    {
        $answer = $this->press('waitlist/people', ['line' => $line, 'filters' => (object) [], 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return self::byName($answer->body['items']);
    }

    /** @return array<string, array<string, mixed>> first name => everybody of the round */
    private function everybody(array $filters = []): array
    {
        $answer = $this->press('people', ['filters' => (object) $filters, 'page' => 1]);
        $this->assertSame(200, $answer->status, (string) json_encode($answer->body));
        return self::byName($answer->body['items']);
    }

    private static function byName(array $items): array
    {
        return array_combine(array_map(static fn(array $p): string => explode(' ', $p['name'])[0], $items), $items);
    }

    private function call(string $who, int $line, ?array $warnings = null, ?Caller $caller = null): Answer
    {
        return $this->press('waitlist/call', ['person' => $this->people[$who], 'lines' => [$line], 'reason' => 'Faltou gente', 'warnings' => $warnings], $caller);
    }

    /** @return array{0: string, 1: string} first names: who has the place, who waits */
    private function whoIsWhere(): array
    {
        $states = array_flip(array_column(array_map(static fn(string $n, array $p): array => [$n, $p['state']], array_keys($this->everybody()), $this->everybody()), 1, 0));
        return [$states['selecionado'], $states['lista_de_espera']];
    }

    // ---- Tests -------------------------------------------------------------

    /** Another place opens. Whoever waits is called for it, reads it at once, and gets the e-mail. A colleague who had the same list open calls nobody. */
    public function testCallingSomebody(): void
    {
        [, $waiting] = $this->whoIsWhere();
        $this->assertSame([[], 1, 2, true], [$this->read()['open'], $this->read()['with_place'], $this->read()['limit'], $this->read()['may_decide']]);
        $line = $this->line('final');
        $this->assertSame([['line' => $line, 'day' => '2099-03-20', 'from' => '14:00', 'to' => '17:00', 'activities' => ['Final'], 'people' => 1, 'missing' => 1, 'fit' => 1]], $this->read()['open']);
        $list = $this->whoFits($line);
        $this->assertSame([$waiting], array_keys($list));
        $this->assertSame([1, [], false], [$list[$waiting]['position'], $list[$waiting]['warnings'], $list[$waiting]['needs_confirmation']]);
        $this->assertNotNull($list[$waiting]['phone']);

        $this->banco->executar('DELETE FROM voluntario_email');
        $called = $this->call($waiting, $line);
        $this->assertSame(200, $called->status, (string) json_encode($called->body));
        $this->assertSame([[], 2], [$called->body['open'], $called->body['with_place']]);
        $this->assertSame(1, (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_email WHERE chave LIKE 'chamada:%'"));
        $parts = $this->get($this->callers[$waiting], 'signup?event=' . $this->banco->valor('SELECT c.codigo FROM voluntario_campanha c JOIN voluntario_rodada r USING (campanha_id) WHERE r.rodada_id = ?', [$this->rodada]))->body;
        $this->assertStringContainsString('selecionado', (string) json_encode($parts));

        $this->assertRefused(409, 'not_possible_now', $this->call($waiting, $line, caller: $this->hr('rh2')));
        $this->assertSame(1, (int) $this->banco->valor("SELECT COUNT(*) FROM voluntario_email WHERE chave LIKE 'chamada:%'"), 'one call, one e-mail');
    }

    /**
     * HR recognises people by their face, so every list of theirs has the
     * small photo. Whoever waits has one, and whoever has the place has none:
     * if a list mixed two people up, or invented one, it would show here.
     *
     * A list has only a code. The picture itself is another request, which
     * checks again who is asking (PhotoTest).
     */
    public function testEveryListHasThePhotos(): void
    {
        [$placed, $waiting] = $this->whoIsWhere();
        $this->carregar(['programa' => self::PROGRAM, 'cadastro' => ['privacidade' => 'privacidade', 'foto' => 'opcional']]);
        $privacy = $this->get($this->callers[$waiting], 'registration')->body['privacy']['id'];
        $sent = $this->ask('PUT', $this->callers[$waiting], 'profile/photo', ['photo' => base64_encode(FotoTeste::lisa(300, 300, 'png', [255, 0, 0])), 'privacy_id' => $privacy]);
        $code = $sent->body['card']['data']['photo'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $code);

        $all = ['filters' => (object) [], 'page' => 1];
        $run = $this->s->selecoes->daRodada($this->rodada, $this->rh->user)[0]['selecao_id'];
        $lists = [
            'registrations' => $this->manage($this->rh, 'registrations', $all + ['sort' => '']),
            'sign-ups' => $this->manage($this->rh, 'event/signups', $all + ['event' => $this->campanha]),
            'selection' => $this->press('selection/people', $all + ['selection' => $run]),
            'everybody of the round' => $this->press('people', $all),
        ];
        foreach ($lists as $name => $list) {
            $this->assertSame(200, $list->status, $name . ' ' . json_encode($list->body));
            $photos = array_map(static fn(array $p): ?string => $p['photo'], self::byName($list->body['items']));
            $this->assertSame([null, $code], [$photos[$placed], $photos[$waiting]], $name);
        }
        $this->assertSame([$waiting => $code], array_map(static fn(array $p): ?string => $p['photo'], $this->whoFits($this->line('final'))), 'the waitlist');
        $this->assertSame('image/jpeg', $this->get($this->rh, "photo?code=$code&size=small")->content->type);
    }

    /**
     * Whoever waits says now that they graduated last year, and the rule asks
     * for two. They can still be called, but only by somebody who read that.
     */
    public function testCallingSomebodyWithSomethingAgainstThem(): void
    {
        [, $waiting] = $this->whoIsWhere();
        $line = $this->line('final');
        $person = $this->personOf($this->registrationOf($this->callers[$waiting]));
        $this->banco->executar('UPDATE pessoa_formacao SET ano_conclusao = 2098 WHERE pessoa_id = ?', [$person]);

        // The list was open since before: it showed nothing against them.
        $this->assertRefused(409, 'out_of_date', $this->call($waiting, $line));
        $listed = $this->whoFits($line)[$waiting];
        $this->assertTrue($listed['needs_confirmation']);
        $this->assertNotSame([], $listed['warnings']);
        $this->assertRefused(409, 'out_of_date', $this->call($waiting, $line, ['Outro aviso.']));
        $this->assertSame(1, $this->read()['with_place'], 'nobody was called');

        $this->assertSame(200, $this->call($waiting, $line, $listed['warnings'])->status);
        $changes = $this->get($this->rh, "manage/volunteers/round/people/changes?prog=ZZEXEMPLO&round={$this->rodada}&person={$this->people[$waiting]}")->body['changes'];
        $last = $changes[count($changes) - 1];
        $this->assertSame(['selecionado', 'rh', $this->rh->username], [$last['to'], $last['origin'], $last['by']]);
        $this->assertStringStartsWith('Faltou gente [Confirmado: ', $last['reason']);
    }

    /** By phone: one confirms, and then leaves. The place is open again. Then HR refuses them, and lets them back in. */
    public function testWritingDownWhatPeopleSaid(): void
    {
        [$in, $waiting] = $this->whoIsWhere();
        $decide = fn(string $seen, string $to, ?Caller $who = null): Answer => $this->press('people/decide', ['person' => $this->people[$in], 'seen' => $seen, 'to' => $to, 'reason' => 'Ligou para nós'], $who);
        $this->assertSame(['recusado', 'desistiu', 'lista_de_espera', 'confirmado'], $this->everybody()[$in]['may_become']);
        $this->assertSame([['Projeto'], '14:00'], [$this->everybody()[$in]['places'][0]['activities'], $this->everybody()[$in]['places'][0]['from']]);
        $this->assertSame('confirmado', $decide('selecionado', 'confirmado')->body['state']);
        // A colleague still has "Selecionado" on the screen.
        $this->assertRefused(409, 'out_of_date', $decide('selecionado', 'lista_de_espera', $this->hr('rh2')));
        $this->assertRefused(403, 'forbidden', $decide('confirmado', 'desistiu', $this->with('volunteer_manager')));
        $this->assertSame(['id' => $this->people[$in], 'state' => 'desistiu', 'may_become' => ['recusado', 'inscrito']], $decide('confirmado', 'desistiu')->body);
        $this->assertSame([1, 0], [$this->read()['open'][0]['missing'], $this->read()['with_place']]);
        $this->assertSame([$in], array_keys($this->everybody(['state' => 'desistiu'])));
        $this->assertSame([$waiting], array_keys($this->everybody(['text' => $waiting])));

        $this->assertSame(200, $decide('desistiu', 'recusado')->status);
        $this->assertRefused(409, 'not_possible_now', $decide('recusado', 'confirmado'));
        $this->assertSame('inscrito', $decide('recusado', 'inscrito')->body['state']);
        // What the page offers is exactly what the service takes.
        foreach ($this->everybody()[$in]['may_become'] as $to) {
            $this->assertContains($to, ['recusado', 'desistiu', 'lista_de_espera']);
        }
    }

    public function testWhatIsMissing(): void
    {
        [$in] = $this->whoIsWhere();
        $body = ['person' => $this->people[$in], 'seen' => 'selecionado', 'to' => 'recusado', 'reason' => 'Texto'];
        $this->assertRefused(422, 'invalid_fields', $this->press('people/decide', ['reason' => ' '] + $body));
        $this->assertRefused(422, 'invalid_fields', $this->press('people/decide', ['to' => 'presidente'] + $body));
        // A place is only given by the selection or by a call.
        $this->assertRefused(422, 'not_possible_now', $this->press('people/decide', ['to' => 'selecionado'] + $body));
        $this->assertRefused(403, 'forbidden', $this->press('people/decide', ['person' => 999999999] + $body));
        $this->assertRefused(403, 'forbidden', $this->press('waitlist/people', ['line' => 999999999, 'filters' => (object) [], 'page' => 1]));
        $this->assertRefused(422, 'invalid_fields', $this->press('waitlist/call', ['person' => $this->people[$in], 'lines' => [], 'reason' => 'Texto', 'warnings' => null]));
    }
}
