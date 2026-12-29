<!--
	The program's rules for its volunteers: title, text and link come from its
	JSON file. Whoever agreed with this version only gets the link.
-->
<script lang="ts">
	import type { RulesReply } from '../rulesReply.svelte.ts';

	let { reply }: { reply: RulesReply } = $props();
	const id = $props.id();
</script>

{#if reply.rules !== null}
	{@const { title, body, url, have_changed } = reply.rules}
	{#snippet link(text: string)}<a href={url} target="_blank" rel="noopener noreferrer">{text}<span class="visually-hidden"> (abre em outra aba)</span></a>{/snippet}
	{#if reply.isAsked}
		<section data-wrong={reply.error !== ''}>
			<h3>{title}</h3>
			{#if have_changed}<p class="changed">As regras mudaram desde que você concordou com elas. Leia as novas e marque de novo.</p>{/if}
			<p>{body}</p>
			{@render link('Ler as regras')}
			<label class="choice">
				<input type="checkbox" aria-describedby="{id}-error" aria-invalid={reply.error !== ''} checked={reply.isTicked} onchange={(event) => reply.tick(event.currentTarget.checked)} />
				Li e concordo com as regras para voluntários
			</label>
			<p id="{id}-error" class="error" role="status">{reply.error}</p>
		</section>
	{:else}
		<p class="agreed">Você já concordou com as regras para voluntários. {@render link('Ler de novo')}</p>
	{/if}
{/if}

<style>
	section {
		margin-top: var(--space-6);
	}
	h3 {
		margin: 0 0 var(--space-1);
		font: 700 22px/28px var(--font-display);
	}
	p {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.changed {
		margin-bottom: var(--space-2);
		font-weight: 600;
	}
	.agreed {
		margin: var(--space-4) 0;
		color: var(--ink-muted);
	}
	a {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
	/* Room for the longest message, so that it moves nothing. */
	.error {
		min-height: 44px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
		line-height: 20px;
	}
</style>
