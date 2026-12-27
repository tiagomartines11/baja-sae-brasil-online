<!-- The program's rules for its volunteers: a title, a text and a link, from its JSON file. To read; nobody has to say that they did. -->
<script lang="ts">
	import type { Agreement } from '../answers.ts';

	let { rules }: { rules: Agreement } = $props();
</script>

<h3>{rules.title}</h3>
{#if rules.body !== null}<p>{rules.body}</p>{/if}
{#if rules.url !== null}
	<a href={rules.url} target="_blank" rel="noopener noreferrer">Ler as regras<span class="visually-hidden"> (abre em outra aba)</span></a>
{/if}

<style>
	h3 {
		margin: var(--space-3) 0 var(--space-1);
		font: 700 22px/28px var(--font-display);
	}
	p {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	a {
		display: inline-block;
		padding: 10px 0;
		margin-bottom: var(--space-4);
		color: var(--link);
	}
</style>
