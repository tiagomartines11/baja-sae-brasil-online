<!--
	For a page that shows who works where: loads the board, opens the window
	where HR changes something, and shows afterwards how it is now. For who only
	reads, the window says who somebody is and where they work.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { openingDay, type Allocation, type AllocationPage, type Counts } from '../allocation.ts';
	import { roundAddress } from '../rounds.ts';
	import { API } from '../words.ts';
	import AllocatedPersonDialog from './AllocatedPersonDialog.svelte';
	import AllocationFrame from './AllocationFrame.svelte';
	import ChangeDialog, { type Start } from './ChangeDialog.svelte';
	import IncludeDialog from './IncludeDialog.svelte';

	let { program, mayPrepare = true, round, here, opens = 0, tools, onchanged, children }: {
		program: string;
		/** False: only to read. */
		mayPrepare?: boolean;
		round: number;
		here: AllocationPage;
		/** Above the line that says what just happened. */
		tools?: Snippet<[Allocation, () => Promise<void>]>;
		/** The candidacy whose window is open from the beginning. */
		opens?: number;
		/** HR closed the window, and somebody's place is another now. */
		onchanged?: () => void;
		children: Snippet<[Allocation, (start: Start) => void, (counts: Counts) => void]>;
	} = $props();
	const address = $derived(`${API}/round/allocation?prog=${program}&round=${round}`);
	const screen = loadScreen<Allocation>(() => address);

	let changing = $state.raw<Start | null>(null);
	let outcome = $state('');
	let status = $state<HTMLElement>();
	/** Each time HR asks how it is now, the list is drawn anew: it is another list. */
	let readings = $state(0);

	// svelte-ignore state_referenced_locally (only at the beginning)
	let toOpen = opens;
	$effect(() => {
		const person = screen.data?.people.find(({ id }) => id === toOpen);
		if (person === undefined) return;
		toOpen = 0;
		changing = { person, day: screen.data === null ? null : openingDay(screen.data) };
	});

	async function closed(saved: Allocation | null, what: string, isOld: boolean) {
		changing = null;
		outcome = what;
		if (saved === null && !isOld) return;
		if (saved === null) await refresh();
		else screen.data = saved;
		onchanged?.();
		// The name that was pressed may be somewhere else now: the keyboard goes on from what happened.
		status?.focus();
	}
	async function refresh() {
		try {
			screen.data = await session.get<Allocation>(address);
			readings++;
			outcome = 'A lista está como agora.';
		} catch (cause) {
			outcome = cause instanceof ApiError ? cause.message : 'Não foi possível atualizar. Tente de novo.';
		}
	}
</script>

<AllocationFrame {program} {mayPrepare} {round} {here} counts={screen.data}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(board: Allocation)}
			{#if board.published_at === null}
				<Notice title="O resultado ainda não saiu">A alocação começa depois da <a href={roundAddress(program, round, 'publicar')}>publicação</a>.</Notice>
			{:else}
				{@render tools?.(board, refresh)}
				<p class="outcome" role="status" tabindex="-1" bind:this={status}>{outcome}</p>
				{#key readings}{@render inside(board)}{/key}
			{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#snippet inside(board: Allocation)}{@render children(board, (start) => (changing = start), (counts) => screen.data !== null && (screen.data = { ...screen.data, untold: counts.untold, told: counts.told }))}{/snippet}

{#if changing !== null && screen.data !== null}
	{#key changing}
		{#if !mayPrepare}
			{#if 'person' in changing}<AllocatedPersonDialog board={screen.data} person={changing.person} onclose={() => (changing = null)} />{/if}
		{:else if 'include' in changing}
			<IncludeDialog {program} {round} board={screen.data} line={changing.include} onclose={closed} />
		{:else}
			<ChangeDialog {program} {round} board={screen.data} start={changing} onstart={(start) => (changing = start)} onclose={closed} />
		{/if}
	{/key}
{/if}

<style>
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
