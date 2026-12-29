<!-- The courses somebody took or is taking: one block for each, all saved together. -->
<script lang="ts">
	import { tick } from 'svelte';
	import type { CardDraft, CourseRow } from '../cardDraft.svelte.ts';
	import ChoiceField from './ChoiceField.svelte';
	import SuggestField from './SuggestField.svelte';
	import TextField from './TextField.svelte';

	type Levels = { code: string; label: string }[];
	let { draft, levels, oldLevels }: { draft: CardDraft; levels: Levels; /** Not offered any more, and somebody still has it. */ oldLevels: Levels } = $props();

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
	/** One that nobody can choose any more is there only for who has it. */
	const options = $derived(
		[...levels, ...oldLevels.filter(({ code }) => draft.card.code === 'education' && draft.card.data.items.some(({ level }) => level === code))].map(({ code, label }) => ({ value: code, label }))
	);
	const yearLabel = (finished: boolean | null) => (finished === false ? 'Ano em que deve concluir' : 'Ano em que concluiu');
</script>

<div class="courses" bind:this={list}>
	<!-- By position: a course has nothing else that is its own while it is typed. -->
	{#each courses as course, index (index)}
		<fieldset class="course">
			<legend>{courses.length === 1 ? 'Curso' : `Curso ${index + 1}`}</legend>
			<ChoiceField {draft} path="items.{index}.level" label="Nível" {options} />
			<SuggestField {draft} path="items.{index}.course" label="Nome do curso" about="course" maxlength={120} isOptional />
			<SuggestField {draft} path="items.{index}.school" label="Escola ou universidade" about="school" maxlength={200} isOptional={draft.isOldLevel(index)} />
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
