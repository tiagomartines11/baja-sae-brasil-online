<!-- Somebody saved the links since they were opened here. Nothing was saved, and nothing is put together: the person sees the difference and decides. -->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { when } from '../texts.ts';
	import LinkChanges from './LinkChanges.svelte';
	import type { EventLinksAnswer, StoredLink } from './linksApi.ts';

	let {
		conflict,
		opened,
		typed,
		onkeep,
		ondiscard,
		onclose
	}: {
		conflict: EventLinksAnswer['conflict'];
		opened: StoredLink[];
		typed: StoredLink[];
		/** Goes on with the person's list, over what is stored now. */
		onkeep: () => void;
		/** Throws the person's list away and opens the stored one. */
		ondiscard: () => void;
		onclose: () => void;
	} = $props();
</script>

<Dialog isOpen={conflict !== null} wide title="Outra pessoa salvou antes" {onclose}>
	{#if conflict !== null}
		<p>
			Nada foi salvo.
			{#if conflict.by !== null && conflict.at !== null}<strong>{conflict.by}</strong> salvou em {when(conflict.at)}, depois que você abriu.{/if}
		</p>
		<h3>O que mudou desde que você abriu</h3>
		<LinkChanges before={opened} after={conflict.stored.links} />
		<h3>O que muda se a sua lista for salva por cima</h3>
		<LinkChanges before={conflict.stored.links} after={typed} />
		<div class="buttons">
			<button type="button" class="button" onclick={onkeep}>Continuar com a minha lista</button>
			<button type="button" class="button" onclick={ondiscard}>Descartar a minha e abrir a salva</button>
		</div>
		<p class="muted">Continuar não salva: você volta aos links, e pode acertar o que faltar e conferir de novo.</p>
	{/if}
</Dialog>

<style>
	h3 {
		margin: var(--space-6) 0 var(--space-1);
		font: 600 18px/24px var(--font-data);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-6);
	}
	.muted {
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
