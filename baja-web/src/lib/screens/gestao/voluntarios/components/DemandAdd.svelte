<!-- The fast way to write a day: an activity, who for, a number, Enter, and the next one. Everything else is in "Com mais detalhes". -->
<script lang="ts">
	import { quickChoices, type Demand } from '../demand.ts';
	import type { DemandBoard } from '../demandBoard.svelte.ts';

	let { demand, board, day, onmore }: { demand: Demand; board: DemandBoard; day: string | null; onmore: () => void } = $props();
	let activity = $state<number | null>(null);
	const choices = $derived(quickChoices(demand));
	/** Its place in the list. The first one is anybody. */
	let role = $state(0);
	let people = $state<number | null>(null);
	let select = $state<HTMLSelectElement>();
	let number = $state<HTMLInputElement>();

	async function add(event: SubmitEvent) {
		event.preventDefault();
		if (activity === null) {
			board.say('Escolha a atividade.', true);
			return select?.focus();
		}
		if (!Number.isInteger(people) || (people ?? 0) < 1) {
			board.say('Escreva quantas pessoas.', true);
			return number?.focus();
		}
		const typed = { activity, role, people };
		const saving = board.add({ activities: [activity], people: people ?? 0, day, ...choices[role].data });
		activity = people = null;
		role = 0;
		select?.focus();
		// Refused: what was typed comes back, unless the next one is already being typed.
		if (!(await saving) && activity === null && role === 0 && people === null) ({ activity, role, people } = typed);
	}
</script>

<form onsubmit={add} aria-label="Nova linha">
	<label class="activity">
		<span>Atividade</span>
		<select class="input" bind:this={select} bind:value={activity}>
			<option value={null}>Escolha</option>
			{#each demand.activities as { id, name, level, may_use } (id)}<option value={id} disabled={!may_use}>{'\u00a0\u00a0\u00a0'.repeat(level)}{name}</option>{/each}
		</select>
	</label>
	<label class="role">
		<span>Cargo</span>
		<select class="input" bind:value={role}>{#each choices as { name }, index (name)}<option value={index}>{name}</option>{/each}</select>
	</label>
	<label class="people"><span>Pessoas</span><input class="input" type="number" inputmode="numeric" min="1" max="1000" bind:this={number} bind:value={people} /></label>
	<button type="submit" class="button primary">Adicionar</button>
	<button type="button" class="button quiet" onclick={onmore}>Com mais detalhes</button>
</form>

<style>
	form {
		display: flex;
		flex-wrap: wrap;
		align-items: end;
		gap: var(--space-2) var(--space-3);
		margin-top: var(--space-4);
	}
	label {
		display: grid;
		gap: var(--space-1);
	}
	.activity {
		flex: 1 1 220px;
		max-width: 420px;
	}
	.role {
		flex: 0 1 200px;
	}
	.people {
		width: 96px;
	}
	button {
		min-height: var(--size-touch);
	}
</style>
