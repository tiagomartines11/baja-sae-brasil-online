<!-- The cars of one prova or resultado that a save would change. The first few, until all are asked for. -->
<script lang="ts">
	import { sortRows, type ColumnSort } from '#lib/components/columnSort.ts';
	import ColumnSortHeader from '#lib/components/ColumnSortHeader.svelte';
	import { changeSortValue, mainValue, type ChangedCar } from './changedCars.ts';

	let { cars }: { cars: ChangedCar[] } = $props();

	/** Cars shown before "Mostrar todos". */
	const FEW = 8;
	let showsAll = $state(false);
	let sort = $state.raw<ColumnSort>(null);

	const hasPositions = $derived(cars.some((car) => car.position !== undefined));
	const main = $derived(mainValue(cars));
	// All of them first, and then the first few: the best eight, and not eight in order.
	const sorted = $derived.by(() => {
		if (sort === null) return cars;
		const { column, direction } = sort;
		return sortRows(cars, (car) => changeSortValue(car, column, main), direction);
	});
	const shown = $derived(showsAll ? sorted : sorted.slice(0, FEW));

	const place = (position: number | null) => (position === null ? 'sem posição' : `${position}º`);
</script>

<table>
	<colgroup>
		<col style:width={hasPositions ? '34%' : '40%'} />
		{#if hasPositions}<col style:width="28%" />{/if}
		<col />
	</colgroup>
	<thead>
		<tr>
			<ColumnSortHeader column="car" label="Carro" {sort} onsort={(next) => (sort = next)} />
			{#if hasPositions}<ColumnSortHeader column="position" label="Posição" {sort} onsort={(next) => (sort = next)} />{/if}
			<ColumnSortHeader column="values" label="O que muda" {sort} onsort={(next) => (sort = next)} />
		</tr>
	</thead>
	<tbody>
		<!-- By place and not by car: a car with several runs has several lines. -->
		{#each shown as car, index (index)}
			<tr>
				<th scope="row">{car.car} <span>{car.team}</span></th>
				{#if car.position}
					{@const { before, after } = car.position}
					<td>
						{#if before === after}{place(after)}{:else}{place(before)} → <strong>{place(after)}</strong>{/if}
					</td>
				{/if}
				<td>
					{#each car.values as value (value.name)}
						<div>{value.name}: {value.before ?? '(vazio)'} → <strong>{value.after ?? '(vazio)'}</strong></div>
					{/each}
				</td>
			</tr>
		{/each}
	</tbody>
</table>
{#if shown.length < cars.length}
	<button type="button" class="button" onclick={() => (showsAll = true)}>Mostrar todos os {cars.length} carros</button>
{/if}

<style>
	table {
		width: 100%;
		border-collapse: collapse;
		/* Fixed widths: other cars at the top move no column. */
		table-layout: fixed;
		font: 500 15px/22px var(--font-data);
	}
	th,
	td {
		padding: var(--space-1) var(--space-2);
		border-bottom: 1px solid var(--line);
		text-align: left;
		vertical-align: top;
		overflow-wrap: anywhere;
	}
	th {
		font-weight: 600;
	}
	th span {
		color: var(--ink-muted);
		font-weight: 500;
	}
	.button {
		margin-top: var(--space-2);
	}
</style>
