<!-- The courses somebody took or is taking: one block for each, all saved together. -->
<script lang="ts">
	import { tick } from 'svelte';
	import type { CardDraft, CourseRow } from '../cardDraft.svelte.ts';
	import ChoiceField from './ChoiceField.svelte';
	import TextField from './TextField.svelte';

	let { draft, levels }: { draft: CardDraft; levels: { code: string; label: string }[] } = $props();

	const courses = $derived(draft.read('items') as CourseRow[]);
	let list = $state<HTMLElement>();

	async function add() {
		draft.addCourse();
		await tick();
		list?.querySelector<HTMLElement>('.course:last-of-type input')?.focus();
	}
	async function remove(index: number) {
		draft.removeCourse(index);
		await tick();
		list?.querySelector<HTMLElement>('.add')?.focus();
	}
	const yearLabel = (finished: boolean | null) => (finished === false ? 'Ano em que deve concluir' : 'Ano em que concluiu');
</script>

<div class="courses" bind:this={list}>
	<!-- By position: a course has nothing else that is its own while it is typed. -->
	{#each courses as course, index (index)}
		<fieldset class="course">
			<legend>{courses.length === 1 ? 'Curso' : `Curso ${index + 1}`}</legend>
			<ChoiceField {draft} path="items.{index}.level" label="Nível" options={levels.map(({ code, label }) => ({ value: code, label }))} />
			<TextField {draft} path="items.{index}.course" label="Curso" maxlength={120} isOptional />
			<TextField {draft} path="items.{index}.school" label="Onde" maxlength={200} isOptional />
			<ChoiceField
				{draft}
				path="items.{index}.finished"
				label="Já concluiu?"
				options={[{ value: true, label: 'Sim' }, { value: false, label: 'Ainda não' }]}
				onpick={() => draft.leave(`items.${index}.year`)}
			/>
			<TextField {draft} path="items.{index}.year" label={yearLabel(course.finished)} maxlength={4} inputmode="numeric" />
			<button type="button" class="as-link" onclick={() => remove(index)}>Remover este curso</button>
		</fieldset>
	{/each}
	<p class="error" role="status">{draft.errors.items ?? ''}</p>
	<button type="button" class="button add" onclick={add}>{courses.length === 0 ? 'Adicionar curso' : 'Adicionar outro curso'}</button>
</div>

<style>
	.course {
		min-width: 0;
		margin: 0 0 var(--space-4);
		padding: var(--space-3) var(--space-4) var(--space-1);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	legend {
		padding: 0 var(--space-2);
		font: 600 16px/24px var(--font-data);
	}
	.error {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
		font-weight: 600;
	}
	.add {
		margin-bottom: var(--space-4);
	}
</style>
