<!-- A text to read before agreeing: the privacy notice, a consent. As text, never as HTML. -->
<script lang="ts">
	import type { Agreement } from '../answers.ts';

	let { agreement }: { agreement: Agreement } = $props();
</script>

<div class="agreement">
	<strong>{agreement.title}</strong>
	{#if agreement.body !== null}<p>{agreement.body}</p>{/if}
	{#if agreement.url !== null}
		<a href={agreement.url} target="_blank" rel="noopener noreferrer">Ler o texto completo<span class="visually-hidden"> de {agreement.title} (abre em outra aba)</span></a>
	{/if}
</div>

<style>
	.agreement {
		display: grid;
		gap: var(--space-1);
		padding: var(--space-3) var(--space-4);
		border-left: 3px solid var(--line-strong);
		background: var(--surface);
		font-size: 15px;
		line-height: 22px;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	p {
		white-space: pre-line;
	}
	a {
		justify-self: start;
		padding: var(--space-2) 0;
		color: var(--link);
	}
</style>
