<!-- The registry of a program: its teams, the schools, and the cars without a team. -->
<script lang="ts">
	import type { School, TeamCar, TeamRegistry } from '#lib/api/appClient.ts';
	import Notice from '#lib/components/Notice.svelte';
	import CarsTable from './CarsTable.svelte';
	import { Loaded } from './loaded.svelte.ts';
	import LoadFailed from './LoadFailed.svelte';
	import { registryAddress, schoolAddress, teamAddress, VIEWS, type View } from './place.ts';
	import { carSearchText, cityText, schoolSearchText, search, teamRows, type TeamRow } from './registry.ts';
	import RegistryTable from './RegistryTable.svelte';
	import SchoolEditor from './SchoolEditor.svelte';

	let {
		program,
		view,
		schoolId
	}: {
		program: string;
		view: View;
		/** The school whose form is open. */
		schoolId: number | 'new' | null;
	} = $props();

	const TEAM_COLUMNS = [
		{ id: 'name', label: 'Equipe', width: 260, value: ({ name }: TeamRow) => name },
		{ id: 'school', label: 'Escola', width: 320, value: ({ school }: TeamRow) => school },
		{ id: 'city', label: 'Cidade', width: 200, value: ({ city }: TeamRow) => city },
		{ id: 'cars', label: 'Carros', width: 100, numeric: true, value: ({ cars }: TeamRow) => cars },
		{ id: 'last_year', label: 'Último evento', width: 120, numeric: true, value: ({ last_year }: TeamRow) => last_year }
	];
	const teamsOf = ({ campuses }: School) => campuses.reduce((sum, campus) => sum + campus.teams, 0);
	const citiesOf = ({ campuses }: School) => campuses.map((campus) => (campuses.length > 1 && campus.name !== campus.city ? `${campus.name} (${cityText(campus)})` : cityText(campus))).join('; ');
	const SCHOOL_COLUMNS = [
		{ id: 'name', label: 'Escola', width: 340, value: ({ name }: School) => name },
		{ id: 'initials', label: 'Sigla', width: 120, value: ({ initials }: School) => initials },
		{ id: 'campuses', label: 'Campus', width: 320, value: citiesOf },
		{ id: 'teams', label: 'Equipes', width: 110, numeric: true, value: teamsOf }
	];

	const registry = new Loaded<TeamRegistry>(() => `/teams?prog=${program}`);
	const unlinked = new Loaded<{ cars: TeamCar[] }>(() => `/teams/unlinked?prog=${program}`);

	let typed = $state('');
	const teams = $derived(registry.answer === null ? [] : teamRows(registry.answer.teams, registry.answer.schools));
	const school = $derived(registry.answer?.schools.find(({ id }) => id === schoolId) ?? null);
</script>

{#if registry.error !== null && registry.answer === null}
	<LoadFailed title="Equipes permanentes" error={registry.error} onretry={() => registry.again()} />
{:else if schoolId !== null}
	{#if registry.answer === null || (registry.isLoading && schoolId !== 'new' && school === null)}
		<!-- The second case: a school just made, which the list from before does not have. -->
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 400px"></span></div>
	{:else if schoolId !== 'new' && school === null}
		<Notice kind="warn" title="Esta escola não existe"><a href={registryAddress(program, 'escolas')}>Ver as escolas</a></Notice>
	{:else}
		<div class="prose">
			{#key schoolId}<SchoolEditor {program} {school} schools={registry.answer.schools} onchange={() => registry.again()} />{/key}
		</div>
	{/if}
{:else}
	<h1>Equipes permanentes</h1>
	<p class="program">{registry.answer?.program.name ?? ''}</p>
	<nav aria-label="Partes do cadastro">
		{#each VIEWS as { view: one, label } (one)}
			<a href={registryAddress(program, one)} aria-current={view === one ? 'page' : undefined}>{label}</a>
		{/each}
	</nav>
	<div class="tools">
		<input type="search" aria-label="Buscar" placeholder="Buscar nome, escola, cidade{view === 'carros' ? ' ou evento' : ''}" bind:value={typed} autocomplete="off" />
		{#if view === 'equipes'}
			<a class="button" href={teamAddress(program, 'new')}>Nova equipe</a>
		{:else if view === 'escolas'}
			<a class="button" href={schoolAddress(program, 'new')}>Nova escola</a>
		{/if}
	</div>

	{#if registry.answer === null || (view === 'carros' && unlinked.answer === null && unlinked.error === null)}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 400px"></span></div>
	{:else if view === 'equipes'}
		<RegistryTable label="Equipes" columns={TEAM_COLUMNS} rows={search(teams, typed, (team) => team.text)} keyOf={(team) => team.id} empty={teams.length === 0 ? 'Este programa ainda não tem equipes.' : 'Nada com este nome.'}>
			{#snippet cell(team, column)}
				{#if column === 'name'}
					<a href={teamAddress(program, team.id)}>{team.name}</a>{#if !team.active}<small>inativa</small>{/if}
				{:else if column === 'school'}
					{team.school}
				{:else if column === 'city'}
					{team.city}
				{:else if column === 'cars'}
					{team.cars}
				{:else}
					{team.last_year ?? '–'}
				{/if}
			{/snippet}
		</RegistryTable>
	{:else if view === 'escolas'}
		<RegistryTable label="Escolas" columns={SCHOOL_COLUMNS} rows={search(registry.answer.schools, typed, schoolSearchText)} keyOf={(one) => one.id} empty={registry.answer.schools.length === 0 ? 'Ainda não há escolas.' : 'Nada com este nome.'}>
			{#snippet cell(one, column)}
				{#if column === 'name'}
					<a href={schoolAddress(program, one.id)}>{one.name}</a>{#if !one.active}<small>inativa</small>{/if}
				{:else if column === 'initials'}
					{one.initials ?? '–'}
				{:else if column === 'campuses'}
					{citiesOf(one)}
				{:else}
					{teamsOf(one)}
				{/if}
			{/snippet}
		</RegistryTable>
	{:else if unlinked.answer !== null}
		<CarsTable {program} cars={search(unlinked.answer.cars, typed, carSearchText)} {teams} team={null} empty={unlinked.answer.cars.length === 0 ? 'Todos os carros têm equipe.' : 'Nada com este nome.'} />
	{:else if unlinked.error !== null}
		<Notice kind="danger" title="Não foi possível abrir os carros">{unlinked.error.message}</Notice>
		<button type="button" class="button" onclick={() => unlinked.again()}>Tentar de novo</button>
	{/if}
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	.program {
		min-height: 24px;
		color: var(--ink-muted);
	}
	.prose {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	nav {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0;
	}
	nav a {
		display: flex;
		align-items: center;
		min-height: 44px;
		padding: 0 var(--space-4);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		color: var(--ink);
		font: 600 16px/24px var(--font-data);
		text-decoration: none;
	}
	nav a[aria-current] {
		border-color: var(--action);
		background: var(--action);
		color: var(--on-action);
	}
	.tools {
		display: flex;
		gap: var(--space-2);
		min-height: 48px;
		margin-bottom: var(--space-3);
	}
	input {
		flex: 1;
		min-width: 0;
		max-width: 480px;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	.tools .button {
		flex: none;
	}
</style>
