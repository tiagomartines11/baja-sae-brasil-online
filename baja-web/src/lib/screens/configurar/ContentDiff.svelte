<!-- What is another between two versions of a config: the name, the provas and the lines of the text. -->
<script lang="ts">
	import type { Content } from './configApi.ts';
	import { diffLines } from './diff.ts';

	let { before, after, nothing = 'As duas versões são iguais.' }: { before: Content; after: Content; nothing?: string } = $props();

	const fields = $derived(
		[
			{ label: 'Nome', before: before.name, after: after.name },
			{ label: 'Provas', before: before.provas.join(', '), after: after.provas.join(', ') }
		].filter((field) => field.before !== field.after)
	);
	const lines = $derived(diffLines(before.text, after.text));
	const SAID = { removed: 'Saiu: ', added: 'Entrou: ', same: '' };
	const SIGN = { removed: '−', added: '+', same: ' ' };
</script>

{#each fields as field (field.label)}
	<p>{field.label}: <del>{field.before || '(vazio)'}</del> → <ins>{field.after || '(vazio)'}</ins></p>
{/each}
{#if lines.length > 0}
	<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
	<div class="diff" tabindex="0" role="group" aria-label="Linhas que mudam">
		{#each lines as line, index (index)}
			{#if line.kind === 'gap'}
				<div class="gap">⋯ {line.count} {line.count === 1 ? 'linha igual' : 'linhas iguais'}</div>
			{:else}
				<div class="line {line.kind}"><span class="number" aria-hidden="true">{line.line} {SIGN[line.kind]}</span><span class="visually-hidden">{SAID[line.kind]}</span>{line.text}</div>
			{/if}
		{/each}
	</div>
{:else if fields.length === 0}
	<p>{nothing}</p>
{/if}

<style>
	del {
		color: var(--danger);
	}
	ins {
		color: var(--ok);
		text-decoration: none;
	}
	.diff {
		max-height: 320px;
		margin-top: var(--space-2);
		overflow: auto;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		font: 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
	}
	.line {
		position: relative;
		padding: 0 var(--space-2) 0 72px;
		white-space: pre-wrap;
		overflow-wrap: anywhere;
		tab-size: 4;
	}
	.number {
		position: absolute;
		left: 0;
		width: 60px;
		color: var(--ink-faint);
		text-align: right;
		white-space: pre;
		user-select: none;
	}
	.removed {
		background: var(--danger-soft);
	}
	.added {
		background: var(--ok-soft);
	}
	.gap {
		padding: 2px var(--space-2) 2px 72px;
		background: var(--surface-sunken);
		color: var(--ink-muted);
	}
</style>
