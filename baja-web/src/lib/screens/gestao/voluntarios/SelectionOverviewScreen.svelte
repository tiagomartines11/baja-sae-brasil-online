<!--
	"Seleção em números": what the last run did, to read. It answers what HR is
	asked in meetings: how many got in, which days fill up, what people wanted and
	what is needed, why others stayed out, and what the last run changed.

	Deciding about people is on the page of the selection (SelectionScreen.svelte).
-->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { whichDay } from './allocation.ts';
	import AllocationFrame from './components/AllocationFrame.svelte';
	import AreaName from './components/AreaName.svelte';
	import PersonSummary from './components/PersonSummary.svelte';
	import SortHeader from './components/SortHeader.svelte';
	import { colourOf } from './map.ts';
	import { areaValue, dayBars, isWantedLess, missingSince, ranWords, reasonGroups, totalsOf, type RunOverview, type SelectionOverview } from './overview.ts';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<SelectionOverview>(() => `${API}/round/selection/overview?prog=${program.id}&round=${round.id}`);
	const order = new Sorting();
	/** How many names are on the page before HR asks for the others. */
	const FEW = 8;
	let reading = $state.raw<{ id: number; name: string } | null>(null);
	const isPublished = $derived(screen.data !== null && screen.data.published_at !== null);
</script>

{#snippet note()}
	{#if screen.data?.run === null}<span>A seleção ainda não rodou.</span>
	{:else if isPublished}<span>Como a seleção terminou.</span>
	{:else}<span><strong>Proposta da seleção, ainda não publicada.</strong></span>{/if}
	<a href={roundAddress(program.id, round.id, 'resultado')}>{isPublished ? 'Ver pessoa por pessoa' : 'Conferir e decidir'}</a>
{/snippet}

<AllocationFrame program={program.id} mayPrepare={program.may_prepare} round={round.id} here="panorama" counts={null} note={screen.data === null ? undefined : note} isCalm={isPublished}>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children({ run }: SelectionOverview)}
			{#if run === null}
				<Notice title="Ainda não há números">Eles aparecem depois que a <a href={roundAddress(program.id, round.id, 'resultado')}>seleção</a> rodar.</Notice>
			{:else}
				<p class="ran">{ranWords(run)} A demanda e as pessoas são as daquele momento: o que mudou depois não está aqui{isPublished ? ', e sim no Mapa' : ''}.</p>
				<div class="boxes">{@render totals(run)}{@render filled(run)}{@render wishes(run)}{@render reasons(run)}{@render since(run)}</div>
			{/if}
		{/snippet}
	</LoadedPage>
</AllocationFrame>

{#snippet totals(run: RunOverview)}
	<section class="whole" aria-label="Resultado">
		<dl class="totals">
			{#each totalsOf(run) as { result, name, people, note: about } (result)}<div class:warn={result === 'decidir' && people > 0}><dt>{name}</dt><dd>{people} <small>{about}</small></dd></div>{/each}
		</dl>
	</section>
{/snippet}

{#snippet filled(run: RunOverview)}
	<section>
		<h2>Dá para encher cada dia?</h2>
		{#each dayBars(run.days) as { day, bars, answer, isShort, besides } (day)}
			<div class="day">
				<h3>{whichDay(day)} <span class:warn={isShort}>{answer}</span></h3>
				<dl>{#each bars as { name, people, percent }, place (name)}<div class="bar"><dt>{name}</dt><dd><i class="bar-{place}" style:width="{percent}%"></i><b>{people}</b></dd></div>{/each}</dl>
				{#if besides !== ''}<p class="about">{besides}</p>{/if}
			</div>
		{:else}
			<!-- Reports have no days: all of them are one number. -->
			<p>{run.missing === 0 ? `Todas as ${run.asked} vagas têm alguém.` : `De ${run.asked} vagas, ${run.missing} sem ninguém.`}</p>
		{/each}
	</section>
{/snippet}

{#snippet wishes(run: RunOverview)}
	<section>
		<h2>O que pediram e o que precisa</h2>
		<table>
			<thead><tr><SortHeader list={order} code="name" label="Área" /><SortHeader list={order} code="asked" label="Pediram" isNumeric /><SortHeader list={order} code="first" label="1ª opção" isNumeric /><SortHeader list={order} code="needs" label="Precisa" isNumeric /></tr></thead>
			<tbody>
				{#each sortRows(run.areas, order.sort, areaValue) as area (area.id)}
					<tr><th scope="row"><AreaName area={{ name: area.name, colour: colourOf(area.order) }} /></th><td class:warn={isWantedLess(area)}>{area.asked_for_it}</td><td>{area.first_choice}</td><td>{area.needs}{#if area.day !== null}<small>{whichDay(area.day)}</small>{/if}</td></tr>
				{/each}
			</tbody>
		</table>
		<p class="about">“Precisa” é o dia mais cheio de cada área. Quem pediu várias áreas conta em cada uma.</p>
	</section>
{/snippet}

{#snippet reasons(run: RunOverview)}
	<section>
		<h2>Por que não entraram</h2>
		{#each reasonGroups(run.reasons) as group (group.result)}
			<h3>{group.name} <span>{group.people}</span></h3>
			<dl class="reasons">{#each group.reasons as { text, people } (text)}<div><dt>{text}</dt><dd>{people}</dd></div>{/each}</dl>
		{:else}<p>Todos têm lugar.</p>{/each}
	</section>
{/snippet}

{#snippet since({ before, missing }: RunOverview)}
	<section>
		<h2>Desde a última vez que a seleção rodou</h2>
		{#if before === null}
			<p>Foi a primeira vez.</p>
		{:else}
			{@const open = missingSince(before.missing, missing)}
			{#if before.at !== null}<p class="about">Antes desta, rodou em {momentLabel(before.at)}{before.by === null ? '' : `, por ${before.by}`}.</p>{/if}
			<h3>Vagas abertas <span>{open.text}{open.change === 'igual' ? '' : ` (${open.change})`}</span></h3>
			{@render names('Entraram', before.came_in)}
			{@render names('Saíram', before.went_out)}
		{/if}
	</section>
{/snippet}

{#snippet names(title: string, people: { person: number; name: string }[])}
	<h3>{title} <span>{people.length}</span></h3>
	{#if people.length === 0}
		<p>Ninguém.</p>
	{:else if people.length <= FEW + 2}
		{@render list(people)}
	{:else}
		<!-- When the demand of the whole event comes in, hundreds get in at once. -->
		{@render list(people.slice(0, FEW))}
		<details><summary>Ver os outros {people.length - FEW}</summary>{@render list(people.slice(FEW))}</details>
	{/if}
{/snippet}

{#snippet list(people: { person: number; name: string }[])}
	<ul>{#each people as { person, name } (person)}<li><button type="button" class="as-link" onclick={() => (reading = { id: person, name })}>{name}</button></li>{/each}</ul>
{/snippet}

{#if reading !== null}
	{#key reading.id}<PersonSummary program={program.id} round={round.id} person={reading} onclose={() => (reading = null)} />{/key}
{/if}

<style>
	a {
		color: var(--link);
	}
	.ran {
		max-width: var(--size-prose);
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
	}
	.boxes {
		display: grid;
		gap: var(--space-4);
	}
	section {
		min-width: 0;
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	@media (min-width: 900px) {
		.boxes {
			grid-template-columns: repeat(2, minmax(0, 1fr));
		}
		.whole {
			grid-column: 1 / -1;
		}
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 600 20px/26px var(--font-data);
	}
	h3 {
		display: flex;
		flex-wrap: wrap;
		justify-content: space-between;
		gap: 0 var(--space-4);
		margin: var(--space-4) 0 var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	h3 span {
		color: var(--ink-muted);
		font-weight: 400;
		font-variant-numeric: tabular-nums;
	}
	.about {
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
	}
	dl,
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	dd {
		margin: 0;
	}
	small {
		color: var(--ink-muted);
		font: 400 14px/18px var(--font-body);
	}
	summary {
		min-height: var(--size-touch);
		padding: var(--space-2) 0;
		color: var(--link);
		line-height: 24px;
		cursor: pointer;
	}
	.totals {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: var(--space-4);
	}
	@media (min-width: 900px) {
		.totals {
			grid-template-columns: repeat(4, minmax(0, 1fr));
		}
	}
	.totals dt {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.totals dd {
		font: 700 32px/40px var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.bar {
		display: grid;
		grid-template-columns: 92px 1fr;
		align-items: center;
		min-height: 26px;
		font-size: 15px;
	}
	.bar dt {
		color: var(--ink-muted);
	}
	.bar dd {
		display: flex;
		align-items: center;
		gap: var(--space-2);
	}
	/* The number has its room after the longest bar too. */
	.bar i {
		max-width: calc(100% - 44px);
		height: 12px;
		border-radius: 0 4px 4px 0;
		background: var(--ink-faint);
	}
	.bar .bar-1 {
		background: var(--ok);
	}
	.bar .bar-2 {
		border: 2px solid var(--ink-muted);
		border-left: 0;
		background: transparent;
	}
	.bar b {
		font: 600 15px/20px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	th,
	td {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		font-weight: 400;
		text-align: left;
	}
	td {
		text-align: right;
		font-variant-numeric: tabular-nums;
	}
	td small {
		display: block;
	}
	tbody th {
		overflow-wrap: anywhere;
	}
	/* On a phone the name of an area has a line of its own, above its numbers. Beside them a long word, like "Cronometragem", had to break. */
	@media (max-width: 599px) {
		table,
		thead,
		tbody {
			display: block;
		}
		tr {
			display: grid;
			grid-template-columns: repeat(3, minmax(0, 1fr));
			border-bottom: 1px solid var(--line);
		}
		tr > :global(th) {
			grid-column: 1 / -1;
		}
		thead :global(th.numeric) {
			grid-column: auto;
		}
		tr > :global(th),
		td {
			border: 0;
		}
		tbody th {
			padding-bottom: 0;
		}
		td small {
			display: inline;
			margin-left: var(--space-1);
			white-space: nowrap;
		}
	}
	.reasons > div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
	.reasons dd {
		flex: none;
		font: 600 16px/24px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	.warn,
	h3 .warn,
	.warn dt,
	.warn dd {
		color: var(--warn);
	}
</style>
