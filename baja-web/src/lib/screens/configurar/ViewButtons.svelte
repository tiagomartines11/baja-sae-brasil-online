<!-- A row of buttons of which one is on: the views of an editor, and what it shows next to them. -->
<script lang="ts" generics="Key extends string">
	let {
		label,
		views,
		chosen,
		isEven = false,
		onchoose
	}: {
		label: string;
		/** `count` comes after the name; its place is there also while it is ''. */
		views: { key: Key; name: string; count?: string; isDisabled?: boolean }[];
		chosen: Key;
		/** As wide as there is room, in parts that a new count does not move. */
		isEven?: boolean;
		onchoose: (key: Key) => void;
	} = $props();
</script>

<div class="views" class:even={isEven} role="group" aria-label={label}>
	{#each views as { key, name, count, isDisabled } (key)}
		<button type="button" class:counts={count !== undefined} aria-pressed={chosen === key} disabled={isDisabled} onclick={() => onchoose(key)}>{#if count === undefined}{name}{:else}{name} <span class="count">{count}</span>{/if}</button>
	{/each}
</div>

<style>
	.views {
		display: flex;
	}
	button {
		min-height: 44px;
		padding: var(--space-1) var(--space-4);
		border: 1px solid var(--line-strong);
		border-left-width: 0;
		background: transparent;
		color: var(--ink);
		font: 600 16px/24px var(--font-data);
		cursor: pointer;
	}
	button:first-child {
		border-left-width: 1px;
		border-radius: var(--radius-control) 0 0 var(--radius-control);
	}
	button:last-child {
		border-radius: 0 var(--radius-control) var(--radius-control) 0;
	}
	button[aria-pressed='true'] {
		background: var(--action-soft);
		box-shadow: inset 0 -3px 0 var(--action);
	}
	button:disabled {
		opacity: 0.5;
		cursor: default;
	}
	button:focus-visible {
		z-index: 1;
	}
	.even {
		margin-bottom: var(--space-2);
	}
	.even button {
		flex: 1 1 0;
		padding: var(--space-1);
		font-size: 15px;
	}
	.even .counts {
		flex-grow: 1.35;
	}
	/* Its place is there before the number is, and fits two digits. */
	.count {
		display: inline-block;
		min-width: 4ch;
		text-align: left;
	}
</style>
