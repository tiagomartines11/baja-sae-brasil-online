<!-- The form of a permanent team, or of a new one. -->
<script lang="ts">
	import { goto } from '$app/navigation';
	import type { School, Team } from '#lib/api/appClient.ts';
	import { askBeforeLosing } from '#lib/screens/configurar/unsaved.ts';
	import FormField from './FormField.svelte';
	import { NETWORKS, teamForm, teamValues } from './forms.ts';
	import { registryAddress, schoolAddress, teamAddress } from './place.ts';
	import SaveBar from './SaveBar.svelte';
	import { Saving } from './saving.svelte.ts';

	let {
		program,
		team,
		hasCars,
		schools,
		onchange
	}: {
		program: string;
		/** Null for a new one. */
		team: Team | null;
		hasCars: boolean;
		schools: School[];
		/** Something was saved: load it again. */
		onchange: () => void;
	} = $props();

	// The form starts with the team as it was opened, and is the person's from then on.
	// svelte-ignore state_referenced_locally
	let form = $state(teamForm(team));
	// svelte-ignore state_referenced_locally
	const saving = new Saving(team?.version);
	let asksToDelete = $state(false);
	const id = $props.id();

	/** The form as it was opened or last saved. */
	let saved = $state.raw(JSON.stringify(form));
	askBeforeLosing(() => JSON.stringify(form) !== saved);

	async function save(event: SubmitEvent) {
		event.preventDefault();
		const sent = JSON.stringify(form);
		if (team === null) {
			const done = await saving.send('POST', `/team?prog=${program}`, teamValues(form));
			if (done?.id == null) return;
			saved = sent;
			await goto(teamAddress(program, done.id), { replaceState: true });
			return;
		}
		if ((await saving.send('PUT', `/team?prog=${program}&id=${team.id}`, teamValues(form))) !== null) {
			saved = sent;
			onchange();
			saving.said = { kind: 'info', text: 'Equipe salva.' };
		}
	}

	async function remove() {
		if (team !== null && (await saving.send('DELETE', `/team?prog=${program}&id=${team.id}`, {})) !== null) {
			saved = JSON.stringify(form);
			await goto(registryAddress(program), { replaceState: true });
		}
		asksToDelete = false;
	}
</script>

<form onsubmit={save} aria-label="Equipe">
	<FormField id="{id}-name" label="Nome da equipe" help="Não muda o nome dos carros em evento nenhum." wrong={saving.wrong.name}>
		<input id="{id}-name" type="text" bind:value={form.name} maxlength="100" autocomplete="off" aria-describedby="{id}-name-about" />
	</FormField>
	<FormField id="{id}-campus" label="Escola" wrong={saving.wrong.campus_id}>
		<select id="{id}-campus" bind:value={form.campus_id} aria-describedby="{id}-campus-about">
			<option value={null}>Escolha</option>
			{#each schools as school (school.id)}
				{#each school.campuses as campus (campus.id)}
					<option value={campus.id}>{school.name}{school.campuses.length > 1 ? `, campus ${campus.name}` : ''}{school.active && campus.active ? '' : ' (inativa)'}</option>
				{/each}
			{/each}
		</select>
	</FormField>
	<p class="help">A escola não está na lista? <a href={schoolAddress(program, 'new')}>Criar a escola</a></p>
	<div class="pair">
		<FormField id="{id}-short" label="Nome curto" wrong={saving.wrong.short_name}>
			<input id="{id}-short" type="text" bind:value={form.short_name} maxlength="100" autocomplete="off" aria-describedby="{id}-short-about" />
		</FormField>
		<FormField id="{id}-founded" label="Ano de fundação" wrong={saving.wrong.founded}>
			<input id="{id}-founded" type="number" bind:value={form.founded} min="1950" max="2100" aria-describedby="{id}-founded-about" />
		</FormField>
	</div>
	<FormField id="{id}-text" label="Texto da página da equipe" help="Até 1000 letras, sem formatação." wrong={saving.wrong.text}>
		<textarea id="{id}-text" rows="5" bind:value={form.text} maxlength="1000" aria-describedby="{id}-text-about"></textarea>
	</FormField>
	<FormField id="{id}-site" label="Site" help="Começa com https:// ou http://." wrong={saving.wrong.site}>
		<input id="{id}-site" type="text" inputmode="url" bind:value={form.site} maxlength="500" autocomplete="off" aria-describedby="{id}-site-about" />
	</FormField>
	<fieldset>
		<legend>Redes sociais</legend>
		<p class="help" class:wrong={saving.wrong.social !== undefined}>{saving.wrong.social ?? 'O endereço completo da página, com https://.'}</p>
		<div class="pair">
			{#each NETWORKS as network (network.id)}
				<FormField id="{id}-{network.id}" label={network.label}>
					<input id="{id}-{network.id}" type="text" inputmode="url" bind:value={form.social[network.id]} maxlength="500" autocomplete="off" />
				</FormField>
			{/each}
		</div>
	</fieldset>
	{#if team !== null}
		<label class="check"><input type="checkbox" bind:checked={form.active} /> Ativa</label>
	{/if}
	<SaveBar {saving} {schools}>
		{#if team !== null && !hasCars}
			{#if asksToDelete}
				<button type="button" class="button" disabled={saving.isSending} onclick={remove}>Apagar mesmo</button>
			{:else}
				<button type="button" class="button quiet" onclick={() => (asksToDelete = true)}>Apagar a equipe</button>
			{/if}
		{/if}
	</SaveBar>
</form>

<style>
	form {
		max-width: var(--size-prose);
	}
	.pair {
		display: grid;
		gap: 0 var(--space-4);
	}
	@media (min-width: 600px) {
		.pair {
			grid-template-columns: 1fr 1fr;
		}
	}
	.help {
		min-height: 20px;
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.help.wrong {
		color: var(--danger);
		font-weight: 600;
	}
	.help a {
		color: var(--link);
	}
	fieldset {
		min-width: 0;
		margin: var(--space-4) 0 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
		font: 600 18px/24px var(--font-data);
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
