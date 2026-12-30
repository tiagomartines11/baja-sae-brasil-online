<!--
	Every permanent team of this site's program, with a search and two filters.
	The whole list comes in one answer, and the browser looks in it. What was
	chosen is kept in the address, so "back" from a team finds the same list.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount } from 'svelte';
	import { browser } from '$app/env';
	import { beforeNavigate, goto } from '$app/navigation';
	import { navigating } from '$app/state';
	import { fetchPublicTeams, teamsProblem } from '#lib/api/client.ts';
	import type { PublicTeamInList } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import RegistryTable from '../equipes/RegistryTable.svelte';
	import { countText, filterChoices, filtersIn, filterTeams, isListAt, listAddress, publicTeamAddress, schoolOf, stateOf, type Filters } from './publicTeams.ts';

	const COLUMNS = [
		{ id: 'name', label: 'Equipe', width: 220, value: ({ name }: PublicTeamInList) => name },
		{ id: 'school', label: 'Escola', width: 340, value: schoolOf },
		{ id: 'city', label: 'Cidade', width: 190, value: ({ city }: PublicTeamInList) => city },
		{ id: 'state', label: 'Estado', width: 100, value: stateOf },
		{ id: 'events', label: 'Eventos', width: 100, numeric: true, value: ({ events }: PublicTeamInList) => events },
		{ id: 'last_year', label: 'Último', width: 100, numeric: true, value: ({ last_year }: PublicTeamInList) => last_year }
	];
	const NO_FILTER: Filters = { typed: '', state: '', school: '' };

	let teams = $state.raw<PublicTeamInList[] | null>(null);
	let problem = $state<string | null>(null);
	let attempt = $state(0);
	let filters = $state<Filters>({ ...NO_FILTER });

	const choices = $derived(filterChoices(teams ?? []));
	const shown = $derived(filterTeams(teams ?? [], filters));
	const isFiltered = $derived(listAddress(filters) !== listAddress(NO_FILTER));

	// From the browser's own address: after "back", page.url is the one this page
	// was first opened with, without the filters chosen since.
	onMount(() => (filters = filtersIn(new URLSearchParams(location.search))));

	$effect(() => {
		void attempt;
		const cancel = new AbortController();
		fetchPublicTeams(cancel.signal)
			.then((answer) => (teams = answer.teams))
			.catch((cause) => {
				if (!cancel.signal.aborted) problem = teamsProblem(cause);
			});
		return () => cancel.abort();
	});

	// Once the person stops typing: browsers refuse an address that changes at every key.
	// Never while another page opens: this goto() would cancel it, and the tap would do nothing.
	let wait: ReturnType<typeof setTimeout> | undefined;
	$effect(() => {
		const wanted = { ...filters };
		if (!browser || teams === null) return;
		wait = setTimeout(() => {
			if (navigating.to === null && !isListAt(location, wanted)) void goto(listAddress(wanted), { replace: true, shallow: true });
		}, 250);
		return () => clearTimeout(wait);
	});

	// Leaving before that: the address is written now, for "back", in a way that
	// cancels nothing. With "back" itself the browser is already at the other address.
	beforeNavigate(({ type }) => {
		clearTimeout(wait);
		if ((type === 'link' || type === 'goto') && !isListAt(location, filters)) history.replaceState(history.state, '', listAddress(filters));
	});

	function tryAgain() {
		problem = null;
		attempt += 1;
	}
</script>

<svelte:head><title>Equipes - {site.name}</title></svelte:head>

<h1>Equipes</h1>
<p class="about">As equipes da competição, e os eventos em que cada uma esteve.</p>

<div class="tools">
	<label class="search">Buscar<input type="search" placeholder="Equipe, escola ou cidade" bind:value={filters.typed} autocomplete="off" /></label>
	<label>
		Estado
		<select bind:value={filters.state}>
			<option value="">Todos</option>
			{#each choices.states as state (state)}<option>{state}</option>{/each}
			<!-- From the address, before the list has come or when no team is of it. -->
			{#if filters.state !== '' && !choices.states.includes(filters.state)}<option>{filters.state}</option>{/if}
		</select>
	</label>
	<label class="school">
		Escola
		<select bind:value={filters.school}>
			<option value="">Todas</option>
			{#each choices.schools as school (school)}<option>{school}</option>{/each}
			{#if filters.school !== '' && !choices.schools.includes(filters.school)}<option>{filters.school}</option>{/if}
		</select>
	</label>
</div>

<div class="count">
	<span role="status">{teams === null || teams.length === 0 ? '' : countText(shown.length, teams.length)}</span>
	{#if teams !== null && isFiltered}<button type="button" class="button quiet" onclick={() => (filters = { ...NO_FILTER })}>Limpar filtros</button>{/if}
</div>

<!-- As tall while it loads as after, so that what is under it stays there. -->
<div class="list">
	{#if teams !== null}
		<RegistryTable label="Equipes" columns={COLUMNS} rows={shown} keyOf={(team) => team.id} empty={teams.length === 0 ? 'Ainda não há equipes aqui.' : 'Nenhuma equipe com esta busca.'}>
			{#snippet cell(team, column)}
				{#if column === 'name'}
					<a href={publicTeamAddress(team.id)}>{team.name}</a>{#if !team.active}<small>inativa</small>{/if}
				{:else if column === 'school'}
					{schoolOf(team)}
				{:else if column === 'city'}
					{team.city}{#if team.country !== 'BR'}, {team.country}{/if}
				{:else if column === 'state'}
					{stateOf(team) ?? '–'}
				{:else if column === 'events'}
					{team.events}
				{:else}
					{team.last_year}
				{/if}
			{/snippet}
		</RegistryTable>
	{:else if problem !== null}
		<Notice kind="danger" title="Não foi possível abrir as equipes">{problem}</Notice>
		<button type="button" class="button again" onclick={tryAgain}>Tentar de novo</button>
	{:else}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 480px"></span></div>
	{/if}
</div>

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	.about {
		color: var(--ink-muted);
	}
	.tools {
		display: grid;
		grid-template-columns: 2fr 1fr 2fr;
		gap: var(--space-3);
		margin-top: var(--space-4);
	}
	label {
		display: grid;
		gap: var(--space-1);
		min-width: 0;
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
	}
	input,
	select {
		width: 100%;
		min-width: 0;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	select {
		text-overflow: ellipsis;
	}
	.count {
		display: flex;
		align-items: center;
		justify-content: space-between;
		min-height: 44px;
		margin: var(--space-2) 0;
		color: var(--ink-muted);
		font: 500 15px/20px var(--font-data);
	}
	.list {
		min-height: 480px;
	}
	.again {
		margin-top: var(--space-3);
	}
	@media (max-width: 599px) {
		.tools {
			grid-template-columns: 1fr 2fr;
		}
		.search {
			grid-column: 1 / -1;
		}
	}
</style>
