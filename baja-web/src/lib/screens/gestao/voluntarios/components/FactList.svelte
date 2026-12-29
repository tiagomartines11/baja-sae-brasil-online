<!-- What a formula may use, with what each one means. A press writes it in the formula somebody was writing. -->
<script lang="ts">
	import type { Fact } from '../rulesEditor.svelte.ts';

	let { facts, oninsert }: { facts: Fact[]; oninsert: (code: string) => void } = $props();
	const TYPE = { sim_nao: 'sim ou não', numero: 'número', texto: 'texto' };
	// Beside the rules on a wide screen; above them on a phone, where it would be in the way.
	const isWide = matchMedia('(min-width: 1000px)').matches;
</script>

<details open={isWide}>
	<summary>O que uma fórmula pode usar</summary>
	<p>Exemplo: <code>$eventos &gt;= 1 || $comite_nacional</code>. <code>||</code> é “ou”, <code>&amp;&amp;</code> é “e”. Toque em um nome para pôr na fórmula.</p>
	<ul>
		{#each facts as { code, name, type, explanation } (code)}
			<li>
				<button type="button" class="as-link" onclick={() => oninsert(code)}><code>${code}</code></button>
				<span>{name} <small>({TYPE[type]})</small></span>
				{#if explanation !== ''}<small>{explanation}</small>{/if}
			</li>
		{/each}
	</ul>
</details>

<style>
	details {
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	summary {
		padding: var(--space-3) var(--space-4);
		font: 600 16px/24px var(--font-data);
		cursor: pointer;
	}
	p {
		padding: 0 var(--space-4) var(--space-3);
		font-size: 15px;
	}
	ul {
		max-height: 60vh;
		margin: 0;
		padding: 0 var(--space-4) var(--space-3);
		overflow-y: auto;
		list-style: none;
	}
	li {
		display: grid;
		justify-items: start;
		padding: var(--space-1) 0 var(--space-2);
		border-top: 1px solid var(--line);
		line-height: 20px;
	}
	button {
		min-height: 32px;
	}
	small {
		color: var(--ink-muted);
		font-size: 14px;
	}
	code {
		font-size: 15px;
		overflow-wrap: anywhere;
	}
</style>
