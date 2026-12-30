<?php
declare(strict_types=1);

namespace Baja\Api\App;

use Baja\Evento\EventLocked;

/**
 * A request answered with an error. The shape is the results API's,
 *
 *     {"success": false, "error": "in Portuguese", "code": "stable_word"}
 *
 * plus "fields" ({"name": "what is wrong with it"}) when values of a form are
 * wrong. The screen decides by "code" and may show "error" as it is.
 */
final class ApiError extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const METHOD_NOT_ALLOWED = 'method_not_allowed';
    public const NOT_LOGGED_IN = 'not_logged_in';
    public const FORBIDDEN = 'forbidden';
    public const FOREIGN_ORIGIN = 'foreign_origin';
    public const CSRF = 'csrf';
    public const JSON_REQUIRED = 'json_required';
    public const INVALID_JSON = 'invalid_json';
    public const INVALID_FIELDS = 'invalid_fields';
    /** Sign-up for this event is not open. */
    public const CLOSED = 'closed';
    /** Nobody may register yet: HR is still preparing the program. */
    public const REGISTRATION_CLOSED = 'registration_closed';
    /** The account is not connected to a person yet: /voluntarios asks who they are. */
    public const UNKNOWN_PERSON = 'unknown_person';
    /** Expired, cancelled, used by another account or never existed: the same for all. */
    public const INVALID_LINK = 'invalid_link';
    public const ACCOUNT_IN_USE = 'account_in_use';
    /** Something newer was saved on another device: load the page again. */
    public const OUT_OF_DATE = 'out_of_date';
    /** The rules do not allow it from where things stand; the sentence says why. */
    public const NOT_POSSIBLE_NOW = 'not_possible_now';
    /** The event has ended, and nothing in it changes any more (Baja\Evento\EventLock). */
    public const EVENT_FINISHED = 'event_finished';
    public const REFUSED = 'refused';
    public const RATE_LIMITED = 'rate_limited';
    public const UNAVAILABLE = 'unavailable';
    public const INTERNAL_ERROR = 'internal_error';

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers extra headers of the answer
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $message = 'Endereço desconhecido.'): self
    {
        return new self(404, self::NOT_FOUND, $message);
    }

    public static function notLoggedIn(): self
    {
        return new self(401, self::NOT_LOGGED_IN, 'Entre com sua conta do fórum para continuar.');
    }

    /** One answer for "not yours" and "does not exist", so nobody learns which. */
    public static function forbidden(): self
    {
        return new self(403, self::FORBIDDEN, 'Você não tem acesso a isto, ou o endereço não existe.');
    }

    public static function eventFinished(): self
    {
        return new self(409, self::EVENT_FINISHED, EventLocked::MESSAGE);
    }

    /** The request is well formed, and cannot be done: the message says why, to the person. */
    public static function refused(string $message): self
    {
        return new self(422, self::REFUSED, $message);
    }

    /** @param non-empty-array<string, string> $fields field name => what is wrong, in Portuguese */
    public static function invalidFields(array $fields): self
    {
        return new self(422, self::INVALID_FIELDS, 'Confira os campos marcados.', $fields);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        $body = ['success' => false, 'error' => $this->getMessage(), 'code' => $this->errorCode];
        return $this->fields === [] ? $body : $body + ['fields' => $this->fields];
    }
}
