<!--
	The registrations, one per line. On a computer, a table; on a phone, the
	same lines, each as a small card.
-->
<script lang="ts">
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import SortHeader from './SortHeader.svelte';
	import { canApproveWithOthers, type RegistrationList } from '../registrationList.svelte.ts';
	import { registrationAddress, STATE, TO_CHECK } from '../words.ts';

	const COLUMNS = [
		{ code: 'name', label: 'Nome' }, { code: 'sent', label: 'Enviado em' }, { code: 'state', label: 'Situação' }, { code: 'rank', label: 'Cargo' }, { code: 'check', label: 'Para conferir' }
	];

	const id = $props.id();
	let { list, mayApprove }: { list: RegistrationList; mayApprove: boolean } = $props();
	const items = $derived(list.current?.items ?? []);
	const areAllMarked = $derived(list.canBeMarked.length > 0 && list.markedItems.length === list.canBeMarked.length);
</script>

<!-- On a phone the lines are cards, and there is no header to press. -->
<div class="order">
	<label for="{id}-order">Ordem</label>
	<select id="{id}-order" class="input" value={list.sort} onchange={(event) => list.sortBy(event.currentTarget.value)}>
		<option value="">Quem espera há mais tempo</option>
		{#each COLUMNS as { code, label } (code)}
			<option value={code}>{label}</option>
			<option value="-{code}">{label}, ao contrário</option>
		{/each}
	</select>
</div>
<table class:is-loading={list.isLoading} aria-busy={list.isLoading}>
	<thead>
		<tr>
			{#if mayApprove}
				<th class="mark">
					<label title="Marcar todos os que não têm nada para conferir">
						<input type="checkbox" checked={areAllMarked} disabled={list.canBeMarked.length === 0} onchange={(event) => list.markAll(event.currentTarget.checked)} />
						<span class="on-phone">Marcar todos os que não têm nada para conferir</span>
						<span class="visually-hidden on-computer">Marcar todos os que não têm nada para conferir</span>
					</label>
				</th>
			{/if}
			{#each COLUMNS as { code, label } (code)}<SortHeader {list} {code} {label} />{/each}
		</tr>
	</thead>
	<tbody>
		<!-- Another answer is another list: no line of the old one slides to
		     its place in the new one. -->
		{#key items}
			{#each items as item (item.id)}
				<tr>
					{#if mayApprove}
						<td class="mark">
							{#if canApproveWithOthers(item)}
								<label>
									<input type="checkbox" checked={list.marked.includes(item.id)} onchange={(event) => list.mark(item.id, event.currentTarget.checked)} />
									<span class="visually-hidden">Marcar {item.name}</span>
								</label>
							{/if}
						</td>
					{/if}
					<td class="name">
						<div class="person">
							<PersonPhoto code={item.photo} name={item.name} />
							<div>
								<a href={registrationAddress(list.program, item.id)}>{item.name}</a>
								{#if item.nickname !== null}<span class="nickname">{item.nickname}</span>{/if}
							</div>
						</div>
					</td>
					<td class="sent">{item.sent_at === null ? 'Nunca' : momentLabel(item.sent_at)}</td>
					<td class="state"><StatusFlag kind={STATE[item.state].flag} text={STATE[item.state].text} /></td>
					<td class="rank">
						{#if item.rank !== null}{item.rank.name}{:else if item.suggested_rank !== null}<span class="suggested">Sugerido: {item.suggested_rank.name}</span>{/if}
					</td>
					<td class="check">
						{#each item.to_check as reason (reason)}<StatusFlag kind="warn" text={TO_CHECK[reason].short} />{/each}
							{#if item.mistakes > 0}<StatusFlag kind="info" text="Apontou um erro" />{/if}
					</td>
				</tr>
			{/each}
		{/key}
	</tbody>
</table>

<style>
	table {
		width: 100%;
		max-width: var(--size-content);
		border-collapse: collapse;
		/* The columns do not follow what is in them, so another page of the
		   list does not move them. */
		table-layout: fixed;
	}
	.is-loading {
		opacity: 0.6;
	}
	th {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line-strong);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		text-align: left;
	}
	td {
		height: 56px;
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		vertical-align: middle;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	.order {
		display: none;
	}
	.mark {
		width: 52px;
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(.sent) {
		width: 140px;
	}
	thead :global(.state) {
		width: 160px;
	}
	thead :global(.rank) {
		width: 210px;
	}
	thead :global(.check) {
		width: 26%;
	}
	td.check :global(.flag) {
		margin: 2px var(--space-1) 2px 0;
	}
	.mark label {
		display: flex;
		align-items: center;
		justify-content: center;
		min-height: 40px;
		cursor: pointer;
	}
	.mark input {
		flex: none;
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	/* The photo beside the name. Its place is there with or without one. */
	.person {
		display: flex;
		align-items: center;
		gap: var(--space-3);
	}
	.person > div {
		flex: 1;
		min-width: 0;
	}
	.name a {
		color: var(--link);
		font: 600 16px/24px var(--font-data);
	}
	.nickname {
		margin-left: var(--space-2);
		color: var(--ink-muted);
	}
	.suggested {
		color: var(--ink-muted);
	}
	.on-phone {
		display: none;
	}

	@media (max-width: 899px) {
		.order {
			display: grid;
			gap: var(--space-1);
			margin-bottom: var(--space-3);
			font: 600 14px/20px var(--font-data);
		}
		table,
		thead,
		tbody {
			display: block;
		}
		thead tr {
			display: block;
		}
		thead :global(th:not(.mark)) {
			display: none;
		}
		thead .mark {
			display: block;
			width: auto;
		}
		thead .mark label {
			justify-content: flex-start;
			gap: var(--space-3);
		}
		.on-phone {
			display: inline;
		}
		.on-computer {
			display: none;
		}
		tbody tr {
			display: grid;
			grid-template-columns: 44px 1fr;
			padding: var(--space-3) 0;
			border-bottom: 1px solid var(--line);
		}
		tbody td {
			grid-column: 2;
			width: auto;
			height: auto;
			padding: 2px var(--space-2);
			border: 0;
		}
		tbody td.mark {
			grid-row: 1 / span 5;
			grid-column: 1;
			padding: 0;
		}
		.sent:is(td)::before {
			content: 'Enviado em: ';
			color: var(--ink-muted);
		}
		td:empty {
			display: none;
		}
	}
</style>
