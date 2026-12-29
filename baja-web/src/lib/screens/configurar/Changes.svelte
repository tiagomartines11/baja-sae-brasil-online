<!-- What a save would change in the results, compared with what is published now. -->
<script lang="ts">
	import type { ConfigChanges } from './configApi.ts';
	import { count } from './texts.ts';

	let { changes }: { changes: ConfigChanges } = $props();

	/** Cars shown before "Mostrar todos". */
	const FEW = 8;
	let open = $state<string[]>([]);

	const tables = $derived([
		...changes.resultados.map((one) => ({ key: `r ${one.id}`, title: `Resultado ${one.name}`, cars: one.cars })),
		...changes.provas.map((one) => ({ key: `p ${one.id}`, title: `Pontos da prova ${one.name}`, cars: one.cars.map((car) => ({ ...car, position: null })) }))
	]);
	const place = (position: number | null) => (position === null ? 'sem posição' : `${position}º`);
</script>

{#if tables.length === 0}
	<p>Nenhum ponto e nenhum resultado muda.</p>
{/if}
{#each tables as table (table.key)}
	{@const shown = open.includes(table.key) ? table.cars : table.cars.slice(0, FEW)}
	<h4>{table.title}: {count(table.cars.length, 'carro muda', 'carros mudam')}</h4>
	<table>
		<thead><tr><th scope="col">Carro</th><th scope="col">O que muda</th></tr></thead>
		<tbody>
			{#each shown as car, index (index)}
				<tr>
					<th scope="row">{car.car} <span>{car.team}</span></th>
					<td>
						{#if car.position !== null && car.position.before !== car.position.after}
							<div>Posição: {place(car.position.before)} → <strong>{place(car.position.after)}</strong></div>
						{/if}
						{#each car.values as value (value.name)}
							<div>{value.name}: {value.before ?? '(vazio)'} → <strong>{value.after ?? '(vazio)'}</strong></div>
						{/each}
					</td>
				</tr>
			{/each}
		</tbody>
	</table>
	{#if shown.length < table.cars.length}
		<button type="button" class="button" onclick={() => (open = [...open, table.key])}>Mostrar todos os {table.cars.length} carros</button>
	{/if}
{/each}
{#if changes.unchanged.length > 0}
	<p class="same">Continuam iguais: {changes.unchanged.map((one) => one.name).join(', ')}.</p>
{/if}
{#if changes.unsent === null}
	<p class="same">Não foi possível saber se há notas ainda nos celulares dos juízes.</p>
{:else if changes.unsent > 0}
	<p class="unsent">
		{count(changes.unsent, 'nota desta prova ainda está', 'notas desta prova ainda estão')} nos celulares dos juízes, digitadas no formulário de agora. Se os campos mudarem, elas podem ser recusadas.
	</p>
{/if}

<style>
	h4 {
		margin: var(--space-4) 0 var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	table {
		width: 100%;
		border-collapse: collapse;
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
	thead th {
		color: var(--ink-muted);
	}
	th[scope='row'] {
		width: 40%;
		font-weight: 600;
	}
	th span {
		color: var(--ink-muted);
		font-weight: 500;
	}
	.button {
		margin-top: var(--space-2);
	}
	.same {
		margin-top: var(--space-3);
		color: var(--ink-muted);
	}
	.unsent {
		margin-top: var(--space-3);
		padding: var(--space-2) var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
</style>
