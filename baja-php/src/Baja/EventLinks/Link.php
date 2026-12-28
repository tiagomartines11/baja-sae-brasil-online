<?php
declare(strict_types=1);

namespace Baja\EventLinks;

/**
 * One link of an event's page. The name is plain text: "<b>" in it is shown as
 * those three characters.
 *
 * problem*() say what is wrong with what somebody typed. The app checks the
 * same rules while they type (baja-web/src/lib/eventLinks/rules.ts); both are
 * tested with tests/Unit/EventLinks/examples.json.
 */
final class Link
{
    public const LONGEST_NAME = 80;
    public const LONGEST_ADDRESS = 2000;

    /**
     * https://, a name with a dot, perhaps a port, and then the rest. So no
     * "javascript:", no "http:", and nothing before an "@": in
     * https://saebrasil.org.br@example.com the site is example.com.
     */
    private const ADDRESS = '~^https://(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*(?::\d{1,5})?(?:[/?#][^\s\\\\<>"\x00-\x1f\x7f]*)?$~iuD';

    /** Control characters, and those that turn the direction of the text around. */
    private const NOT_IN_A_NAME = '~[\x00-\x1f\x7f\x{2028}-\x{202e}\x{2066}-\x{2069}]~u';

    public function __construct(
        public readonly Section $section,
        public readonly string $name,
        public readonly string $address,
        public readonly bool $visible = true,
    ) {
    }

    public static function problemOfName(string $name): ?string
    {
        return match (true) {
            $name === '' => 'Dê um nome ao link.',
            mb_strlen($name) > self::LONGEST_NAME => 'Use até ' . self::LONGEST_NAME . ' letras.',
            preg_match(self::NOT_IN_A_NAME, $name) !== 0 => 'O nome tem um caractere invisível. Apague e digite de novo.',
            default => null,
        };
    }

    public static function problemOfAddress(string $address): ?string
    {
        return match (true) {
            $address === '' => 'Cole o endereço do link.',
            stripos($address, 'https://') !== 0 => 'O endereço precisa começar com https://.',
            mb_strlen($address) > self::LONGEST_ADDRESS => 'Este endereço é longo demais.',
            preg_match(self::ADDRESS, $address) !== 1 => 'Este endereço não é válido. Abra a página e copie o endereço de novo.',
            default => null,
        };
    }

    /** @return array{section: string, name: string, address: string, visible: bool} for the app and the history */
    public function toArray(): array
    {
        return ['section' => $this->section->word(), 'name' => $this->name, 'address' => $this->address, 'visible' => $this->visible];
    }
}
