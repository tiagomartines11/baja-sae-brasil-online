<!-- A field of the registry's forms: its name, the field itself, and what is wrong with it, whose room is always there. -->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let {
		id,
		label,
		help,
		wrong,
		children
	}: {
		/** The field's id. The field says aria-describedby="{id}-about". */
		id: string;
		label: string;
		help?: string;
		wrong?: string;
		children: Snippet;
	} = $props();
</script>

<div class="field" class:isWrong={wrong !== undefined}>
	<label for={id}>{label}</label>
	{@render children()}
	<p id="{id}-about">{wrong ?? help ?? ''}</p>
</div>

<style>
	.field {
		min-width: 0;
		margin-top: var(--space-2);
	}
	label {
		font: 600 15px/20px var(--font-data);
	}
	p {
		min-height: 20px;
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.isWrong p {
		color: var(--danger);
		font-weight: 600;
	}
	.field > :global(:is(input, select, textarea)) {
		width: 100%;
		min-height: var(--size-touch);
		margin-top: var(--space-1);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	.field > :global(textarea) {
		padding-block: var(--space-2);
		resize: vertical;
	}
	.field > :global(:disabled) {
		opacity: 0.6;
	}
	.isWrong > :global(:is(input, select, textarea)) {
		border-color: var(--danger);
	}
</style>
