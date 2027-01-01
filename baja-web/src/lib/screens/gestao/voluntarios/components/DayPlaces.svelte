<!--
	The places of one day, a box for each activity. Every place of the demand has
	one button, always of the same size: "+ Colocar alguém", or "Pôr Ana aqui" while
	HR has Ana picked up. So nothing moves when somebody is picked up or dropped.
-->
<script lang="ts">
	import { asksFor, firstName, fullness, hasProblem, hoursOf, placeName, type AllocatedPerson, type AllocationLine } from '../allocation.ts';
	import { areasOf, askedBy, cellWords, changeTo, emptyWords, outsideWords, sectionsOf, type AllocationMap, type DaySection } from '../map.ts';
	import AreaName from './AreaName.svelte';
	import PersonLine from './PersonLine.svelte';
	import type { Actions } from './WithMap.svelte';

	let { map, day, onlyProblems, picked, onpick, actions }: {
		map: AllocationMap;
		day: string | null;
		onlyProblems: boolean;
		/** Who HR has picked up. */
		picked: AllocatedPerson | null;
		onpick: (person: AllocatedPerson) => void;
		actions: Actions;
	} = $props();
	const board = $derived(map.board);
	const areas = $derived(areasOf(board.activities));
	const asked = $derived(askedBy(map));
	const people = $derived(new Map(board.people.map((person) => [person.id, person])));
	const sections = $derived(
		sectionsOf(board, day)
			.map((section) => (onlyProblems ? { ...section, lines: section.lines.filter(hasProblem) } : section))
			.filter(({ lines }) => lines.length > 0)
	);

	/** A box with one place and nothing special about it needs no line that says so. */
	const aboutLine = (line: AllocationLine) => [hoursOf(line), asksFor(line), line.note ?? ''].filter((part) => part !== '').join(' · ');
	function stateOf(line: AllocationLine, { cell, empty }: DaySection): string {
		if (line.kind === 'extra') return 'lugar extra';
		if (line.is_closed) return 'não precisa mais';
		// The box says how many already, and there is one count for everybody. A place of two activities has no count of its own, so it says it here.
		if (cell === null) return line.kind === 'default' ? '' : fullness(line);
		const left = empty.get(line.id) ?? 0;
		return left === 0 ? '' : emptyWords(left);
	}
	function put(line: AllocationLine) {
		if (picked === null) return actions.open({ line });
		const change = changeTo(board, picked.id, line);
		if (change !== null) actions.open({ change });
	}
	const isThere = (line: AllocationLine) => picked !== null && line.placed.some(({ person }) => person === picked.id);
	const missingIn = (section: DaySection, line: AllocationLine) => (section.empty.get(line.id) ?? 0);
</script>

{#each sections as section (section.key)}
	{@const words = section.cell === null ? null : cellWords(section.cell)}
	<section style:border-left-color="var(--area-{section.area?.colour ?? 0})">
		{#if section.isDefault}<p class="about">Lugar padrão do dia, para quem não tem outro</p>{/if}
		<h2>
			<span>{section.name}</span>
			{#if words !== null}<span class="count"><b class={words.fullness}>{words.main}</b>{#if words.rest !== ''}&nbsp;{words.rest}{/if}</span>{:else if section.isDefault}<span class="count">{fullness(section.lines[0])}</span>{/if}
		</h2>
		{#if section.area !== null && section.area.name !== section.name}<p class="area"><AreaName area={section.area} /></p>{/if}
		{#each section.lines as line (line.id)}
			{@const state = stateOf(line, section)}
			{#if aboutLine(line) !== '' || state !== ''}<p class="about line"><span>{aboutLine(line)}</span><span class:missing={missingIn(section, line) > 0}>{state}</span></p>{/if}
			<ul>
				{#each line.placed as placed (placed.person)}
					{@const person = people.get(placed.person)}
					{#if person !== undefined}
						<PersonLine
							{person}
							note="{person.role ?? 'Sem cargo'}{placed.since === null ? '' : `, desde ${placed.since}`}"
							outside={outsideWords(line, asked.get(person.id), areas)}
							isPicked={picked?.id === person.id}
							onpick={actions.mayChange ? () => onpick(person) : undefined}
							onshow={() => actions.show(person)}
						>
							{#if person.included?.must_complete}<p class="warning">⚠ entrou sem inscrição, e falta completar o cadastro</p>{/if}
							{#each placed.warnings as warning (warning)}<p class="warning">⚠ {warning}</p>{/each}
						</PersonLine>
					{/if}
				{/each}
			</ul>
			{#if actions.mayChange && line.kind !== 'extra' && !line.is_closed}
				{@const left = missingIn(section, line)}
				<button type="button" class="button put" class:empty={left > 0} class:target={picked !== null && !isThere(line)} disabled={isThere(line)} onclick={() => put(line)}>
					{#if picked === null}+ Colocar alguém{left === 0 ? '' : left === 1 ? ' (falta 1)' : ` (faltam ${left})`}{:else if isThere(line)}{firstName(picked.name)} já está aqui{:else}Pôr {firstName(picked.name)} aqui{/if}<span class="visually-hidden">{picked === null ? ` em ${placeName(line)}` : `: ${placeName(line)}`}</span>
				</button>
			{:else if missingIn(section, line) > 0}
				<p class="vacancy">{emptyWords(missingIn(section, line))}</p>
			{/if}
		{/each}
	</section>
{:else}
	<p>{onlyProblems ? 'Nenhum problema neste dia.' : 'A demanda não pede ninguém neste dia.'}</p>
{/each}

<style>
	section {
		margin-bottom: var(--space-4);
		padding: var(--space-3) var(--space-3) var(--space-4);
		border: 1px solid var(--line);
		border-left: 6px solid;
		border-radius: var(--radius-control);
	}
	h2 {
		display: flex;
		align-items: baseline;
		justify-content: space-between;
		gap: var(--space-4);
		font: 600 18px/28px var(--font-data);
		overflow-wrap: anywhere;
	}
	.count {
		max-width: 60%;
		color: var(--ink-muted);
		font-size: 16px;
		font-variant-numeric: tabular-nums;
		text-align: right;
	}
	b {
		color: var(--ink);
		font-size: 20px;
	}
	b.few,
	b.quarter,
	b.third {
		color: var(--warn);
	}
	b.full {
		color: var(--ok);
	}
	.area,
	.about {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.line {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		margin-top: var(--space-2);
	}
	.line span:last-child {
		flex: none;
	}
	.missing {
		color: var(--warn);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.warning {
		padding: 0 var(--space-2) var(--space-1);
		color: var(--warn);
		font-size: 15px;
	}
	/* As tall with any name in it. */
	.put {
		display: block;
		width: 100%;
		height: 48px;
		margin-top: var(--space-2);
		overflow: hidden;
		border-style: dashed;
		text-overflow: ellipsis;
		white-space: nowrap;
		scroll-margin-bottom: 104px;
	}
	.put.empty {
		border-color: var(--warn);
	}
	.put.target {
		border: 2px solid var(--action);
		background: var(--action-soft);
	}
	.vacancy {
		display: grid;
		place-items: center;
		height: 48px;
		margin-top: var(--space-2);
		border: 1px dashed var(--warn);
		border-radius: var(--radius-control);
		color: var(--ink-muted);
	}
</style>
