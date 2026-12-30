<!--
	The provas a resultado reads: one line that says which, always as tall, and
	the whole list when it is pressed. Nothing else opens it.
-->
<script lang="ts">
	import { provasLine } from './texts.ts';

	let {
		provas = $bindable(),
		eventProvas,
		isLocked = false
	}: {
		/** The ticked ones. */
		provas: string[];
		eventProvas: { id: string; name: string }[];
		/** Only to read: it still opens. */
		isLocked?: boolean;
	} = $props();

	/** Kept in the list after being unticked, so that no choice disappears under the pointer. */
	let missing = $state<string[]>([]);
	$effect.pre(() => {
		const unknown = provas.filter((prova) => !missing.includes(prova) && !eventProvas.some((one) => one.id === prova));
		if (unknown.length > 0) missing = [...missing, ...unknown];
	});
	/** Those of the event, and any other the config names: a prova that was deleted is shown, not dropped. */
	const choices = $derived([
		...eventProvas.map((prova) => ({ id: prova.id, label: `${prova.id} · ${prova.name}` })),
		...missing.map((prova) => ({ id: prova, label: `${prova} (não existe neste evento)` }))
	]);
	/** The others keep their place: a prova ticked and unticked again changes nothing. */
	function tick(prova: string, isOn: boolean) {
		provas = isOn ? [...provas, prova] : provas.filter((one) => one !== prova);
	}
</script>

<details>
	<summary>{provasLine(provas)}</summary>
	<div class="provas" role="group" aria-label="Provas que ele lê">
		{#each choices as prova (prova.id)}
			<label><input type="checkbox" checked={provas.includes(prova.id)} disabled={isLocked} onchange={(event) => tick(prova.id, event.currentTarget.checked)} /> {prova.label}</label>
		{/each}
	</div>
</details>

<style>
	details {
		margin-bottom: var(--space-3);
	}
	summary {
		overflow: hidden;
		height: 44px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		font: 600 16px/42px var(--font-data);
		white-space: nowrap;
		text-overflow: ellipsis;
		cursor: pointer;
	}
	summary:hover {
		border-color: var(--action);
	}
	.provas {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
		padding: var(--space-2) var(--space-3);
	}
	label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
		font: 500 16px/24px var(--font-data);
	}
	input {
		flex: none;
		width: 20px;
		height: 20px;
	}
</style>
