<?php
declare(strict_types=1);

namespace Baja\Tests\Unit\Evento;

use Baja\Evento\EventLock;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Reads the source: every file that writes to a table of an event must be on
 * the list below, with what it does about the lock (Baja\Evento\EventLock).
 *
 * IF THIS FAILED because you wrote a new file: ask EventLock::hold() inside
 * the transaction that writes, before writing. Then add the file here, and
 * what it does to tests/Evento/Db/EventLockTest.php. Saving through a Propel
 * class needs nothing: the class asks by itself.
 */
final class WritersListTest extends TestCase
{
    private const HOLDS = 'asks EventLock itself';

    /** Files with SQL that writes to one of the tables. */
    private const WRITERS = [
        'src/Baja/Configuracao/ConfigStore.php' => self::HOLDS,
        'src/Baja/Contagem/Service/LapStore.php' => self::HOLDS,
        'src/Baja/Contagem/Service/RaceReset.php' => self::HOLDS,
        'src/Baja/Contagem/Service/ScorePublisher.php' => self::HOLDS,
        'src/Baja/Contagem/Sync/DeviceTokens.php' => self::HOLDS,
        'src/Baja/Contagem/Review/TotalsImport.php' => self::HOLDS,
        'src/Baja/Equipes/Cars.php' => self::HOLDS,
        'src/Baja/Evento/EventCopy.php' => self::HOLDS,
        'src/Baja/Fila/QueueChange.php' => self::HOLDS,
        'src/Baja/Notas/Recalculations.php' => self::HOLDS,
        'src/Baja/Notas/ScoreRows.php' => self::HOLDS,

        'src/Baja/Contagem/Sync/DeviceHeartbeat.php' => 'its UPDATE does nothing in an ended event, and SyncHandler refuses before it',
        'src/Baja/Contagem/Sync/EntryWriter.php' => 'only inside SyncHandler::store(), which holds the event',
        'src/Baja/Fila/Notices.php' => 'only inside a QueueChange that holds the event',
        'src/Baja/Fila/QueueService.php' => 'QueueChange::holdEvent() in every change',
        'src/Baja/Fila/QueueSettings.php' => 'QueueChange::holdEvent() in every change',

        'src/Baja/Equipes/CarLinks.php' => 'open: which permanent team brought a car changes no result',
        'src/Baja/Equipes/Records.php' => 'the registry of schools and teams, which belongs to no event; cars are written by Cars',
        'src/Baja/Equipes/Import/Importer.php' => 'open: which permanent team brought a car changes no result',
        'src/Baja/Programa/SitePrograma.php' => 'open: the default event of a site, often taken from an ended one',
        'src/Baja/Evento/EventDeletion.php' => 'deletes the whole event, and decides by itself which may be deleted',
        'src/Baja/ResultsCheck/SqlFix.php' => 'writes a file for a person to run, and nothing in the database',
        'scripts/marcar-eventos-teste.php' => 'open: marks, once, which events of before are tests',
        'scripts/contagem-load-seed.php' => 'development only: makes a race of its own',
        'scripts/contagem-simular-apoio.php' => 'development only: makes a race of its own',
        'juiz/torneio.php' => self::HOLDS,
    ];

    /** Propel classes of these tables, which ask the lock when saved. */
    private const MODELS = [
        'Equipe', 'Input', 'Prova', 'Resultado', 'Premiacao', 'Tournament', 'Timer', 'Fila', 'Senha', 'ContagemFonte', 'ContagemFonteUsuario',
        'ContagemDispositivo', 'ContagemPassagem', 'ContagemOcorrencia', 'ContagemDecisao', 'ContagemTotal', 'ContagemVolta',
    ];

    public function testEveryFileThatWritesIsOnTheList(): void
    {
        $found = $this->writingFiles();
        $this->assertGreaterThan(15, count($found), 'the search works');
        $this->assertSame([], array_values(array_diff($found, array_keys(self::WRITERS))), 'these write to a table of an event and are not on the list');
        $this->assertSame([], array_values(array_diff(array_keys(self::WRITERS), $found)), 'these are on the list and no longer write');
    }

    public function testTheOnesThatAskTheLockReallyDo(): void
    {
        foreach (array_keys(self::WRITERS, self::HOLDS, true) as $file) {
            $this->assertMatchesRegularExpression('/EventLock::hold(Source)?\(/', $this->source($file), $file);
        }
    }

    public function testEveryPropelClassOfTheseTablesAsksTheLock(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertStringContainsString('    use HeldByItsEvent;', $this->source("src/Baja/Model/$model.php"), $model);
        }
        // The tables without a Propel class are written with SQL only.
        $tables = array_map(static fn(string $model): string => strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $model)), self::MODELS);
        $this->assertSame(['fila_historico', 'nota_apagada', 'recalculo'], array_values(array_intersect(self::sorted(EventLock::TABLES), array_diff(EventLock::TABLES, $tables))));
    }

    /** @return list<string> */
    private function writingFiles(): array
    {
        $tables = implode('|', [...EventLock::TABLES, 'evento']);
        $sql = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|UPDATE|DELETE\s+(?:\w+\s+)?FROM)\s+`?(?:' . $tables . ')`?(?![\w`])/';
        // Propel's writes of many rows at once, which no hook of a class sees; and a table named by a variable.
        $many = '/\b(?:' . implode('|', [...self::MODELS, 'Evento']) . ')Query::create\([^;]*->(?:delete|deleteAll|update)\(/s';
        // The same, when the query was made somewhere else.
        $propelUpdate = '/->update\(\s*\[\s*\'[A-Z]/';
        $variable = '/\b(?:INSERT INTO|UPDATE|DELETE t FROM|DELETE FROM) (?:\' \. )?\$/';
        $found = [];
        foreach (['src/Baja', 'juiz', 'api', 'scripts', 'default', 'resultados'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
                $path = substr((string) $file, strlen(self::root()));
                if ($file->getExtension() !== 'php' || preg_match('#^src/Baja/(Model/(Base|Map)|Voluntario|Pessoa|Certificado|Rbac)/|/cache/#', $path)) {
                    continue;
                }
                $code = $this->withoutComments($path);
                if (preg_match($sql, $code) || preg_match($variable, $code) || preg_match($propelUpdate, $code) || $this->writesMany($many, $code)) {
                    $found[] = $path;
                }
            }
        }
        return self::sorted($found);
    }

    /** ->delete() of ONE row that was found first is not of many: the class's own hook sees it. */
    private function writesMany(string $pattern, string $code): bool
    {
        preg_match_all($pattern, $code, $calls);
        return array_filter($calls[0], static fn(string $call): bool => !preg_match('/->(findOne\w*|findPk)\(/', $call)) !== [];
    }

    private function withoutComments(string $path): string
    {
        $code = '';
        foreach (token_get_all($this->source($path)) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        return $code;
    }

    private function source(string $path): string
    {
        return (string) file_get_contents(self::root() . $path);
    }

    private static function root(): string
    {
        return dirname(__DIR__, 3) . '/';
    }

    /** @param list<string> $names @return list<string> */
    private static function sorted(array $names): array
    {
        sort($names);
        return $names;
    }
}
