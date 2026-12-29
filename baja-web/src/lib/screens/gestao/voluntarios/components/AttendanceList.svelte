<!--
	Marks who came, on a phone and standing: the days, and for the chosen one
	everybody by activity, with three big buttons each. Nothing moves when a
	mark is made or saved: every line has its room from the beginning.

	Who only reads (voluntario.read) has the same list with the marks in words.
-->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import { outbox } from '#lib/attendance/outbox.svelte.ts';
	import { clockLabel, longDayLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { AttendanceBoard } from '../attendanceBoard.svelte.ts';
	import { hoursLine, markName, MARKS, restLabel, rowReading, rowStatus, type Row } from '../attendance.ts';
	import DayButtons from './DayButtons.svelte';

	let { board, only = null }: { board: AttendanceBoard; /** Only this activity. Null: all of them. */ only?: number | null } = $props();
	const shown = $derived(only === null ? board.activities : board.activities.filter(({ id }) => id === only));
	const mayMark = $derived(board.activities.some((activity) => activity.mayMark));
	const isOffline = $derived(outbox.status === 'offline');
</script>

{#if board.dayButtons.length > 0}<DayButtons days={board.dayButtons} chosen={board.day} onchoose={(day) => void board.open(day)} />{/if}
{#if board.error !== null}
	<Notice kind="danger" title="Não foi possível abrir este dia">{board.error.message}</Notice>
	<p class="again"><button type="button" class="button" onclick={() => void board.open(board.day)}>Tentar de novo</button></p>
{:else if board.current === null || board.day === null}
	<div class="loading" role="status" aria-label="Carregando">
		{#each [56, 128, 128, 128] as height, i (i)}<span class="placeholder" style="height: {height}px"></span>{/each}
	</div>
{:else}
	<!-- Another day, or a newer list, is another list: nothing slides. -->
	{#key `${board.day} ${board.readings}`}
		<div class="day" class:is-loading={board.isLoading} inert={board.isLoading}>
			<h2>{longDayLabel(board.day)}</h2>
			<p class="which" role="status">
				{#if board.isFuture}A presença é marcada no próprio dia, ou depois.
				{:else if board.isOld}Sem conexão: esta é a lista das {clockLabel(board.current.time)}.{#if mayMark}&nbsp;Você pode marcar.{/if}
				{:else}Alguém trabalhou aqui e não está na lista? Avise o RH.{/if}
			</p>
			{#each shown as activity (activity.id)}
				<section aria-labelledby="activity-{activity.id}">
					<h3 id="activity-{activity.id}">{activity.name}</h3>
					{#if activity.mayMark && !board.isFuture}
						<div class="everybody">
							<button type="button" class="button" disabled={activity.count.unmarked === 0} onclick={() => board.markRest(activity)}>{restLabel(activity.count.unmarked)}</button>
							{#if board.undoable?.activity === activity.id}<button type="button" class="button quiet" onclick={() => board.undo()}>Desfazer</button>{/if}
						</div>
					{/if}
					<ul>
						{#each activity.rows as row (row.person.id)}
							<li>
								<div class="who">
									<div>
										<strong id="who-{activity.id}-{row.person.id}">{row.person.name}</strong>
										<span class="line">{row.person.has_left ? 'O RH já tirou desta atividade' : hoursLine(row.person)}</span>
									</div>
									{#if activity.mayMark && !board.isFuture}<button type="button" class="as-link clear" class:is-hidden={row.mark === null || row.state === 'choose'} aria-label="Tirar a marca de {row.person.name}" onclick={() => board.mark(row, null)}>Tirar marca</button>{/if}
								</div>
								{#if !activity.mayMark}{#if !board.isFuture}<span class="line read {row.mark ?? ''}">{rowReading(row)}</span>{/if}
								{:else if !board.isFuture}<span class="line status {row.state}">{rowStatus(row, isOffline)}</span>{@render choices(row, activity.id)}{/if}
							</li>
						{/each}
					</ul>
				</section>
			{:else}
				<p>Ninguém trabalha neste dia.</p>
			{/each}
		</div>
	{/key}
{/if}

{#snippet choices(row: Row, activity: number)}
	<div class="choices" class:two={row.state === 'choose'} role="group" aria-labelledby="who-{activity}-{row.person.id}">
		{#if row.state === 'choose'}
			<button type="button" onclick={() => outbox.choose(row.place, false)}>{markName(row.theirs?.mark ?? null)}<small>{row.theirs?.by == null ? 'a que está salva' : `de ${row.theirs.by}`}</small></button>
			<button type="button" onclick={() => outbox.choose(row.place, true)}>{markName(row.waiting?.mark ?? null)}<small>a sua</small></button>
		{:else}
			{#each MARKS as { mark, name } (mark)}<button type="button" class={mark} aria-pressed={row.mark === mark} onclick={() => board.mark(row, mark)}>{name}</button>{/each}
		{/if}
	</div>
{/snippet}

<style>
	.loading {
		display: grid;
		gap: var(--space-3);
		max-width: 640px;
	}
	.again {
		margin-top: var(--space-4);
	}
	.day {
		max-width: 640px;
	}
	.is-loading {
		opacity: 0.6;
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	/* The first letter only: "Quinta-feira, 18 de março". */
	h2::first-letter {
		text-transform: uppercase;
	}
	.which {
		min-height: 48px;
		color: var(--ink-muted);
		line-height: 24px;
	}
	section {
		margin-top: var(--space-4);
	}
	h3 {
		margin: 0;
		font: 600 18px/28px var(--font-data);
	}
	/* Room for two lines: the number in it changes. */
	.everybody {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 68px;
		margin: var(--space-1) 0;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
		/* The bar at the end of the screen covers what is behind it. */
		scroll-margin-bottom: 96px;
	}
	.who {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
	}
	.who > div {
		min-width: 0;
	}
	strong {
		font: 600 17px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.line {
		display: block;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.status {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.read.came {
		color: var(--ok);
	}
	.read.part {
		color: var(--warn);
	}
	.read.absent {
		color: var(--danger);
	}
	.phone,
	.choose,
	.refused {
		color: var(--warn);
	}
	.saved {
		color: var(--ok);
	}
	.clear {
		flex: none;
		font-size: 15px;
	}
	.is-hidden {
		visibility: hidden;
	}
	.choices {
		display: grid;
		grid-template-columns: repeat(3, 1fr);
		gap: var(--space-2);
		margin-top: var(--space-2);
	}
	.two {
		grid-template-columns: repeat(2, 1fr);
	}
	.choices button {
		position: relative;
		display: grid;
		align-content: center;
		height: 52px;
		min-width: 0;
		padding: 0 var(--space-1);
		overflow: hidden;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		cursor: pointer;
		/* A quick second touch is not a zoom. */
		touch-action: manipulation;
	}
	small {
		overflow: hidden;
		color: var(--ink-muted);
		font: 400 14px/18px var(--font-data);
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	/* Not only a colour: the edge is thicker, and there is a tick in the corner. */
	.choices button[aria-pressed='true'] {
		box-shadow: inset 0 0 0 2px currentColor;
	}
	.choices button[aria-pressed='true']::before {
		position: absolute;
		top: 1px;
		right: 5px;
		content: '✓';
		content: '✓' / '';
		font-size: 14px;
		line-height: 16px;
	}
	.came[aria-pressed='true'] {
		background: var(--ok-soft);
		color: var(--ok);
	}
	.part[aria-pressed='true'] {
		background: var(--warn-soft);
		color: var(--warn);
	}
	.absent[aria-pressed='true'] {
		background: var(--danger-soft);
		color: var(--danger);
	}
</style>
