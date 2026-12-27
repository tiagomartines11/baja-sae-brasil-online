<!--
	A list of choices arranged in titled groups: an event's results under the
	organisers' groups, or the events under their years.

	Each group has its title, a line above it, and its entries indented under
	the title, so it is clear where one group ends and the next begins.
	Entries that belong to no group are not indented.
-->
<script lang="ts">
	export interface ListGroup {
		/** Null for entries that belong to no group. */
		title: string | null;
		entries: { value: string; label: string }[];
	}

	let {
		groups,
		selectedValue,
		onSelect,
		roomy = false
	}: {
		groups: ListGroup[];
		selectedValue: string | null;
		onSelect: (value: string) => void;
		/** Taller rows, for fingers. */
		roomy?: boolean;
	} = $props();
</script>

<div class="list" class:roomy>
	{#each groups as group (group.title)}
		<div class="group" class:titled={group.title !== null}>
			{#if group.title !== null}<div class="group-title">{group.title}</div>{/if}
			{#each group.entries as entry (entry.value)}
				<button
					type="button"
					aria-current={entry.value === selectedValue ? 'page' : undefined}
					onclick={() => onSelect(entry.value)}
				>
					{entry.label}
				</button>
			{/each}
		</div>
	{/each}
</div>

<style>
	.group {
		padding: var(--space-2) 0;
	}
	/* A line between groups. */
	.group + .group {
		border-top: 1px solid var(--line);
	}
	.group-title {
		padding: var(--space-1) var(--space-3) var(--space-1);
		color: var(--ink);
		font: 600 13px/20px var(--font-data);
	}
	button {
		display: block;
		width: 100%;
		min-height: 40px;
		padding: 0 var(--space-3);
		border: 0;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink-muted);
		font: 500 15px/20px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	/* Entries of a titled group sit further in than the title. */
	.titled button {
		padding-left: calc(var(--space-3) + var(--space-4));
	}
	button:hover {
		background: var(--surface-raised);
		color: var(--ink);
	}
	button[aria-current='page'] {
		background: var(--action-soft);
		color: var(--ink);
		font-weight: 600;
		box-shadow: inset 3px 0 0 var(--action);
	}
	.roomy button {
		min-height: var(--size-touch);
		font-size: 17px;
	}
	.roomy .group-title {
		font-size: 14px;
	}
</style>
