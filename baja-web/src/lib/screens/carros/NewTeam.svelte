<!-- One more permanent team, with only what it needs: its name and its school. The rest is for the registry's own page. -->
<script lang="ts">
	import type { TeamRegistry } from '#lib/api/appClient.ts';
	import FormField from '#lib/screens/equipes/FormField.svelte';
	import { teamForm, teamValues } from '#lib/screens/equipes/forms.ts';
	import { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import { schoolAddress } from '#lib/screens/equipes/place.ts';
	import { Saving } from '#lib/screens/equipes/saving.svelte.ts';
	import QueueDialog from '#lib/screens/fila/components/QueueDialog.svelte';

	let { program, name, oncreate, onclose }: { program: string; name: string; oncreate: (team: number) => void; onclose: () => void } = $props();

	const registry = new Loaded<TeamRegistry>(() => `/teams?prog=${program}`);
	const saving = new Saving();
	// It starts with the car's name, and is the person's from then on.
	// svelte-ignore state_referenced_locally
	let form = $state({ ...teamForm(null), name });
	const id = $props.id();

	async function save(event: SubmitEvent) {
		event.preventDefault();
		const done = await saving.send('POST', `/team?prog=${program}`, teamValues(form));
		if (done?.id != null) oncreate(done.id);
	}
</script>

<QueueDialog title="Nova equipe permanente" {onclose}>
	<form onsubmit={save} aria-label="Nova equipe">
		<FormField id="{id}-name" label="Nome da equipe" wrong={saving.wrong.name}>
			<input id="{id}-name" type="text" bind:value={form.name} maxlength="100" autocomplete="off" aria-describedby="{id}-name-about" />
		</FormField>
		<FormField id="{id}-campus" label="Escola da equipe" wrong={saving.wrong.campus_id}>
			<select id="{id}-campus" bind:value={form.campus_id} disabled={registry.answer === null} aria-describedby="{id}-campus-about">
				<option value={null}>{registry.answer === null ? 'Carregando' : 'Escolha'}</option>
				{#each registry.answer?.schools ?? [] as school (school.id)}
					{#each school.campuses as campus (campus.id)}
						<option value={campus.id}>{school.name}{school.campuses.length > 1 ? `, campus ${campus.name}` : ''}</option>
					{/each}
				{/each}
			</select>
		</FormField>
		<p class="help">A escola não está na lista? <a href={schoolAddress(program, 'new')} target="_blank">Criar a escola em outra aba</a>, e depois <button type="button" onclick={() => registry.again()}>atualizar a lista</button>.</p>
		<p class="said" role="status">{saving.said?.text ?? registry.error?.message ?? ''}</p>
		<div class="end">
			<button type="submit" class="button primary" disabled={saving.isSending}>Criar a equipe</button>
			<button type="button" class="button" onclick={onclose}>Cancelar</button>
		</div>
	</form>
</QueueDialog>

<style>
	.help {
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.help a,
	.help button {
		color: var(--link);
	}
	.help button {
		padding: 0;
		border: 0;
		background: none;
		font: inherit;
		text-decoration: underline;
		cursor: pointer;
	}
	.said {
		min-height: 48px;
		color: var(--danger);
		font: 600 15px/24px var(--font-data);
	}
	.end {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
</style>
