<!-- "Conta": one car's calculation, step by step, with the numbers in the place of the names. The server worked it out. -->
<script lang="ts">
	import { GROUPS, GROUP_KEYS, keyOf, replaceNames, shownValue, type Preview } from './provaModel.ts';

	let { car, selected }: { car: NonNullable<Preview['car']>; /** The formula open in "Fórmulas", as "pontos/ACEPTS". */ selected: string } = $props();

	type Step = (typeof car.steps)[number];
	let box = $state<HTMLElement>();
	// To the chosen formula, inside this panel only; the panel is what the places are measured from.
	$effect(() => {
		const step = selected === '' ? null : box?.querySelector<HTMLElement>(`[data-step="${CSS.escape(selected)}"]`);
		const panel = box?.parentElement;
		if (step && panel) panel.scrollTop = step.offsetTop - panel.clientHeight / 3;
	});

	function withNumbers(step: Step): string {
		const values = new Map(step.values.map(({ name, value }) => [name, value]));
		return replaceNames(step.formula, (name) => (values.has(name) ? shownValue(values.get(name)) : null));
	}
	const result = (step: Step) => (step.result === null ? 'vazio' : typeof step.result === 'number' ? shownValue(step.result).replace('.', ',') : step.result);
</script>

<div bind:this={box}>
	{#if car.steps.length === 0}
		<p>{car.has_score ? 'Esta prova não tem fórmulas.' : 'Este carro não tem nota. Digite números em "Tela do juiz" para ver a conta.'}</p>
	{/if}
	<!-- Another answer, other elements: a longer line does not push what somebody is reading, it takes its place. -->
	{#key car}{#each GROUP_KEYS as group (group)}
		{@const steps = car.steps.filter((step) => step.group === group)}
		{#if steps.length > 0}
			<h3>{GROUPS[group]}</h3>
			<ol>
				{#each steps as step (step.name)}
					{@const key = keyOf([group, step.name])}
					<li data-step={key} class:selected={key === selected} aria-current={key === selected ? 'true' : undefined}>
						<p class="result"><strong>{step.name}</strong> = <output class:failed={step.failed}>{step.failed ? 'deu erro, fica vazio' : result(step)}</output></p>
						<code>{withNumbers(step)}</code>
					</li>
				{/each}
			</ol>
		{/if}
	{/each}{/key}
	{#if car.disqualified}<p>Carro desclassificado: não recebe pontos.</p>{/if}
</div>

<style>
	h3 {
		margin: var(--space-3) 0 var(--space-1);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
	}
	h3:first-child {
		margin-top: 0;
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) var(--space-3);
		border-left: 4px solid transparent;
		border-bottom: 1px solid var(--line);
	}
	.selected {
		border-left-color: var(--action);
		background: var(--action-soft);
	}
	.result {
		font: 500 16px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.failed {
		color: var(--danger);
	}
	code {
		color: var(--ink-muted);
		font: 13px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		overflow-wrap: anywhere;
	}
</style>
