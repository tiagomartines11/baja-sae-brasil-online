<!--
	"Quem vai trabalhar", for who leads an activity: one day at a time, each of
	their activities with its people and "4 de 5". From here they move somebody to
	another of their activities (components/LedChangeDialog.svelte).

	Used standing, on a phone: everything of the round is in one answer, so
	another day asks the server for nothing. The page never changes by itself: only
	after a change, whose answer has the new page, and with "Atualizar".
-->
<script lang="ts">
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { clockLabel } from '#lib/screens/voluntarios/dates.ts';
	import { hoursOf, whichDay } from './allocation.ts';
	import DayButtons from './components/DayButtons.svelte';
	import LedChangeDialog from './components/LedChangeDialog.svelte';
	import { demandQuery } from './demandBoard.svelte.ts';
	import { countText, nameOf, openingDay, peopleOn, type LedActivity, type LedAllocation, type LedDay, type LedPerson } from './ledAllocation.ts';
	import { API, PART_STATE } from './words.ts';

	let { program, round, activity }: { program: string; round: number; activity: number } = $props();
	const screen = loadScreen<LedAllocation>(() => `${API}/round/led${demandQuery(program, activity)}&round=${round}`);
	/** The day they pressed. Until then, the one the page opens on. */
	let pressed = $state<string | null>(null);
	let moving = $state.raw<{ day: LedDay; person: LedPerson } | null>(null);
	let outcome = $state('');
	const readAt = $derived(screen.data === null ? '' : clockLabel(new Date().toISOString()));

	/** What a change did is drawn at once, with the touch that closes the window. Asking for it then would move the list a moment later. */
	function closed(text: string, saved: LedAllocation | null, mustRead: boolean) {
		moving = null;
		if (text !== '') outcome = text;
		if (saved !== null) [screen.data, screen.error] = [saved, null];
		if (mustRead) screen.reload();
	}
</script>

<LoadedPage {screen} visitorText="">
	{#snippet children(board: LedAllocation)}
		{@const day = board.days.find((one) => one.day === pressed) ?? openingDay(board)}
		<p>{board.why_not ?? 'Você pode mudar as pessoas de lugar entre as suas atividades. Vale na hora, e o RH vê.'}</p>
		<p class="muted">O telefone aparece quando a pessoa confirma que vai.</p>
		<p class="read"><span role="status">{screen.error === null ? `Lista das ${readAt}` : 'Não foi possível atualizar. Tente de novo.'}</span><button type="button" class="button" onclick={() => screen.reload()}>Atualizar</button></p>
		<p class="outcome" role="status">{outcome}</p>
		{#if day === null}
			<p>Ninguém ainda.</p>
		{:else}
			{#if board.days.length > 1}
				<DayButtons days={board.days.map((one) => ({ value: one.day ?? '', name: `${whichDay(one.day)}${one.day === board.today ? ' · hoje' : ''}`, text: peopleOn(one) }))} chosen={day.day ?? ''} onchoose={(value) => (pressed = value)} />
			{/if}
			{#key day.day}{#each day.activities as one (one.id)}{@render activityOf(board, day, one)}{/each}{/key}
		{/if}
	{/snippet}
</LoadedPage>

{#snippet activityOf(board: LedAllocation, day: LedDay, one: LedActivity)}
	<section>
		<h2><span>{nameOf(board, one.id)}</span><span class="count">{countText(one)}</span></h2>
		<ul>
			{#each one.people as person (person.person)}
				<li>
					<div class="who">
						<strong>{person.name}</strong>{#if person.nickname !== null}&nbsp;<span class="muted">({person.nickname})</span>{/if}
						<span class="muted line">{[person.role ?? 'Sem cargo', person.state === 'selecionado' ? 'Ainda não confirmou' : PART_STATE[person.state as keyof typeof PART_STATE], hoursOf(person)].filter((part) => part !== '').join('. ')}</span>
						{#if person.phone !== null}<span class="line">{person.phone}</span>
						{:else if person.state !== 'selecionado'}<span class="muted line">Sem telefone no cadastro</span>{/if}
						{#if board.why_not === null && person.why_not !== null}<span class="muted line">{person.why_not}</span>{/if}
					</div>
					<div class="actions">
						<WhatsAppButton phone={person.phone} name={person.name} />
						{#if board.why_not === null && person.why_not === null}
							<button type="button" class="button" onclick={() => (moving = { day, person })}>Mudar de lugar<span class="visually-hidden">: {person.name}</span></button>
						{/if}
					</div>
				</li>
			{:else}<li class="muted">Ninguém neste dia.</li>{/each}
		</ul>
	</section>
{/snippet}

{#if moving !== null && screen.data !== null}
	<LedChangeDialog {program} {activity} board={screen.data} day={moving.day} person={moving.person} onclose={closed} />
{/if}

<style>
	section {
		max-width: 760px;
		padding: var(--space-3) 0 var(--space-6);
		border-top: 1px solid var(--line-strong);
	}
	h2 {
		display: flex;
		flex-wrap: wrap;
		align-items: baseline;
		justify-content: space-between;
		gap: 0 var(--space-4);
		font: 600 18px/28px var(--font-data);
	}
	.count {
		color: var(--ink-muted);
		font-size: 16px;
		font-variant-numeric: tabular-nums;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.who {
		flex: 1 1 260px;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.line {
		display: block;
	}
	.muted {
		color: var(--ink-muted);
	}
	.actions,
	.read {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-3);
	}
	.read {
		color: var(--ink-muted);
		font-size: 15px;
	}
	/* Always there, so that nothing moves when it says something. */
	.outcome {
		min-height: 24px;
	}
</style>
