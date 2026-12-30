<!-- The fields of a car, the same for a new one and for one that is there. -->
<script lang="ts">
	import FormField from '#lib/screens/equipes/FormField.svelte';
	import { ABROAD, stateOptions, type CarForm } from './cars.ts';

	let {
		form = $bindable(),
		storedState,
		wrong,
		isLocked = false
	}: { form: CarForm; storedState: string | null; wrong: Record<string, string>; /** Only to read. */ isLocked?: boolean } = $props();
	const id = $props.id();
</script>

<FormField id="{id}-name" label="Nome no evento" help="É o que aparece nos resultados." wrong={wrong.name}>
	<input id="{id}-name" type="text" readonly={isLocked} bind:value={form.name} maxlength="100" autocomplete="off" aria-describedby="{id}-name-about" />
</FormField>
<FormField id="{id}-school" label="Escola" wrong={wrong.school}>
	<input id="{id}-school" type="text" readonly={isLocked} bind:value={form.school} maxlength="100" autocomplete="off" aria-describedby="{id}-school-about" />
</FormField>
<div class="pair">
	<FormField id="{id}-city" label="Cidade" wrong={wrong.city}>
		<input id="{id}-city" type="text" readonly={isLocked} bind:value={form.city} maxlength="100" autocomplete="off" aria-describedby="{id}-city-about" />
	</FormField>
	<FormField id="{id}-state" label="Estado" wrong={wrong.state}>
		<select id="{id}-state" disabled={isLocked} bind:value={form.state} aria-describedby="{id}-state-about">
			<option value="">Sem estado</option>
			{#each stateOptions(storedState) as state (state)}<option value={state}>{state === ABROAD ? 'Exterior' : state}</option>{/each}
		</select>
	</FormField>
	<FormField id="{id}-short" label="Nome curto" help="Para a transmissão ao vivo." wrong={wrong.short_name}>
		<input id="{id}-short" type="text" readonly={isLocked} bind:value={form.short_name} maxlength="100" autocomplete="off" aria-describedby="{id}-short-about" />
	</FormField>
	<FormField id="{id}-shortschool" label="Nome curto da escola" help="Para a transmissão ao vivo." wrong={wrong.short_school}>
		<input id="{id}-shortschool" type="text" readonly={isLocked} bind:value={form.short_school} maxlength="100" autocomplete="off" aria-describedby="{id}-shortschool-about" />
	</FormField>
</div>

<style>
	.pair {
		display: grid;
		gap: 0 var(--space-4);
	}
	@media (min-width: 600px) {
		.pair {
			grid-template-columns: 1fr 1fr;
		}
	}
</style>
