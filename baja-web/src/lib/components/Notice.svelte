<!-- An inline message: what happened (title) and what the visitor can do (body). -->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let {
		kind = 'info',
		title,
		children
	}: { kind?: 'info' | 'warn' | 'danger'; title: string; children?: Snippet } = $props();
</script>

<div class="notice {kind}" role={kind === 'danger' ? 'alert' : 'status'}>
	<strong>{title}</strong>
	{#if children}<p>{@render children()}</p>{/if}
</div>

<style>
	.notice {
		display: grid;
		grid-template-columns: auto 1fr;
		column-gap: var(--space-3);
		padding: var(--space-3) var(--space-4);
		border-radius: var(--radius-control);
		background: var(--info-soft);
	}
	.notice::before {
		content: '';
		width: 12px;
		height: 10px;
		margin-top: 7px;
		background: var(--link);
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	p {
		grid-column: 2;
		font-size: 15px;
		line-height: 22px;
	}
	.warn {
		background: var(--warn-soft);
	}
	.warn::before {
		background: var(--warn);
	}
	.danger {
		background: var(--danger-soft);
	}
	.danger::before {
		background: var(--danger);
	}
</style>
