<?php
declare(strict_types=1);

namespace Baja\Api\App\Profile;

use Baja\Api\App\ApiError;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Voluntario\AceiteRegras;
use Baja\Voluntario\Formulario\RespostasInvalidas;

/**
 * A card of the profile, between the page and the services (BAJAAPP-135).
 *
 * The page's names are in English and the services' in Portuguese. This is
 * the only place that knows both: for what is read, for what is sent, and for
 * the errors, whose keys are names of fields.
 */
final class CardView
{
    private const CARDS = [
        'contact' => 'contato', 'identity' => 'identificacao', 'photo' => 'foto', 'education' => 'formacao', 'work' => 'trabalho',
        'history' => 'historico', 'teams' => 'equipes', 'preferences' => 'preferencias',
    ];
    private const FIELDS = [
        'contact' => ['phone' => 'telefone', 'emails' => 'emails'],
        'identity' => ['name' => 'nome', 'nickname' => 'apelido', 'cpf' => 'cpf', 'has_no_cpf' => 'sem_cpf'],
        'photo' => ['photo' => 'foto'],
        'education' => ['items' => 'formacoes'],
        'work' => ['company' => 'empresa', 'city' => 'cidade', 'areas' => 'areas', 'other_areas' => 'outras_areas'],
        'history' => ['facts' => 'fatos'],
        'teams' => ['has_tie' => 'tem_vinculo', 'text' => 'texto'],
        'preferences' => ['shirt' => 'camiseta', 'receives_invitations' => 'recebe_convites', 'kept_answers' => 'guardadas'],
    ];
    /** Of one course, in the list of the card "education". */
    private const COURSE = ['level' => 'nivel', 'course' => 'curso', 'school' => 'escola', 'finished' => 'concluida', 'year' => 'ano'];

    // ---- To the page -------------------------------------------------------

    /** @param array<string, mixed> $card one of "cartoes" of Perfil::ler() */
    public static function card(array $card): array
    {
        $code = self::code($card['codigo']);
        $fields = $problems = [];
        foreach ($card['campos'] as $field => $asked) {
            $fields[self::fieldName($code, $field)] = ['is_required' => $asked['obrigatorio'], 'why' => $asked['porque']];
        }
        foreach ($card['corrigir'] as $field => $message) {
            $problems[self::fieldName($code, $field)] = $message;
        }
        return [
            'code' => $code, 'version' => $card['versao'], 'is_empty' => $card['vazio'],
            'fields' => (object) $fields, 'problems' => (object) $problems, 'data' => self::data($code, $card['dados']),
        ];
    }

    /** @param array<string, mixed> $d without the fields that this person is not asked: then they are null, or false */
    private static function data(string $code, array $d): array
    {
        return match ($code) {
            'contact' => [
                'phone' => $d['telefone'] ?? null, 'phone_shown' => $d['telefone_mostrado'] ?? null,
                'emails' => array_map(static fn(array $e): array => [
                    'email' => $e['email'], 'is_main' => $e['principal'], 'is_confirmed' => $e['confirmado'], 'is_waiting' => $e['esperando'],
                ], $d['emails'] ?? []),
            ],
            'identity' => [
                'name' => $d['nome'], 'nickname' => $d['apelido'] ?? null, 'cpf' => $d['cpf'] ?? null,
                'has_no_cpf' => $d['sem_cpf'] ?? false, 'is_checked' => $d['identidade_conferida'] ?? false,
            ],
            'photo' => self::photo($d),
            'education' => [
                'items' => array_map(static fn(array $f): array => array_map(static fn(string $name) => $f[$name], self::COURSE), $d['formacoes']),
                'is_confirmed' => $d['confirmada'],
                'levels' => self::levels($d['niveis']),
                // Not offered any more, and somebody still has it.
                'old_levels' => self::levels($d['niveis_antigos']),
            ],
            'work' => ['company' => $d['empresa'] ?? null, 'city' => $d['cidade'] ?? null, 'areas' => $d['areas'] ?? [], 'area_options' => $d['opcoes_areas'], 'other_areas' => $d['outras_areas'] ?? null],
            'history' => [
                'facts' => array_map(static fn(array $f): array => [
                    'id' => $f['historico_id'], 'event' => $f['evento'], 'event_code' => $f['evento_codigo'], 'year' => $f['ano'],
                    'activity' => $f['atividade'], 'detail' => $f['atividade_texto'], 'activity_id' => $f['atividade_catalogo_id'], 'certainty' => $f['certeza_rotulo'], 'result' => $f['resultado'],
                    'is_own' => $f['minha'], 'is_disputed' => $f['apontada'], 'is_settled' => $f['conferida'],
                ], $d['fatos']),
                'never_took_part' => $d['nunca_participou'],
            ],
            // In their own words. What HR decided about it is never here.
            'teams' => ['has_tie' => $d['tem_vinculo'], 'text' => $d['texto'], 'answered_at' => VolunteerArea::moment($d['respondida_em'])],
            'preferences' => [
                'shirt' => $d['camiseta'] ?? null, 'shirt_options' => $d['tamanhos'], 'receives_invitations' => $d['recebe_convites'] ?? false,
                'kept_answers' => array_map(static fn(array $k): array => [
                    'question' => $k['pergunta'], 'answer' => $k['resposta'], 'kept_until' => VolunteerArea::moment($k['apaga_em']),
                ], $d['guardadas'] ?? []),
            ],
        };
    }

    /**
     * The code goes in the address of the picture. Null: there is none.
     *
     * @param array<string, mixed> $d Fotos::ler()
     */
    public static function photo(array $d): array
    {
        $note = static fn(?array $n): ?array => $n === null ? null : ['at' => VolunteerArea::moment($n['em']), 'reason' => $n['motivo']];
        return ['photo' => $d['codigo'], 'sent_at' => VolunteerArea::moment($d['enviada_em']), 'removed' => $note($d['removida']), 'changed' => $note($d['trocada'])];
    }

    /** A file from the page, which comes as text (base64) inside the JSON. Null: that is not what it is. */
    public static function picture(#[\SensitiveParameter] mixed $sent): ?string
    {
        return is_string($sent) ? base64_decode($sent, true) ?: null : null;
    }

    /** @param list<array<string, mixed>> $levels @return list<array{code: string, label: string}> */
    private static function levels(array $levels): array
    {
        return array_map(static fn(array $l): array => ['code' => $l['codigo'], 'label' => $l['rotulo']], $levels);
    }

    /** @param array<string, mixed> $notice "privacidade" of Perfil::ler() */
    public static function privacy(array $notice): array
    {
        return ['id' => $notice['texto_id'], 'title' => $notice['titulo'], 'url' => $notice['endereco'], 'was_seen' => $notice['vista']];
    }

    // ---- From the page -----------------------------------------------------

    /** "contact" to "contato". */
    public static function service(string $code): string
    {
        return self::CARDS[$code] ?? throw ApiError::notFound('Esta parte do perfil não existe.');
    }

    /**
     * What the page changed, with the services' names. They check the values.
     *
     * @return array<string, mixed>
     */
    public static function received(string $code, #[\SensitiveParameter] mixed $data): array
    {
        self::service($code);
        if (!is_array($data)) {
            throw ApiError::invalidFields(['data' => 'Faltam os dados.']);
        }
        $received = [];
        foreach ($data as $field => $value) {
            $name = self::FIELDS[$code][$field] ?? throw ApiError::invalidFields([(string) $field => 'Este campo não existe no seu perfil.']);
            $received[$name] = $field === 'items' && is_array($value) ? array_map(self::course(...), $value) : $value;
        }
        return $received;
    }

    private static function course(#[\SensitiveParameter] mixed $course): mixed
    {
        return is_array($course) ? array_map(static fn(string $name) => $course[$name] ?? null, array_flip(self::COURSE)) : $course;
    }

    /**
     * Runs $save, and gives the errors the page's names.
     *
     * @param string|null $code the card they are about; null when each says its own ("contato.telefone")
     */
    public static function saving(?string $code, \Closure $save): array
    {
        try {
            return $save();
        } catch (RespostasInvalidas $invalid) {
            $errors = [];
            foreach ($invalid->erros as $field => $message) {
                $errors[$code === null ? self::withCard($field) : self::fieldName($code, $field)] = $message;
            }
            // The year of one course is wrong: that the list is "missing" too would only confuse.
            $isWhole = static fn(string $field): bool => array_filter(array_keys($errors), static fn(string $f): bool => str_starts_with($f, "$field.")) !== [];
            throw new RespostasInvalidas(array_filter($errors, static fn(string $field): bool => !$isWhole($field), ARRAY_FILTER_USE_KEY));
        }
    }

    // ---- Names -------------------------------------------------------------

    public static function code(string $service): string
    {
        return (string) array_search($service, self::CARDS, true);
    }

    /** "formacoes.1.ano" to "items.1.year". One we do not know stays as it is. */
    public static function fieldName(string $code, string $field): string
    {
        $parts = explode('.', $field);
        $parts[0] = array_search($parts[0], self::FIELDS[$code], true) ?: $parts[0];
        if (isset($parts[2])) {
            $parts[2] = array_search($parts[2], self::COURSE, true) ?: $parts[2];
        }
        return implode('.', $parts);
    }

    /** "contato.telefone" to "contact.phone". The motivation is the one question that is in no card. */
    public static function withCard(string $field): string
    {
        if ($field === 'motivacao') {
            return 'motivation';
        }
        if ($field === AceiteRegras::CAMPO) {
            return 'rules';
        }
        [$card, $rest] = explode('.', $field, 2) + [1 => ''];
        $code = self::code($card);
        return $code === '' ? $field : $code . '.' . self::fieldName($code, $rest);
    }
}
