/**
 * The page "Novo evento" being filled in. A date nobody touched follows the
 * first day of the competition; one that was typed stays as typed.
 */
import type { SvelteMap as Typed } from 'svelte/reactivity';
import { SvelteMap } from 'svelte/reactivity';
import type { components } from '#lib/api/app-api.d.ts';
import { daysFrom, demandOf, firstDay, nextYears, renamed, shifted, type CampaignToCopy, type EventToCopy } from './eventCopy.ts';

type Request = components['schemas']['CopyEvent'];
/** Which date: of a campaign, of a round or of an item, by its number. */
export type DateField = `${'opens' | 'closes' | 'from' | 'to' | 'deadline'}:${number}`;

export class EventCopy {
	readonly source: EventToCopy;
	readonly #oldFirst: string;
	readonly #typed: Typed<string, string> = new SvelteMap();
	readonly #left: Typed<number, true> = new SvelteMap();
	first = $state('');
	withDemand = $state(true);

	constructor(source: EventToCopy, today: string) {
		this.source = source;
		this.#oldFirst = firstDay(source);
		this.first = this.#oldFirst === '' ? today : nextYears(this.#oldFirst, today);
	}

	// ---- Names ---------------------------------------------------------------

	get name() {
		return this.#typed.get('name') ?? this.#renamed(this.source.name);
	}
	set name(typed: string) {
		this.#typed.set('name', typed);
	}
	nameOf = ({ id, name }: CampaignToCopy) => this.#typed.get(`name:${id}`) ?? this.#renamed(name);
	rename = ({ id }: CampaignToCopy, typed: string) => void this.#typed.set(`name:${id}`, typed);
	#renamed = (name: string) => (this.first === '' ? name : renamed(name, this.#oldFirst, this.first));

	// ---- Which sign-ups come --------------------------------------------------

	comes = ({ id }: CampaignToCopy) => !this.#left.has(id);
	choose(campaign: CampaignToCopy, comes: boolean) {
		if (comes) this.#left.delete(campaign.id);
		else this.#left.set(campaign.id, true);
	}
	readonly chosen = $derived.by(() => this.source.campaigns.filter(this.comes));
	readonly demand = $derived.by(() => demandOf(this.chosen));

	// ---- Dates -----------------------------------------------------------------

	/** The new date for one of last time. "" when there was none, or the first day is not filled in. */
	date(field: DateField, before: string | null): string {
		const typed = this.#typed.get(field);
		if (typed !== undefined) return typed;
		return before === null || this.first === '' ? '' : shifted(before, daysFrom(this.#oldFirst, this.first));
	}
	setDate = (field: DateField, typed: string) => void this.#typed.set(field, typed);

	/** The day of a deadline changes; its time stays the one of last time or, when there was none, the end of the day. */
	#deadline(id: number, before: string | null): string | null {
		const day = this.date(`deadline:${id}`, before).slice(0, 10);
		return day === '' ? null : `${day}${before?.slice(10) ?? 'T23:59'}`;
	}

	/** What to correct before sending; "" when nothing. */
	readonly problem = $derived.by((): string => {
		if (this.first === '') return 'Escolha o primeiro dia da competição.';
		if (this.name.trim() === '') return 'Escreva o nome do evento.';
		if (this.chosen.length === 0) return 'Escolha pelo menos uma inscrição para copiar.';
		for (const campaign of this.chosen) {
			const name = this.nameOf(campaign).trim();
			if (name === '') return 'Cada inscrição precisa de um nome.';
			const [opens, closes] = [this.date(`opens:${campaign.id}`, campaign.opens_at), this.date(`closes:${campaign.id}`, campaign.closes_at)];
			if (opens !== '' && closes !== '' && closes <= opens) return `${name}: as inscrições fecham antes de abrir.`;
			for (const round of campaign.rounds) {
				const [from, to] = [this.date(`from:${round.id}`, round.from), this.date(`to:${round.id}`, round.to)];
				if (from === '' || to === '') return `${name}, ${round.name}: escolha o primeiro e o último dia.`;
				if (to < from) return `${name}, ${round.name}: o último dia é antes do primeiro.`;
			}
		}
		return '';
	});

	request(): Request {
		return {
			event: this.source.campaigns[0].id,
			name: this.name.trim(),
			with_demand: this.withDemand,
			campaigns: this.chosen.map((campaign) => ({
				id: campaign.id,
				name: this.nameOf(campaign).trim(),
				opens_at: this.date(`opens:${campaign.id}`, campaign.opens_at) || null,
				closes_at: this.date(`closes:${campaign.id}`, campaign.closes_at) || null,
				rounds: campaign.rounds.map(({ id, from, to }) => ({ id, from: this.date(`from:${id}`, from), to: this.date(`to:${id}`, to) })),
				items: campaign.rounds.flatMap(({ items }) => items.map(({ id, deadline }) => ({ id, deadline: this.#deadline(id, deadline) })))
			}))
		};
	}
}
