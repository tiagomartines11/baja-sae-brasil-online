<!--
	The strip above a live table.

	It always takes the same height, whether or not it has something to say, so
	the table under it never moves. It tells the visitor when the data was last
	fetched and, when the ranking on screen is out of date, offers to re-sort.
-->
<script lang="ts">
	let {
		isLive,
		lastUpdateText,
		hasOrder,
		isOrderOutOfDate,
		reordersByItself,
		onReorder,
		onToggleAutomatic
	}: {
		/** False for a finished event: the data is official and never refreshed. */
		isLive: boolean;
		lastUpdateText: string;
		/** False for a tournament: a bracket has no rows to put in order. */
		hasOrder: boolean;
		isOrderOutOfDate: boolean;
		reordersByItself: boolean;
		onReorder: () => void;
		onToggleAutomatic: (enabled: boolean) => void;
	} = $props();
</script>

<div class="bar">
	<span class="when" aria-live="polite">{lastUpdateText}</span>
	{#if isLive && hasOrder}
		<label class="automatic">
			<input
				type="checkbox"
				checked={reordersByItself}
				onchange={(event) => onToggleAutomatic(event.currentTarget.checked)}
			/>
			Reordenar sozinho
		</label>
		<!-- Hidden with "visibility" so that it keeps its space when not needed. -->
		<button type="button" class:unneeded={!isOrderOutOfDate} disabled={!isOrderOutOfDate} onclick={onReorder}>
			Reordenar
		</button>
	{/if}
</div>

<style>
	.bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: flex-end;
		gap: 0 var(--space-3);
	}
	/* On a phone the text takes a line of its own and the controls go under
	   it; from 600px up everything shares one line. Either way the heights
	   are fixed. */
	.when {
		flex: 1 1 100%;
		height: 32px;
		line-height: 32px;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		color: var(--ink-muted);
		font-size: 14px;
	}
	.automatic {
		display: inline-flex;
		align-items: center;
		gap: var(--space-2);
		min-height: var(--size-touch);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		white-space: nowrap;
		cursor: pointer;
	}
	.automatic input {
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	button {
		min-height: 40px;
		padding: 0 var(--space-4);
		border: 0;
		border-radius: var(--radius-control);
		background: var(--action);
		color: var(--on-action);
		font: 600 15px/20px var(--font-data);
		cursor: pointer;
	}
	button:hover {
		background: var(--action-hover);
	}
	button.unneeded {
		visibility: hidden;
	}
	@media (min-width: 600px) {
		.when {
			flex: 1 1 0;
			height: var(--size-touch);
			line-height: var(--size-touch);
		}
	}
</style>
