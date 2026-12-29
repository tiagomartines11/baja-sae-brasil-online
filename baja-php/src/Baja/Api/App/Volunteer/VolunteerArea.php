<?php
declare(strict_types=1);

namespace Baja\Api\App\Volunteer;

use Baja\Api\App\ApiError;
use Baja\Api\App\Caller;
use Baja\Api\App\Content;
use Baja\Api\App\Request;
use Baja\Pessoa\ContaForum;
use Baja\Pessoa\Recusado;
use Baja\Programa\SitePrograma;
use Baja\Voluntario\Campanhas;
use Baja\Voluntario\Formulario\RespostasInvalidas;
use Baja\Voluntario\Servicos;

/**
 * What the volunteer's endpoints share (BAJAAPP-120).
 *
 * The rules are in the services (Baja\Voluntario, docs/voluntarios.md). An
 * endpoint here finds out who is asking, calls a service, and chooses what of
 * its answer the page gets.
 *
 * THREE THINGS HOLD FOR ALL OF THEM
 *
 *   - The person is worked out from who is logged in. No endpoint takes the
 *     number of a person or of a sign-up from the page: an event and a round
 *     are named by their codes, and looked up among what is theirs.
 *   - What a round says about somebody is the PUBLIC state (EstadoPublico).
 *     The internal one, which tells the result before HR publishes it, is
 *     never read here.
 *   - "campanha", "rodada" and "candidatura" are our words, not theirs.
 */
final class VolunteerArea
{
    private static ?self $forTests = null;

    public function __construct(public readonly Servicos $services, public readonly string $program)
    {
    }

    /** Tests put services with their own clock, forum and program here; null goes back. */
    public static function useForTests(?self $area): void
    {
        self::$forTests = $area;
    }

    /**
     * Turns a function of this area into an endpoint's handler: gives it the
     * area, and turns what a service refused into the API's error.
     *
     * @param \Closure(self, Request): array<string, mixed> $handler
     * @return \Closure(Request): array<string, mixed>
     */
    public static function handler(\Closure $handler): \Closure
    {
        return static function (Request $request) use ($handler): array|Content {
            try {
                return $handler(self::$forTests ?? new self(Servicos::daAplicacao(), SitePrograma::doPedido()->id()), $request);
            } catch (RespostasInvalidas $invalid) {
                throw ApiError::invalidFields($invalid->erros);
            } catch (Recusado $refused) {
                throw self::error($refused);
            }
        };
    }

    // ---- Who is asking -----------------------------------------------------

    /** The forum account as it is now. Refused when the forum has deactivated it. */
    public function account(Caller $caller): ContaForum
    {
        return $this->services->forum->buscar($caller->forumUserId) ?? throw ApiError::forbidden();
    }

    /** Whose account this is; null while nobody said. Changes nothing. */
    public function personOf(?Caller $caller): ?int
    {
        return $caller === null ? null : $this->services->pessoas->porConta($caller->forumUserId);
    }

    public function person(Request $request): int
    {
        return $this->personOf($request->caller())
            ?? throw new ApiError(409, ApiError::UNKNOWN_PERSON, 'Antes, diga se já temos um cadastro seu.');
    }

    public function isRegistrationOpen(): bool
    {
        return $this->services->programas->cadastroAberto($this->program);
    }

    /** Before the program is ready there is no profile and no registration, for anybody. */
    public function requireOpenRegistration(): void
    {
        $this->isRegistrationOpen() || throw new ApiError(409, ApiError::REGISTRATION_CLOSED, 'O cadastro de voluntários ainda não abriu. Volte em breve.');
    }

    /** "Ana", or the nickname she chose. */
    public function firstName(int $personId): string
    {
        $data = $this->services->pessoas->dados($personId);
        return (string) ($data['apelido'] ?? explode(' ', trim((string) $data['nome']))[0]);
    }

    /** The address to write to about anything here; null while HR has not set one. */
    public function contact(): ?string
    {
        try {
            return $this->services->modelos->remetente($this->program)['responder_a'];
        } catch (Recusado) {
            return null;
        }
    }

    // ---- Events ------------------------------------------------------------

    /**
     * The campaign behind an event's code. One HR is still preparing, or of a
     * program this site is not about, answers like one that does not exist.
     *
     * @return array<string, mixed> its row
     */
    public function campaign(string $code): array
    {
        try {
            $campaign = $this->services->campanhas->ler($this->services->campanhas->id($code));
        } catch (Recusado) {
            throw self::unknownEvent();
        }
        return $this->isOurs((string) $campaign['programa_id']) && $campaign['estado'] !== 'rascunho' ? $campaign : throw self::unknownEvent();
    }

    /** Whether an event of this program belongs to the site: of its program, or of one under it. */
    public function isOurs(string $programId): bool
    {
        return in_array($this->program, $this->services->cadastros->programaEAcima($programId), true);
    }

    /** @param array<string, mixed> $campaign */
    public function isOpen(array $campaign): bool
    {
        return Campanhas::recebendo($campaign, $this->services->relogio->now());
    }

    private static function unknownEvent(): ApiError
    {
        return ApiError::notFound('Este evento não existe.');
    }

    // ---- Shapes ------------------------------------------------------------

    /** "2027-01-08 09:00:00", as stored, to "2027-01-08T09:00:00-03:00", which says the time zone. */
    public static function moment(?string $stored): ?string
    {
        return $stored === null ? null : (new \DateTimeImmutable($stored))->format(\DATE_ATOM);
    }

    /** What a service refused, for whoever is asking. Its messages never hold personal data. */
    public static function error(Recusado $refused): ApiError
    {
        return match ($refused->motivo) {
            Recusado::FECHADA => new ApiError(409, ApiError::CLOSED, 'As inscrições para este evento não estão abertas.'),
            Recusado::NAO_EXISTE => ApiError::notFound('Não encontrado.'),
            Recusado::LINK_INVALIDO => new ApiError(422, ApiError::INVALID_LINK, 'Este link não vale mais.'),
            Recusado::CONTA_EM_USO => new ApiError(409, ApiError::ACCOUNT_IN_USE, $refused->getMessage()),
            Recusado::DESATUALIZADO => new ApiError(409, ApiError::OUT_OF_DATE, $refused->getMessage()),
            Recusado::ESTADO => new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()),
            Recusado::VALOR_INVALIDO => new ApiError(422, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()),
            Recusado::FORUM, Recusado::SEM_CHAVE => new ApiError(503, ApiError::UNAVAILABLE, 'O servidor está indisponível. Tente de novo em instantes.'),
            // Anything else is our mistake: logged by the Dispatcher, without details for the page.
            default => throw $refused,
        };
    }
}
