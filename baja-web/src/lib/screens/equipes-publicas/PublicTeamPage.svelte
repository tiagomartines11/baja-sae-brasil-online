<!--
	One permanent team: who it is, and every event it was in, the latest first,
	with a link from each car to its results there. /equipe?id=12

	The cars have the names they had in each event. No placings: they will come
	with the official results (BAJAAPP-160).
-->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import { ApiError, fetchPublicTeam, teamsProblem } from '#lib/api/client.ts';
	import type { PublicTeamAnswer } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { cleanName } from '#lib/screens/resultados/formatting.ts';
	import { carResultsAddress } from '#lib/site/navigation.ts';
	import { cityText } from '../equipes/registry.ts';
	import RegistryTable from '../equipes/RegistryTable.svelte';
	import { carRows, schoolOf, shownLinks, teamIdIn, TEAMS_PATH, type CarRow } from './publicTeams.ts';

	// The first three fit in a phone: two cars of one event differ only in the number.
	const COLUMNS = [
		{ id: 'year', label: 'Ano', width: 76, value: ({ event }: CarRow) => event.year },
		{ id: 'event', label: 'Evento', width: 200, value: ({ event }: CarRow) => cleanName(event.title) },
		{ id: 'car', label: 'Carro', width: 84, numeric: true, value: ({ number }: CarRow) => number },
		{ id: 'name', label: 'Nome no evento', width: 250, value: ({ name }: CarRow) => cleanName(name) },
		{ id: 'place', label: 'Onde e quando', width: 300, value: (row: CarRow) => placeOf(row) }
	];
	const placeOf = ({ event }: CarRow) => [event.location, event.dates].filter((part) => part !== null && part !== '').map((part) => cleanName(part as string)).join(', ');

	let answer = $state.raw<PublicTeamAnswer | null>(null);
	/** Why there is no team to show. "missing": there is none with this id here. */
	let problem = $state<{ missing: boolean; text: string } | null>(null);
	let attempt = $state(0);
	const id = $derived(browser ? teamIdIn(page.url.searchParams) : null);

	$effect(() => {
		void attempt;
		answer = null;
		problem = null;
		if (id === null) {
			problem = { missing: true, text: '' };
			return;
		}
		const cancel = new AbortController();
		fetchPublicTeam(id, cancel.signal)
			.then((team) => (answer = team))
			.catch((cause) => {
				if (!cancel.signal.aborted) problem = { missing: cause instanceof ApiError && cause.httpStatus === 404, text: teamsProblem(cause) };
			});
		return () => cancel.abort();
	});
</script>

<svelte:head><title>{answer?.team.name ?? 'Equipe'} - {site.name}</title></svelte:head>

<p class="up"><a href={TEAMS_PATH}>Todas as equipes</a></p>

<!-- Its room is kept, and everything comes at once: nothing is pushed down. -->
<div class="page">
	{#if answer !== null}
		{@const { team, events } = answer}
		{@const links = shownLinks(team.links)}
		<h1>{team.name}</h1>
		<p class="school">{schoolOf(team)}</p>
		<p class="facts">
			{cityText(team)}{#if team.founded !== null}<span>Fundada em {team.founded}</span>{/if}{#if !team.active}<span>Equipe inativa</span>{/if}
		</p>
		{#if team.text}<p class="text">{team.text}</p>{/if}
		{#if links.length > 0}
			<ul>
				{#each links as { label, address } (label)}
					<li><a class="button" href={address} target="_blank" rel="external nofollow noopener noreferrer">{label}<span class="visually-hidden">, abre em outra aba</span><span aria-hidden="true">&nbsp;↗</span></a></li>
				{/each}
			</ul>
		{/if}

		<h2>Eventos</h2>
		<RegistryTable label="Eventos" columns={COLUMNS} rows={carRows(events)} keyOf={({ event, number }) => `${event.id}/${number}`} empty="Nenhum evento.">
			{#snippet cell(row, column)}
				{#if column === 'year'}
					{row.event.year}
				{:else if column === 'event'}
					<a href={carResultsAddress(row.event.id, row.number)}>{cleanName(row.event.title)}<span class="visually-hidden">, resultados do carro {row.number}</span></a>
				{:else if column === 'car'}
					{row.number}
				{:else if column === 'name'}
					{cleanName(row.name)}
				{:else}
					{placeOf(row) || '–'}
				{/if}
			{/snippet}
		</RegistryTable>
	{:else if problem?.missing}
		<Notice kind="warn" title="Esta equipe não existe">Confira o endereço, ou procure em "Todas as equipes".</Notice>
	{:else if problem !== null}
		<Notice kind="danger" title="Não foi possível abrir a equipe">{problem.text}</Notice>
		<button type="button" class="button again" onclick={() => (attempt += 1)}>Tentar de novo</button>
	{:else}
		<div role="status" aria-label="Carregando">
			<span class="placeholder" style="width: min(300px, 80%); height: 40px"></span>
			<span class="placeholder" style="width: min(420px, 95%); height: 18px; margin: 8px 0"></span>
			<span class="placeholder" style="height: 240px; margin-top: 60px"></span>
		</div>
	{/if}
</div>

<style>
	.up {
		/* As tall as a finger needs. */
		display: flex;
		height: 44px;
		line-height: 44px;
	}
	.up a {
		color: var(--link);
	}
	.page {
		min-height: 480px;
	}
	h1 {
		font: 700 32px/40px var(--font-display);
		overflow-wrap: anywhere;
	}
	.school {
		font: 600 18px/26px var(--font-data);
	}
	.facts {
		color: var(--ink-muted);
	}
	.facts span::before {
		content: ' · ';
	}
	.text {
		max-width: var(--size-prose);
		margin-top: var(--space-3);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	ul {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0 0;
		padding: 0;
		list-style: none;
	}
	h2 {
		margin: var(--space-6) 0 var(--space-1);
		font: 600 22px/28px var(--font-data);
	}
	.again {
		margin-top: var(--space-3);
	}
</style>
