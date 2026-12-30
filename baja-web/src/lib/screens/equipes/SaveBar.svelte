<!-- The end of a form of the registry: what the server said, and the buttons. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { School } from '#lib/api/appClient.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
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

	/** Closed by the person, who may open it again while there is a conflict. */
	let isClosed = $state(false);
	$effect(() => {
		if (!saving.conflict) isClosed = false;
	});
</script>

<div class="end">
	<button type="submit" class="button primary" disabled={saving.isSending || !canSave}>Salvar</button>
	{@render children?.()}
</div>
<!-- With room for two lines, because some pages have more under it. -->
<div class="said {saving.said?.kind ?? ''}" role="status">
	{#if saving.conflict}
		<p>Nada foi salvo.</p>
		<button type="button" onclick={() => (isClosed = false)}>Ver o que mudou</button>
	{:else if saving.said !== null}<p>{saving.said.text}</p>{/if}
</div>

<!-- A window: as long as it needs to be, and nothing on the page moves, however late the answer comes. -->
{#if saving.conflict && !isClosed}
	<ConfirmDialog title="Outra pessoa salvou antes" cancelLabel="Voltar" errorLines={0} onclose={() => (isClosed = true)}>
		<p>{saving.said?.text}</p>
		{#if saving.differences.length > 0}
			<p>O que está salvo agora e é diferente da sua tela:</p>
			<ul>
				{#each saving.differences as { field, stored } (field)}<li>{FIELD_NAMES[field]}: <strong>{storedText(field, stored, schools)}</strong></li>{/each}
			</ul>
		{/if}
	</ConfirmDialog>
{/if}

<style>
	.end {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.said {
		display: flex;
		align-items: start;
		gap: var(--space-3);
		min-height: 72px;
		padding: var(--space-3) 0;
		color: var(--ok);
		font: 600 16px/24px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	.said button {
		min-height: 44px;
		/* Its text is on the line of the message. */
		margin-top: -10px;
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
	ul {
		margin: 0;
		overflow-wrap: anywhere;
	}
</style>
