<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Recusado;
use Baja\Util\Encryption;
use Throwable;

/**
 * The encryption of sensitive answers (BAJAAPP-119), for the two tables that
 * have them: Envios and SigilosasGuardadas.
 *
 * The encrypted text also says whose it is ($dono: the numbers and codes that
 * identify its row), so a row copied to somebody else does not open.
 */
final class Cifra
{
    /** @param list<int|string> $dono */
    public static function fechar(array $dono, #[\SensitiveParameter] mixed $valor): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $texto = json_encode([...$dono, $valor], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        // Padded, so that the length does not tell a blank from an answer.
        return base64_encode($nonce . sodium_crypto_secretbox(sodium_pad($texto, 256), $nonce, self::chave()));
    }

    /** @throws Recusado SEM_CHAVE when it does not open, or is not this row's */
    public static function abrir(array $dono, string $cifrado): mixed
    {
        $dados = (string) base64_decode($cifrado, true);
        $nonce = substr($dados, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $texto = strlen($nonce) === SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ? sodium_crypto_secretbox_open(substr($dados, strlen($nonce)), $nonce, self::chave()) : false;
        $partes = $texto === false ? [null] : json_decode(sodium_unpad($texto, 256), true, 16, JSON_THROW_ON_ERROR);
        $valor = array_pop($partes);
        if ($partes !== $dono) {
            throw new Recusado(Recusado::SEM_CHAVE, 'Não foi possível abrir as respostas sigilosas: confira a STORAGE_ENCRYPTION_KEY.');
        }
        return $valor;
    }

    /** Can answers be encrypted on this server? */
    public static function disponivel(): bool
    {
        try {
            return self::chave() !== '';
        } catch (Recusado) {
            return false;
        }
    }

    private static function chave(): string
    {
        try {
            return Encryption::derivedKey(3, 'pess_sig');
        } catch (Throwable) {
            throw new Recusado(Recusado::SEM_CHAVE, 'As respostas sigilosas estão indisponíveis: falta a STORAGE_ENCRYPTION_KEY no servidor.');
        }
    }
}
