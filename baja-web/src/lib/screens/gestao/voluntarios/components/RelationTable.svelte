<!--
	What people answered about their relations with teams: each text whole, so
	that HR reads it here, without opening the record. Nothing is ticked
	beforehand, and nothing here is guessed from the text.
-->
<script lang="ts">
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { teamsAnswer } from '#lib/screens/perfil/cards.ts';
	import { isWaitingForEvaluation, type RegistrationList } from '../registrationList.svelte.ts';
	import { registrationAddress, relationState, STATE, tookItBack, type RegistrationItem } from '../words.ts';

	let { list, mayEvaluate, onevaluate }: { list: RegistrationList; mayEvaluate: boolean; onevaluate: (item: RegistrationItem) => void } = $props();
	const items = $derived(list.current?.items ?? []);
	const areAllMarked = $derived(list.canBeMarked.length > 0 && list.markedItems.length === list.canBeMarked.length);
</script>

<!-- Also when there is nothing to mark: without it the list would jump up. -->
{#if mayEvaluate}
	<label class="all">
		<input type="checkbox" checked={areAllMarked} disabled={list.canBeMarked.length === 0} onchange={(event) => list.markAll(event.currentTarget.checked)} />
		Já li todas desta página: marcar todas
	</label>
{/if}
<ul class:is-loading={list.isLoading} aria-busy={list.isLoading}>
	{#key items}
		{#each items as item (item.id)}
			{@const state = relationState(item.relation ?? { is_waiting: false, result: null })}
			<li>
				{#if mayEvaluate}
					<span class="mark">
						{#if isWaitingForEvaluation(item)}
							<label>
								<input type="checkbox" checked={list.marked.includes(item.id)} onchange={(event) => list.mark(item.id, event.currentTarget.checked)} />
								<span class="visually-hidden">Marcar {item.name}</span>
							</label>
						{/if}
					</span>
				{/if}
				<div class="who">
					<a href={registrationAddress(list.program, item.id)}>{item.name}</a>
					<span>Cadastro: {STATE[item.state].text}</span>
				</div>
				<p class="text">
					{item.relation === null ? '' : teamsAnswer(item.relation)}
					{#if item.relation !== null && tookItBack(item.relation) !== null}<small>{tookItBack(item.relation)}</small>{/if}
				</p>
				<div class="result">
					<StatusFlag kind={state.flag} text={state.text} />
					{#if mayEvaluate && item.relation !== null && (item.relation.is_waiting || item.relation.result !== null)}
						<button type="button" class="button" aria-label="Avaliar {item.name}" onclick={() => onevaluate(item)}>Avaliar</button>
					{/if}
				</div>
			</li>
		{/each}
	{/key}
</ul>

<style>
	ul {
		max-width: var(--size-content);
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--line-strong);
		list-style: none;
	}
	.is-loading {
		opacity: 0.6;
	}
	li {
		display: grid;
		grid-template-columns: 44px 1fr;
		gap: var(--space-2);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	/* Without the boxes, the text starts at the edge. */
	li:not(:has(.mark)) {
		grid-template-columns: 0 1fr;
	}
	li > :not(.mark) {
		grid-column: 2;
		min-width: 0;
	}
	.mark {
		grid-row: 1 / span 3;
	}
	.mark label {
		display: flex;
		justify-content: center;
		min-height: 44px;
		padding-top: 2px;
		cursor: pointer;
	}
	input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	.all {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
		padding-left: 12px;
		cursor: pointer;
	}
	.who a {
		display: block;
		color: var(--link);
		font: 600 16px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.who span {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.text {
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 15px;
	}
	.result {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2);
	}
	@media (min-width: 900px) {
		li,
		li:not(:has(.mark)) {
			grid-template-columns: 44px 240px 1fr 210px;
		}
		li:not(:has(.mark)) {
			grid-template-columns: 0 240px 1fr 210px;
		}
		.mark,
		li > :not(.mark) {
			grid-row: 1;
			grid-column: auto;
		}
		li > .who {
			grid-column: 2;
		}
		.result {
			display: grid;
			align-content: start;
			justify-items: start;
		}
	}
</style>
