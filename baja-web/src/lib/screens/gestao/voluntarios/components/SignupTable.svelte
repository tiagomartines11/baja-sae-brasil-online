<!-- Who signed up, one person per line, with each part of the event they chose. On a phone, a small card each. -->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { SignupList } from '../signupList.svelte.ts';
	import { PART_STATE, periodLine, registrationAddress, STATE } from '../words.ts';

	let { list }: { list: SignupList } = $props();
	const items = $derived(list.current?.items ?? []);
</script>

<table class:is-loading={list.isLoading} aria-busy={list.isLoading}>
	<thead>
		<tr><th class="name">Nome</th><th class="role">Papel</th><th class="registration">Cadastro</th><th>Inscrição</th></tr>
	</thead>
	<tbody>
		<!-- Another answer is another list: no line slides to a new place. -->
		{#key items}
			{#each items as item (item.id)}
				<tr>
					<td class="name">
						<div class="person">
							<PersonPhoto code={item.photo} name={item.name} />
							<div>
								{#if item.registration_id !== null}<a href={registrationAddress(list.program, item.registration_id)}>{item.name}</a>{:else}<strong>{item.name}</strong>{/if}
								{#if item.nickname !== null}<span class="muted">{item.nickname}</span>{/if}
								<span class="muted when">{item.state === 'cancelada' ? 'Cancelada' : item.sent_at === null ? 'Importada' : `Enviada em ${momentLabel(item.sent_at)}`}</span>
								{#if item.is_out_of_audience}<span class="when"><StatusFlag kind="warn" text="Fora do público" /></span>{/if}
							</div>
						</div>
					</td>
					<td class="role">{item.role ?? 'Sem cargo'}</td>
					<td class="registration">
						{#if item.registration === null}<span class="muted">Sem cadastro</span>{:else}<StatusFlag kind={STATE[item.registration].flag} text={STATE[item.registration].text} />{/if}
					</td>
					<td>
						{#each item.rounds as round (round.code)}
							<div class="round">
								<strong>{round.name}</strong>: {PART_STATE[round.state]}
								{#each round.available as period (period.from)}<div>{periodLine(period)}</div>{/each}
								{#if round.preferences.length > 0}<div class="muted">Prefere: {round.preferences.join(', ')}</div>{/if}
							</div>
						{/each}
					</td>
				</tr>
			{/each}
		{/key}
	</tbody>
</table>

<style>
	table {
		width: 100%;
		border-collapse: collapse;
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
		padding: var(--space-3) var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		vertical-align: top;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	.name {
		width: 28%;
	}
	.role {
		width: 160px;
	}
	.registration {
		width: 160px;
	}
	/* The photo beside the name. Its place is there with or without one. */
	.person {
		display: flex;
		gap: var(--space-3);
	}
	.person > div {
		flex: 1;
		min-width: 0;
	}
	.name a,
	.name strong {
		font: 600 16px/24px var(--font-data);
	}
	.name a {
		color: var(--link);
	}
	.muted {
		color: var(--ink-muted);
	}
	.when {
		display: block;
		font-size: 15px;
	}
	.round + .round {
		margin-top: var(--space-2);
	}
	@media (max-width: 899px) {
		table,
		tbody,
		tr,
		td {
			display: block;
		}
		thead {
			display: none;
		}
		tbody tr {
			padding: var(--space-3) 0;
			border-bottom: 1px solid var(--line);
		}
		tbody td:nth-child(n) {
			width: auto;
			padding: 2px 0;
			border: 0;
		}
	}
</style>
