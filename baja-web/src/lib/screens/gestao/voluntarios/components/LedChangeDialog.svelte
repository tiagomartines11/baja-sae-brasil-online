<!--
	Who leads an activity moves somebody, or swaps two people. Where this person
	goes is chosen here. The steps after it are in StepDialog.svelte, the same as
	HR's, with what a leader reads in place of what HR reads.

	Nothing is saved before the last button.
-->
<script lang="ts">
	import { dayLine, fewNames, firstName, isCalled, whichDay } from '../allocation.ts';
	import { destinations, nameOf, partners, toldLine, whereIs, type LedAllocation, type LedDay, type LedPerson } from '../ledAllocation.ts';
	import { LedChange, ledPost } from '../ledChange.svelte.ts';
	import StepDialog from './StepDialog.svelte';

	let { program, activity, board, day, person, onclose }: {
		program: string;
		activity: number;
		board: LedAllocation;
		day: LedDay;
		person: LedPerson;
		/** @param saved the page after the change, or null: nothing was saved. @param mustRead somebody else changed it, or nobody knows whether it was saved: the page has to ask again */
		onclose: (outcome: string, saved: LedAllocation | null, mustRead: boolean) => void;
	} = $props();

	// svelte-ignore state_referenced_locally (the window is about one person, until it closes)
	const change = new LedChange(ledPost(program, board.id, activity));
	// svelte-ignore state_referenced_locally
	const [places, others, here, name] = [destinations(board, day, person), partners(board, day, person), whereIs(board, day, person), firstName(person.name)];
	let isSwapping = $state(false);
	let text = $state('');
	/** What was chosen, in words: "Ana: Tenda 1 → Tenda 2". */
	let moves = $state.raw<string[]>([]);

	function goTo(id: number) {
		moves = [`${person.name}: ${here} → ${nameOf(board, id)}`];
		void change.rehearse({ kind: 'move', person: person.person, line: person.line, to: { kind: 'same_hours', activity: id } });
	}
	function swapWith(other: (typeof others)[number]) {
		moves = [`${person.name}: ${here} → ${other.where}`, `${other.person.name}: ${other.where} → ${here}`];
		void change.rehearse({ kind: 'swap', person: person.person, line: person.line, other: other.person.person, other_line: other.person.line });
	}
	const shown = $derived(others.filter((other) => isCalled(other.person, text)));
	const mustConfirm = $derived((change.rehearsal?.confirm.length ?? 0) > 0);
</script>

<StepDialog
	{change} mayTell step={isSwapping ? 'swap' : 'where'} title={isSwapping ? `Com quem ${name} troca?` : `Para onde ${name} vai?`} under="{whichDay(day.day)} · {here}"
	back={isSwapping ? () => (isSwapping = false) : null} {reading} {saving} onclose={(_, outcome, isOld) => onclose(outcome, change.page, isOld || change.step === 'unknown')}
>
	{#if isSwapping}
		<label class="search"><span>Buscar pelo nome</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
		{#each shown as other (other.person.person)}
			<button type="button" class="choose" onclick={() => swapWith(other)}><strong>{other.person.name}</strong><span>{other.where}</span></button>
		{:else}<p>{others.length === 0 ? 'Ninguém mais trabalha nas suas outras atividades neste horário.' : 'Ninguém com este nome.'}</p>{/each}
	{:else}
		<p>Só as atividades que você lidera, no mesmo dia e horário.</p>
		{#each places as place (place.id)}
			<button type="button" class="choose" style="--below: {place.level * 16}px" onclick={() => goTo(place.id)}><strong>{place.name}</strong><span>{place.count || 'Ninguém neste dia'}</span></button>
		{:else}<p>Você não lidera outra atividade.</p>{/each}
		<button type="button" class="button swap" onclick={() => (isSwapping = true)}>Trocar com alguém</button>
	{/if}
</StepDialog>

{#snippet reading()}
	<ul>{#each moves as move (move)}<li><strong>{move}</strong></li>{/each}</ul>
	<h3>Quantas pessoas ficam</h3>
	<ul>{#each change.counts as count (count.activity)}<li>{count.name}: {count.before ?? 'ninguém'} → {count.now ?? 'ninguém'}</li>{/each}</ul>
	{#if mustConfirm}
		<div class="warnings"><strong>Atenção</strong><ul>{#each change.rehearsal?.confirm ?? [] as warning (warning)}<li>⚠ {warning}</li>{/each}</ul></div>
	{/if}
	{#each change.people as one (one.person)}
		<section class:not={!one.would_be_told}>
			<h3>{firstName(one.name)}</h3>
			<p class:warning={one.cannot_tell !== null}>{toldLine(one)}</p>
			{#if one.would_be_told}{#each one.changes as { day: value, now } (value)}<p><strong>{whichDay(value)}: {dayLine(now)}</strong></p>{/each}{/if}
			{#if one.cannot_tell !== null && one.phone !== null}<p>Telefone: {one.phone}</p>{/if}
		</section>
	{/each}
	<p class="after">A mudança vale na hora. O RH vê quem mudou, e pode desfazer.</p>
{/snippet}

{#snippet saving()}
	<button type="button" class="button primary" disabled={change.busy !== ''} onclick={() => change.save(true)}>{mustConfirm ? 'Li a atenção, e quero salvar' : change.tellable.length > 0 ? `Salvar e avisar ${fewNames(change.tellable)}` : 'Salvar'}</button>
{/snippet}

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	p {
		margin: 0 0 var(--space-2);
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 var(--space-1);
		color: var(--ink-muted);
		font: 600 15px/22px var(--font-data);
	}
	.search {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-3);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.choose {
		display: grid;
		/* An activity below another one starts a little to the right. */
		width: calc(100% - var(--below, 0px));
		min-height: 56px;
		margin: 0 0 var(--space-2) var(--below, 0px);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 15px/22px var(--font-body);
		text-align: left;
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	.choose:hover {
		border-color: var(--action);
	}
	.choose span,
	.after {
		color: var(--ink-muted);
	}
	.swap {
		margin-top: var(--space-4);
	}
	.warnings {
		margin-top: var(--space-3);
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	section {
		margin: var(--space-3) 0;
		padding: var(--space-3);
		border: 1px solid var(--link);
		border-left-width: 8px;
		border-radius: var(--radius-control);
		background: var(--info-soft);
	}
	.not {
		border-color: var(--line-strong);
		background: transparent;
	}
	section h3,
	section p {
		margin: 0;
	}
	.warning {
		color: var(--warn);
	}
</style>
