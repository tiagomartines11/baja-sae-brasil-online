<!--
	One person of a day. HR touches the name to pick them up, and then a place to
	put them down; "Ver resumo" is beside it. For whoever moves nobody, the name
	opens the summary at once.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import type { AllocatedPerson } from '../allocation.ts';

	let { person, note, outside = '', isPicked = false, onpick, onshow, children }: {
		person: AllocatedPerson;
		/** Under the name: their role, or where they are. */
		note: string;
		/** "pediu Projeto": they work outside what they asked for. */
		outside?: string;
		isPicked?: boolean;
		/** Left out: this user moves nobody. */
		onpick?: () => void;
		onshow: () => void;
		/** What is not right about them here. */
		children?: Snippet;
	} = $props();
</script>

<li class:picked={isPicked}>
	<div>
		<button type="button" class="name" aria-pressed={onpick === undefined ? undefined : isPicked} onclick={onpick ?? onshow}>
			<PersonPhoto code={null} name={person.name} pixels={36} />
			<span><strong>{person.name}</strong><small>{note}{#if outside !== ''}<em>{note === '' ? '' : ' · '}{outside}</em>{/if}</small></span>
		</button>
		{#if onpick !== undefined}<button type="button" class="summary" onclick={onshow}>Ver resumo<span class="visually-hidden"> de {person.name}</span></button>{/if}
	</div>
	{@render children?.()}
</li>

<style>
	li {
		/* The names only a screen reader reads stay inside their line. */
		position: relative;
		border-bottom: 1px solid var(--line);
	}
	.picked {
		background: var(--action-soft);
		box-shadow: inset 3px 0 0 var(--action);
	}
	div {
		display: flex;
		align-items: stretch;
	}
	button {
		border: 0;
		background: none;
		cursor: pointer;
		/* The bar at the bottom of the page is never over what the keyboard is on. */
		scroll-margin-bottom: 104px;
	}
	.name {
		display: flex;
		flex: 1;
		align-items: center;
		gap: var(--space-2);
		min-width: 0;
		min-height: 52px;
		padding: var(--space-1) var(--space-2);
		color: var(--ink);
		text-align: left;
	}
	.name > span {
		min-width: 0;
	}
	.name:hover,
	.summary:hover {
		background: var(--action-soft);
	}
	strong {
		display: block;
		font: 600 16px/22px var(--font-data);
		overflow-wrap: anywhere;
	}
	small {
		display: block;
		min-height: 20px;
		color: var(--ink-muted);
		font: 400 14px/20px var(--font-body);
		overflow-wrap: anywhere;
	}
	em {
		color: var(--warn);
		font-style: normal;
	}
	.summary {
		flex: none;
		padding: 0 var(--space-2);
		color: var(--link);
		font: 400 15px/20px var(--font-body);
		text-decoration: underline;
	}
</style>
