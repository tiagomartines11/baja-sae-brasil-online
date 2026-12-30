<!--
	The people of a selection, one per line. On a phone, a small card each.

	A row keeps its height when a decision changes what it says: the texts take
	the lines there were, and the rest is there after "Atualizar a lista". It also
	keeps its place, whatever the list is sorted by: the server sorts it, because it
	has pages, and only when HR asks.
-->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { DECISION, placeLine, RESULT, standingOf, wayOut, whyLine, type Candidate } from '../selection.ts';
	import type { SelectionList } from '../selectionList.svelte.ts';
	import { registrationAddress } from '../words.ts';
	import SortHeader from './SortHeader.svelte';
	import SortSelect from './SortSelect.svelte';

	const COLUMNS = [{ code: 'name', label: 'Nome' }, { code: 'result', label: 'Resultado' }, { code: 'place', label: 'Lugar e motivo' }];

	let { list, mayPrepare, mayDecide, isOpen, onundo }: { list: SelectionList; /** False: only to read, and there is no column for what to do. */ mayPrepare: boolean; mayDecide: boolean; /** False once it is approved: then nothing about it changes. */ isOpen: boolean; onundo: (person: Candidate) => void } = $props();
	const items = $derived(list.current?.items ?? []);
	const LINE = 24;
	const details: Record<number, HTMLElement> = {};
	/** How many lines each row had when the list came. */
	let lines = $state.raw<Record<number, number>>({});
	$effect(() => {
		// A new list has nobody changed yet: these are its own heights.
		if (Object.keys(list.before).length === 0) lines = Object.fromEntries(items.map(({ id }) => [id, Math.max(2, Math.round((details[id]?.offsetHeight ?? 0) / LINE))]));
	});
	const isChanged = (person: Candidate) => list.before[person.id] !== undefined;
</script>

<SortSelect {list} columns={COLUMNS} usual="A ordem da seleção" />
<table class:to-read={!mayPrepare} class:is-loading={list.isLoading} aria-busy={list.isLoading}>
	<thead>
		<tr>
			{#if mayDecide}
				<th class="mark">
					<label title="Marcar todos desta página">
						<input type="checkbox" disabled={!isOpen} checked={items.length > 0 && list.marked.length === items.length} onchange={(event) => list.markAll(event.currentTarget.checked)} />
						<span class="on-phone">Marcar todos desta página</span>
						<span class="visually-hidden on-computer">Marcar todos desta página</span>
					</label>
				</th>
			{/if}
			{#each COLUMNS as { code, label } (code)}<SortHeader {list} {code} {label} />{/each}
			{#if mayPrepare}<th class="action"><span class="visually-hidden">Ação</span></th>{/if}
		</tr>
	</thead>
	<tbody>
		<!-- Another page of the list has other lines: none slides to a new place. A decision keeps these. -->
		{#key list.arrivals}
		{#each items as person (person.id)}
			{@const way = wayOut(person)}
			<tr>
				{#if mayDecide}
					<td class="mark">
						<label>
							<input type="checkbox" disabled={!isOpen} checked={list.marked.includes(person.id)} onchange={(event) => list.mark(person.id, event.currentTarget.checked)} />
							<span class="visually-hidden">Marcar {person.name}</span>
						</label>
					</td>
				{/if}
				<td class="name">
					<div class="person">
						<PersonPhoto code={person.photo} name={person.name} />
						<div>
							{#if person.registration !== null}<a href={registrationAddress(list.program, person.registration)}>{person.name}</a>{:else}<strong>{person.name}</strong>{/if}
							<span class="muted">{[person.nickname, person.role ?? 'Sem cargo'].filter((part) => part !== null).join(', ')}</span>
							{#if person.away_from.length > 0}<span class="muted">Fica longe de: {person.away_from.join(', ')}</span>{/if}
						</div>
					</div>
				</td>
				<td class="result">
					<StatusFlag kind={RESULT[person.result].flag} text={RESULT[person.result].text} />
					<span class="muted">{standingOf(person, list.before[person.id])}</span>
				</td>
				<td class="why">
					<div bind:this={details[person.id]} class:is-changed={isChanged(person)} style:--lines={lines[person.id]}>
						<!-- Written anew when it changes, so that no text slides inside the row. -->
						{#key person.mark}
						{#each person.places as place (place.line)}<span class="line">{placeLine(place)}</span>{/each}
						{#if person.decision !== null}<span class="line">{DECISION[person.decision.kind].text}, por {person.decision.by ?? 'alguém do RH'}{person.decision.reason === null ? '' : `: ${person.decision.reason}`}</span>{/if}
						{#if whyLine(person) !== ''}<span class="line muted">{whyLine(person)}</span>{/if}
						{/key}
					</div>
				</td>
				{#if mayPrepare}
					<td class="action">
						{#if mayDecide && isOpen && person.decision !== null}
							<button type="button" class="as-link" onclick={() => onundo(person)}>Desfazer<span class="visually-hidden"> a decisão sobre {person.name}</span></button>
						{:else if way !== null && person.registration !== null}
							<a href={registrationAddress(list.program, person.registration)}>{way}<span class="visually-hidden"> de {person.name}</span></a>
						{/if}
					</td>
				{/if}
			</tr>
		{/each}
		{/key}
	</tbody>
</table>

<style>
	table {
		width: 100%;
		border-collapse: collapse;
		table-layout: fixed;
	}
	.is-loading {
		opacity: 0.6;
	}
	th {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line-strong);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		text-align: left;
	}
	td {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		line-height: 24px;
		vertical-align: top;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	.mark {
		width: 52px;
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(.name) {
		width: 28%;
	}
	thead :global(.result) {
		width: 190px;
	}
	.action {
		width: 110px;
	}
	td.action > :global(*) {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
	}
	.mark label {
		display: flex;
		align-items: center;
		justify-content: center;
		min-height: 40px;
		cursor: pointer;
	}
	.mark input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	a {
		color: var(--link);
	}
	/* The photo beside the name. Its place is there with or without one. */
	.person {
		display: flex;
		gap: var(--space-3);
	}
	.person > div {
		flex: 1;
		min-width: 0;
	}
	.name a,
	.name strong {
		font: 600 16px/24px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.name .muted,
	.result .muted,
	.line {
		display: block;
	}
	td.result .muted {
		/* There with or without a text: a decision writes in it. */
		min-height: 24px;
		font-size: 15px;
	}
	.why > div {
		min-height: 48px;
	}
	.why > .is-changed {
		display: -webkit-box;
		height: calc(var(--lines) * 24px);
		overflow: hidden;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: var(--lines);
		line-clamp: var(--lines);
	}
	.on-phone {
		display: none;
	}
	@media (max-width: 899px) {
		table,
		thead,
		tbody {
			display: block;
		}
		thead tr {
			display: block;
		}
		thead :global(th:not(.mark)) {
			display: none;
		}
		thead .mark {
			display: block;
			width: auto;
		}
		thead .mark label {
			justify-content: flex-start;
			gap: var(--space-3);
		}
		.on-phone {
			display: inline;
		}
		.on-computer {
			display: none;
		}
		tbody tr {
			display: grid;
			grid-template-columns: 44px 1fr 130px;
			padding: var(--space-3) 0;
			border-bottom: 1px solid var(--line);
		}
		tbody td:nth-child(n) {
			grid-column: 2 / span 2;
			width: auto;
			padding: 2px var(--space-2);
			border: 0;
		}
		tbody td.mark:nth-child(n) {
			grid-row: 1 / span 3;
			grid-column: 1;
			padding: 0;
		}
		/* Beside the result: the row is as tall with it as without it. */
		tbody td.result:nth-child(n) {
			grid-column: 2;
			min-height: 52px;
		}
		tbody td.action:nth-child(n) {
			grid-row: 2;
			grid-column: 3;
		}
		/* Nothing to mark and nothing to press: the texts take the whole width. */
		.to-read tbody tr {
			grid-template-columns: 1fr;
		}
		.to-read tbody td:nth-child(n) {
			grid-column: 1;
			padding-inline: 0;
		}
		.to-read tbody td.result:nth-child(n) {
			min-height: 0;
		}
	}
</style>
