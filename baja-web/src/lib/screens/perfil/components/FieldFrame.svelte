<!--
	Around every field of the profile: its name, why we ask, the field itself,
	and a place that always has room for what is wrong or for a suggestion, so
	that nothing moves when they come.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import type { CardDraft } from '../cardDraft.svelte.ts';

	let {
		draft,
		path,
		label,
		why = '',
		isOptional = false,
		isGroup = false,
		children
	}: {
		draft: CardDraft;
		/** "phone", or "items.0.year" for a field of a list. */
		path: string;
		label: string;
		why?: string;
		isOptional?: boolean;
		/** More than one thing to press: a <fieldset> instead of a <label>. */
		isGroup?: boolean;
		/** The field. It gets the ids to put in id and aria-describedby. */
		children: Snippet<[{ id: string; describedBy: string; isWrong: boolean }]>;
	} = $props();

	const id = $derived(`${draft.card.code}-${path.replaceAll('.', '-')}`);
	const error = $derived(draft.errors[path]);
	const suggestion = $derived(error === undefined ? draft.suggestions[path] : undefined);
	const ids = $derived({ id, describedBy: `${id}-why ${id}-message`, isWrong: error !== undefined });
</script>

{#snippet title()}{label}{#if isOptional}&nbsp;<span class="optional">(opcional)</span>{/if}{/snippet}

{#snippet rest()}
	{#if why !== ''}<p id="{id}-why" class="why">{why}</p>{/if}
	{@render children(ids)}
	<!-- role=status: read out when it changes, without interrupting. -->
	<p id="{id}-message" class="message" class:wrong={error !== undefined} role="status">
		{#if error !== undefined}{error}{:else if suggestion !== undefined}
			Você quis dizer <button type="button" class="as-link" onclick={() => draft.acceptSuggestion(path)}>{suggestion}</button>?
		{/if}
	</p>
{/snippet}

{#if isGroup}
	<fieldset class="field" data-path={path}>
		<legend class="title">{@render title()}</legend>
		{@render rest()}
	</fieldset>
{:else}
	<div class="field" data-path={path}>
		<label class="title" for={id}>{@render title()}</label>
		{@render rest()}
	</div>
{/if}

<style>
	.field {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	.title {
		display: block;
		padding: 0;
		font: 600 16px/24px var(--font-data);
	}
	.optional {
		color: var(--ink-muted);
		font-weight: 500;
	}
	.why {
		margin-bottom: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	/* Two lines, whatever it holds. */
	.message {
		height: 44px;
		padding-top: var(--space-1);
		overflow: hidden;
		font-size: 15px;
		line-height: 20px;
	}
	.message.wrong {
		color: var(--danger);
		font-weight: 600;
	}
	.message button {
		min-height: 0;
		overflow-wrap: anywhere;
	}
</style>
