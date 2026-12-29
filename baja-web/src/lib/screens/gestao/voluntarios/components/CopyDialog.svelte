<!-- Lines to other days. It only adds: a day that already has the very same line keeps one. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { DemandLine } from '../demand.ts';
	import type { DemandBoard } from '../demandBoard.svelte.ts';

	let { lines, what, days, board, onclose }: { lines: DemandLine[]; what: string; days: string[]; board: DemandBoard; onclose: () => void } = $props();
	let chosen = $state<string[]>([]);

	async function send() {
		if (chosen.length === 0) throw new ApiError('Escolha pelo menos um dia.', 0, null);
		await board.copy(lines, chosen);
	}
</script>

<ConfirmDialog title="Copiar para outros dias" confirmLabel="Copiar" confirm={send} {onclose}>
	<p>{what}. O que já está nos outros dias continua lá, e uma linha igual não se repete.</p>
	<fieldset>
		<legend>Para</legend>
		{#each days as day (day)}<label class="choice"><input type="checkbox" value={day} bind:group={chosen} /> {dayLabel(day)}</label>{/each}
	</fieldset>
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-1);
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
	}
</style>
