<!--
	What the kitchen cooks: how many people cannot eat what, on each day. Nobody by
	name. Whoever cooks does not log in: HR or SAE's staff print it, or send it by
	WhatsApp.
-->
<script lang="ts">
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { namesAddress } from './addresses.ts';
	import { API, kitchenTable, unconfirmedLine, type Kitchen, type KitchenList, type Row } from './kitchen.ts';
	import MessageDialog from './MessageDialog.svelte';

	let { round }: { round: Kitchen } = $props();
	const screen = loadScreen<KitchenList>(() => `${API}/list?round=${round.id}`);
	let isSending = $state(false);
	let message = $state('');

	function send() {
		message = '';
		isSending = true;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver a lista da cozinha.">
	{#snippet children(list: KitchenList)}
		{@const { hasNoDay, everybody, restrictions, unknown } = kitchenTable(list)}
		{@const columns = 1 + list.days.length + (hasNoDay ? 1 : 0)}
		{@const unconfirmed = unconfirmedLine(list.unconfirmed)}
		<div class="actions no-print">
			<button type="button" class="button" onclick={send}>Copiar para o WhatsApp</button>
			<button type="button" class="button" onclick={() => window.print()}>Imprimir</button>
			{#if round.may_name}<a class="button" href={namesAddress(round.id)}>Dar nome ao que escreveram</a>{/if}
		</div>
		<p class="message no-print" role="status">{message}</p>
		<!-- svelte-ignore a11y_no_noninteractive_tabindex (it scrolls, also with the keyboard) -->
		<div class="frame" role="region" aria-label="Restrições por dia" tabindex="0">
			<table>
				<thead>
					<tr>
						<th scope="col">Restrição</th><th scope="col">Pessoas</th>
						{#each list.days as day (day)}<th scope="col">{dayLabel(day)}</th>{/each}
						{#if hasNoDay}<th scope="col">Ainda sem dia</th>{/if}
					</tr>
				</thead>
				<tbody>{@render line(everybody)}</tbody>
				<tbody>
					{#each restrictions as row (row.key)}{@render line(row)}{:else}<tr><td class="none" colspan={columns + 1}>Nenhuma restrição informada até agora.</td></tr>{/each}
				</tbody>
				<tbody class="unknown">
					<tr><th scope="rowgroup" colspan={columns + 1}>Ainda não sabemos o que estas pessoas não podem comer</th></tr>
					{#each unknown as row (row.key)}{@render line(row)}{/each}
				</tbody>
			</table>
		</div>
		<ul>
			<li>Quem tem duas restrições conta nas duas.</li>
			<li>Cada pessoa conta nos dias em que trabalha.{#if hasNoDay}&nbsp;“Ainda sem dia”: tem vaga, e ainda não sabemos em que dia vai trabalhar.{/if}</li>
			{#if unconfirmed !== null}<li>{unconfirmed}</li>{/if}
			<li class="no-print">São dados de saúde: use só para preparar a comida. Fica registrado quem abriu esta lista, e quando.</li>
		</ul>
	{/snippet}
</LoadedPage>

{#if isSending}<MessageDialog {round} oncopied={() => (message = 'Copiado. Agora cole na conversa do WhatsApp.')} onclose={() => (isSending = false)} />{/if}

{#snippet line(row: Row)}
	<tr><th scope="row">{row.name}</th>{#each row.cells as people, index (index)}<td class:zero={people === 0}>{people}</td>{/each}</tr>
{/snippet}

<style>
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-4);
	}
	/* Its room is always there, so that the table does not jump. */
	.message {
		min-height: 24px;
		margin: var(--space-2) 0;
		line-height: 24px;
	}
	.frame {
		overflow-x: auto;
	}
	table {
		border-collapse: collapse;
		font-variant-numeric: tabular-nums;
	}
	th,
	td {
		min-width: 76px;
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		text-align: right;
		vertical-align: top;
	}
	th {
		font: 600 15px/20px var(--font-data);
	}
	thead th {
		vertical-align: bottom;
	}
	th:first-child {
		position: sticky;
		left: 0;
		min-width: 148px;
		max-width: 320px;
		background: var(--bg);
		text-align: left;
		overflow-wrap: anywhere;
	}
	.unknown th[scope='rowgroup'] {
		padding-top: var(--space-6);
		max-width: none;
	}
	td:nth-child(2) {
		font-weight: 600;
	}
	.zero {
		color: var(--ink-muted);
		font-weight: 400;
	}
	.none {
		text-align: left;
	}
	ul {
		margin: var(--space-4) 0 0;
		padding-left: var(--space-6);
		color: var(--ink-muted);
	}
	/* On paper the whole table, without scrolling. */
	@media print {
		.no-print {
			display: none;
		}
		.frame {
			overflow: visible;
		}
		th:first-child {
			position: static;
			background: none;
		}
	}
</style>
