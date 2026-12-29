<!-- What somebody with a place still has to answer or to sign, in one part of the event. -->
<script lang="ts">
	import { itemPath, toDoText, type SignupPart } from '../nextStep.ts';

	let { event, part }: { event: string; part: SignupPart } = $props();
</script>

<div class="to-do">
	<h4>O que pedimos para você</h4>
	{#each part.to_do as item (item.code)}
		<div class="item">
			<div class="about">
				<strong>{item.name}</strong>
				<p class:late={item.is_late} class:good={item.is_done}>{toDoText(item)}</p>
				{#if item.help !== null && !item.is_done}<p>{item.help}</p>{/if}
				{#if item.document?.text?.url}<a href={item.document.text.url} target="_blank" rel="noopener noreferrer">Ler o texto<span class="visually-hidden">: {item.name} (abre em outra aba)</span></a>{/if}
			</div>
			{#if item.kind === 'questions'}
				<a class="button" class:primary={!item.is_done} href={itemPath(event, part.code, item.code)}>{item.is_done ? 'Mudar' : 'Responder'}<span class="visually-hidden">: {item.name}</span></a>
			{:else if item.document !== null && item.document.address !== null}
				<a class="button" class:primary={!item.is_done} href={item.document.address} target="_blank" rel="noopener noreferrer">{item.is_done ? 'Abrir' : 'Assinar'}<span class="visually-hidden">: {item.name} (abre em outra aba)</span></a>
			{/if}
		</div>
	{/each}
</div>

<style>
	.to-do {
		width: 100%;
		margin-top: var(--space-4);
	}
	h4 {
		margin: 0;
		font: 600 16px/24px var(--font-data);
	}
	.item {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
	}
	.about {
		min-width: 0;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	p {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
		overflow-wrap: anywhere;
	}
	.late {
		color: var(--warn);
	}
	.good {
		color: var(--ok);
	}
	.about a {
		display: inline-block;
		padding: var(--space-2) 0;
		color: var(--link);
	}
	.button {
		flex: none;
	}
</style>
