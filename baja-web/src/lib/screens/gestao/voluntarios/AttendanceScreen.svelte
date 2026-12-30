<!--
	Who came, for HR: which activities nobody checked yet on each day, who did
	not come, and who came for part of the day. Opening an activity marks and
	corrects, with the same list a leader has.
-->
<script lang="ts">
	import { pushState } from '$app/navigation';
	import { page } from '$app/state';
	import { outbox } from '#lib/attendance/outbox.svelte.ts';
	import { Sorting } from '#lib/components/sorting.svelte.ts';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { longDayLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { Allocation } from './allocation.ts';
	import { COLUMNS, countOf, hoursLine, sortActivities, type Row } from './attendance.ts';
	import { AttendanceBoard } from './attendanceBoard.svelte.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import AttendanceBar from './components/AttendanceBar.svelte';
	import AttendanceList from './components/AttendanceList.svelte';
	import DayButtons from './components/DayButtons.svelte';
	import SortHeader from './components/SortHeader.svelte';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const allocation = loadScreen<Allocation>(() => `${API}/round/allocation?prog=${program.id}&round=${round.id}`);
	// svelte-ignore state_referenced_locally (another round is another component)
	const board = new AttendanceBoard(round.id);
	const sorting = new Sorting();
	/** The activity whose list is open: a step in the browser's history, so its "back" comes back here. 0: all of them. */
	const open = $derived(page.state.attendance);
	const isPublished = $derived(allocation.data !== null && allocation.data.published_at !== null);
	const rows = $derived(board.activities.flatMap((activity) => activity.rows.map((row) => ({ activity: activity.name, row }))));
	const total = $derived(countOf(rows.map(({ row }) => row)));
	const mayMark = $derived(board.activities.some((activity) => activity.mayMark));
	const checked = $derived(board.activities.filter(({ count }) => count.unmarked === 0).length);

	let hasAsked = false;
	$effect(() => {
		if (!isPublished || hasAsked) return;
		hasAsked = true;
		void board.open(null);
	});
	const having = (mark: Row['mark']) => rows.filter(({ row }) => row.mark === mark);
</script>

<AllocationFrame program={program.id} mayPrepare={program.may_prepare} round={round.id} here="presenca" counts={allocation.data}>
	<LoadedPage screen={allocation} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#if !isPublished}
			<Notice title="O resultado ainda não saiu">A presença é marcada durante o evento, depois da <a href={roundAddress(program.id, round.id, 'publicar')}>publicação</a>.</Notice>
		{:else if open !== undefined}
			<p><button type="button" class="as-link" onclick={() => history.back()}>Voltar ao resumo do dia</button></p>
			<AttendanceList {board} only={open === 0 ? null : open} />
			{#if mayMark || outbox.list.length > 0}<AttendanceBar {board} />{/if}
		{:else if board.current === null || board.error !== null}
			<AttendanceList {board} />
		{:else}
			<p>Quem marca é a liderança de cada atividade, no celular, até dois dias depois do evento. O RH marca e corrige qualquer uma, também depois.</p>
			<DayButtons days={board.dayButtons} chosen={board.day} onchoose={(day) => void board.open(day)} />
			{#key `${board.day} ${board.readings}`}
				<div class:is-loading={board.isLoading}>
					<h2>{longDayLabel(board.day ?? '')}</h2>
					<p class="muted">{#if board.isFuture}Este dia ainda não chegou.{:else}{checked} de {board.activities.length} atividades conferidas.{/if}</p>
					{#if board.activities.length === 0}<p>Ninguém trabalha neste dia.</p>{:else}
						<p class="all"><button type="button" class="button" onclick={() => pushState('', { attendance: 0 })}>Abrir a lista do dia</button></p>
						<div class="table">
							<table>
								<thead><tr><SortHeader list={sorting} code="name" label="Atividade" />{#each COLUMNS as { code, label } (code)}<SortHeader list={sorting} {code} {label} isNumeric />{/each}</tr></thead>
								<tbody>
									{#each sortActivities(board.activities, sorting.sort) as { id, name, count } (id)}
										<tr>
											<th scope="row"><button type="button" class="as-link" onclick={() => pushState('', { attendance: id })}>{name}</button></th>
											{#each COLUMNS as { code } (code)}<td class:missing={code === 'unmarked' && count[code] > 0 && !board.isFuture}>{count[code]}</td>{/each}
										</tr>
									{/each}
								</tbody>
								<tfoot><tr><th scope="row">Todas as atividades</th>{#each COLUMNS as { code } (code)}<td>{total[code]}</td>{/each}</tr></tfoot>
							</table>
						</div>
						<p class="muted note">Quem está em duas atividades no mesmo dia conta nas duas.</p>
						{#if !board.isFuture}
							{@render people('Quem não veio', 'absent', 'Ninguém foi marcado assim neste dia.')}
							{@render people('Quem veio só parte do dia', 'part', 'Ninguém foi marcado assim neste dia.')}
						{/if}
					{/if}
				</div>
			{/key}
			<!-- Nobody marks here. Only what was marked before and is not saved yet. -->
			{#if outbox.list.length > 0}<AttendanceBar {board} />{/if}
		{/if}
	</LoadedPage>
</AllocationFrame>

{#snippet people(title: string, mark: Row['mark'], nobody: string)}
	<section aria-label={title}>
		<h3>{title}</h3>
		<ul>
			{#each having(mark) as { activity, row } (`${row.place.activity} ${row.person.id}`)}
				<li><strong>{row.person.name}</strong><span class="muted">{activity}{mark === 'part' && row.person.hours.length > 0 ? `. Na alocação: ${hoursLine(row.person)}` : ''}</span></li>
			{:else}<li class="muted">{nobody}</li>{/each}
		</ul>
	</section>
{/snippet}

<style>
	a {
		color: var(--link);
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	h2::first-letter {
		text-transform: uppercase;
	}
	h3 {
		margin: 0;
		font: 600 18px/28px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.is-loading {
		opacity: 0.6;
	}
	.all {
		margin: var(--space-3) 0;
	}
	/* On a phone the table is wider than the screen, and scrolls by itself. */
	.table {
		max-width: 860px;
		overflow-x: auto;
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	tbody th,
	tfoot th {
		min-width: 150px;
		padding: 0 var(--space-2);
		font-weight: 400;
		text-align: left;
	}
	td {
		padding: var(--space-2);
		font-variant-numeric: tabular-nums;
		text-align: right;
	}
	tbody tr > * {
		border-bottom: 1px solid var(--line);
	}
	tfoot tr > * {
		height: 48px;
		border-top: 1px solid var(--line-strong);
		font-weight: 600;
	}
	.note {
		margin-top: var(--space-3);
	}
	.missing {
		color: var(--warn);
		font-weight: 600;
	}
	section {
		max-width: 640px;
		margin-top: var(--space-6);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
</style>
