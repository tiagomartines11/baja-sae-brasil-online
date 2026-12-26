<!-- Each part of an event the person signed up for, and where they stand in it. -->
<script lang="ts">
	import { partText, type SignupPart } from '../nextStep.ts';

	let { parts, onwithdraw }: { parts: SignupPart[]; onwithdraw?: (part: SignupPart) => void } = $props();
	/** The height of each row when "Desistir" was pressed. It has less to say after that, and the next one must not jump up. */
	let held = $state<Record<string, number>>({});
	function withdraw(part: SignupPart, row: HTMLElement | null) {
		held[part.code] = row?.offsetHeight ?? 0;
		onwithdraw?.(part);
	}
	const GOOD = ['selecionado', 'confirmado'];
</script>

<ul>
	{#each parts as part (part.code)}
		<li style:min-height="{held[part.code] ?? 0}px">
			<div>
				<strong>{part.name}</strong>
				<span class="state" class:good={GOOD.includes(part.state)}>{part.label}</span>
				{#if partText(part) !== null}<p>{partText(part)}</p>{/if}
			</div>
			{#if onwithdraw && ['inscrito', 'selecionado', 'confirmado', 'lista_de_espera'].includes(part.state)}
				<button type="button" class="as-link" onclick={(event) => withdraw(part, event.currentTarget.closest('li'))}>Desistir<span class="visually-hidden"> de {part.name}</span></button>
			{/if}
		</li>
	{/each}
</ul>

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	strong {
		display: block;
		font: 600 16px/22px var(--font-data);
	}
	.state {
		font: 600 16px/24px var(--font-data);
	}
	.good {
		color: var(--ok);
	}
	p {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	button {
		flex: none;
	}
</style>
