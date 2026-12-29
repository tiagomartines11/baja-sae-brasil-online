<!-- The fields of a campus. In the form of a new school they are part of it, with "prefix" in the names of what is wrong. -->
<script lang="ts">
	import FormField from './FormField.svelte';
	import { STATES, type CampusForm } from './forms.ts';

	let {
		form = $bindable(),
		wrong,
		prefix = '',
		isNew
	}: { form: CampusForm; wrong: Record<string, string>; prefix?: string; isNew: boolean } = $props();

	const id = $props.id();
	const isAbroad = $derived(form.country.trim().toUpperCase() !== 'BR');
</script>

<div class="pair">
	<FormField id="{id}-city" label="Cidade" wrong={wrong[`${prefix}city`]}>
		<input id="{id}-city" type="text" bind:value={form.city} maxlength="100" autocomplete="off" aria-describedby="{id}-city-about" />
	</FormField>
	<FormField id="{id}-name" label="Nome do campus" help="Sem nome próprio, deixe vazio: fica o da cidade." wrong={wrong[`${prefix}name`]}>
		<input id="{id}-name" type="text" bind:value={form.name} maxlength="150" autocomplete="off" aria-describedby="{id}-name-about" />
	</FormField>
	<FormField id="{id}-country" label="País" help="Duas letras: BR, AR." wrong={wrong[`${prefix}country`]}>
		<input id="{id}-country" type="text" bind:value={form.country} maxlength="2" autocomplete="off" aria-describedby="{id}-country-about" />
	</FormField>
	<FormField id="{id}-state" label="Estado" help="Só no Brasil." wrong={wrong[`${prefix}state`]}>
		<select id="{id}-state" bind:value={form.state} disabled={isAbroad} aria-describedby="{id}-state-about">
			<option value="">–</option>
			{#each STATES as state (state)}<option>{state}</option>{/each}
		</select>
	</FormField>
	<FormField id="{id}-short" label="Nome curto do campus" wrong={wrong[`${prefix}short_name`]}>
		<input id="{id}-short" type="text" bind:value={form.short_name} maxlength="100" autocomplete="off" aria-describedby="{id}-short-about" />
	</FormField>
</div>
{#if !isNew}
	<label class="check"><input type="checkbox" bind:checked={form.active} /> Ativo</label>
{/if}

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
	.check {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: var(--size-touch);
		font: 600 16px/24px var(--font-data);
	}
	.check input {
		width: 22px;
		height: 22px;
		accent-color: var(--action);
	}
</style>
