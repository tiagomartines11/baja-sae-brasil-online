<!-- The end of a form of the registry: what the server said, and the buttons. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { School } from '#lib/api/appClient.ts';
	import { FIELD_NAMES, storedText } from './registry.ts';
	import type { Saving } from './saving.svelte.ts';

	let {
		saving,
		schools = [],
		canSave = true,
		children
	}: {
		saving: Saving;
		/** To name a campus that somebody else chose. */
		schools?: School[];
		canSave?: boolean;
		/** Other buttons. */
		children?: Snippet;
	} = $props();
</script>

<div class="end">
	<button type="submit" class="button primary" disabled={saving.isSending || !canSave}>Salvar</button>
	{@render children?.()}
</div>
<!-- Last, so that what it says moves nothing. -->
<div class="said {saving.said?.kind ?? ''}" role="status">
	{#if saving.said !== null}<p>{saving.said.text}</p>{/if}
	{#if saving.differences.length > 0}
		<p>O que está salvo agora e é diferente da sua tela:</p>
		<ul>
			{#each saving.differences as { field, stored } (field)}<li>{FIELD_NAMES[field]}: <strong>{storedText(field, stored, schools)}</strong></li>{/each}
		</ul>
	{/if}
</div>

<style>
	.end {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.said {
		min-height: 48px;
		padding: var(--space-3) 0;
		color: var(--ok);
		font: 600 16px/24px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	ul {
		margin: 0;
		color: var(--ink);
		font-weight: 500;
		overflow-wrap: anywhere;
	}
</style>
