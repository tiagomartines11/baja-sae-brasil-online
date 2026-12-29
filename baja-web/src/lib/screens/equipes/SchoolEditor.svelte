<!--
	One school and its campuses, or a new school with its first campus. A
	school is shared by every program, so changing one takes whoever manages the
	teams of all the programs that use it. The others see it and may add a campus.
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import type { Campus, School } from '#lib/api/appClient.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { askBeforeLosing } from '#lib/screens/configurar/unsaved.ts';
	import CampusEditor from './CampusEditor.svelte';
	import CampusFields from './CampusFields.svelte';
	import FormField from './FormField.svelte';
	import { campusForm, campusValues, schoolForm, schoolValues } from './forms.ts';
	import { registryAddress, schoolAddress } from './place.ts';
	import { cityText } from './registry.ts';
	import SaveBar from './SaveBar.svelte';
	import { Saving } from './saving.svelte.ts';

	let {
		program,
		school,
		schools,
		onchange
	}: {
		program: string;
		/** Null for a new one. */
		school: School | null;
		schools: School[];
		/** Something was saved: load it again. */
		onchange: () => void;
	} = $props();

	// The form starts with the school as it was opened, and is the person's from then on.
	// svelte-ignore state_referenced_locally
	let form = $state(schoolForm(school));
	let firstCampus = $state(campusForm(null));
	// svelte-ignore state_referenced_locally
	const saving = new Saving(school?.version);
	let asksToDelete = $state(false);
	/** The campus whose form is open. */
	let editing = $state<number | 'new' | null>(null);
	let saidOfCampus = $state('');

	/** The form as it was opened or last saved. */
	const typed = $derived(JSON.stringify([form, school === null ? firstCampus : null]));
	// svelte-ignore state_referenced_locally
	let saved = $state.raw(typed);
	askBeforeLosing(() => typed !== saved);

	const id = $props.id();
	const isLocked = $derived(school !== null && !school.can_change);
	const teams = $derived(school?.campuses.reduce((sum, campus) => sum + campus.teams, 0) ?? 0);

	async function save(event: SubmitEvent) {
		event.preventDefault();
		const sent = typed;
		if (school === null) {
			const done = await saving.send('POST', `/school?prog=${program}`, { ...schoolValues(form), campus: campusValues(firstCampus) });
			if (done?.id == null) return;
			saved = sent;
			onchange();
			await goto(schoolAddress(program, done.id), { replaceState: true });
			return;
		}
		if ((await saving.send('PUT', `/school?prog=${program}&id=${school.id}`, schoolValues(form))) !== null) {
			saved = sent;
			onchange();
			saving.said = { kind: 'info', text: 'Escola salva.' };
		}
	}

	async function remove() {
		if (school !== null && (await saving.send('DELETE', `/school?prog=${program}&id=${school.id}`, {})) !== null) {
			saved = typed;
			await goto(registryAddress(program, 'escolas'), { replaceState: true });
			onchange();
		}
		asksToDelete = false;
	}

	function campusDone(said: string) {
		editing = null;
		saidOfCampus = said;
		onchange();
	}

	const campusUse = (campus: Campus) => (campus.teams === 1 ? '1 equipe' : `${campus.teams} equipes`);
</script>

<p class="back"><a href={registryAddress(program, 'escolas')}>← Escolas</a></p>
<h1>{school === null ? 'Nova escola' : school.name}</h1>

{#if school !== null && isLocked}
	<Notice kind="warn" title="Esta escola também é de outro programa">
		Há equipes de {school.programs.join(', ')} aqui. Só quem cuida das equipes de todos eles muda os dados da escola. Você pode acrescentar um campus.
	</Notice>
{/if}

<form onsubmit={save} aria-label="Escola">
	<fieldset disabled={isLocked}>
		<FormField id="{id}-name" label="Nome da escola" help="Completo, como nos resultados. Até 100 letras." wrong={saving.wrong.name}>
			<input id="{id}-name" type="text" bind:value={form.name} maxlength="100" autocomplete="off" aria-describedby="{id}-name-about" />
		</FormField>
		<div class="pair">
			<FormField id="{id}-short" label="Nome curto" wrong={saving.wrong.short_name}>
				<input id="{id}-short" type="text" bind:value={form.short_name} maxlength="100" autocomplete="off" aria-describedby="{id}-short-about" />
			</FormField>
			<FormField id="{id}-initials" label="Sigla" wrong={saving.wrong.initials}>
				<input id="{id}-initials" type="text" bind:value={form.initials} maxlength="20" autocomplete="off" aria-describedby="{id}-initials-about" />
			</FormField>
		</div>
		<FormField id="{id}-site" label="Site" help="Começa com https:// ou http://." wrong={saving.wrong.site}>
			<input id="{id}-site" type="text" inputmode="url" bind:value={form.site} maxlength="500" autocomplete="off" aria-describedby="{id}-site-about" />
		</FormField>
		{#if school !== null}
			<label class="check"><input type="checkbox" bind:checked={form.active} /> Ativa</label>
		{:else}
			<h2>O campus</h2>
			<p class="help">Toda escola tem pelo menos um. Outros podem vir depois.</p>
			<CampusFields bind:form={firstCampus} wrong={saving.wrong} prefix="campus_" isNew />
		{/if}
	</fieldset>
	<SaveBar {saving} {schools} canSave={!isLocked}>
		{#if school !== null && teams === 0 && !isLocked}
			{#if asksToDelete}
				<button type="button" class="button" disabled={saving.isSending} onclick={remove}>Apagar mesmo</button>
			{:else}
				<button type="button" class="button quiet" onclick={() => (asksToDelete = true)}>Apagar a escola</button>
			{/if}
		{/if}
	</SaveBar>
</form>

{#if school !== null}
	<h2>Campus</h2>
	<ul>
		{#each school.campuses as campus (campus.id)}
			<li>
				{#if editing === campus.id}
					<CampusEditor {program} {school} {campus} {schools} ondone={campusDone} onclose={() => (editing = null)} />
				{:else}
					<strong>{campus.name}</strong>
					<p class="help">{[cityText(campus), campusUse(campus), campus.active ? '' : 'inativo'].filter(Boolean).join(' · ')}</p>
					{#if campus.can_change}
						<button type="button" class="button" aria-label="Mudar o campus {campus.name}" onclick={() => (editing = campus.id)}>Mudar</button>
					{:else}
						<p class="help">Só muda quem cuida das equipes de {campus.programs.join(', ')}.</p>
					{/if}
				{/if}
			</li>
		{/each}
		{#if editing === 'new'}
			<li><CampusEditor {program} {school} campus={null} {schools} ondone={campusDone} onclose={() => (editing = null)} /></li>
		{/if}
	</ul>
	{#if editing !== 'new'}
		<button type="button" class="button" onclick={() => (editing = 'new')}>Acrescentar um campus</button>
	{/if}
	<p class="saidOfCampus" role="status">{saidOfCampus}</p>
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
		overflow-wrap: anywhere;
	}
	h2 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	.back a {
		color: var(--link);
	}
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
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
	ul {
		display: grid;
		gap: var(--space-3);
		margin: 0 0 var(--space-3);
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-4);
		border-radius: var(--radius-panel);
		background: var(--surface);
		overflow-wrap: anywhere;
	}
	.help {
		color: var(--ink-muted);
		font-size: 15px;
	}
	li .button {
		margin-top: var(--space-2);
	}
	.saidOfCampus {
		min-height: 48px;
		padding: var(--space-3) 0;
		color: var(--ok);
		font: 600 16px/24px var(--font-data);
	}
</style>
