<!--
	For who leads an activity: which of the events it is, and then its demand.
	Their role is only on that activity, so HR's pages are not theirs. They are
	volunteers too, and read "parte do evento", never "rodada".
-->
<script lang="ts">
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import ActivityPeople from './components/ActivityPeople.svelte';
	import DemandScreen from './DemandScreen.svelte';
	import EventDemandScreen from './EventDemandScreen.svelte';
	import GuidanceScreen from './GuidanceScreen.svelte';
	import { type MyDemand } from './demand.ts';
	import { API } from './words.ts';

	type Shown = 'people' | 'demand' | 'groups' | 'event';
	const NAMES: Record<Shown, string> = { people: 'Quem vai trabalhar', demand: 'Demanda', groups: 'Grupo e recado', event: 'O evento inteiro' };
	const shownIn = ({ is_published, has_event }: MyDemand['rounds'][number]): Shown[] => [...(is_published ? ['people' as const] : []), 'demand', 'groups', ...(has_event ? ['event' as const] : [])];

	const screen = loadScreen<MyDemand>(() => `${API}/demand/mine`);
	let chosen = $state<number | null>(null);
	/** Once the result is out, who comes matters more than how many were asked for. */
	let asked = $state<Shown>('people');
	let activity = $state<number | null>(null);
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver as atividades que você lidera.">
	{#snippet children({ rounds }: MyDemand)}
		{@const round = rounds.find(({ id }) => id === chosen) ?? rounds[0]}
		{#if round === undefined}
			<p>Você não lidera nenhuma atividade de um evento que ainda vai acontecer.</p>
		{:else}
			{#if rounds.length > 1}
				<label>
					<span>Parte do evento</span>
					<select class="input" value={round.id} onchange={(event) => (chosen = Number(event.currentTarget.value))}>
						{#each rounds as { id, name, event_name } (id)}<option value={id}>{event_name}: {name}</option>{/each}
					</select>
				</label>
			{:else}
				<p class="which">{round.event_name}: {round.name}</p>
			{/if}
			<p>{dayRange(round.from, round.to)}. Você lidera: {round.activities.map(({ name }) => name).join(', ')}.</p>
			{@const all = shownIn(round)}
			{@const shows = all.includes(asked) ? asked : all[0]}
			{#if all.length > 1}
				<div class="shows" role="group" aria-label="O que ver">
					{#each all as one (one)}<button type="button" class="button" aria-pressed={shows === one} onclick={() => (asked = one)}>{NAMES[one]}</button>{/each}
				</div>
			{/if}
			{#if shows === 'event'}
				{#key round.id}<EventDemandScreen program={round.program} round={round.id} activity={round.activities[0].id} />{/key}
			{:else if shows === 'groups'}
				{#key round.id}<GuidanceScreen program={round.program} round={round.id} activity={round.activities[0].id} />{/key}
			{:else if shows === 'people'}
				{@const led = round.activities.find(({ id }) => id === activity) ?? round.activities[0]}
				{#if round.activities.length > 1}
					<label>
						<span>Atividade</span>
						<select class="input" value={led.id} onchange={(event) => (activity = Number(event.currentTarget.value))}>
							{#each round.activities as { id, name } (id)}<option value={id}>{name}</option>{/each}
						</select>
					</label>
				{/if}
				{#key led.id}<ActivityPeople program={round.program} activity={led.id} />{/key}
			{:else}
				{#key round.id}<DemandScreen program={round.program} round={round.id} activity={round.activities[0].id} />{/key}
			{/if}
		{/if}
	{/snippet}
</LoadedPage>

<style>
	label {
		display: grid;
		max-width: 480px;
		margin-bottom: var(--space-3);
	}
	.shows {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0;
	}
	.shows button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.which {
		font: 600 18px/28px var(--font-data);
	}
</style>
