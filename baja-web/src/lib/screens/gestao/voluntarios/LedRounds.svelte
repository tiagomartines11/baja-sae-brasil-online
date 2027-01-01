<!--
	For who leads an activity: which of the events it is, and then its demand,
	its people and, from the first day on, who came. Two days after the event
	only the last one is left.
	Their role is only on that activity, so HR's pages are not theirs. They are
	volunteers too, and read "parte do evento", never "rodada".

	The e-mail about changes opens it at ?rodada=12&ver=mudancas.
-->
<script lang="ts">
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import { ledRounds, type AttendanceRounds, type Led } from './attendance.ts';
	import DemandScreen from './DemandScreen.svelte';
	import EventDemandScreen from './EventDemandScreen.svelte';
	import GuidanceScreen from './GuidanceScreen.svelte';
	import LedAttendance from './LedAttendance.svelte';
	import LedChanges from './LedChanges.svelte';
	import LedPeople from './LedPeople.svelte';
	import { type MyDemand } from './demand.ts';
	import { API } from './words.ts';

	type Shown = 'attendance' | 'people' | 'changes' | 'demand' | 'groups' | 'event';
	const NAMES: Record<Shown, string> = { attendance: 'Presença', people: 'Quem vai trabalhar', changes: 'Mudanças', demand: 'Demanda', groups: 'Grupo e recado', event: 'O evento inteiro' };
	const shownIn = ({ mine, canMark }: Led): Shown[] => [
		...(canMark ? ['attendance' as const] : []),
		...(mine === null ? [] : [...(mine.is_published ? ['people' as const, 'changes' as const] : []), 'demand' as const, 'groups' as const, ...(mine.has_event ? ['event' as const] : [])])
	];

	const screen = loadScreen<MyDemand>(() => `${API}/demand/mine`);
	const marking = loadScreen<AttendanceRounds>(() => `${API}/attendance`);
	const inAddress = (name: string) => (browser ? page.url.searchParams.get(name) : null);
	let chosen = $state<number | null>(inAddress('rodada') === null ? null : Number(inAddress('rodada')));
	/** Until they choose, the first one: during the event who came, and before it who comes. */
	let asked = $state<Shown | null>(inAddress('ver') === 'mudancas' ? 'changes' : null);
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver as atividades que você lidera.">
	{#snippet children(demand: MyDemand)}
		<LoadedPage screen={marking} visitorText="">
			{#snippet children(attendance: AttendanceRounds)}{@render led(ledRounds(demand, attendance))}{/snippet}
		</LoadedPage>
	{/snippet}
</LoadedPage>

{#snippet led(rounds: Led[])}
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
		{@const { mine } = round}
		<p>{dayRange(round.from, round.to)}.{#if mine !== null}&nbsp;Você lidera: {mine.activities.map(({ name }) => name).join(', ')}.{/if}</p>
		{@const all = shownIn(round)}
		{@const shows = asked !== null && all.includes(asked) ? asked : all[0]}
		{#if all.length > 1}
			<div class="shows" role="group" aria-label="O que ver">
				{#each all as one (one)}<button type="button" class="button" aria-pressed={shows === one} onclick={() => (asked = one)}>{NAMES[one]}</button>{/each}
			</div>
		{/if}
		{#if shows === 'attendance'}
			{#key round.id}<LedAttendance round={round.id} until={round.until} />{/key}
		{:else if mine === null}
			<!-- Nothing else is left after the event. -->
		{:else if shows === 'event'}
			{#key mine.id}<EventDemandScreen program={mine.program} round={mine.id} activity={mine.activities[0].id} />{/key}
		{:else if shows === 'groups'}
			{#key mine.id}<GuidanceScreen program={mine.program} round={mine.id} activity={mine.activities[0].id} />{/key}
		{:else if shows === 'changes'}
			{#key mine.id}<LedChanges program={mine.program} round={mine.id} activity={mine.activities[0].id} />{/key}
		{:else if shows === 'people'}
			{#key mine.id}<LedPeople program={mine.program} round={mine.id} activity={mine.activities[0].id} />{/key}
		{:else}
			{#key mine.id}<DemandScreen program={mine.program} round={mine.id} activity={mine.activities[0].id} />{/key}
		{/if}
	{/if}
{/snippet}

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
