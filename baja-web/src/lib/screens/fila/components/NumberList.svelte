<!--
	The numbers, to look one up or to correct it. A row never moves by itself:
	one that leaves the queue stays, grey, until the person brings the list up
	to date.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import Plate from '#lib/screens/resultados/components/Plate.svelte';
	import { find, isOpen, keepRows, outdatedRows, type Content, type ManagedNumber } from '../managing.ts';
	import { STATUS_NAMES, timeLeft } from '../texts.ts';

	let {
		numbers,
		notices,
		now,
		onpick
	}: {
		numbers: ManagedNumber[];
		notices: Content['notices'];
		now: number;
		onpick: (number: ManagedNumber) => void;
	} = $props();

	let search = $state('');
	let showsAll = $state(false);

	const found = $derived(find(numbers, search, !showsAll).map(({ number }) => number));
	const byNumber = $derived(new Map(numbers.map((number) => [number.number, number])));
	let rows = $state.raw<number[]>([]);
	$effect(() => {
		const kept = keepRows(untrack(() => rows), found);
		if (kept.length !== untrack(() => rows.length)) rows = kept;
	});
	const outdated = $derived(outdatedRows(rows, found));

	/** The person's own doing, so the rows may move. */
	function bringUpToDate() {
		rows = found;
	}

	const NOTICES = { pending: 'Aviso saindo', sent: 'Avisada', no_subscriber: 'Sem aviso no celular', failed: 'Aviso não enviado', late: 'Aviso ainda não saiu', captured: 'Aviso só capturado' };

	function about(number: ManagedNumber): string {
		const texts = [STATUS_NAMES[number.status]];
		if (number.status === 'at_door' && number.until_ms !== null) {
			const left = timeLeft(number.until_ms, now);
			texts[0] = left.isOver ? 'Na porta, tempo esgotado' : `Na porta, ${left.text}`;
		}
		const notice = isOpen(number.status) ? notices.findLast((one) => one.number === number.number) : undefined;
		if (notice !== undefined) texts.push(NOTICES[notice.state]);
		return texts.join(' · ');
	}
</script>

<section aria-label="Senhas">
	<div class="tools">
		<input
			type="search"
			aria-label="Buscar carro, senha ou equipe"
			placeholder="Buscar carro ou equipe"
			bind:value={
				() => search,
				(typed) => {
					search = typed;
					bringUpToDate();
				}
			}
		/>
		<label>
			<input
				type="checkbox"
				bind:checked={
					() => showsAll,
					(checked) => {
						showsAll = checked;
						bringUpToDate();
					}
				}
			/>
			Mostrar todas
		</label>
	</div>
	<div class="state">
		<span>{found.length === 1 ? '1 senha' : `${found.length} senhas`}{showsAll ? '' : ' na fila'}</span>
		<!-- Keeps its place when there is nothing to do. -->
		<button type="button" class="button" class:unneeded={outdated === 0} onclick={bringUpToDate}>Atualizar a lista ({outdated})</button>
	</div>
	<ul>
		{#each rows as row (row)}
			{@const number = byNumber.get(row)}
			{#if number !== undefined}
				<li class:ended={!isOpen(number.status)}>
					<span class="number">{number.number}</span>
					<Plate carNumber={number.car} />
					<span class="text">
						<span class="team">{number.team ?? ''}</span>
						<span class="about">{about(number)}</span>
					</span>
					<button type="button" class="button" aria-label="Mudar a senha {number.number}, carro {number.car}" onclick={() => onpick(number)}>Mudar</button>
				</li>
			{/if}
		{/each}
	</ul>
</section>

<style>
	.tools {
		display: flex;
		align-items: center;
		gap: var(--space-3);
	}
	input[type='search'] {
		flex: 1;
		min-width: 0;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		/* Under 16px an iPhone zooms the page in. */
		font: 500 16px/24px var(--font-data);
	}
	label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: var(--size-touch);
		font: 600 15px/20px var(--font-data);
	}
	input[type='checkbox'] {
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	.state {
		display: flex;
		align-items: center;
		justify-content: space-between;
		height: 56px;
		color: var(--ink-muted);
		font: 600 15px/20px var(--font-data);
	}
	.unneeded {
		visibility: hidden;
	}
	ul {
		margin: 0;
		padding: 0;
		border-top: 1px solid var(--line);
		list-style: none;
	}
	li {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		height: 60px;
		border-bottom: 1px solid var(--line);
	}
	.number {
		flex: none;
		width: 40px;
		font: 700 24px/28px var(--font-display);
		font-variant-numeric: tabular-nums;
		text-align: right;
	}
	.text {
		display: grid;
		flex: 1;
		min-width: 0;
	}
	.team,
	.about {
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.team {
		font: 600 16px/22px var(--font-data);
	}
	.about {
		color: var(--ink-muted);
		font: 500 14px/18px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	.ended .number,
	.ended .team {
		color: var(--ink-faint);
	}
</style>
