<!--
	Where does somebody go? The empty places first, then the default one of the
	day, then the full ones, and any other activity as an extra place. One press
	chooses: nothing is saved yet.
-->
<script lang="ts">
	import { activitiesOf, asksFor, fullness, hoursOf, linesOf, whichDay, type Allocation, type AllocationLine, type AllocationTarget } from '../allocation.ts';

	let { board, day: first, except = null, onchoose }: { board: Allocation; day: string | null; /** The place they leave. */ except?: number | null; onchoose: (to: AllocationTarget) => void } = $props();
	// svelte-ignore state_referenced_locally (where it begins)
	let day = $state(first);
	let activity = $state('');
	// svelte-ignore state_referenced_locally
	let [from, to] = $state([board.hours?.from ?? '', board.hours?.to ?? '']);

	const lines = $derived(linesOf(board, day).filter(({ id }) => id !== except));
	const asked = $derived(lines.filter(({ kind, is_closed }) => kind === 'asked' && !is_closed));
	const open = $derived(asked.filter(({ missing }) => missing > 0));
	const full = $derived(asked.filter(({ missing }) => missing === 0));
	const standard = $derived(lines.find(({ kind, is_closed }) => kind === 'default' && !is_closed));

	/** Hours of its own go only when they are not those of a normal day. */
	const ownHours = (start: string | null, end: string | null) => (start === null || end === null || (start === board.hours?.from && end === board.hours.to) ? null : { from: start, to: end });
	/** A full place takes nobody else. An extra one opens beside it, and "1 de 1" stays what was asked for. */
	const beside = (line: AllocationLine): AllocationTarget => ({ kind: 'activity', activity: line.activities[0].id, day, hours: ownHours(line.from, line.to) });

	function extra(event: SubmitEvent) {
		event.preventDefault();
		if (activity !== '') onchoose({ kind: 'activity', activity: Number(activity), day, hours: day === null ? null : ownHours(from, to) });
	}
</script>

{#if board.days.length > 1}
	<label class="field"><span>Dia</span><select class="input" bind:value={day}>{#each board.days as value (value)}<option {value}>{whichDay(value)}</option>{/each}</select></label>
{/if}

{#key day}
	<h3>Lugares vazios</h3>
	{#each open as line (line.id)}{@render place(line, line.missing === 1 ? 'falta 1' : `faltam ${line.missing}`, { kind: 'line', line: line.id })}{:else}<p>Nenhum neste dia.</p>{/each}
	{#if standard !== undefined && day !== null}
		<h3>Lugar padrão do dia</h3>
		{@render place(standard, fullness(standard), { kind: 'default', day })}
	{/if}
	{#if full.length > 0}
		<h3>Completos: abrir um lugar extra</h3>
		{#each full as line (line.id)}{@render place(line, 'lugar extra', beside(line))}{/each}
	{/if}
{/key}

<h3>Outra atividade: abrir um lugar extra</h3>
<form onsubmit={extra}>
	<label class="field wide"><span>Atividade</span><select class="input" required bind:value={activity}><option value="" disabled>Escolha</option>{#each board.activities as { id, name, level } (id)}<option value={String(id)}>{'\u00a0\u00a0'.repeat(level)}{name}</option>{/each}</select></label>
	{#if board.days.length > 0}
		<label class="field"><span>Das</span><input class="input" type="time" required bind:value={from} /></label>
		<label class="field"><span>Às</span><input class="input" type="time" required bind:value={to} /></label>
	{/if}
	<button type="submit" class="button wide">Escolher esta atividade</button>
</form>

{#snippet place(line: AllocationLine, state: string, target: AllocationTarget)}
	<button type="button" class="place" onclick={() => onchoose(target)}>
		<strong>{activitiesOf(line)}</strong>
		<span>{[hoursOf(line), state, asksFor(line)].filter((part) => part !== '').join(' · ')}</span>
	</button>
{/snippet}

<style>
	h3 {
		margin: var(--space-4) 0 var(--space-2);
		color: var(--ink-muted);
		font: 600 15px/22px var(--font-data);
	}
	p {
		color: var(--ink-muted);
	}
	.place {
		display: grid;
		width: 100%;
		min-height: 56px;
		margin-bottom: var(--space-2);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 15px/22px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	.place:hover {
		border-color: var(--action);
	}
	.place strong {
		font: 600 16px/24px var(--font-data);
	}
	.place span {
		color: var(--ink-muted);
	}
	form {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-2);
	}
	.wide {
		grid-column: 1 / -1;
	}
	.field {
		display: grid;
		gap: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
