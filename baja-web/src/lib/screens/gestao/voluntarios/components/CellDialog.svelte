<!--
	One cell of "Mapa": who is in this activity on this day, the empty places, and
	who is free. HR fills several places one after the other, so the window stays
	open behind "Confira antes de salvar" and shows how it is after each change.

	HR reads beside each free person how they fit, in the order of the server.
	Whoever only reads gets their names: the rest is for who decides.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import type { components } from '#lib/api/app-api.d.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { asksFor, firstName, hoursOf, linesOf, whichDay, type AllocatedPerson, type AllocationLine } from '../allocation.ts';
	import { areasOf, askedBy, busyOn, cellWords, changeTo, emptyWords, freeOn, inTheOrderOf, keyOf, outsideWords, sectionsOf, type AllocationMap } from '../map.ts';
	import { API } from '../words.ts';
	import PersonLine from './PersonLine.svelte';
	import SideWindow from './SideWindow.svelte';
	import type { Actions } from './WithMap.svelte';

	let { program, round, map, activity, day, actions, changes, dayAddress, onclose }: {
		program: string;
		round: number;
		map: AllocationMap;
		activity: number;
		day: string | null;
		actions: Actions;
		/** One more each time somebody's place is another. */
		changes: number;
		dayAddress: string;
		onclose: () => void;
	} = $props();
	const board = $derived(map.board);
	const name = $derived(board.activities.find(({ id }) => id === activity)?.name ?? '');
	const words = $derived(cellWords(board.cells.find((cell) => cell.activity === activity && keyOf(cell.day) === keyOf(day))));
	const areas = $derived(areasOf(board.activities));
	const asked = $derived(askedBy(map));
	const people = $derived(new Map(board.people.map((person) => [person.id, person])));
	const lines = $derived(linesOf(board, day).filter((line) => line.activities.some(({ id }) => id === activity)));
	const empty = $derived(new Map(sectionsOf(board, day).flatMap((section) => [...section.empty])));
	const aboutLine = (line: AllocationLine) => [line.kind === 'default' ? 'Lugar padrão do dia' : line.kind === 'extra' ? 'Lugar extra' : '', hoursOf(line), asksFor(line), line.note ?? ''].filter((part) => part !== '').join(' · ');

	// ---- Who could go: to one place, because each asks for its own hours and rank ------
	const open = $derived(lines.filter(({ kind, is_closed }) => kind !== 'extra' && !is_closed));
	let wanted = $state<number | null>(null);
	const line = $derived(open.find(({ id }) => id === wanted) ?? open.find(({ id }) => (empty.get(id) ?? 0) > 0) ?? open[0]);
	type Who = components['schemas']['WhoCouldGo']['people'];
	let who = $state.raw<{ line: number; people: Who } | null>(null);
	let error = $state('');
	async function loadWho(place: number) {
		error = '';
		try {
			const answer = await session.send<{ people: Who }>('POST', `${API}/round/allocation/who?prog=${program}`, { round, line: place });
			// HR may have chosen another place while this was on its way.
			if (line?.id === place) who = { line: place, people: who?.line === place ? inTheOrderOf(who.people, answer.people) : answer.people };
		} catch (cause) {
			error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir a lista. Tente de novo.';
		}
	}
	const lineId = $derived(line?.id);
	$effect(() => {
		void changes;
		if (actions.mayChange && lineId !== undefined) void loadWho(lineId);
	});
	/**
	 * The list of before stays while the new one comes, if it is of the same place.
	 * Whoever got a place leaves it at once, with the press that saved it. Left for
	 * the new answer, they would leave later, and the next name would jump away from HR's finger.
	 */
	const busy = $derived(busyOn(board, day));
	const shownWho = $derived(who !== null && who.line === lineId ? who.people.flatMap((one) => (people.has(one.person) && !busy.has(one.person) ? [{ ...one, person: people.get(one.person) as AllocatedPerson }] : [])) : null);
	const times = (count: number) => (count === 0 ? 'nunca fez' : count === 1 ? 'fez 1 vez' : `fez ${count} vezes`);
	const daysWith = (count: number) => (count === 0 ? 'sem nenhum dia ainda' : count === 1 ? '1 dia' : `${count} dias`);

	function put(person: AllocatedPerson) {
		const change = line === undefined ? null : changeTo(board, person.id, line);
		if (change !== null) actions.open({ change });
	}

	/** After a change, the name that was pressed may be gone: the keyboard goes on from what happened. */
	let status = $state<HTMLElement>();
	// svelte-ignore state_referenced_locally (those of before this window)
	let seen = changes;
	$effect(() => {
		if (changes === seen) return;
		seen = changes;
		status?.focus({ preventScroll: true });
	});
</script>

<SideWindow title={name} under="{whichDay(day)} · {words.spoken}" {onclose}>
	<p class="outcome" tabindex="-1" role="status" bind:this={status}>{changes > 0 ? actions.outcome : ''}</p>
	{#each lines as one (one.id)}
		{#if aboutLine(one) !== ''}<p class="about">{aboutLine(one)}</p>{/if}
		<ul>
			{#each one.placed as placed (placed.person)}
				{@const person = people.get(placed.person)}
				{#if person !== undefined}
					<PersonLine {person} note="{person.role ?? 'Sem cargo'}{placed.since === null ? '' : `, desde ${placed.since}`}" outside={outsideWords(one, asked.get(person.id), areas)} onshow={() => actions.show(person)}>
						{#if person.included?.must_complete}<p class="warning">⚠ entrou sem inscrição, e falta completar o cadastro</p>{/if}
						{#each placed.warnings as warning (warning)}<p class="warning">⚠ {warning}</p>{/each}
					</PersonLine>
				{/if}
			{/each}
		</ul>
		{#if (empty.get(one.id) ?? 0) > 0}<p class="vacancy">{emptyWords(empty.get(one.id) ?? 0)}</p>{/if}
	{/each}

	{#if day !== null || actions.mayChange}
		<h3>{day === null ? 'Quem pode entrar' : 'Livres neste dia'}</h3>
	{/if}
	{#if actions.mayChange && line !== undefined}
		{#if open.length > 1}
			<label class="field"><span>Para o lugar</span><select class="input" value={line.id} onchange={(event) => (wanted = Number(event.currentTarget.value))}>{#each open as one, place (one.id)}<option value={one.id}>{aboutLine(one) || `Lugar ${place + 1}`}{(empty.get(one.id) ?? 0) > 0 ? ` (${emptyWords(empty.get(one.id) ?? 0)})` : ''}</option>{/each}</select></label>
		{/if}
		{#if (empty.get(line.id) ?? 0) === 0 && line.kind !== 'default'}<p class="about">Este lugar está completo. Quem entrar agora fica em um lugar extra.</p>{/if}
		{#if shownWho !== null}
			<ul>
				{#each shownWho as { person, experience, preference, days, warnings } (person.id)}
					<li class="free">
						<button type="button" class="name" onclick={() => actions.show(person)}><strong>{person.name}</strong><small>{[person.role ?? 'Sem cargo', times(experience), preference === null ? '' : `${preference}ª preferência`, daysWith(days)].filter((part) => part !== '').join(' · ')}</small>{#each warnings as warning (warning)}<small class="warning">⚠ {warning}</small>{/each}</button>
						<button type="button" class="button" onclick={() => put(person)}>Colocar<span class="visually-hidden"> {firstName(person.name)} em {name}</span></button>
					</li>
				{:else}<li>Ninguém está livre neste dia.</li>{/each}
			</ul>
		{:else if error !== ''}
			<p class="error" role="alert">{error}</p>
			<button type="button" class="button" onclick={() => line !== undefined && loadWho(line.id)}>Tentar de novo</button>
		{:else}
			<div role="status" aria-label="Carregando">{#each [1, 2, 3, 4, 5] as row (row)}<span class="placeholder"></span>{/each}</div>
		{/if}
	{:else if day !== null}
		<ul>{#each freeOn(board, day) as person (person.id)}<PersonLine {person} note={person.role ?? 'Sem cargo'} onshow={() => actions.show(person)} />{:else}<li>Ninguém está livre neste dia.</li>{/each}</ul>
	{/if}
	{#snippet footer()}<a class="button" href={dayAddress}>Abrir no Dia</a>{/snippet}
</SideWindow>

<style>
	.outcome {
		min-height: 24px;
		margin-top: calc(-1 * var(--space-2));
		color: var(--ok);
	}
	.outcome:focus {
		outline: none;
	}
	ul {
		margin: 0 0 var(--space-2);
		padding: 0;
		list-style: none;
	}
	h3 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 17px/24px var(--font-data);
	}
	.about {
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.vacancy {
		display: grid;
		place-items: center;
		height: 48px;
		margin-bottom: var(--space-3);
		border: 1px dashed var(--warn);
		border-radius: var(--radius-control);
		color: var(--ink-muted);
	}
	.field {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.free {
		position: relative;
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 64px;
		border-bottom: 1px solid var(--line);
	}
	.free .button {
		flex: none;
	}
	.name {
		flex: 1;
		min-width: 0;
		min-height: 60px;
		padding: var(--space-1) 0;
		border: 0;
		background: none;
		color: var(--ink);
		text-align: left;
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	.name strong {
		display: block;
		font: 600 16px/22px var(--font-data);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font: 400 14px/18px var(--font-body);
	}
	.warning {
		color: var(--warn);
		font-size: 15px;
	}
	.error {
		margin-bottom: var(--space-2);
		color: var(--danger);
	}
	.placeholder {
		height: 60px;
		margin-bottom: var(--space-1);
	}
</style>
