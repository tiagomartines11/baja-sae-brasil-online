<?php
declare(strict_types=1);

namespace Robos\Testes;

use PHPUnit\Framework\Attributes\DataProvider;
use Robos\Regras;
use Robos\Robo;

/**
 * Do the robots notice when the system breaks a rule?
 *
 * A rule that never complains is worth nothing. So each test breaks ONE thing
 * in the database, as a defect of the system would, and looks at which rule
 * complained: it must be the right one, and only it.
 */
final class RegrasTest extends ComBanco
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->robos();
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'"); // As if they had been sent.
    }

    public function testNothingIsWrongAfterAnOrdinaryRun(): void
    {
        self::assertSame([], $this->quebradas());
    }

    /** @return array<string, array{string, string, string}> what we break => [the SQL that does it, part of the rule that must complain, the robot it must name] */
    public static function defeitos(): array
    {
        $de = static fn(int $n): string => "(SELECT pessoa_id FROM pessoa_email WHERE email = 'robo-00$n@robos.invalid')";
        $cadastro = "(SELECT cadastro_id FROM (SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = {$de(1)}) x)";
        // As the system does it: the state, and who changed it and when.
        $vira = static fn(string $estado): string => "UPDATE voluntario_candidatura SET estado = '$estado'; INSERT INTO voluntario_candidatura_mudanca (candidatura_id, para, origem, autor_id, criado_em) SELECT candidatura_id, '$estado', 'selecao', (SELECT user_id FROM user WHERE username = 'robo-901'), NOW() FROM voluntario_candidatura";
        $umaMudanca = "UPDATE voluntario_cadastro_mudanca SET %s WHERE para = 'aprovado' AND origem = 'rh' AND cadastro_id = $cadastro";
        return [
            'two presses made two people' => ["INSERT INTO pessoa_email (pessoa_id, email, principal, criado_em) SELECT pessoa_id, 'robo-001@robos.invalid', 0, NOW() FROM pessoa WHERE nome = 'Pessoa Extra'", 'um só cadastro', 'robo-001'],
            'a sign-up without a registration' => ["UPDATE voluntario_cadastro SET enviado_em = NULL WHERE pessoa_id = {$de(1)}", 'Só quem mandou o cadastro', 'robo-001'],
            'a sign-up with a phone that cannot be right' => ["UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = {$de(1)}", 'no perfil', 'robo-001'],
            'a sign-up without education' => ["DELETE FROM pessoa_formacao WHERE pessoa_id = {$de(1)}", 'no perfil', 'robo-001'],
            'a place without approval' => ["{$vira('selecionado')}; UPDATE voluntario_cadastro SET estado = 'em_analise' WHERE pessoa_id = {$de(1)}; INSERT INTO voluntario_cadastro_mudanca (cadastro_id, de, para, origem, criado_em) VALUES ($cadastro, 'aprovado', 'em_analise', 'pessoa', NOW())", 'vaga sem cadastro aprovado', 'robo-001'],
            'a place while the answer about teams waits' => ["{$vira('confirmado')}; DELETE FROM pessoa_relacao_avaliacao", 'não leu a resposta sobre equipes', 'robo-001'],
            'a place for somebody not eligible' => ["{$vira('confirmado')}; UPDATE pessoa_relacao_avaliacao SET resultado = 'nao_elegivel', motivo = 'x'", 'não leu a resposta sobre equipes', 'robo-001'],
            'hours outside the event' => ['UPDATE voluntario_disponibilidade SET inicio = inicio - INTERVAL 9 DAY', 'cai nos dias do evento', 'robo-001'],
            'a decision without an author' => [sprintf($umaMudanca, 'autor_id = NULL'), 'tem autor', 'robo-001'],
            'a refusal without a reason' => ["UPDATE pessoa_relacao_avaliacao SET resultado = 'restrito', motivo = NULL", 'motivo ou o recado', 'robo-001'],
            'approved without a rank' => ["DELETE FROM pessoa_cargo WHERE pessoa_id = {$de(1)}", 'tem cargo', 'robo-001'],
            "approved with somebody else's CPF" => ["UPDATE pessoa SET cpf_situacao = 'em_conflito' WHERE pessoa_id = {$de(1)}", 'CPF não é de outra', 'robo-001'],
            'a state nobody wrote down' => ["UPDATE voluntario_cadastro SET estado = 'aprovado' WHERE pessoa_id = {$de(4)}", 'termina na situação de hoje', 'robo-004'],
            'the same e-mail twice' => ["INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em) SELECT CONCAT(chave, ':2'), modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em FROM voluntario_email WHERE chave LIKE 'convite:%'", 'uma vez só', 'robo-003'],
            'an e-mail that was held' => ["UPDATE voluntario_email SET estado = 'bloqueado' WHERE chave LIKE 'convite:%'", 'ficou preso', 'robo-003'],
        ];
    }

    #[DataProvider('defeitos')]
    public function testNotices(string $defeito, string $regra, string $robo): void
    {
        // For the first case: one more person, who signed up by themselves.
        $this->s->pessoas->criar(['nome' => 'Pessoa Extra'], 'inscricao');
        foreach (explode('; ', $defeito) as $sql) {
            $this->banco->executar($sql);
        }
        $quebradas = $this->quebradas();
        self::assertCount(1, $quebradas, implode(' | ', array_keys($quebradas)));
        self::assertStringContainsString($regra, (string) array_key_first($quebradas));
        self::assertSame([$robo], array_values($quebradas)[0]);
    }

    public function testNoticesAnEmailToSomebodyWhoIsNotARobotWithoutSayingWho(): void
    {
        $ana = $this->voluntario('ana-real', 'ana@exemplo.invalid', 'Ana Real');
        $this->s->fila->colocar('convite:x', 'convite', Robo::PROGRAMA, $ana, ['campanha_id' => $this->s->campanhas->id(Robo::EVENTO)]);
        self::assertSame(['Só robôs receberam e-mails sobre o evento dos robôs' => ['(ninguém dos robôs)']], $this->quebradas());
        self::assertStringNotContainsStringIgnoringCase('ana@', json_encode((new Regras($this->banco))->conferir()));
    }

    /** @return array<string, list<string>> each broken rule => the robots */
    private function quebradas(): array
    {
        return array_filter(array_map(static fn(array $falhas): array => array_column($falhas, 'robo'), array_column((new Regras($this->banco))->conferir(), 'falhas', 'frase')));
    }
}
