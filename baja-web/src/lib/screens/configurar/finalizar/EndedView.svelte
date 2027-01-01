<!-- After the end: who ended it, what was saved, and the way to open it again. -->
<script lang="ts">
	import { count, when } from '../texts.ts';
	import type { Ended } from './finishApi.ts';
	import { contentsText } from './finishView.ts';

	let { ended, onreopen }: { ended: Ended; onreopen: (reason: string) => void } = $props();

	let reason = $state('');
	let error = $state('');
	let field = $state<HTMLTextAreaElement>();
	const version = $derived(ended.version);

	function press() {
		error = reason.trim() === '' ? 'Escreva por quê.' : '';
		if (error === '') onreopen(reason.trim());
		else field?.focus();
	}
</script>

<div class="ended">
	<h2>Evento finalizado</h2>
	{#if ended.at !== null}<p>Em {when(ended.at).replace(' ', ' às ')}, por {ended.by}.</p>{/if}
	{#if version === null}
		<p>Este evento não tem resultado guardado.</p>
	{:else}
		<p>Resultado guardado: {contentsText(version.contents)}.</p>
		<p class="muted">Versão {version.number} · {version.code === null ? 'código desconhecido' : `código ${version.code}`}</p>
		{#if version.reason !== null}<p>Os pontos publicados ficaram. Motivo: {version.reason}</p>{/if}
	{/if}
</div>

{#if version !== null && version.warnings.length > 0}
	<details>
		<summary>Avisos aceitos: {count(version.warnings.length, 'aviso', 'avisos')}</summary>
		<ul>
			{#each version.warnings as warning, index (index)}<li>{warning}</li>{/each}
		</ul>
	</details>
{/if}

<section aria-labelledby="reopen-title">
	<h2 id="reopen-title">Reabrir o evento</h2>
	<p>Tudo volta a poder mudar. O resultado guardado não se perde.</p>
	<label for="reopen-reason">Por que reabrir?</label>
	<textarea id="reopen-reason" class="input" rows="3" maxlength="500" bind:value={reason} bind:this={field} aria-invalid={error !== ''} aria-describedby="reopen-error"></textarea>
	<p id="reopen-error" class="error" role="alert">{error}</p>
	<button type="button" class="button" onclick={press}>Reabrir o evento</button>
</section>

<style>
	h2 {
		font: 600 18px/24px var(--font-data);
	}
	.ended {
		padding: var(--space-4);
		border-left: 4px solid var(--ok);
		background: var(--ok-soft);
		overflow-wrap: anywhere;
	}
	.muted {
		color: var(--ink-muted);
	}
	summary {
		min-height: 44px;
		align-content: center;
		color: var(--link);
		cursor: pointer;
	}
	details ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding-left: var(--space-6);
		overflow-wrap: anywhere;
	}
	section {
		display: grid;
		gap: var(--space-2);
		justify-items: start;
	}
	.error {
		min-height: 24px;
		color: var(--danger);
	}
</style>
