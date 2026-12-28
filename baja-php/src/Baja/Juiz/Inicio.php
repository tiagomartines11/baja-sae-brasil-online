<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Certificado\Insercao\Acesso;
use Baja\Contagem\Access\ContagemAccess;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\ProvaQuery;
use Baja\Model\User;
use Baja\Notas\ScoreSheet;
use Baja\Programa\SitePrograma;
use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Rbac\Scope\ScopeNode;
use Baja\Rbac\Scope\ScopeType;

/**
 * What a person finds on the start page of an event: the pages of the judge
 * area their roles open.
 *
 * Two pages show it, juiz/index.php and the app's Início (the API's
 * HomeEndpoint). Both ask here, so they cannot disagree; neither decides
 * anything by itself. Every page linked here checks the permission again.
 */
final class Inicio
{
    /** Something to work on: a prova, the prizes, the certificates, the timers. */
    public const TRABALHO = 'trabalho';
    /** Managing the event or its people: index.php shows these at the bottom. */
    public const GESTAO = 'gestao';

    /** May this person open the start page of the event at all? */
    public static function podeAbrir(?User $user, string $eventoId): bool
    {
        return Authorization::hasAnyGrantInEvent($user, $eventoId);
    }

    /**
     * The events whose start page this person may open, newest first; in the
     * same year, the Nacional first, as in the site's menus.
     *
     * @return list<Evento>
     */
    public static function eventos(User $user): array
    {
        $eventos = EventoQuery::create()->orderByAno('desc')->orderByTipo('asc')->orderByEventoId('asc')->find()->getData();
        return array_values(array_filter(
            $eventos,
            static fn(Evento $evento): bool => self::podeAbrir($user, (string) $evento->getEventoId())
        ));
    }

    /**
     * The one to show when nobody chose: the default event of the site's
     * program, or its newest. Somebody with no role in that program gets the
     * same from the events they do have.
     *
     * @param list<Evento> $eventos eventos()
     */
    public static function eventoPadrao(array $eventos): ?Evento
    {
        return SitePrograma::doPedido()->preferidoEntre($eventos);
    }

    /**
     * The links, in the order they are shown.
     *
     * @return list<array{grupo: string, nome: string, pagina: string, notas?: string}>
     *         nome: as stored, not escaped. pagina: relative to the event's
     *         address in the judge area (/26BR/), not escaped for HTML.
     *         notas: the prova whose scores this person may type in the app's
     *         own screens (BAJAAPP-136); only for the app.
     */
    public static function itens(User $user, string $eventoId): array
    {
        $noEvento = static fn(Permission $permission): bool => Authorization::can($user, $permission, ScopeNode::evento($eventoId));
        $itens = [];
        $adicionar = static function (string $grupo, string $nome, string $pagina, ?string $notas = null) use (&$itens): void {
            $itens[] = ['grupo' => $grupo, 'nome' => $nome, 'pagina' => $pagina] + ($notas === null ? [] : ['notas' => $notas]);
        };

        foreach (ProvaQuery::create()->findByEventoId($eventoId) as $prova) {
            $provaId = (string) $prova->getProvaId();
            // A laps prova is listed for its controller, its counters and the
            // pit log. contagem.php then sends each of them to the right place.
            if ($prova->getType() == ContagemAccess::PROVA_TYPE) {
                if (ContagemAccess::userMayEnter($user, $prova)) {
                    $digitaNotas = Authorization::can($user, Permission::PROVA_ENTER_SCORES, ScopeNode::prova($eventoId, $provaId)) && ScoreSheet::kind($prova) !== null;
                    $adicionar(self::TRABALHO, (string) $prova->getNome(), 'contagem.php?p=' . rawurlencode($provaId), $digitaNotas ? $provaId : null);
                }
                continue;
            }
            if (Authorization::can($user, Permission::PROVA_ENTER_SCORES, ScopeNode::prova($eventoId, $provaId))
                && (count($prova->getParamsInputs()) > 0 || $prova->getType() == 'tournament')) {
                $pagina = match ($prova->getType()) {
                    'normal' => 'dashboard.php',
                    'tournament' => 'tournament_entry.php',
                    default => 'rolling_entry.php',
                };
                $adicionar(self::TRABALHO, (string) $prova->getNome(), $pagina . '?p=' . rawurlencode($provaId), $prova->getType() == 'tournament' ? null : $provaId);
            }
        }

        if ($noEvento(Permission::PREMIACAO_VIEW)) {
            $adicionar(self::TRABALHO, 'Premiações', 'premiacoes.php');
        }

        // Shown to anyone with certificate access anywhere, even on one
        // program only (Acesso::temAlgumAcesso). Someone with access on some
        // programs but not all is told by the certificate page which ones
        // they still lack.
        if (Acesso::temAlgumAcesso($user)) {
            $adicionar(self::TRABALHO, 'Certificados', 'certificados.php');
        }

        // Whoever configures this event's timers or operates them.
        if ($noEvento(Permission::TIMER_MANAGE) || $noEvento(Permission::TIMER_OPERATE)) {
            $adicionar(self::TRABALHO, 'Timers', 'timer.php');
        }

        // admin_filas.php sends each one to the right page of the app.
        if ($noEvento(Permission::FILA_MANAGE) || self::gerenciaUmaFila($user, $eventoId)) {
            $adicionar(self::TRABALHO, 'Filas', 'admin_filas.php');
        }

        if ($noEvento(Permission::EVENTO_MANAGE)) {
            $adicionar(self::GESTAO, 'Administração', 'admin.php');
        }

        // Whoever may give roles somewhere (a head judge on their prova, an
        // event or program manager) reaches the users and their roles from
        // here, not only through admin.php, which is for event managers.
        if (Authorization::canAnywhere($user, Permission::ROLE_GRANT)) {
            $adicionar(self::GESTAO, 'Papéis', 'admin_usuarios.php');
        }

        return $itens;
    }

    /** Whether they manage one queue of the event, not all of them. */
    private static function gerenciaUmaFila(User $user, string $eventoId): bool
    {
        foreach (Authorization::nodesGiving($user, Permission::FILA_MANAGE) as $node) {
            if ($node->type === ScopeType::FILA && $node->eventAndLocalId()[0] === $eventoId) {
                return true;
            }
        }
        return false;
    }
}
