<?php
declare(strict_types=1);

namespace Baja\Api\App\Hr;

use Baja\Api\App\ApiError;
use Baja\Api\App\Request;
use Baja\Api\App\Volunteer\VolunteerArea;
use Baja\Model\User;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Permission\Permission;
use Baja\Voluntario\Email\EstadoServico;
use Baja\Voluntario\EstadoCadastro;
use Baja\Voluntario\Servicos;

/**
 * What the endpoints of HR's pages share (BAJAAPP-120).
 *
 * WHO MAY DO WHAT IS CHECKED THREE TIMES, on purpose
 *
 *   1. The Dispatcher: the permission in the program the address names
 *      (?prog=BAJA). voluntario.read to see, voluntario.manage to see and
 *      prepare, voluntario.approve to decide.
 *   2. registration(), here: the registration is of that program, or of the
 *      one above a regional, and the person is one the program in the address
 *      reaches (AcessoPessoa). Anybody else's answers exactly like one that
 *      does not exist, also to somebody who has the permission in both.
 *   3. The services, which ask AcessoPessoa again.
 *
 * WHOEVER HAS ONLY voluntario.read gets less in the same answers: see Shown.
 *
 * WHAT THIS NEVER DOES: put a name, an e-mail or a CPF in an address, an
 * error or a log. A search by name goes in the body of a POST for that
 * reason, although it changes nothing.
 */
final class HrArea
{
    private static ?self $forTests = null;

    public function __construct(public readonly Servicos $services)
    {
    }

    /** Tests put services with their own clock and forum here; null goes back. */
    public static function useForTests(?self $area): void
    {
        self::$forTests = $area;
    }

    /** The services of the application, or the ones of a test. */
    public static function services(): Servicos
    {
        return self::$forTests?->services ?? Servicos::daAplicacao();
    }

    /**
     * Turns a function of this area into an endpoint's handler, as
     * VolunteerArea::handler() does for the volunteer's.
     *
     * @param \Closure(self, Request): array<string, mixed> $handler
     * @return \Closure(Request): array<string, mixed>
     */
    public static function handler(\Closure $handler): \Closure
    {
        return static function (Request $request) use ($handler): array {
            try {
                return $handler(self::$forTests ?? new self(Servicos::daAplicacao()), $request);
            } catch (Recusado $refused) {
                throw match ($refused->motivo) {
                    // "Not yours" and "does not exist" are one answer.
                    Recusado::SEM_PERMISSAO, Recusado::NAO_EXISTE => ApiError::forbidden(),
                    Recusado::EM_USO => new ApiError(409, ApiError::NOT_POSSIBLE_NOW, $refused->getMessage()),
                    default => VolunteerArea::error($refused),
                };
            }
        };
    }

    /** Whoever is asking. The Dispatcher has checked that they have a permission, so they have a row in `user`. */
    public static function user(Request $request): User
    {
        return $request->caller()->user ?? throw ApiError::forbidden();
    }

    public static function program(Request $request): string
    {
        return $request->query['prog'];
    }

    /**
     * For a regional, the programs through which a person must have a tie to be on its pages: AcessoPessoa::pode() takes them.
     * Null for a program that keeps its own registrations, where the user's permission says enough.
     *
     * @return non-empty-list<string>|null
     */
    public function reach(Request $request): ?array
    {
        $program = self::program($request);
        return $this->services->programas->doCadastro($program) === $program ? null : [$program, ...$this->services->cadastros->programasAbaixo($program)];
    }

    /**
     * The registration the request is about, once it is certain that this
     * user may see it, in this program, and the person too.
     *
     * @return array{id: int, person: int, state: string, sent_at: ?string}
     */
    public function registration(Request $request, Permission $permission = Permission::VOLUNTARIO_MANAGE): array
    {
        $id = $request->body['id'] ?? $request->query['id'] ?? null;
        $row = is_int($id) || (is_string($id) && ctype_digit($id)) ? $this->row((int) $id) : null;
        if ($row === null || $row['programa_id'] !== $this->services->programas->doCadastro(self::program($request))) {
            throw ApiError::forbidden();
        }
        $this->services->acesso->exigir(self::user($request), $permission, (int) $row['pessoa_id'], $this->reach($request));
        return ['id' => (int) $row['cadastro_id'], 'person' => $this->services->pessoas->sobrevivente((int) $row['pessoa_id']), 'state' => $row['estado'], 'sent_at' => VolunteerArea::moment($row['enviado_em'])];
    }

    /**
     * The registration of each person of a list, to link to it. For a
     * regional, only of who it reaches: the page of anybody else would not open.
     *
     * @param int[] $people
     * @return array<int, int> person => registration
     */
    public function registrationsOf(array $people, Request $request): array
    {
        return $this->services->analiseCadastros->cadastrosDe($people, self::program($request), self::user($request));
    }

    /**
     * The photo of each person of a list, for PersonPhoto on the page. Only the
     * code: opening the photo is another request, which checks again.
     *
     * @param int[] $people
     * @return array<int, string> person => code; who has none is left out
     */
    public function photosOf(array $people): array
    {
        return $this->services->fotos->codigos($people);
    }

    /**
     * Decides about a registration, unless it is no longer what the person
     * deciding has on the screen: a colleague was quicker, or the volunteer
     * sent it again. "seen" in the body is what the page showed.
     *
     * The service already refuses what the state does not allow. It cannot
     * know, though, that this refusal answers a form which was corrected a
     * minute ago.
     *
     * @param array<string, mixed>|mixed $seen {"state": "em_analise", "sent_at": "2027-01-08T09:00:00-03:00"}
     */
    public function decide(int $registrationId, int $personId, mixed $seen, \Closure $decision): void
    {
        if (!is_array($seen) || !is_string($seen['state'] ?? null) || !array_key_exists('sent_at', $seen)) {
            throw ApiError::invalidFields(['seen' => 'Falta dizer o que estava na tela.']);
        }
        $this->services->banco->transacao(function () use ($registrationId, $personId, $seen, $decision): void {
            // The person first and the registration second, as the services lock them.
            $this->services->pessoas->travar($personId);
            $now = $this->row($registrationId, lock: true) ?? throw ApiError::forbidden();
            if ($now['estado'] !== $seen['state'] || VolunteerArea::moment($now['enviado_em']) !== $seen['sent_at']) {
                $label = EstadoCadastro::from($now['estado'])->rotulo();
                throw new ApiError(409, ApiError::OUT_OF_DATE, "Este cadastro mudou enquanto a página estava aberta: agora está “{$label}”. Nada foi feito.");
            }
            $decision();
        });
    }

    /**
     * The filters of a list, from the page's names to the service's.
     *
     * @param array<string, string> $names the page's => the service's
     * @return array<string, mixed>
     */
    public static function filters(Request $request, array $names): array
    {
        $asked = $request->body['filters'] ?? [];
        if (!is_array($asked) || array_diff_key($asked, $names) !== []) {
            throw ApiError::invalidFields(['filters' => 'Filtro desconhecido.']);
        }
        $filters = [];
        foreach ($asked as $name => $value) {
            $filters[$names[$name]] = $value;
        }
        return $filters;
    }

    /**
     * The column they sort a list by, as the service calls it: "-name" to "-nome". '' is the usual order.
     *
     * @param array<string, string> $names the page's name of each column => the service's
     */
    public static function sort(Request $request, array $names): string
    {
        $asked = $request->body['sort'] ?? '';
        if ($asked === '') {
            return '';
        }
        [$minus, $column] = is_string($asked) && str_starts_with($asked, '-') ? ['-', substr($asked, 1)] : ['', $asked];
        return $minus . ($names[is_string($column) ? $column : ''] ?? throw ApiError::invalidFields(['sort' => 'Ordem desconhecida.']));
    }

    /** A text field of the body, trimmed. Whether it may be blank is the service's to say. */
    public static function text(Request $request, string $field): string
    {
        $value = $request->body[$field] ?? '';
        return is_string($value) ? trim($value) : throw ApiError::invalidFields([$field => 'Escreva um texto.']);
    }

    /** A text the page must have. */
    public static function requiredText(Request $request, string $field, int $longest, string $whenBlank): string
    {
        $value = self::text($request, $field);
        if ($value === '' || mb_strlen($value) > $longest) {
            throw ApiError::invalidFields([$field => $value === '' ? $whenBlank : "Use até $longest caracteres."]);
        }
        return $value;
    }

    /**
     * Whether the e-mails are leaving, for the pages that send some.
     *
     * @param array{situacao: string, desde: ?string} $state of EstadoServico::ler()
     */
    public static function emailService(array $state): array
    {
        return [
            'state' => [
                EstadoServico::FUNCIONANDO => 'working', EstadoServico::PARADO => 'stopped', EstadoServico::RECUSADO => 'refused',
                EstadoServico::LIMITE_DO_DIA => 'day_limit', EstadoServico::SO_URGENTES => 'only_urgent', EstadoServico::NINGUEM => 'nobody_allowed',
            ][$state['situacao']],
            'since' => VolunteerArea::moment($state['desde']),
        ];
    }

    /** @return array<string, mixed>|null */
    private function row(int $id, bool $lock = false): ?array
    {
        return $this->services->banco->linha("SELECT cadastro_id, pessoa_id, programa_id, estado, enviado_em FROM voluntario_cadastro WHERE cadastro_id = ? AND estado <> 'rascunho'" . ($lock ? ' FOR UPDATE' : ''), [$id]);
    }
}
