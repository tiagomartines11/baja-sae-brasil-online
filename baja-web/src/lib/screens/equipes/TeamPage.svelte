<!-- One permanent team: its cars, event by event, its data and its history. -->
<script lang="ts">
	import type { TeamPageAnswer, TeamRegistry } from '#lib/api/appClient.ts';
	import CarsTable from './CarsTable.svelte';
	import { Loaded } from './loaded.svelte.ts';
	import LoadFailed from './LoadFailed.svelte';
	import { registryAddress } from './place.ts';
	import { actionText, campusesById, cityText, FIELD_NAMES, schoolText, storedText, teamRows, timeText } from './registry.ts';
	import TeamEditor from './TeamEditor.svelte';

	let { program, id }: { program: string; id: number } = $props();

	const page = new Loaded<TeamPageAnswer>(() => `/team?prog=${program}&id=${id}`);
	/** The other teams, to move a car to one of them. */
	const registry = new Loaded<TeamRegistry>(() => `/teams?prog=${program}`);
	const teams = $derived(registry.answer === null ? [] : teamRows(registry.answer.teams, registry.answer.schools));

	/** The cars as when the page opened: one that is moved keeps its row and says where it went. */
	let cars = $state.raw<TeamPageAnswer['cars'] | null>(null);
	$effect(() => {
		if (page.answer !== null) cars ??= page.answer.cars;
	});
	const place = $derived(page.answer === null ? null : (campusesById(page.answer.schools).get(page.answer.team.campus_id) ?? null));
</script>

<p class="back"><a href={registryAddress(program)}>← Equipes permanentes</a></p>
{#if page.error !== null && page.answer === null}
	<LoadFailed title="Equipe" error={page.error} onretry={() => page.again()} />
{:else if page.answer === null}
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 600px"></span></div>
{:else}
	{@const { team, schools, history } = page.answer}
	<h1>{team.name}</h1>
	<p class="help">{place === null ? '' : [schoolText(place), cityText(place.campus), team.active ? '' : 'inativa'].filter(Boolean).join(' · ')}</p>

	<h2>Carros, evento por evento</h2>
	<CarsTable {program} cars={cars ?? []} {teams} team={id} empty="Esta equipe ainda não tem carros." onchange={() => page.again()} />
	<p class="help more">Falta um carro? <a href={registryAddress(program, 'carros')}>Ver os carros sem equipe</a></p>

	<h2>Dados</h2>
	<TeamEditor {program} {team} hasCars={page.answer.cars.length > 0} {schools} onchange={() => page.again()} />

	<h2>Histórico</h2>
	<ol>
		{#each history as line (line.id)}
			<li>
				<span class="help">{timeText(line.at)}</span> <strong>{line.username}</strong> {actionText(line)}
				{#each line.changes as change (change.field)}
					<div>{FIELD_NAMES[change.field]}: {storedText(change.field, change.before, schools)} → <strong>{storedText(change.field, change.after, schools)}</strong></div>
				{/each}
			</li>
		{/each}
	</ol>
{/if}

<style>
	h1 {
		overflow-wrap: anywhere;
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-8) 0 var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	.help {
		color: var(--ink-muted);
	}
	.more {
		margin-top: var(--space-3);
	}
	.back a,
	.more a {
		color: var(--link);
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		font: 500 16px/24px var(--font-data);
	}
</style>
