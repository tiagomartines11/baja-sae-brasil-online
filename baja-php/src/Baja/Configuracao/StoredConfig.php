<?php
declare(strict_types=1);

namespace Baja\Configuracao;

/** A config as it is in the database now. */
final class StoredConfig
{
    /**
     * A short mark of everything the editor can change: the name, the provas
     * and the JSON. Any write changes it, whoever made it: this app, an old
     * page, the lap counting. A save says which one it was opened with.
     */
    public readonly string $version;

    /** @param string $backups the stored backups, as JSON text; "" when there are none */
    public function __construct(public readonly Draft $config, public readonly string $backups)
    {
        $this->version = substr(hash('sha256', (string) json_encode([$config->name, $config->provas, $config->json->text])), 0, 16);
    }
}
