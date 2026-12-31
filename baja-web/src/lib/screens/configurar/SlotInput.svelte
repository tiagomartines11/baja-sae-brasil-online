<!-- One formula of a resultado: its box, and one line that says what is wrong with it. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { Problem } from './configApi.ts';
	import FormulaInput from './FormulaInput.svelte';
	import { moveMarks } from './formulaText.ts';
	import type { Path } from './jsonEdit.ts';
	import { keyOf, type UsableNames } from './provaModel.ts';

	let {
		label,
		help = '',
		path,
		value,
		problems,
		checkedValue,
		names,
		rows = 5,
		tools,
		onchange,
		onuse
	}: {
		label: string;
		/** What to say when nothing is wrong. */
		help?: string;
		/** Where it is in the text. */
		path: Path;
		value: string;
		/** Of the last check, about anything. */
		problems: Problem[];
		/** This formula as it was in that check. */
		checkedValue: string;
		names: UsableNames[];
		/** How tall the box is. It never grows: a longer formula scrolls inside. */
		rows?: number;
		/** Buttons about the box, on the line of its name. */
		tools?: Snippet;
		onchange: (formula: string) => void;
		/** The person went into this box: the buttons and the names are now about it. */
		onuse: () => void;
	} = $props();

	const id = $props.id();
	let input = $state<FormulaInput>();

	const own = $derived(problems.filter((problem) => problem.paths.some((one) => keyOf(one) === keyOf(path))));
	const worst = $derived(own.find((problem) => problem.severity === 'error') ?? own.find((problem) => problem.code === 'variable') ?? own[0]);
	const marksOf = (some: Problem[]) => moveMarks(some.flatMap((problem) => problem.marks), checkedValue, value);
	const marks = $derived(marksOf(own.filter((problem) => problem.code === worst?.code)));
	const saidMarks = $derived(worst === undefined ? [] : marksOf([worst]));
	const suggestion = $derived(saidMarks.length > 0 ? (worst?.suggestion ?? null) : null);

	/** The right name in the place of the wrong one, everywhere. */
	function replaceName() {
		onchange(saidMarks.toSorted((a, b) => b.start - a.start).reduce((text, { start, length }) => `${text.slice(0, start)}$${suggestion}${text.slice(start + length)}`, value));
		input?.focus();
	}
	export const insert = (what: string) => input?.insert(what);
	export const edit: FormulaInput['edit'] = (by) => input?.edit(by);
	export const focus = () => input?.focus();
	/** Puts the cursor where it is wrong. */
	export function goToError() {
		if (saidMarks.length > 0) void input?.goTo(saidMarks[0]);
		else focus();
	}
</script>

<div class="head"><label for="{id}-formula">{label}</label>{@render tools?.()}</div>
<FormulaInput bind:this={input} id="{id}-formula" {value} {marks} kind={worst?.severity ?? 'error'} names={names.flatMap((group) => group.names)} describedBy="{id}-status" {rows} {onchange} {onuse} />
<div class="under">
	<p class={worst?.severity ?? ''} id="{id}-status" role="status">{worst?.message ?? help}</p>
	{#if suggestion !== null}<button type="button" class="button" onclick={replaceName}>Trocar por ${suggestion}</button>{/if}
</div>

<style>
	.head {
		display: flex;
		align-items: center;
		gap: var(--space-1);
		margin-bottom: 2px;
	}
	label {
		flex: 1;
		font: 600 15px/20px var(--font-data);
	}
	/* Two lines, always there. */
	.under {
		display: flex;
		gap: var(--space-2);
		height: 44px;
		overflow: hidden auto;
		margin-bottom: var(--space-1);
	}
	p {
		flex: 1;
		padding-top: 2px;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
		overflow-wrap: anywhere;
	}
	.error {
		color: var(--danger);
	}
	.warning {
		color: var(--warn);
	}
	.button {
		flex: none;
		min-height: 32px;
		height: 32px;
		margin-top: var(--space-1);
		padding: 0 var(--space-2);
		font-size: 14px;
	}
	@media (pointer: coarse) {
		.button {
			height: 44px;
			margin-top: 0;
		}
	}
</style>
