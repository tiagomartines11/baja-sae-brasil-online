<!--
	Everything HR does with one person or one place. The steps where HR chooses
	are here, and the ones after them in StepDialog.svelte.

	    somebody ─ Mudar de lugar ─ where? ─────────────┐
	             ─ Trocar com alguém ─ with whom? ──────┤   until   what
	             ─ Substituir ─ who? ─ where do they go?┼─ when? ─ changes ─ saved
	             ─ Tirar ─ where do they go? ───────────┤
	    a place  ─ Colocar alguém ─ who? ───────────────┘

	Nothing is saved before the last step: allocationChange.svelte.ts. The board
	behind shows the change when the window closes.
-->
<script lang="ts" module>
	import type { AllocatedPerson, Allocation, AllocationChange, AllocationLine } from '../allocation.ts';

	export type Start = { person: AllocatedPerson; day: string | null } | { line: AllocationLine } | { change: AllocationChange } | { /** Somebody who never signed up, for this place or for one still to be chosen. */ include: AllocationLine | null };
</script>

<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import type { components } from '#lib/api/app-api.d.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { activitiesOf, allocationAddress, dayOf, FIRST_SENDING, firstName, lineOf, linesOf, placeName, placeTarget, whichDay, type AllocationTarget } from '../allocation.ts';
	import { WHO_INCLUDES } from '../inclusion.ts';
	import { Change } from '../allocationChange.svelte.ts';
	import { API } from '../words.ts';
	import LinkDialog from './LinkDialog.svelte';
	import PeoplePicker, { type Group } from './PeoplePicker.svelte';
	import PersonHistory from './PersonHistory.svelte';
	import PlacePicker from './PlacePicker.svelte';
	import StepDialog from './StepDialog.svelte';

	let { program, round, board, start, onstart, onclose }: {
		program: string;
		round: number;
		board: Allocation;
		/** Somebody HR pressed, a place that needs people, or a change that is already chosen. */
		start: Exclude<Start, { include: unknown }>;
		/** Closes this window and opens another. */
		onstart: (start: Start) => void;
		/** @param saved the board after a change, or null: nothing was saved. @param isOld somebody else changed it: look again */
		onclose: (saved: Allocation | null, outcome: string, isOld: boolean) => void;
	} = $props();

	type Step = 'person' | 'where' | 'swap' | 'replace' | 'place' | 'leaves' | 'history' | 'chosen';
	// svelte-ignore state_referenced_locally (what was pressed, while the window is open)
	const opened = start;
	const person = 'person' in opened ? opened.person : null;
	let day = $state('person' in opened ? opened.day : 'line' in opened ? opened.line.day : null);
	/** The steps so far. The last one is on the screen. */
	let steps = $state.raw<Step[]>(['person' in opened ? 'person' : 'line' in opened ? 'place' : 'chosen']);
	/** Who takes the place, in a replacement. */
	let enters = $state.raw<AllocatedPerson | null>(null);
	const step = $derived(steps[steps.length - 1]);
	const line = $derived('line' in opened ? opened.line : person === null ? undefined : lineOf(board, person.id, day));
	const name = $derived(person === null ? '' : firstName(person.name));

	const change = new Change((path, body) => session.send('POST', `${API}/round/allocation/${path}?prog=${program}`, { round, ...body }));
	const standard = $derived(linesOf(board, day).find(({ kind, is_closed }) => kind === 'default' && !is_closed));

	// ---- Who could go ---------------------------------------------------------
	type Who = components['schemas']['WhoCouldGo']['people'];
	let who = $state.raw<Who | null>(null);
	async function loadWho(place: AllocationLine) {
		who = null;
		change.error = '';
		try {
			who = (await session.send<{ people: Who }>('POST', `${API}/round/allocation/who?prog=${program}`, { round, line: place.id })).people;
		} catch (cause) {
			change.error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir a lista. Tente de novo.';
		}
	}
	const byId = $derived(new Map(board.people.map((one) => [one.id, one])));
	const times = (count: number) => (count === 0 ? 'nunca fez' : count === 1 ? 'fez 1 vez' : `fez ${count} vezes`);
	const daysWith = (count: number) => (count === 0 ? 'sem nenhum dia ainda' : count === 1 ? '1 dia' : `${count} dias`);
	const free = $derived<Group>({
		title: 'Livres neste dia',
		empty: 'Ninguém está livre neste dia.',
		people: (who ?? []).flatMap(({ person: id, experience, preference, days, warnings }) => {
			const one = byId.get(id);
			return one === undefined ? [] : [{ person: one, warnings, note: [times(experience), preference === null ? '' : `${preference}ª preferência`, daysWith(days)].filter((part) => part !== '').join(' · ') }];
		})
	});
	/** Whoever works somewhere else on the same day. */
	const busy = $derived<Group>({
		title: 'Trabalham em outro lugar neste dia',
		empty: 'Ninguém.',
		people: linesOf(board, day).filter(({ id }) => id !== line?.id).flatMap((other) => other.placed.flatMap(({ person: id }) => {
			const one = byId.get(id);
			return one === undefined ? [] : [{ person: one, note: placeName(other), warnings: [] }];
		}))
	});

	// ---- From step to step ----------------------------------------------------
	function go(next: Step) {
		change.error = '';
		steps = [...steps, next];
		if ((next === 'replace' || next === 'place') && line !== undefined) void loadWho(line);
	}
	function back() {
		steps = steps.slice(0, -1);
	}
	if ('line' in opened) void loadWho(opened.line);
	else if ('change' in opened) void change.rehearse(opened.change);

	function choosePlace(to: AllocationTarget) {
		if (person === null) return;
		void change.rehearse(line === undefined ? { kind: 'place', person: person.id, to } : { kind: 'move', person: person.id, line: line.id, to });
	}
	function choosePerson(one: AllocatedPerson) {
		if (step === 'place' && line !== undefined) return void change.rehearse({ kind: 'place', person: one.id, to: placeTarget(line, board.hours) });
		if (person === null || line === undefined) return;
		if (step === 'swap') {
			const other = lineOf(board, one.id, day);
			if (other !== undefined) void change.rehearse({ kind: 'swap', person: person.id, line: line.id, other: one.id, other_line: other.id });
			return;
		}
		enters = one;
		go('leaves');
	}
	function chooseLeaving(to: AllocationTarget) {
		if (person === null || line === undefined) return;
		void change.rehearse(steps.includes('replace') && enters !== null ? { kind: 'replace', person: person.id, line: line.id, enters: enters.id, to } : { kind: 'remove', person: person.id, line: line.id, to });
	}

	const title = $derived(
		step === 'place'
			? `Quem vai para ${line === undefined ? '' : activitiesOf(line)}?`
			: { person: person?.name ?? '', where: `Para onde ${name} vai?`, swap: `Com quem ${name} troca?`, replace: `Quem fica no lugar de ${name}?`, leaves: `E ${name}, vai para onde?`, history: `Histórico de ${name}`, chosen: 'Vendo o que muda…' }[step]
	);
	const under = $derived(step === 'history' || step === 'chosen' ? '' : [whichDay(day), line === undefined ? '' : placeName(line)].filter((part) => part !== '').join(' · '));
	let isLinking = $state(false);
</script>

<StepDialog {change} mayTell={board.may_tell} {step} {title} {under} back={steps.length > 1 ? back : null} isChosen={'change' in opened} {review} messages={allocationAddress(program, round, 'avisos')} {onclose}>
	{#if step === 'person' && person !== null}
		<div class="card">
			<PersonPhoto code={person.photo} name={person.name} pixels={112} />
			<div>
				{#if person.nickname !== null}<span>{person.nickname}</span>{/if}
				<span>{person.role ?? 'Sem cargo'}</span>
				<span>{person.has_confirmed ? 'Confirmou presença' : 'Ainda não confirmou presença'}</span>
				{#if person.phone !== null}<span>{person.phone}</span>{/if}
				{#if person.included !== null}<span>Entrou sem inscrição{person.included.must_complete ? ', e falta completar o cadastro' : ''}</span>{/if}
				<WhatsAppButton phone={person.phone} name={person.name} />
			</div>
		</div>
		{#if board.days.length > 0}
			<div class="days" role="group" aria-label="Dia">
				{#each board.days as value (value)}<button type="button" aria-pressed={value === day} onclick={() => (day = value)}><strong>{whichDay(value)}</strong><span>{dayOf(board, person, value).text}</span></button>{/each}
			</div>
		{/if}
		<div class="actions">
			{#if line === undefined}
				<button type="button" class="button primary" onclick={() => go('where')}>Colocar em um lugar</button>
			{:else}
				<button type="button" class="button" onclick={() => go('where')}>Mudar de lugar</button>
				<button type="button" class="button" onclick={() => go('swap')}>Trocar com alguém</button>
				<button type="button" class="button" onclick={() => go('replace')}>Substituir</button>
				<button type="button" class="button" onclick={() => go('leaves')}>Tirar deste lugar</button>
			{/if}
			{#if person.included?.must_complete && (board.including === 'may' || board.may_tell)}<button type="button" class="button" onclick={() => (isLinking = true)}>Mandar de novo o link do cadastro</button>{/if}
			<button type="button" class="button quiet" onclick={() => go('history')}>Ver histórico</button>
		</div>
	{:else if step === 'where'}
		<PlacePicker {board} {day} except={line?.id ?? null} onchoose={choosePlace} />
	{:else if step === 'swap'}
		<PeoplePicker groups={[busy]} onchoose={choosePerson} />
	{:else if step === 'replace' || step === 'place'}
		{#if who !== null}
			<PeoplePicker groups={step === 'replace' ? [free, { ...busy, title: 'Trabalham em outro lugar neste dia, e sairiam de lá' }] : [free]} onchoose={choosePerson} />
			{#if step === 'place'}{@render including()}{/if}
		{:else if change.error === ''}
			<div role="status" aria-label="Carregando">{#each [1, 2, 3, 4, 5] as row (row)}<span class="placeholder"></span>{/each}</div>
		{:else if line !== undefined}
			<button type="button" class="button" onclick={() => line !== undefined && loadWho(line)}>Tentar de novo</button>
		{/if}
	{:else if step === 'leaves'}
		<div class="actions">
			{#if standard !== undefined && day !== null && standard.id !== line?.id}
				<button type="button" class="button" onclick={() => day !== null && chooseLeaving({ kind: 'default', day })}>Lugar padrão do dia: {activitiesOf(standard)}</button>
			{/if}
			<button type="button" class="button" onclick={() => chooseLeaving({ kind: 'nowhere' })}>Nenhuma atividade{day === null ? '' : ' neste dia'}</button>
		</div>
		<p>{name} continua com o lugar no evento.{standard === undefined && day !== null ? ' Este dia não tem lugar padrão: ele é escolhido nos ajustes da seleção.' : ''}</p>
	{:else if step === 'history' && person !== null}
		<PersonHistory {program} {round} person={person.id} />
	{/if}
</StepDialog>

{#snippet review()}
	{#if board.may_tell && board.told === 0 && change.tellable.length > 0}<p>{FIRST_SENDING}</p>{/if}
{/snippet}

{#snippet including()}
	{#if board.including === 'may'}
		<button type="button" class="button include" onclick={() => onstart({ include: line ?? null })}>Incluir quem não se inscreveu</button>
	{:else if board.including === 'may_not'}<p class="include">{WHO_INCLUDES}</p>{/if}
{/snippet}

{#if isLinking && person !== null}<LinkDialog {program} {round} {person} onclose={() => (isLinking = false)} />{/if}

<style>
	.card {
		display: flex;
		gap: var(--space-4);
		min-height: 148px;
	}
	.card span {
		display: block;
	}
	.days {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
		gap: var(--space-2);
		margin: var(--space-4) 0;
	}
	.days button {
		min-height: 60px;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 15px/20px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	.days button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.actions {
		display: grid;
		gap: var(--space-2);
		margin-bottom: var(--space-3);
	}
	.placeholder {
		height: 58px;
		margin-bottom: var(--space-2);
	}
	.days strong,
	.days span {
		display: block;
	}
	.days strong {
		font: 600 16px/24px var(--font-data);
	}
	.include {
		margin-top: var(--space-4);
	}
</style>
