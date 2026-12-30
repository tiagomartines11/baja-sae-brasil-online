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
    private const FOTO = 'A foto guardada de cada pessoa é a que ela mandou, nos dois tamanhos';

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
        // This many links to one new address of robo-001, whose number is in the key.
        $links = static fn(int $n, int $quantos): string => "INSERT INTO pessoa_email_pendente (pessoa_id, email, criado_em) SELECT pessoa_id, 'novo-$n@robos.invalid', NOW() FROM pessoa_email WHERE email = 'robo-001@robos.invalid'; "
            . "INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, pendente_id, estado, enviar_apos, criado_em) SELECT CONCAT('link:$n:', t.n), (SELECT MIN(modelo_id) FROM voluntario_email_modelo WHERE codigo = 'confirmar_email'), p.pessoa_id, p.pendente_id, 'enviado', NOW(), NOW()"
            . " FROM pessoa_email_pendente p JOIN (SELECT 1 AS n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4) t ON t.n <= $quantos WHERE p.email = 'novo-$n@robos.invalid'";
        // This many links to enter, all asked for by robo-003, who is on file.
        $paraEntrar = static fn(int $quantos): string => "INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, estado, enviar_apos, criado_em) SELECT CONCAT('link_conta:', p.pessoa_id, ':', t.n),"
            . " (SELECT MIN(modelo_id) FROM voluntario_email_modelo WHERE codigo = 'link_conta'), p.pessoa_id, 'enviado', NOW(), NOW()"
            . " FROM pessoa_email p JOIN (SELECT 1 AS n UNION SELECT 2 UNION SELECT 3 UNION SELECT 4) t ON t.n <= $quantos WHERE p.email = 'robo-003-antigo@robos.invalid'";
        $umaMudanca = "UPDATE voluntario_cadastro_mudanca SET %s WHERE para = 'aprovado' AND origem = 'rh' AND cadastro_id = $cadastro";
        return [
            'two presses made two people' => ["INSERT INTO pessoa_email (pessoa_id, email, principal, criado_em) SELECT pessoa_id, 'robo-001@robos.invalid', 0, NOW() FROM pessoa WHERE nome = 'Pessoa Extra'", 'um só cadastro', 'robo-001'],
            'a sign-up without a registration' => ["UPDATE voluntario_cadastro SET enviado_em = NULL WHERE pessoa_id = {$de(1)}", 'Só quem mandou o cadastro', 'robo-001'],
            'a sign-up with a phone that cannot be right' => ["UPDATE pessoa SET telefone = '9111-11' WHERE pessoa_id = {$de(1)}", 'no perfil', 'robo-001'],
            'a sign-up without education' => ["DELETE FROM pessoa_formacao WHERE pessoa_id = {$de(1)}", 'no perfil', 'robo-001'],
            'a registration without a photo' => ["DELETE FROM pessoa_foto WHERE pessoa_id = {$de(4)}", 'sem uma foto', 'robo-004'],
            'a registration without the tick' => ["DELETE FROM voluntario_aceite WHERE tipo = 'aceite' AND pessoa_id = {$de(4)}", 'leu as regras', 'robo-004'],
            'a "não" that waits for HR' => ["UPDATE pessoa_relacao_equipe SET precisa_avaliar = 1 WHERE pessoa_id = {$de(1)}", 'só espera o RH quando', 'robo-001'],
            'a "não" after a "sim" that nobody of HR hears about' => ["UPDATE pessoa_relacao_equipe SET substituida_em = NOW() WHERE pessoa_id = {$de(4)}; INSERT INTO pessoa_relacao_equipe (pessoa_id, programa_id, tem_vinculo, precisa_avaliar, criado_em) SELECT pessoa_id, 'BAJA', 0, 0, NOW() FROM pessoa_email WHERE email = 'robo-004@robos.invalid'", 'só espera o RH quando', 'robo-004'],
            'somebody graduated in the event of the others' => ["UPDATE voluntario_campanha SET publico = 'nao_formados' WHERE codigo = 'teste-robos'", 'quem pode estar', 'robo-001'],
            'somebody read what they cannot eat' => ["INSERT INTO pessoa_acesso_restrito (pessoa_id, tipo, finalidade, criado_em) SELECT pessoa_id, 'resposta_sigilosa', 'x', NOW() FROM pessoa_email WHERE email = 'robo-001@robos.invalid'", 'Ninguém leu a resposta sobre comida', 'robo-001'],
            'food that is not encrypted' => ["UPDATE voluntario_resposta_sigilosa SET valor_cifrado = 'comida do robo-001'", 'só existe cifrada', 'robo-001'],
            'food in the ordinary answers' => ["INSERT INTO voluntario_resposta (envio_id, pergunta_id, texto) SELECT envio_id, pergunta_id, 'x' FROM voluntario_resposta_sigilosa LIMIT 1", 'só existe cifrada', 'robo-001'],
            'the food of who left' => ["UPDATE voluntario_inscricao SET estado = 'cancelada'", 'foi apagada', 'robo-001'],
            'hours outside the event' => ['UPDATE voluntario_disponibilidade SET inicio = inicio - INTERVAL 9 DAY', 'cai nos dias do evento', 'robo-001'],
            'a decision without an author' => [sprintf($umaMudanca, 'autor_id = NULL'), 'tem autor', 'robo-001'],
            'a refusal without a reason' => ["UPDATE pessoa_relacao_avaliacao SET resultado = 'restrito', motivo = NULL", 'motivo ou o recado', 'robo-001'],
            'approved without a rank' => ["DELETE FROM pessoa_cargo WHERE pessoa_id = {$de(1)}", 'tem cargo', 'robo-001'],
            "approved with somebody else's CPF" => ["UPDATE pessoa SET cpf_situacao = 'em_conflito' WHERE pessoa_id = {$de(1)}", 'CPF não é de outra', 'robo-001'],
            'a CPF that HR checked with another person' => ["INSERT INTO pessoa_documento (pessoa_id, cpf_cifrado, cpf_indice, conferido, origem, criado_em) VALUES ({$de(1)}, 'x', REPEAT('a', 64), NULL, 'manual', NOW()), ({$de(4)}, 'x', REPEAT('a', 64), 1, 'manual', NOW())", 'uma pessoa só', 'robo-001'],
            'two e-mails to write the CPF once' => ["INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, estado, enviar_apos, criado_em) SELECT CONCAT('cpf:', t.n), (SELECT MIN(modelo_id) FROM voluntario_email_modelo WHERE codigo = 'cadastro_novidade'), {$de(1)}, 'enviado', NOW(), NOW() FROM (SELECT 1 AS n UNION SELECT 2) t", 'um e-mail só', 'robo-001'],
            'a state nobody wrote down' => ["UPDATE voluntario_cadastro SET estado = 'aprovado' WHERE pessoa_id = {$de(4)}", 'termina na situação de hoje', 'robo-004'],
            'the same e-mail twice' => ["INSERT INTO voluntario_email (chave, modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em) SELECT CONCAT(chave, ':2'), modelo_id, pessoa_id, campanha_id, estado, enviar_apos, criado_em FROM voluntario_email WHERE chave LIKE 'convite:%'", 'uma vez só', 'robo-003'],
            'four links to one address' => [$links(1, 4), '3 links no máximo', 'robo-001'],
            'six links in a day, three to each address' => [$links(1, 3) . '; ' . $links(2, 3), '5 por dia no máximo', 'robo-001'],
            'four links to enter with one record' => [$paraEntrar(4), 'links para entrar por dia', 'robo-003'],
            'two records joined without asking the person' => ["UPDATE pessoa p JOIN pessoa_email velho ON velho.pessoa_id = p.pessoa_id AND velho.email = 'robo-004-antigo@robos.invalid'
                JOIN pessoa_email novo ON novo.email = 'robo-004@robos.invalid' SET p.unida_a_id = novo.pessoa_id", 'Duas fichas só viraram uma', 'robo-004'],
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

    /** The opposite of the four links above: three are allowed, and nothing may complain. */
    public function testThreeLinksToEnterAreFine(): void
    {
        foreach ([1, 2, 3] as $n) {
            $ficha = (int) $this->banco->valor("SELECT pessoa_id FROM pessoa_email WHERE email = 'robo-003-antigo@robos.invalid'");
            $this->s->fila->colocar("link_conta:$ficha:$n", 'link_conta', Robo::PROGRAMA, $ficha);
        }
        $this->banco->executar("UPDATE voluntario_email SET estado = 'enviado'");
        self::assertSame([], $this->quebradas());
    }

    public function testNoticesAPhotoOfSomebodyElse(): void
    {
        [$um, $quatro] = array_map(fn(int $n): int => (int) $this->banco->valor('SELECT pessoa_id FROM pessoa_email WHERE email = ?', ["robo-00$n@robos.invalid"]), [1, 4]);
        $this->mandarFoto($quatro, 1);
        self::assertSame([self::FOTO => ['robo-004']], $this->quebradas());
        $this->mandarFoto($quatro, 4);
        self::assertSame([], $this->quebradas());
        $codigo = $this->banco->valor('SELECT codigo FROM pessoa_foto WHERE pessoa_id = ?', [$um]);
        $this->armazens->pelo('local')->apagar('fotos/' . substr($codigo, 0, 2) . "/$codigo-pequena.jpg");
        self::assertSame([self::FOTO => ['robo-001']], $this->quebradas(), 'one of the two sizes is lost');
    }

    public function testNoticesAnEmailToSomebodyWhoIsNotARobotWithoutSayingWho(): void
    {
        $ana = $this->voluntario('ana-real', 'ana@exemplo.invalid', 'Ana Real');
        $this->s->fila->colocar('convite:x', 'convite', Robo::PROGRAMA, $ana, ['campanha_id' => $this->s->campanhas->id(Robo::EVENTO)]);
        self::assertSame(['Só robôs receberam e-mails sobre os eventos dos robôs' => ['(ninguém dos robôs)']], $this->quebradas());
        self::assertStringNotContainsStringIgnoringCase('ana@', json_encode((new Regras($this->banco, $this->armazens))->conferir()));
    }

    /** @return array<string, list<string>> each broken rule => the robots */
    private function quebradas(): array
    {
        return array_filter(array_map(static fn(array $falhas): array => array_column($falhas, 'robo'), array_column((new Regras($this->banco, $this->armazens))->conferir(), 'falhas', 'frase')));
    }
}
