/**
 * The page "Datas e nomes" being filled in. It sends only what is different
 * from what is there, so that a change somebody else makes elsewhere is not
 * undone.
 */
import type { SvelteMap as Typed } from 'svelte/reactivity';
import { SvelteMap } from 'svelte/reactivity';
import type { components } from '#lib/api/app-api.d.ts';

type Schemas = components['schemas'];
export type EventDates = Schemas['EventDates'];
export type EventDatesChange = Schemas['EventDatesChange'];
export type EventDatesReview = Schemas['EventDatesReview'];
/** Which field: "opens:3" is when campaign 3 opens. "name:0" is the event's own name. */
export type EventField = `${'name' | 'campaign' | 'opens' | 'closes' | 'round' | 'from' | 'to' | 'deadline'}:${number}`;

export class EventDatesEditor {
	readonly source: EventDates;
	readonly #typed: Typed<EventField, string> = new SvelteMap();

	constructor(source: EventDates) {
		this.source = source;
	}

	/** @param now what is there: null shows as blank */
	value = (field: EventField, now: string | null): string => this.#typed.get(field) ?? now ?? '';
	set = (field: EventField, typed: string) => void this.#typed.set(field, typed);

	readonly change = $derived.by((): EventDatesChange => {
		const change: EventDatesChange = {};
		const name = this.value('name:0', this.source.name).trim();
		if (name !== this.source.name) change.name = name;
		const campaigns = this.source.campaigns
			.map((c) => ({ c, sent: { id: c.id, name: this.value(`campaign:${c.id}`, c.name).trim(), opens_at: this.value(`opens:${c.id}`, c.opens_at) || null, closes_at: this.value(`closes:${c.id}`, c.closes_at) || null } }))
			.filter(({ c, sent }) => sent.name !== c.name || sent.opens_at !== c.opens_at || sent.closes_at !== c.closes_at);
		const all = this.source.campaigns.flatMap(({ rounds }) => rounds);
		const rounds = all
			.map((r) => ({ r, sent: { id: r.id, name: this.value(`round:${r.id}`, r.name).trim(), from: this.value(`from:${r.id}`, r.from), to: this.value(`to:${r.id}`, r.to) } }))
			.filter(({ r, sent }) => sent.name !== r.name || sent.from !== r.from || sent.to !== r.to);
		const items = all
			.flatMap((r) => r.items)
			.map((i) => ({ i, sent: { id: i.id, deadline: this.value(`deadline:${i.id}`, i.deadline) || null } }))
			.filter(({ i, sent }) => sent.deadline !== i.deadline);
		if (campaigns.length > 0) change.campaigns = campaigns.map(({ sent }) => sent);
		if (rounds.length > 0) change.rounds = rounds.map(({ sent }) => sent);
		if (items.length > 0) change.items = items.map(({ sent }) => sent);
		return change;
	});
	readonly isDirty = $derived.by(() => Object.keys(this.change).length > 0);

	/** What to correct before asking what it does; "" when nothing. */
	readonly problem = $derived.by((): string => {
		if (!this.isDirty) return 'Nada mudou ainda.';
		if (this.change.name === '') return 'Escreva o nome do evento.';
		if ([...(this.change.campaigns ?? []), ...(this.change.rounds ?? [])].some(({ name }) => name === '')) return 'Falta um nome.';
		if ((this.change.campaigns ?? []).some(({ opens_at, closes_at }) => opens_at !== null && closes_at !== null && closes_at <= opens_at)) return 'As inscrições fecham antes de abrir.';
		for (const { name, from, to } of this.change.rounds ?? []) {
			if (from === '' || to === '') return `${name}: escolha o primeiro e o último dia.`;
			if (to < from) return `${name}: o último dia é antes do primeiro.`;
		}
		return '';
	});
}
