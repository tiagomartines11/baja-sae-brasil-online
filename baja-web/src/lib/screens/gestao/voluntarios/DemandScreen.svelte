<!--
	How many people a round needs, on which day and for what. One day at a time,
	or all of them side by side. HR and who leads an activity use the same page:
	a leader gets only the lines with an activity of theirs.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import CopyDialog from './components/CopyDialog.svelte';
	import DemandAdd from './components/DemandAdd.svelte';
	import DemandEveryDay from './components/DemandEveryDay.svelte';
	import DemandTable from './components/DemandTable.svelte';
	import LineDialog from './components/LineDialog.svelte';
	import { dayTotal, type Demand, type DemandLine } from './demand.ts';
	import { DemandBoard, demandQuery } from './demandBoard.svelte.ts';
	import { API } from './words.ts';

	let {
		program,
		round,
		activity = null,
		links
	}: {
		program: string;
		round: number;
		/** For who leads one: their permission is only there. */
		activity?: number | null;
		/** HR's other pages about this. */
		links?: Snippet;
	} = $props();

	const EVERY_DAY = 'todos';
	const screen = loadScreen<Demand>(() => `${API}/round/demand${demandQuery(program, activity)}&round=${round}`);
	const board = $derived(screen.data === null ? null : new DemandBoard(screen.data, program, activity));

	let asked = $state<string | null>(null);
	let showsClosed = $state(false);
	/** The lines closed on this visit stay where they were. */
	const wasClosed = $derived(new Set(screen.data?.lines.filter(({ is_closed }) => is_closed).map(({ id }) => id)));
	let marked = $state<number[]>([]);
	let editing = $state.raw<DemandLine | 'new' | null>(null);
	let copying = $state.raw<{ lines: DemandLine[]; what: string } | null>(null);

	function show(tab: string) {
		asked = tab;
		marked = [];
		board?.say('');
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver esta página.">
	{#snippet children(demand: Demand)}
		{#if board !== null}
			{@const tab = asked ?? demand.days[0] ?? null}
			{@const day = tab === EVERY_DAY ? null : tab}
			{@const ofDay = board.rows.filter(({ line }) => line.day === day)}
			{@const rows = ofDay.filter(({ line }) => showsClosed || !line.is_closed || !wasClosed.has(line.id))}
			{@const closed = ofDay.filter(({ line }) => wasClosed.has(line.id)).length}
			{@const chosen = rows.filter(({ line }) => marked.includes(line.id) && !line.is_closed)}
			{@const copiable = rows.filter(({ line, isSaving }) => line.may_change && !line.is_closed && !isSaving)}
			{#if demand.has_approval}
				<Notice kind="warn" title="A seleção já tem aprovação">Mudar a demanda faz a aprovação deixar de valer: será preciso rodar e aprovar de novo.</Notice>
			{:else if demand.published_at !== null}
				<Notice kind="info" title="O resultado já foi publicado">Numa linha que já tem gente, só dá para mudar a nota e pedir mais pessoas.</Notice>
			{:else if demand.kind === 'presenca' && demand.hours === null}
				<Notice kind="warn" title="Faltam as horas de um dia normal">{demand.sees_all ? 'Informe-as nos ajustes. Até lá, cada linha precisa das suas próprias horas.' : 'O RH ainda vai informá-las. Até lá, cada linha precisa das suas próprias horas.'}</Notice>
			{/if}
			{@render links?.()}

			{#if demand.days.length > 0}
				<div class="days" role="group" aria-label="Dia">
					{#each demand.days as one (one)}
						{@const places = board.places(one)}
						{@const isOver = demand.limit !== null && places > demand.limit}
						<button type="button" aria-pressed={tab === one} onclick={() => show(one)}>
							{dayLabel(one)}
							<span class="places" class:over={isOver}>{places}{#if isOver}&nbsp;<span aria-hidden="true">▲</span><span class="visually-hidden">, acima do limite</span>{/if}</span>
						</button>
					{/each}
					<button type="button" aria-pressed={tab === EVERY_DAY} onclick={() => show(EVERY_DAY)}>Todos os dias<span class="places">resumo</span></button>
				</div>
			{/if}

			{#if tab === EVERY_DAY}
				<DemandEveryDay {demand} lines={board.lines} />
			{:else}
				<h2>{dayTotal(board.places(day), day, demand.limit)}</h2>
				{#if !demand.sees_all}<p class="muted">Só as linhas com as atividades que você lidera.</p>{/if}
				{#key tab}<DemandAdd {demand} {board} {day} onmore={() => (editing = 'new')} />{/key}
				<!-- Always as tall: a message moves nothing. -->
				<p class="outcome" class:error={board.isError} role="status">{board.outcome}</p>
				<div class="tools">
					{#if demand.days.length > 1}
						<button
							type="button"
							class="button"
							disabled={copiable.length === 0}
							onclick={() =>
								(copying = chosen.length > 0
									? { lines: chosen.map(({ line }) => line), what: chosen.length === 1 ? 'A linha marcada' : `As ${chosen.length} linhas marcadas` }
									: { lines: copiable.map(({ line }) => line), what: `O dia inteiro (${copiable.length === 1 ? '1 linha' : `${copiable.length} linhas`})` })}
						>
							Copiar para outros dias
						</button>
						<span class="muted">{chosen.length === 0 ? 'Marque algumas, ou copie o dia inteiro.' : chosen.length === 1 ? '1 marcada.' : `${chosen.length} marcadas.`}</span>
					{/if}
					{#if closed > 0}<label class="choice"><input type="checkbox" bind:checked={showsClosed} /> Mostrar as fechadas ({closed})</label>{/if}
				</div>
				<DemandTable {board} {rows} canMark={demand.days.length > 1} bind:marked onedit={(line) => (editing = line)} />
			{/if}

			{#if editing !== null}<LineDialog {demand} {board} {day} line={editing === 'new' ? null : editing} query={demandQuery(program, activity)} onclose={() => (editing = null)} />{/if}
			{#if copying !== null}<CopyDialog {...copying} days={demand.days.filter((one) => one !== day)} {board} onclose={() => (copying = null)} />{/if}
		{/if}
	{/snippet}
</LoadedPage>

<style>
	.days {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0 var(--space-6);
	}
	.days button {
		display: grid;
		min-width: 104px;
		min-height: var(--size-touch);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	.days button:hover {
		border-color: var(--action);
	}
	.days button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
		box-shadow: inset 0 0 0 1px var(--action);
	}
	.places {
		color: var(--ink-muted);
		font-weight: 400;
	}
	.over {
		color: var(--danger);
		font-weight: 600;
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.outcome {
		min-height: 48px;
		padding-top: var(--space-2);
		color: var(--ok);
		font: 600 15px/20px var(--font-data);
	}
	.outcome.error {
		color: var(--danger);
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
		margin-bottom: var(--space-3);
	}
	.tools .choice {
		margin-left: auto;
	}
	@media (max-width: 899px) {
		/* Three lines. */
		.outcome {
			min-height: 68px;
		}
	}
</style>
