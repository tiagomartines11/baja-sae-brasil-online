<?php
declare(strict_types=1);

namespace Baja\Equipes;

/**
 * The rules for what is typed about a school, a campus, a team or a car, on the
 * screens and in the import's list. Nothing typed is ever changed silently,
 * apart from spaces at the ends and repeated ones.
 */
final class Fields
{
    /** The networks a team can have an address in, in the order they are shown. */
    public const NETWORKS = ['instagram', 'facebook', 'youtube', 'linkedin', 'tiktok'];

    public const STATES = ['AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO'];

    /** What a car from abroad has in place of a state. */
    public const ABROAD = 'EX';

    private const LONGEST_ADDRESS = 500;
    private const LONGEST_TEXT = 1000;

    /** http:// or https://, a name with a dot, perhaps a port, and the rest. So no "javascript:" and nothing before an "@". */
    private const ADDRESS = '~^https?://(?:[a-z0-9-]+\.)+[a-z][a-z0-9-]*(?::\d{1,5})?(?:[/?#][^\s\\\\<>"\x00-\x1f\x7f]*)?$~iuD';

    /** Control characters, and those that turn the direction of the text around. */
    private const INVISIBLE = '~[\x00-\x1f\x7f\x{200b}-\x{200f}\x{2028}-\x{202e}\x{2066}-\x{2069}\x{feff}]~u';

    /**
     * @param array<string, mixed> $typed every field of the kind, but for a
     *        campus's school_id and a team's program, which are not typed
     * @param array<string, mixed> $stored what is there now. A field sent as it
     *        is stored is accepted whatever it is: old cars have states such as
     *        "S" or "T1", and marking one as present must not ask to correct them
     * @return array<string, mixed> the same, clean: null where nothing was typed
     * @throws Refused with what is wrong in each field
     */
    public static function check(Kind $kind, array $typed, array $stored = []): array
    {
        $rules = match ($kind) {
            Kind::SCHOOL => [
                // The school's name fills equipe.escola, which holds 100 letters.
                'name' => self::name(100, required: true),
                'short_name' => self::name(100),
                'initials' => self::name(20),
                'site' => self::address(...),
                'active' => self::yesOrNo(...),
            ],
            Kind::CAMPUS => [
                'name' => self::name(150, required: true),
                'short_name' => self::name(100),
                'city' => self::name(100),
                'state' => self::state(...),
                'country' => self::country(...),
                'active' => self::yesOrNo(...),
            ],
            Kind::TEAM => [
                'campus_id' => self::id(...),
                'name' => self::name(100, required: true),
                'short_name' => self::name(100),
                'founded' => self::year(...),
                'text' => self::text(...),
                'site' => self::address(...),
                'social' => self::social(...),
                'active' => self::yesOrNo(...),
            ],
            Kind::CAR => [
                'name' => self::name(100, required: true),
                'short_name' => self::name(100),
                'school' => self::name(100),
                'short_school' => self::name(100),
                'city' => self::name(100),
                'state' => static fn(mixed $state): ?string => $state === self::ABROAD ? $state : self::state($state),
                'team_id' => static fn(mixed $team): ?int => $team === null || (is_int($team) && $team > 0) ? $team : throw self::no('Valor inválido.'),
                'present' => self::yesOrNo(...),
                'disqualified' => self::yesOrNo(...),
            ],
        };
        $clean = [];
        // A field that does not exist, or was not sent, is a mistake of the program that sent it.
        $wrong = array_fill_keys(array_merge(array_keys(array_diff_key($typed, $rules)), array_keys(array_diff_key($rules, $typed))), 'Valor inválido.');
        foreach (array_intersect_key($rules, $typed) as $field => $rule) {
            if (array_key_exists($field, $stored) && $typed[$field] === $stored[$field]) {
                $clean[$field] = $stored[$field];
                continue;
            }
            try {
                $clean[$field] = $rule($typed[$field]);
            } catch (Refused $problem) {
                $wrong[$field] = $problem->getMessage();
            }
        }
        if ($kind === Kind::CAMPUS && ($clean['country'] ?? 'BR') !== 'BR' && ($clean['state'] ?? null) !== null) {
            $wrong['state'] = 'Fora do Brasil, deixe o estado vazio.';
        }
        return $wrong === [] ? $clean : throw Refused::invalid($wrong);
    }

    /** @return \Closure(mixed): ?string the rule of a name of up to $longest letters */
    private static function name(int $longest, bool $required = false): \Closure
    {
        return static function (mixed $typed) use ($longest, $required): ?string {
            $name = self::string($typed);
            if (preg_match(self::INVISIBLE, $name) !== 0) {
                throw self::no('Tem um caractere invisível. Apague e digite de novo.');
            }
            // The same letter can be written in two ways ("á", or "a" and an accent). This picks the usual one.
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) \Normalizer::normalize($name, \Normalizer::NFC)));
            if ($name === '') {
                return $required ? throw self::no('Preencha o nome.') : null;
            }
            if (mb_strlen($name) > $longest) {
                throw self::no("Use até $longest letras.");
            }
            $strange = self::notStorable($name);
            if ($strange !== []) {
                throw self::no('O sistema não consegue guardar ' . implode(' ', $strange) . '. Use só letras do português e de línguas próximas.');
            }
            return $name;
        };
    }

    /**
     * Names end up in the table `equipe`, which is latin1 (MySQL's is Windows'
     * 1252): it has "ç" and "ñ", not "ł" or Greek. MySQL would refuse the whole
     * car, much later, or store a "?".
     *
     * @return list<string> the letters it can't hold
     */
    private static function notStorable(string $name): array
    {
        return array_values(array_unique(array_filter(
            mb_str_split($name),
            static fn(string $letter): bool => mb_convert_encoding(mb_convert_encoding($letter, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') !== $letter
        )));
    }

    private static function address(mixed $typed): ?string
    {
        $address = trim(self::string($typed));
        return match (true) {
            $address === '' => null,
            preg_match('~^https?://~i', $address) !== 1 => throw self::no('O endereço precisa começar com https:// ou http://.'),
            mb_strlen($address) > self::LONGEST_ADDRESS => throw self::no('Este endereço é longo demais.'),
            preg_match(self::ADDRESS, $address) !== 1 => throw self::no('Este endereço não é válido. Abra a página e copie o endereço de novo.'),
            default => $address,
        };
    }

    /** @return array<string, ?string> every network, null where the team has no address */
    private static function social(mixed $typed): array
    {
        if (!is_array($typed) || array_diff(array_keys($typed), self::NETWORKS) !== []) {
            throw self::no('Valor inválido.');
        }
        $clean = [];
        foreach (self::NETWORKS as $network) {
            try {
                $clean[$network] = self::address($typed[$network] ?? null);
            } catch (Refused $problem) {
                throw self::no(ucfirst($network) . ': ' . $problem->getMessage());
            }
        }
        return $clean;
    }

    private static function text(mixed $typed): ?string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", self::string($typed)));
        return match (true) {
            $text === '' => null,
            mb_strlen($text) > self::LONGEST_TEXT => throw self::no('Use até ' . self::LONGEST_TEXT . ' letras.'),
            preg_match(self::INVISIBLE, str_replace(["\n", "\t"], '', $text)) !== 0 => throw self::no('Tem um caractere invisível. Apague e digite de novo.'),
            default => $text,
        };
    }

    private static function state(mixed $typed): ?string
    {
        $state = trim(self::string($typed));
        return $state === '' ? null : (in_array($state, self::STATES, true) ? $state : throw self::no('Use a sigla do estado, como SP.'));
    }

    private static function country(mixed $typed): string
    {
        $country = trim(self::string($typed));
        return preg_match('/^[A-Z]{2}$/D', $country) === 1 ? $country : throw self::no('Use as duas letras do país, como BR ou AR.');
    }

    private static function year(mixed $typed): ?int
    {
        $latest = (int) date('Y') + 1;
        return match (true) {
            $typed === null => null,
            !is_int($typed) || $typed < 1950 || $typed > $latest => throw self::no("Use um ano de 1950 a $latest."),
            default => $typed,
        };
    }

    private static function id(mixed $typed): int
    {
        return is_int($typed) && $typed > 0 ? $typed : throw self::no('Escolha o campus.');
    }

    private static function yesOrNo(mixed $typed): bool
    {
        return is_bool($typed) ? $typed : throw self::no('Valor inválido.');
    }

    private static function string(mixed $typed): string
    {
        return $typed === null ? '' : (is_string($typed) && mb_check_encoding($typed, 'UTF-8') ? $typed : throw self::no('Valor inválido.'));
    }

    private static function no(string $message): Refused
    {
        return new Refused(Refused::INVALID, $message);
    }
}
