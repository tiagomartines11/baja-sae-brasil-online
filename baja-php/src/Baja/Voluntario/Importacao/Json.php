<?php
declare(strict_types=1);

namespace Baja\Voluntario\Importacao;

use Baja\Pessoa\Recusado;
use JsonException;

/** Reads the JSON files João writes, and points at a mistyped key instead of ignoring it. */
final class Json
{
    /** @return array<string, mixed> */
    public static function ler(string $caminho): array
    {
        $texto = is_file($caminho) ? file_get_contents($caminho) : false;
        if ($texto === false) {
            throw new Recusado(Recusado::NAO_EXISTE, 'Não consegui ler o arquivo ' . basename($caminho) . '.');
        }
        try {
            $dados = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $texto), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new Recusado(Recusado::VALOR_INVALIDO, basename($caminho) . ' não é um JSON válido: ' . $e->getMessage() . '.');
        }
        return is_array($dados) ? $dados : throw new Recusado(Recusado::VALOR_INVALIDO, basename($caminho) . ' precisa ser um objeto JSON.');
    }

    /**
     * The block itself, once it is known to have every required key and no unknown one.
     *
     * @param string[] $obrigatorias
     * @param string[] $opcionais
     */
    public static function bloco(mixed $bloco, string $onde, array $obrigatorias, array $opcionais = []): array
    {
        if (!is_array($bloco)) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "$onde: esperava um objeto.");
        }
        $faltam = array_diff($obrigatorias, array_keys($bloco));
        $sobram = array_diff(array_keys($bloco), $obrigatorias, $opcionais);
        if ($faltam !== [] || $sobram !== []) {
            throw new Recusado(Recusado::VALOR_INVALIDO, "$onde:"
                . ($faltam === [] ? '' : ' falta ' . implode(', ', $faltam) . '.')
                . ($sobram === [] ? '' : ' não conheço ' . implode(', ', $sobram) . '.'));
        }
        return $bloco;
    }
}
