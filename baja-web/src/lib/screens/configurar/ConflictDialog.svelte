<!-- Somebody changed the config since it was opened here. Nothing was saved, and nothing is put together: the person sees the difference and decides. -->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import type { ConfigAnswer, Content } from './configApi.ts';
	import ContentDiff from './ContentDiff.svelte';
	import { when } from './texts.ts';

	let {
		conflict,
		opened,
		typed,
		onkeep,
		ondiscard,
		onclose
	}: {
		conflict: ConfigAnswer['conflict'];
		/** The config as it was opened here. */
		opened: Content;
		typed: Content;
		/** Goes on with the person's text, over the version stored now. */
		onkeep: () => void;
		/** Throws the person's text away and opens the stored one. */
		ondiscard: () => void;
		onclose: () => void;
	} = $props();
</script>

<Dialog isOpen={conflict !== null} wide title={conflict?.deleted ? 'Isto foi excluído' : 'Outra pessoa salvou antes'} {onclose}>
	{#if conflict !== null}
		{#if conflict.stored === null}
			<p>Nada foi salvo: alguém excluiu esta configuração depois que você a abriu. O seu texto continua no editor; copie o que precisar dele.</p>
			<div class="buttons"><button type="button" class="button" onclick={onclose}>Voltar ao texto</button></div>
		{:else}
			<p>
				Nada foi salvo.
				{#if conflict.by !== null && conflict.at !== null}
					<strong>{conflict.by}</strong> salvou em {when(conflict.at)}, depois que você abriu.
				{:else}
					A configuração mudou fora deste editor depois que você a abriu: em uma página antiga, pela contagem de voltas ou pelas chaves.
				{/if}
			</p>
			<h3>O que mudou desde que você abriu</h3>
			<ContentDiff before={opened} after={conflict.stored} nothing="Só mudou a ordem dos itens." />
			<h3>O que muda se o seu texto for salvo por cima</h3>
			<ContentDiff before={conflict.stored} after={typed} />
			<div class="buttons">
				<button type="button" class="button" onclick={onkeep}>Continuar com o meu texto</button>
				<button type="button" class="button" onclick={ondiscard}>Descartar o meu e abrir o salvo</button>
			</div>
			<p class="muted">Continuar não salva: você volta ao editor, e pode acertar o texto e conferir de novo.</p>
		{/if}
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
