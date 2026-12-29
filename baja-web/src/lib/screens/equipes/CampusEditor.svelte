<!-- One campus of a school, to be changed; or one more. -->
<script lang="ts">
	import type { Campus, School } from '#lib/api/appClient.ts';
	import CampusFields from './CampusFields.svelte';
	import { campusForm, campusValues } from './forms.ts';
	import SaveBar from './SaveBar.svelte';
	import { Saving } from './saving.svelte.ts';

	let {
		program,
		school,
		campus,
		schools,
		ondone,
		onclose
	}: {
		program: string;
		school: School;
		/** Null for one more. */
		campus: Campus | null;
		schools: School[];
		/** It was saved, and what to tell the person. */
		ondone: (said: string) => void;
		onclose: () => void;
	} = $props();

	// The form starts with the campus as it was opened, and is the person's from then on.
	// svelte-ignore state_referenced_locally
	let form = $state(campusForm(campus));
	// svelte-ignore state_referenced_locally
	const saving = new Saving(campus?.version);
	let asksToDelete = $state(false);

	const path = $derived(`/campus?prog=${program}${campus === null ? `&school=${school.id}` : `&id=${campus.id}`}`);

	async function save(event: SubmitEvent) {
		event.preventDefault();
		if ((await saving.send(campus === null ? 'POST' : 'PUT', path, campusValues(form))) !== null) ondone('Campus salvo.');
	}

	async function remove() {
		if ((await saving.send('DELETE', path, {})) !== null) ondone('Campus apagado.');
		asksToDelete = false;
	}
</script>

<form onsubmit={save} aria-label={campus === null ? 'Novo campus' : `Campus ${campus.name}`}>
	<CampusFields bind:form wrong={saving.wrong} isNew={campus === null} />
	<SaveBar {saving} {schools}>
		<button type="button" class="button" onclick={onclose}>Voltar sem salvar</button>
		{#if campus !== null && campus.teams === 0 && school.campuses.length > 1}
			{#if asksToDelete}
				<button type="button" class="button" disabled={saving.isSending} onclick={remove}>Apagar mesmo</button>
			{:else}
				<button type="button" class="button quiet" onclick={() => (asksToDelete = true)}>Apagar o campus</button>
			{/if}
		{/if}
	</SaveBar>
</form>
