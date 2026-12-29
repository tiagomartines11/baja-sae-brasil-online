<!-- One line, or a few, to type in a card of the profile. Not shown when this person is not asked for it. -->
<script lang="ts">
	import type { HTMLInputAttributes } from 'svelte/elements';
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import FieldFrame from './FieldFrame.svelte';

	let {
		draft,
		path,
		label,
		maxlength,
		rows = 1,
		isOptional,
		...input
	}: {
		draft: CardDraft;
		path: string;
		label: string;
		maxlength: number;
		/** More than one: a <textarea>. */
		rows?: number;
		/** Only for a field of a list; the others say it themselves (card.fields). */
		isOptional?: boolean;
	} & Pick<HTMLInputAttributes, 'inputmode' | 'autocomplete' | 'type' | 'disabled'> = $props();

	const asked = $derived(draft.card.fields[path]);
	const value = $derived(draft.read(path) as string);
</script>

{#if asked !== undefined || path.includes('.')}
	<FieldFrame {draft} {path} {label} why={asked?.why} isOptional={isOptional ?? (asked !== undefined && !asked.is_required)}>
		{#snippet children({ id, describedBy, isWrong })}
			{#if rows > 1}
				<textarea
					{id}
					class="input"
					{rows}
					{maxlength}
					aria-describedby={describedBy}
					aria-invalid={isWrong}
					{value}
					oninput={(event) => draft.write(path, event.currentTarget.value)}
					onblur={() => draft.leave(path)}
				></textarea>
			{:else}
				<input
					{id}
					class="input"
					type="text"
					{maxlength}
					{...input}
					aria-describedby={describedBy}
					aria-invalid={isWrong}
					{value}
					oninput={(event) => draft.write(path, event.currentTarget.value)}
					onblur={() => draft.leave(path)}
				/>
			{/if}
		{/snippet}
	</FieldFrame>
{/if}
