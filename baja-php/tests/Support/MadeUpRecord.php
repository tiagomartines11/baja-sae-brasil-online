<?php
declare(strict_types=1);

namespace Baja\Tests\Support;

use Baja\Api\Resultados\ApiError;
use Baja\Api\Resultados\CorridaEndpoint;
use Baja\Api\Resultados\Endpoint;
use Baja\Api\Resultados\Lookup;
use Baja\Api\Resultados\ResultadoEndpoint;
use Baja\Api\Resultados\TorneioEndpoint;
use Baja\Model\PremiacaoQuery;
use Baja\Model\ProvaQuery;
use Baja\ResultadoOficial\FrozenView;
use Baja\ResultsSnapshot\Files\SnapshotFiles;
use Baja\ResultsSnapshot\Jobs\PremiacaoJob;
use PDO;

/**
 * A record like the one of v6.1 (Baja\ResultadoOficial\Loading\Record), made
 * from events of the test database as they are now, in a temporary folder.
 *
 * v6.1's answers did not have "prova_state", nor do these. The rest of the two
 * is the same: checked once with v6.1's own code on the dev seed (BAJAAPP-160).
 */
final class MadeUpRecord
{
    private function __construct(public readonly string $folder)
    {
    }

    /** @param list<string> $events */
    public static function of(array $events): self
    {
        FrozenView::forget();
        $record = new self(sys_get_temp_dir() . '/registro-inventado-' . bin2hex(random_bytes(6)));
        mkdir($record->folder . '/api', 0700, true);
        $con = WritableTestDatabase::propel();
        $list = '';
        $about = "evento_id\tnome\tativo\tfinalizado\tspoilers\n";
        foreach ($events as $event) {
            $row = $con->query('SELECT evento_id, nome, ativo, finalizado, spoilers FROM evento WHERE evento_id = ' . $con->quote($event))->fetch(PDO::FETCH_NUM);
            $about .= implode("\t", $row) . "\n";
            $ids = $con->query('SELECT resultado_id FROM resultado WHERE evento_id = ' . $con->quote($event) . ' ORDER BY resultado_id')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids ?: ['NULL'] as $id) {
                $list .= $event . "\t" . $id . "\n";
            }
            foreach ($ids as $id) {
                $record->saveResultado($event, $id);
            }
            foreach (PremiacaoQuery::create()->findByEventoId($event) as $awards) {
                $record->write("paginas/$event/premiacao.{$awards->getPremiacaoId()}.json", SnapshotFiles::encode(PremiacaoJob::run((string) $awards->getPremiacaoId())));
            }
            foreach (ProvaQuery::create()->findByEventoId($event) as $prova) {
                if ($prova->getType() === 'laps') {
                    $id = (string) $prova->getProvaId();
                    $record->write("api/$event.corrida.$id.json", Endpoint::encode(CorridaEndpoint::forEvento(Lookup::evento($event), ['p' => $id])->body));
                }
            }
        }
        $record->write('lista.tsv', $list);
        $record->write('eventos.tsv', $about);
        return $record;
    }

    private function saveResultado(string $event, string $id): void
    {
        try {
            $body = ResultadoEndpoint::forEvento(Lookup::evento($event), ['id' => $id, 'display' => '1'])->body;
            unset($body['prova_state']);
            $this->write("api/$event.$id.json", Endpoint::encode($body));
        } catch (ApiError) {
            $this->write("api/$event.$id.torneio.json", Endpoint::encode(TorneioEndpoint::forEvento(Lookup::evento($event), ['id' => $id])->body));
        }
    }

    public function read(string $file): string
    {
        return (string) file_get_contents($this->folder . '/' . $file);
    }

    public function write(string $file, string $text): void
    {
        $path = $this->folder . '/' . $file;
        is_dir(dirname($path)) || mkdir(dirname($path), 0700, true);
        file_put_contents($path, $text);
    }

    public function delete(string $file): void
    {
        unlink($this->folder . '/' . $file);
    }

    public function remove(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->folder);
    }
}
