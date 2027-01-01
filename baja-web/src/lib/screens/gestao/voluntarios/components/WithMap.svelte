<!--
	For Mapa, Dia and Pessoas, which draw the same answer in three ways: loads it,
	opens the card of a person and the window where HR changes something, and
	shows afterwards how it is now.

	BEFORE THE RESULT IS PUBLISHED there is only what the selection proposes, to
	read. The page says so at the top, and nobody is moved from here.
-->
<script lang="ts" module>
	import type { Start } from './ChangeDialog.svelte';

	/** What a page can ask for. */
	export interface Actions {
		/** HR, and the result is out. */
		mayChange: boolean;
		/** The window where something is changed. */
		open: (start: Start) => void;
		/** The card of somebody. */
		show: (person: { id: number; name: string }) => void;
		refresh: () => Promise<void>;
		/** What just happened: "Mudança salva: Ana. Ninguém foi avisado." */
		outcome: string;
	}
</script>

<script lang="ts">
	import type { Snippet } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { openingDay, type Allocation, type AllocationPage } from '../allocation.ts';
	import type { AllocationMap } from '../map.ts';
	import { roundAddress } from '../rounds.ts';
	import { API, type ManagedProgram } from '../words.ts';
	import AllocationFrame from './AllocationFrame.svelte';
	import ChangeDialog from './ChangeDialog.svelte';
	import IncludeDialog from './IncludeDialog.svelte';
	import PersonSummary from './PersonSummary.svelte';

	let { program, round, here, opens = 0, dayOf = openingDay, isShort = false, tools, onchanged, children }: {
		program: ManagedProgram;
		round: number;
		here: AllocationPage;
		/** The candidacy whose window is open from the beginning. */
		opens?: number;
		/** The day on the screen: where the window of a person begins. */
		dayOf?: (board: Allocation) => string | null;
		/** On a phone: less above the page, and "Atualizar" in the line that says what just happened. The page draws none. */
		isShort?: boolean;
		/** Above the line that says what just happened. */
		tools?: Snippet<[AllocationMap, Actions]>;
		/** Somebody's place is another now. */
		onchanged?: () => void;
		children: Snippet<[AllocationMap, Actions]>;
	} = $props();
	const address = $derived(`${API}/round/allocation/map?prog=${program.id}&round=${round}`);
	const screen = loadScreen<AllocationMap>(() => address);

	let changing = $state.raw<Start | null>(null);
	let reading = $state.raw<{ id: number; name: string } | null>(null);
	let outcome = $state('');
	let status = $state<HTMLElement>();
	/** Each time HR asks how it is now, the list is drawn anew: it is another list. */
	let readings = $state(0);

	const mayChange = $derived(program.may_prepare && screen.data?.source === 'allocation');
	/** Before that nobody said that they come, and nobody was included. */
	const mayReadPlaces = $derived(screen.data?.source === 'allocation');
	const actions = $derived<Actions>({ mayChange, open: (start) => (changing = start), show: (person) => (reading = person), refresh, outcome });
	const personOnBoard = (id: number) => screen.data?.board.people.find((one) => one.id === id);
	const startDay = () => (screen.data === null ? null : dayOf(screen.data.board));

	// svelte-ignore state_referenced_locally (only at the beginning)
	let toOpen = opens;
	$effect(() => {
		const person = screen.data?.board.people.find(({ id }) => id === toOpen);
		if (person === undefined) return;
		toOpen = 0;
		if (mayChange) changing = { person, day: startDay() };
		else reading = person;
	});

	/** From the card to the window where they are moved. */
	function move() {
		const person = reading === null ? undefined : personOnBoard(reading.id);
		reading = null;
		if (person !== undefined) changing = { person, day: startDay() };
	}
	async function closed(saved: Allocation | null, what: string, isOld: boolean) {
		changing = null;
		outcome = what;
		if (saved === null && !isOld) return;
		if (saved === null) await refresh();
		else if (screen.data !== null) screen.data = { ...screen.data, board: saved };
		onchanged?.();
		// The name that was pressed may be somewhere else now: the keyboard goes on from what happened. The page stays where it was.
		status?.focus({ preventScroll: true });
	}
	async function refresh() {
		try {
			screen.data = await session.get<AllocationMap>(address);
			readings++;
			outcome = 'A lista está como agora.';
		} catch (cause) {
			outcome = cause instanceof ApiError ? cause.message : 'Não foi possível atualizar. Tente de novo.';
		}
	}
</script>

{#snippet proposal()}
	<span><strong>Proposta da seleção, ainda não publicada.</strong></span>
	<a href={roundAddress(program.id, round, 'resultado')}>Seleção</a>
{/snippet}

<AllocationFrame program={program.id} mayPrepare={program.may_prepare} {round} {here} {isShort} counts={screen.data?.source === 'allocation' ? screen.data.board : null} note={screen.data === null || screen.data.source === 'allocation' ? undefined : screen.data.source === 'proposal' ? proposal : never}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(map: AllocationMap)}
			{#if map.source === 'none'}
				<Notice title="Ainda não há o que mostrar">O mapa aparece depois que a <a href={roundAddress(program.id, round, 'resultado')}>seleção</a> rodar.</Notice>
			{:else}
				{#if map.proposal !== null}
					<p class="proposal">Rodou{map.proposal.at === null ? '' : ` em ${momentLabel(map.proposal.at)}`}{map.proposal.by === null ? '' : `, por ${map.proposal.by}`}{map.proposal.is_approved ? ', e está aprovada' : ''}. Ninguém tem estes lugares ainda, e ninguém foi avisado. As decisões mudam na página da seleção.</p>
				{/if}
				{@render tools?.(map, actions)}
				<div class="after">
					<p class="outcome" role="status" tabindex="-1" bind:this={status}>{outcome}</p>
					{#if isShort}<button type="button" class="button" onclick={refresh}>Atualizar</button>{/if}
				</div>
				{#key readings}{@render inside(map)}{/key}
			{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#snippet never()}<span>A seleção ainda não rodou.</span>{/snippet}
{#snippet inside(map: AllocationMap)}{@render children(map, actions)}{/snippet}

{#if changing !== null && screen.data !== null}
	{#key changing}
		{#if 'include' in changing}
			<IncludeDialog program={program.id} {round} board={screen.data.board} line={changing.include} onclose={closed} />
		{:else}
			<ChangeDialog program={program.id} {round} board={screen.data.board} start={changing} onstart={(start) => (changing = start)} onclose={closed} />
		{/if}
	{/key}
{/if}
{#if reading !== null}
	{#key reading.id}<PersonSummary program={program.id} {round} person={reading} onBoard={mayReadPlaces ? personOnBoard(reading.id) : undefined} onmove={mayChange && personOnBoard(reading.id) !== undefined ? move : undefined} onclose={() => (reading = null)} />{/key}
{/if}

<style>
	.proposal {
		max-width: var(--size-prose);
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
	}
	.after {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
	}
	.outcome {
		display: flex;
		align-items: center;
		min-height: 52px;
		color: var(--ok);
	}
	.outcome:focus {
		outline: none;
	}
	a {
		color: var(--link);
	}
</style>
