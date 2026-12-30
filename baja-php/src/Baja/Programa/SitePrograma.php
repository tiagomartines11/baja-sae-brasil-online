<?php
declare(strict_types=1);

namespace Baja\Programa;

use Baja\Evento\EventoDoPedido;
use Baja\Model\Evento;
use Baja\Model\EventoQuery;
use Baja\Model\Map\EventoTableMap;
use Baja\Model\ProgramaQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * The program a site is about (BAJAAPP-96): which events it lists, and which
 * one it opens when its address names none.
 *
 * The ADDRESS decides it. nginx maps the host to a program at the top of
 * the tree (baja-infra/nginx/templates/00-sites.conf.template) and passes it
 * as SITE_PROGRAMA; doPedido() below is the only code that reads it. It
 * never comes from the request's parameters, cookies or headers. Without
 * nginx (scripts, tests) it is Baja's.
 *
 * A site covers its program and everything below it: Baja's covers the
 * regional events (BAJA_SU, BAJA_SE, BAJA_NE). An event's program is the one
 * stored (evento.programa_id), never worked out from its code.
 *
 * On Baja's addresses an event of any program still opens at its own
 * address, as it always has. The other sites know their own events only
 * (abre()).
 */
final class SitePrograma
{
    public const PADRAO = 'BAJA';

    /** @var list<string>|null */
    private ?array $programas = null;

    /** @param string $id a program at the top of the tree */
    public function __construct(private string $id, private ProgramaResolver $resolver)
    {
    }

    /** The site this request is for, by its address. */
    public static function doPedido(): self
    {
        $id = (string) ($_SERVER['SITE_PROGRAMA'] ?? '');
        return new self($id === '' ? self::PADRAO : $id, ProgramaResolver::forApp());
    }

    /**
     * For the judge area and the queues, which every program shares: the
     * program of the event in the address (/27FO/), or the site's when the
     * address names none.
     */
    public static function doEndereco(): self
    {
        $eventoId = EventoDoPedido::noEndereco();
        return $eventoId === null ? self::doPedido() : self::doEvento($eventoId);
    }

    /** The one an event belongs to, whatever address it was opened at. */
    public static function doEvento(string $eventoId): self
    {
        $resolver = ProgramaResolver::forApp();
        $programaId = $resolver->programaOfEvento($eventoId);
        return $programaId === null ? self::doPedido() : new self($resolver->tree()->topOf($programaId), $resolver);
    }

    public function id(): string
    {
        return $this->id;
    }

    /** The program's name, as the public knows it: "Baja SAE BRASIL". */
    public function nome(): string
    {
        return (string) ProgramaQuery::create()->findPk($this->id)?->getNome();
    }

    /** @return list<string> this program and every one below it */
    public function programas(): array
    {
        return $this->programas ??= [$this->id, ...$this->resolver->descendantsOf($this->id)];
    }

    /**
     * The events of this site, listed or not, to filter and order further.
     * Test events too: a list that the public reads leaves them out itself.
     */
    public function eventos(): EventoQuery
    {
        return EventoQuery::create()->filterByProgramaId($this->programas(), Criteria::IN);
    }

    public function inclui(Evento $evento): bool
    {
        return in_array($evento->getProgramaId(), $this->programas(), true);
    }

    /** Whether this site answers for the event when asked for it by its code. */
    public function abre(Evento $evento): bool
    {
        return $this->id === self::PADRAO || $this->inclui($evento);
    }

    /**
     * The event to open when the address names none: the one marked "Evento
     * padrão site?" (evento.em_andamento), else the newest listed Nacional.
     * Null when there is neither. Never a test event.
     */
    public function eventoPadrao(): ?Evento
    {
        return $this->eventos()->filterByTeste(false)->filterByEmAndamento(true)->orderByAno('desc')->orderByTipo('asc')->findOne()
            ?? $this->eventos()->filterByTeste(false)->filterByAtivo(true)->filterByTipo(EventoTableMap::COL_TIPO_NACIONAL)->orderByAno('desc')->findOne();
    }

    /**
     * eventoPadrao() among the events somebody may open: this site's marked
     * one, else its newest. When none of them is this site's (a Fórmula judge
     * in Baja's app), the same rule over all of them. A test event only when
     * they may open nothing else.
     *
     * @param list<Evento> $eventos newest first
     */
    public function preferidoEntre(array $eventos): ?Evento
    {
        $reais = array_values(array_filter($eventos, static fn(Evento $evento): bool => !$evento->isTeste())) ?: $eventos;
        $candidatos = array_values(array_filter($reais, $this->inclui(...))) ?: $reais;
        foreach ($candidatos as $evento) {
            if ($evento->getEmAndamento()) {
                return $evento;
            }
        }
        return $candidatos[0] ?? null;
    }

    /**
     * Leaves this event as the only default one of its program: the mark
     * comes off the program's others. Other programs keep theirs.
     */
    public static function desmarcarOutros(string $eventoId): void
    {
        self::doEvento($eventoId)->eventos()
            ->filterByEventoId($eventoId, Criteria::NOT_EQUAL)
            ->update(['EmAndamento' => false]);
    }
}
