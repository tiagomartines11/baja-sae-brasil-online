<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario\Db;

use Baja\Pessoa\Recusado;
use PHPUnit\Framework\Attributes\Group;

/**
 * HR changes the e-mails of an event, and the texts people accept
 * (BAJAAPP-134).
 *
 * WHAT WE ARE AFRAID OF: that words somebody already accepted change under
 * their name, and that a change for one event reaches the others.
 */
#[Group('voluntarios')]
final class TextosEventoTest extends SelecaoDbTestCase
{
    /** The e-mail with this code, as the page gets it. */
    private function email(string $codigo): array
    {
        return array_column($this->s->textosEvento->emails($this->campanha, $this->rh), null, 'codigo')[$codigo];
    }

    /** The text with this title, as the page gets it; null when the event does not use it. */
    private function texto(string $titulo): ?array
    {
        return array_column($this->s->textosEvento->textos($this->campanha, $this->rh), null, 'titulo')[$titulo] ?? null;
    }

    /** An invitation only for this event. The program's, which every other event uses, stays. */
    public function testAnEmailOfThisEventOnly(): void
    {
        $antes = $this->email('convite');
        $this->assertSame([], $antes['campanhas']);
        $this->s->textosEvento->salvarEmail($this->campanha, 'convite', 'Só deste', "Oi, {nome}!\n{link} {link_parar}", [$this->campanha], $this->rh);
        $depois = $this->email('convite');
        $this->assertSame($antes['programa'], $depois['programa']);
        $this->assertSame(['Só deste'], array_column($depois['campanhas'], 'assunto'));
        // Without a sign-up, it is the program's.
        $this->s->textosEvento->salvarEmail($this->campanha, 'convite', 'De todos', "Oi, {nome}!\n{link} {link_parar}", [], $this->rh);
        $this->assertSame(['De todos', 'Só deste'], [$this->email('convite')['programa']['assunto'], $this->email('convite')['campanhas'][0]['assunto']]);
    }

    /** The preview shows a text that is not saved, with an invented person and this event's name. A field that does not exist is refused there, before saving. */
    public function testThePreviewOfAnEmail(): void
    {
        $previa = fn(string $corpo) => $this->s->textosEvento->previaEmail($this->campanha, 'resultado_publicado', 'Saiu: {campanha}', $corpo, $this->rh);
        $this->assertSame(['assunto' => 'Saiu: Nacional 2099', 'corpo' => 'Oi, Maria Exemplo! https://app.exemplo.invalid/voluntarios'], $previa('Oi, {nome}! {link}'));
        $this->assertStringContainsString('{nmoe}', $this->recusa(Recusado::VALOR_INVALIDO, fn() => $previa('Oi, {nmoe}! {link}'))->getMessage());
        $this->assertStringContainsString('{link}', $this->recusa(Recusado::VALOR_INVALIDO, fn() => $previa('Oi, {nome}!'))->getMessage());
        $this->assertNotSame('Saiu: {campanha}', $this->email('resultado_publicado')['programa']['assunto'], 'Nothing was saved.');
    }

    /**
     * Ana accepted "Compromisso do voluntário". HR corrects a sentence. Ana's
     * version keeps its words, and hers is still the one she accepted. Bia, who
     * signs up now, reads and accepts the new one.
     */
    public function testWhatSomebodyAcceptedNeverChanges(): void
    {
        $ana = $this->inscrita('Ana Teste');
        $velho = $this->texto('Compromisso do voluntário');
        $this->assertSame([1, '2'], [$velho['aceites'], $velho['proxima']]);
        $this->assertCount(1, $velho['lugares']);

        $novo = $this->s->textosEvento->novaVersao($this->campanha, $velho['texto_id'], '2', ['titulo' => $velho['titulo'], 'corpo' => 'Outras palavras.', 'endereco' => null], array_column($velho['lugares'], 'chave'), $this->rh);
        $this->assertSame($velho['corpo'], $this->s->textos->ler($velho['texto_id'])['corpo']);
        $this->assertSame([$novo, 'Outras palavras.', 0], [$this->texto('Compromisso do voluntário')['texto_id'], $this->texto('Compromisso do voluntário')['corpo'], $this->texto('Compromisso do voluntário')['aceites']]);

        $bia = $this->inscrita('Bia Teste');
        $aceitou = fn(int $quem, int $texto) => $this->quantas('voluntario_aceite', "pessoa_id = {$this->pessoaDe($quem)} AND texto_id = $texto");
        $this->assertSame([1, 0, 0, 1], [$aceitou($ana, $velho['texto_id']), $aceitou($ana, $novo), $aceitou($bia, $velho['texto_id']), $aceitou($bia, $novo)]);
    }

    /**
     * The privacy notice is used in two places: the sign-up of this event, and
     * the profile of everybody in the program. HR ticks only the first, and the
     * second stays with the old version.
     */
    public function testANewVersionAppliesOnlyWhereHrSaid(): void
    {
        $aviso = $this->texto('Aviso de privacidade');
        $lugares = array_column($aviso['lugares'], 'de_todos', 'chave');
        $this->assertSame(["campanha:$this->campanha" => false, 'programa:privacidade' => true], $lugares);
        $dados = ['titulo' => $aviso['titulo'], 'corpo' => null, 'endereco' => 'https://exemplo.invalid/novo'];
        $this->recusa(Recusado::VALOR_INVALIDO, fn() => $this->s->textosEvento->novaVersao($this->campanha, $aviso['texto_id'], '2099-01', $dados, [], $this->rh));
        $novo = $this->s->textosEvento->novaVersao($this->campanha, $aviso['texto_id'], '2099-01', $dados, ["campanha:$this->campanha"], $this->rh);
        $this->assertSame($novo, (int) $this->s->campanhas->ler($this->campanha)['privacidade_texto_id']);
        $this->assertSame($aviso['texto_id'], (int) $this->banco->valor("SELECT privacidade_texto_id FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'"));
        // And then for everybody. The program's other settings stay.
        $programa = fn() => $this->banco->linha("SELECT regras_texto_id, foto, contas_confirmadas_desde FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'");
        $antes = $programa();
        $deTodos = $this->s->textosEvento->novaVersao($this->campanha, $aviso['texto_id'], '2099-02', $dados, ['programa:privacidade'], $this->rh);
        $this->assertSame([$deTodos, $antes], [(int) $this->banco->valor("SELECT privacidade_texto_id FROM voluntario_programa WHERE programa_id = 'ZZEXEMPLO'"), $programa()]);
    }

    /** Ana signed the document. Another version would make it look as if she signed that one: refused, and no version is left behind. */
    public function testADocumentSomebodySigned(): void
    {
        $ana = $this->selecionada('Ana Teste');
        $termo = $this->texto('Termo de voluntariado');
        $novo = fn(string $versao) => $this->s->textosEvento->novaVersao($this->campanha, $termo['texto_id'], $versao, ['titulo' => $termo['titulo'], 'corpo' => 'Outro termo.', 'endereco' => null], array_column($termo['lugares'], 'chave'), $this->rh);
        $this->banco->inserir('voluntario_item_pessoa', ['item_id' => $this->item('termo'), 'candidatura_id' => $ana, 'estado' => 'assinado', 'atualizado_em' => self::ABERTA]);
        $this->recusa(Recusado::EM_USO, fn() => $novo('2099-2'));
        $this->assertSame(0, $this->quantas('voluntario_texto', "codigo = 'termo' AND versao = '2099-2'"));
        $this->assertSame('2099-2', $termo['proxima'], '2099-1 is followed by 2099-2.');
    }

    /** A version whose name is its date is followed by today's date, and not by the next number: "2099-03-02" would be the wrong day. */
    public function testAVersionNamedByItsDate(): void
    {
        $aviso = current(array_filter($this->s->textosEvento->textos($this->campanha, $this->rh), static fn(array $t) => str_contains($t['titulo'], 'rivacidade')));
        $this->banco->executar("UPDATE voluntario_texto SET versao = '2098-01-01' WHERE texto_id = ?", [$aviso['texto_id']]);
        $hoje = substr(self::ABERTA, 0, 10);
        $this->assertSame($hoje, $this->texto($aviso['titulo'])['proxima']);
        // Two on the same day.
        $this->s->textosEvento->novaVersao($this->campanha, $aviso['texto_id'], $hoje, ['titulo' => $aviso['titulo'], 'corpo' => 'Outras palavras.', 'endereco' => null], array_column($aviso['lugares'], 'chave'), $this->rh);
        $this->assertSame("$hoje-2", $this->texto($aviso['titulo'])['proxima']);
    }

    /** A version that exists already has other words: another name is asked for. */
    public function testTheNameOfAVersionIsUsedOnce(): void
    {
        $t = $this->texto('Compromisso do voluntário');
        $this->recusa(Recusado::EM_USO, fn() => $this->s->textosEvento->novaVersao($this->campanha, $t['texto_id'], $t['versao'], ['titulo' => $t['titulo'], 'corpo' => 'Outras.', 'endereco' => null], array_column($t['lugares'], 'chave'), $this->rh));
    }

    /** A text people accept is for HR of volunteers, also in a draft. The e-mails of a draft are for whoever prepares it; the program's are not. */
    public function testWhoMayChangeThem(): void
    {
        $this->s->campanhas->mudarEstado($this->campanha, 'rascunho', null);
        $t = $this->texto('Compromisso do voluntário');
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $this->s->textosEvento->novaVersao($this->campanha, $t['texto_id'], '9', ['titulo' => 'Outro', 'corpo' => 'Outras.', 'endereco' => null], array_column($t['lugares'], 'chave'), $this->gerente));
        $salvar = fn(array $campanhas) => $this->s->textosEvento->salvarEmail($this->campanha, 'convite', 'Oi', '{link} {link_parar}', $campanhas, $this->gerente);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $salvar([]));
        $salvar([$this->campanha]);
        $this->assertSame(['Oi'], array_column($this->email('convite')['campanhas'], 'assunto'));
        $this->s->campanhas->mudarEstado($this->campanha, 'aberta', null);
        $this->recusa(Recusado::SEM_PERMISSAO, fn() => $salvar([$this->campanha]));
    }
}
