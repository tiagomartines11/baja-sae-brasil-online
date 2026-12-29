<!-- The last step before a save: the page as the public will see it, and what changes. -->
<script lang="ts">
	import EventLinkSections from '#lib/eventLinks/EventLinkSections.svelte';
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import LinkChanges from './LinkChanges.svelte';
	import type { StoredLink } from './linksApi.ts';

	let {
		isOpen,
		before,
		after,
		copiedFrom,
		busy,
		error,
		onsave,
		onclose
	}: {
		isOpen: boolean;
		before: StoredLink[];
		after: StoredLink[];
		/** The event they were copied from, when nobody has checked them yet. */
		copiedFrom: string | null;
		busy: boolean;
		/** Why the save did not happen. */
		error: string;
		onsave: () => void;
		onclose: () => void;
	} = $props();
	const shown = $derived(after.filter((link) => link.visible));
</script>

<Dialog {isOpen} wide title="Conferir antes de salvar" {onclose}>
	<h3>O que você mudou</h3>
	<LinkChanges {before} {after} />
	{#if copiedFrom !== null}<p>Ao salvar, os links copiados do evento {copiedFrom} passam a aparecer para o público.</p>{/if}

	<h3>Como fica na página do evento</h3>
	<div class="preview">
		{#if shown.length === 0}<p>Nenhum link aparece na página.</p>{/if}
		<EventLinkSections links={shown} />
	</div>

	<p class="save-error" role="alert">{error}</p>
	<div class="buttons">
		<button type="button" class="button primary" aria-disabled={busy} onclick={() => !busy && onsave()}>{busy ? 'Salvando…' : 'Salvar'}</button>
		<button type="button" class="button" onclick={onclose}>Voltar aos links</button>
	</div>
</Dialog>

<style>
	h3 {
		margin: var(--space-6) 0 var(--space-1);
		font: 600 18px/24px var(--font-data);
	}
	.preview {
		padding: var(--space-4);
		border: 1px dashed var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--bg);
	}
	.preview :global(section:first-child) {
		margin-top: 0;
	}
	.save-error {
		min-height: 48px;
		padding-top: var(--space-3);
		color: var(--danger);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
	}
	.primary {
		min-width: 128px;
	}
</style>
