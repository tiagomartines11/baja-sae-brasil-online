<!--
	A status chip: a small flag glyph plus a label.
	Each kind has its own glyph shape as well as its own colour, so the status
	can be told apart in sunlight and by colour-blind visitors.
-->
<script lang="ts">
	import type { FlagKind } from '#lib/screens/resultados/labels.ts';

	let { kind, text }: { kind: FlagKind; text: string } = $props();
</script>

<span class="flag {kind}">{text}</span>

<style>
	.flag {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		height: 24px;
		padding: 0 var(--space-2) 0 6px;
		border-radius: var(--radius-plate);
		background: var(--surface-sunken);
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
		white-space: nowrap;
	}
	/* The glyph: a small rectangle, like a flag. */
	.flag::before {
		content: '';
		width: 12px;
		height: 10px;
		flex: none;
		background: currentColor;
	}
	.ok {
		background: var(--ok-soft);
		color: var(--ok);
	}
	.warn {
		background: var(--warn-soft);
		color: var(--warn);
	}
	.warn::before {
		/* Half-filled */
		background: linear-gradient(135deg, currentColor 50%, transparent 50%);
		box-shadow: inset 0 0 0 1.5px currentColor;
	}
	.danger {
		background: var(--danger-soft);
		color: var(--danger);
	}
	.info {
		background: var(--info-soft);
		color: var(--link);
	}
	.info::before {
		/* Hollow */
		background: transparent;
		box-shadow: inset 0 0 0 2px currentColor;
	}
	.done {
		color: var(--ink);
	}
	.done::before {
		/* Chequered */
		background: conic-gradient(currentColor 25%, transparent 0 50%, currentColor 0 75%, transparent 0) 0 0 / 6px 5px;
		box-shadow: 0 0 0 1px currentColor;
	}
</style>
