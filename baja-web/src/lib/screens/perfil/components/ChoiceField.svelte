<!-- One of a few, to touch: a level, a shirt size, yes or no. -->
<script lang="ts" generics="Choice extends string | boolean">
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import FieldFrame from './FieldFrame.svelte';

	let {
		draft,
		path,
		label,
		options,
		columns = 2,
		onpick
	}: {
		draft: CardDraft;
		path: string;
		label: string;
		options: { value: Choice; label: string }[];
		columns?: number;
		onpick?: () => void;
	} = $props();

	const asked = $derived(draft.card.fields[path]);
</script>

{#if asked !== undefined || path.includes('.')}
	<FieldFrame {draft} {path} {label} why={asked?.why} isOptional={asked !== undefined && !asked.is_required} isGroup>
		{#snippet children({ id, describedBy })}
			<div class="choices" style:grid-template-columns="repeat({columns}, minmax(0, 1fr))">
				{#each options as option (option.value)}
					<label class="choice">
						<input
							type="radio"
							name={id}
							aria-describedby={describedBy}
							checked={draft.read(path) === option.value}
							onchange={() => {
								draft.write(path, option.value);
								onpick?.();
							}}
						/>
						{option.label}
					</label>
				{/each}
			</div>
		{/snippet}
	</FieldFrame>
{/if}

<style>
	.choices {
		display: grid;
		gap: var(--space-2);
	}
</style>
