<?php
declare(strict_types=1);

namespace Robos\Testes;

use Robos\Limpeza;
use Robos\Robo;
use RuntimeException;

/**
 * Does cleaning delete everything that is a robot's, also the files of their
 * photos, and nothing else?
 *
 * This is the most dangerous thing the robots do: on staging, real people's
 * records are in the same tables. So the tests are of three kinds:
 *   - after cleaning, the database is as it was before the robots came;
 *   - it also works after a run that stopped half way;
 *   - when a robot's things are mixed with somebody else's, or the count is
 *     wrong by one row, NOTHING is deleted.
 */
final class LimpezaTest extends ComBanco
{
    private const EVENTO_REAL = 'exemplo-2027';

    protected function setUp(): void
    {
        parent::setUp();
        // Somebody "real" who was already here, signed up for another event.
        $this->banco->executar("UPDATE voluntario_campanha SET abre_em = NOW() - INTERVAL 1 DAY, fecha_em = NOW() + INTERVAL 30 DAY WHERE codigo = ?", [self::EVENTO_REAL]);
        $this->inscrever($this->voluntario('ana-real', 'ana@exemplo.invalid', 'Ana Real'), self::EVENTO_REAL);
    }

    public function testAfterCleaningTheDatabaseIsAsItWasBeforeTheRobots(): void
    {
        $antes = $this->fotografia();
        $fotos = $this->arquivos();
        self::assertCount(2, $fotos, 'the large and the small photo of the real person');
        $this->robos();
        self::assertCount(6, $this->arquivos());
        $comRobos = $this->fotografia();
        foreach (['pessoa', 'voluntario_cadastro', 'voluntario_inscricao', 'voluntario_email', 'pessoa_duplicata', 'pessoa_relacao_avaliacao', 'pessoa_foto', 'user', 'user_role'] as $tabela) {
            self::assertNotSame($antes["baja_resultados.$tabela"], $comRobos["baja_resultados.$tabela"], "the robots left nothing in $tabela, so this test would prove nothing about it");
        }

        ['tabelas' => $tabelas, 'arquivos' => $arquivos] = $this->limpeza()->apagar();

        $depois = $this->fotografia();
        // The history of who received which role refuses deletion. Its two new lines stay.
        unset($antes['baja_resultados.role_audit'], $depois['baja_resultados.role_audit']);
        self::assertSame($antes, $depois);
        self::assertSame(5, $tabelas['pessoa']['robos'], 'the numbers shown are the real ones');
        self::assertSame(1, $tabelas['pessoa']['depois']);
        self::assertSame(0, $tabelas['role_audit']['robos']);
        self::assertSame($fotos, $this->arquivos());
        self::assertSame(['total' => 6, 'robos' => 4, 'sem_dono' => 0, 'depois' => 2], $arquivos);
    }

    /** The computer went off after the files were deleted, and before the database heard that it was final. */
    public function testFinishesACleaningThatStoppedBetweenTheFilesAndTheDatabase(): void
    {
        $antes = $this->arquivos();
        $this->robos();
        foreach (array_keys(array_diff_key($this->arquivos(), $antes)) as $n => $arquivo) {
            $n % 2 === 0 && $this->armazens->pelo('local')->apagar($arquivo);
        }
        $this->limpeza()->apagar();
        self::assertSame($antes, $this->arquivos());
        self::assertSame(0, $this->quantosRobos());
    }

    /** Left by somebody's photo that was replaced when the server stopped. The system deletes it, one day later. */
    public function testDoesNotDeleteAFileThatIsNobodys(): void
    {
        $this->armazens->pelo('local')->gravar($perdido = 'fotos/ab/ab' . str_repeat('0', 30) . '-grande.jpg', 'x');
        $this->robos();
        self::assertSame(1, $this->limpeza()->olhar()['arquivos']['sem_dono']);
        self::assertSame(3, $this->limpeza()->apagar()['arquivos']['depois']);
        self::assertSame('x', $this->armazens->pelo('local')->ler($perdido));
    }

    /** If a robot's file cannot be deleted, its row stays too: without it nobody would know whose the file is. */
    public function testKeepsTheRobotsWhenTheirFilesDoNotGo(): void
    {
        $this->robos();
        $antes = $this->fotografia();
        // Another user of the computer may look at the folders, and may not delete from them.
        $fotos = getenv('ARMAZEM_LOCAL_PASTA') . '/fotos';
        array_map(static fn(string $pasta): bool => chmod($pasta, 0755), [$fotos, ...glob("$fotos/*")]);
        posix_seteuid(33);
        try {
            $this->limpeza()->apagar();
            self::fail('It should have refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('4 arquivo(s) de fotos dos robôs não saíram do disco', $e->getMessage());
        } finally {
            posix_seteuid(0);
        }
        self::assertSame($antes, $this->fotografia());
    }

    public function testLookingDeletesNothing(): void
    {
        $this->robos();
        $antes = $this->fotografia();
        $visto = $this->limpeza()->olhar();
        self::assertSame($antes, $this->fotografia());
        self::assertSame([], $visto['misturas']);
        self::assertSame(['total' => 6, 'robos' => 5], $visto['tabelas']['pessoa']);
    }

    /** The computer went off after the event was made and one robot arrived. */
    public function testCleansAfterARunThatStoppedHalfWay(): void
    {
        $antes = $this->fotografia();
        $this->preparo()->fazer(self::plano(), $this->quemRoda);
        $this->s->contas->criar($this->s->forum->buscar($this->conta('robo-001', 'robo-001@robos.invalid')), 'Robô Um', Robo::PROGRAMA);
        $this->limpeza()->apagar();
        self::assertSame($antes['baja_resultados.pessoa'], $this->fotografia()['baja_resultados.pessoa']);
        self::assertSame(0, $this->quantosRobos());
    }

    public function testCleaningTwiceDoesNoHarm(): void
    {
        $this->robos();
        $this->limpeza()->apagar();
        $antes = $this->fotografia();
        $this->limpeza()->apagar();
        self::assertSame($antes, $this->fotografia());
    }

    /** HR said that two robots are the same person. The record that was left has no address any more. */
    public function testFindsARobotWhoseRecordWasJoinedToAnotherRobot(): void
    {
        $this->robos();
        [$um, $dois] = [$this->pessoaDe('robo-001@robos.invalid'), $this->pessoaDe('robo-002@robos.invalid')];
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$um, $dois]);
        $this->banco->executar('DELETE FROM pessoa_email WHERE pessoa_id = ?', [$dois]);
        $this->limpeza()->apagar();
        self::assertNull($this->banco->valor('SELECT 1 FROM pessoa WHERE pessoa_id IN (?, ?)', [$um, $dois]));
    }

    /** Next month somebody adds a table about people. Nobody remembers to tell the cleaning. */
    public function testCoversATableThatDidNotExistWhenThisWasWritten(): void
    {
        $this->robos();
        $this->banco->executar('CREATE TABLE zz_nova (id INT AUTO_INCREMENT PRIMARY KEY, pessoa_id INT NOT NULL, FOREIGN KEY (pessoa_id) REFERENCES pessoa (pessoa_id) ON DELETE CASCADE)');
        try {
            $this->banco->executar('INSERT INTO zz_nova (pessoa_id) SELECT pessoa_id FROM pessoa');
            self::assertSame(['total' => 6, 'robos' => 5, 'depois' => 1], $this->limpeza()->apagar()['tabelas']['zz_nova']);
        } finally {
            $this->banco->executar('DROP TABLE zz_nova');
        }
    }

    /** With PR #201 every change is written down: about a person, about an event, by somebody. */
    public function testDeletesFromTheRecordOfChangesOnlyWhatIsAboutTheRobots(): void
    {
        $jaTem = $this->banco->valor("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'voluntario_registro'") !== null;
        $jaTem || $this->banco->executar("CREATE TABLE voluntario_registro (registro_id INT AUTO_INCREMENT PRIMARY KEY, criado_em DATETIME NOT NULL, quem VARCHAR(12) NOT NULL, autor_id INT NULL, acao VARCHAR(40) NOT NULL, alvo VARCHAR(200) NULL, pessoa_id INT NULL, campos JSON NOT NULL,
            FOREIGN KEY (autor_id) REFERENCES user (user_id) ON DELETE SET NULL, FOREIGN KEY (pessoa_id) REFERENCES pessoa (pessoa_id) ON DELETE CASCADE)");
        try {
            $antes = $this->banco->linhas('SELECT * FROM voluntario_registro ORDER BY registro_id');
            $this->robos();
            $rh = (int) $this->banco->valor("SELECT user_id FROM user WHERE username = 'robo-901'");
            foreach ([[$rh, null, null], [null, 'teste-robos-2/presencial', null], [null, null, $this->pessoaDe('robo-001@robos.invalid')], [null, self::EVENTO_REAL, $this->ana()]] as [$autor, $alvo, $pessoa]) {
                $this->banco->inserir('voluntario_registro', ['criado_em' => '2027-01-02 10:00:00', 'quem' => 'usuario', 'autor_id' => $autor, 'acao' => 'x', 'alvo' => $alvo, 'pessoa_id' => $pessoa, 'campos' => '{}']);
            }
            $this->limpeza()->apagar();
            $ficaram = $this->banco->linhas('SELECT * FROM voluntario_registro ORDER BY registro_id');
            self::assertSame($antes, array_slice($ficaram, 0, -1));
            self::assertSame(self::EVENTO_REAL, end($ficaram)['alvo']);
        } finally {
            $jaTem || $this->banco->executar('DROP TABLE voluntario_registro');
        }
    }

    // ---- Mixed with somebody real: nothing may be deleted ----------------------

    public function testStopsWhenARealPersonSignedUpForTheRobotsEvent(): void
    {
        $this->robos();
        $this->inscrever($this->ana(), Robo::EVENTO);
        $this->naoApagaNada('voluntario_inscricao');
    }

    public function testStopsWhenARobotOfHrDecidedAboutARealPerson(): void
    {
        $this->robos();
        $rh = $this->banco->valor("SELECT user_id FROM user WHERE username = 'robo-901'");
        $this->banco->executar('UPDATE voluntario_cadastro_mudanca SET autor_id = ? WHERE cadastro_id = (SELECT cadastro_id FROM voluntario_cadastro WHERE pessoa_id = ?)', [$rh, $this->ana()]);
        $this->naoApagaNada('voluntario_cadastro_mudanca');
    }

    public function testStopsWhenARobotAndARealPersonAreAPairOfPossibleDuplicates(): void
    {
        $this->robos();
        $this->s->pessoas->apontarDuplicata($this->ana(), $this->pessoaDe('robo-001@robos.invalid'), ['nome']);
        $this->naoApagaNada('pessoa_duplicata');
    }

    public function testStopsWhenARobotsRecordWasJoinedToARealPersons(): void
    {
        $this->robos();
        $this->banco->executar('UPDATE pessoa SET unida_a_id = ? WHERE pessoa_id = ?', [$this->ana(), $this->pessoaDe('robo-002@robos.invalid')]);
        $this->naoApagaNada('e-mail(s) que não são de robô');
    }

    public function testStopsWhenARealPersonHasAnAccountNamedLikeARobots(): void
    {
        $this->robos();
        $this->conta('robo-777', 'pessoa@exemplo.invalid');
        $this->naoApagaNada('nome de robô');
    }

    public function testStopsWhenARobotsRecordIsConnectedToARealAccount(): void
    {
        $this->robos();
        $this->banco->executar('UPDATE pessoa SET forum_user_id = ? WHERE pessoa_id = ?', [$this->conta('bia-real', 'bia@exemplo.invalid'), $this->pessoaDe('robo-002@robos.invalid')]);
        $this->naoApagaNada('ligado(s) à conta de outra pessoa');
    }

    /**
     * We break the database on purpose: deleting the robots' event now also
     * deletes a row nobody asked for. The count must notice and undo all.
     */
    public function testUndoesEverythingWhenOneRowTooManyWouldGo(): void
    {
        $this->robos();
        $this->banco->executar('CREATE TRIGGER zz_estraga AFTER DELETE ON voluntario_campanha FOR EACH ROW DELETE FROM voluntario_remetente');
        try {
            $this->naoApagaNada('voluntario_remetente: tinha 1, 0 de robôs, e ficaria com 0');
        } finally {
            $this->banco->executar('DROP TRIGGER zz_estraga');
        }
    }

    // ---- Help ------------------------------------------------------------------

    private function naoApagaNada(string $motivo): void
    {
        $antes = $this->fotografia();
        try {
            $this->limpeza()->apagar();
        } catch (RuntimeException $e) {
            self::assertStringContainsString($motivo, $e->getMessage());
            self::assertStringNotContainsStringIgnoringCase('ana', str_replace(['campanha', 'mudanca'], '', $e->getMessage()), 'the reason must not say who');
            self::assertSame($antes, $this->fotografia());
            return;
        }
        self::fail('It deleted, and should have refused.');
    }

    private function limpeza(): Limpeza
    {
        return new Limpeza($this->banco, $this->armazens);
    }

    private function quantosRobos(): int
    {
        return array_sum(array_column($this->limpeza()->olhar()['tabelas'], 'robos'));
    }

    private function ana(): int
    {
        return $this->pessoaDe('ana@exemplo.invalid');
    }

    private function pessoaDe(string $email): int
    {
        return (int) $this->banco->valor('SELECT pessoa_id FROM pessoa_email WHERE email = ?', [$email]);
    }
}
