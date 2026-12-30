<!-- What a save would change in the results, compared with what is published now. -->
<script lang="ts">
	import ChangesTable from './ChangesTable.svelte';
	import type { ConfigChanges } from './configApi.ts';
	import { awardChangeLines, count } from './texts.ts';

	let { changes }: { changes: ConfigChanges } = $props();

	const tables = $derived([
		...changes.resultados.map((one) => ({ key: `r ${one.id}`, title: `Resultado ${one.name}`, cars: one.cars })),
		...changes.provas.map((one) => ({ key: `p ${one.id}`, title: `Pontos da prova ${one.name}`, cars: one.cars }))
	]);
</script>

{#if tables.length === 0}
	<p>Nenhum ponto e nenhum resultado muda.</p>
{/if}
{#each tables as table (table.key)}
	<h4>{table.title}: {count(table.cars.length, 'carro muda', 'carros mudam')}</h4>
	<ChangesTable cars={table.cars} />
{/each}
{#if changes.unchanged.length > 0}
	<p class="same">Continuam iguais: {changes.unchanged.map((one) => one.name).join(', ')}.</p>
{/if}
{#if changes.awards.length > 0}
	<div class="awards">
		<h4>Premiações que alguém precisa conferir depois</h4>
		<ul>
			{#each changes.awards as award, index (index)}
				{#each awardChangeLines(award) as line (line)}<li><strong>{award.name ?? 'Uma premiação que ainda não foi publicada'}:</strong> {line}</li>{/each}
			{/each}
		</ul>
		<p>Salvar aqui não muda nenhuma premiação.</p>
	</div>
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
	.same {
		margin-top: var(--space-3);
		color: var(--ink-muted);
	}
	.awards {
		margin-top: var(--space-4);
		padding: var(--space-2) var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.awards h4 {
		margin-top: 0;
	}
	ul {
		margin: 0 0 var(--space-1);
		padding-left: var(--space-6);
	}
	li {
		overflow-wrap: anywhere;
	}
	.unsent {
		margin-top: var(--space-3);
		padding: var(--space-2) var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
</style>
