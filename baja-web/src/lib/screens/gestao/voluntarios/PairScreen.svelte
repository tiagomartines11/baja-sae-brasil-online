<!--
	Two records side by side, and the question: is it the same person?

	Joining does not mix the two: one becomes part of the other, and it can be
	undone. Two different CPFs are two people, unless one was mistyped: then
	HR says which record is right, and the other number is erased.

	The table does not sort: its lines are the same things about two people, in
	the order they are on a record.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
	import { API, comparedLine, registrationAddress, signsLine, type ComparedRecord, type ManagedProgram } from './words.ts';

	let { program, id }: { program: ManagedProgram; id: string } = $props();
	type Pair = { id: number; signs: string[]; may_decide: boolean; records: ComparedRecord[] };
	const screen = loadScreen<Pair>(() => `${API}/duplicate?prog=${program.id}&pair=${encodeURIComponent(id)}`);

	let open = $state<'same' | 'different' | null>(null);
	let stays = $state('');
	let isCpfWrong = $state(false);
	let done = $state<'same' | 'different' | null>(null);
	let heading = $state<HTMLElement>();

	const LINES: [keyof ComparedRecord['says'], string][] = [
		['nickname', 'Apelido'], ['cpf', 'CPF'], ['emails', 'E-mail'], ['phone', 'Telefone'], ['forum_username', 'Usuário no fórum'], ['company', 'Empresa'], ['education', 'Formação'],
		['teams', 'Equipes'], ['history', 'Já trabalhou em'], ['signups', 'Inscrições'], ['registrations', 'Cadastro de voluntário'], ['created', 'Criado em']
	];
	const nameOf = (record: ComparedRecord) => record.names.join(' ou ');
	const areEqual = ([a, b]: ComparedRecord[], field: keyof ComparedRecord['says']) => a.says[field].length > 0 && a.says[field].join() === b.says[field].join();

	async function decide(pair: Pair) {
		const haveCpf = pair.records.every(({ has_cpf }) => has_cpf);
		if (open === 'same' && stays === '') throw new ApiError('Escolha o cadastro que fica.', 0, null);
		if (open === 'same' && haveCpf && !isCpfWrong) throw new ApiError('Dois CPFs diferentes são duas pessoas. Confirme que um deles está errado.', 0, null);
		await session.send('POST', `${API}/duplicate/decide?prog=${program.id}`, { pair: pair.id, decision: open === 'same' && haveCpf ? 'same_wrong_cpf' : open, stays: open === 'same' ? stays : null });
		done = open;
	}
	function closed() {
		open = null;
		// The buttons are gone: the keyboard goes on from what happened.
		if (done !== null) heading?.focus({ preventScroll: true });
	}
</script>

<p class="back"><a href="{MANAGE_VOLUNTEERS_PATH}/repetidos?prog={program.id}">Voltar para a lista</a></p>
<h1 bind:this={heading} tabindex="-1">{done === 'same' ? 'Agora é uma pessoa só' : done === 'different' ? 'Ficou anotado: são duas pessoas' : 'É a mesma pessoa?'}</h1>
{#if screen.error?.code === 'out_of_date'}
	<Notice kind="info" title="Alguém já decidiu sobre estes dois cadastros" />
{:else if screen.error?.code === 'forbidden' || screen.error?.code === 'invalid_parameter'}
	<Notice kind="warn" title="Este par não existe, ou tem alguém que você não pode ver" />
{:else}
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(pair: Pair)}
			<p class="signs">Os dois têm: {signsLine(pair.signs)}.</p>
			<table>
				<thead>
					<tr>
						<td></td>
						{#each pair.records as record (record.code)}
							<th scope="col">
								{#if record.registration_id !== null && done === null}<a href={registrationAddress(program.id, record.registration_id)}>{nameOf(record)}</a>{:else}{nameOf(record)}{/if}
							</th>
						{/each}
					</tr>
				</thead>
				<tbody>
					{#each LINES as [field, label] (field)}
						<tr class:equal={areEqual(pair.records, field)}>
							<th scope="row">{areEqual(pair.records, field) ? `${label} (igual)` : label}</th>
							{#each pair.records as record (record.code)}
								<td>{#each record.says[field] as line, index (index)}<div>{comparedLine(field, line)}</div>{#if field === 'phone'}<WhatsAppButton phone={line} name={nameOf(record)} />{/if}{:else}<span class="blank">Não informado</span>{/each}</td>
							{/each}
						</tr>
					{/each}
				</tbody>
			</table>

			<div class="actions">
				{#if done !== null}
					<p>{done === 'same' ? 'Foi engano? Quem cuida do sistema pode separar os dois.' : 'Este par não aparece mais na lista.'}</p>
				{:else if pair.may_decide && program.may_approve}
					<button type="button" class="button primary" onclick={() => (open = 'same')}>É a mesma pessoa</button>
					<button type="button" class="button" onclick={() => (open = 'different')}>São duas pessoas</button>
				{:else}
					<p>Quem decide é o RH de voluntários.</p>
				{/if}
			</div>

			{#if open === 'different'}
				<ConfirmDialog title="São duas pessoas?" confirmLabel="São duas pessoas" confirm={() => decide(pair)} onclose={closed}>
					<p>Os dois cadastros ficam como estão, e o sistema não pergunta mais sobre este par.</p>
				</ConfirmDialog>
			{:else if open === 'same'}
				<ConfirmDialog title="É a mesma pessoa?" confirmLabel="Juntar os dois" confirm={() => decide(pair)} onclose={closed}>
					<fieldset>
						<legend>Qual cadastro fica? O outro passa a fazer parte dele.</legend>
						{#each pair.records as record, index (record.code)}
							<label>
								<input type="radio" name="stays" value={record.code} bind:group={stays} />
								<span>{index === 0 ? 'O primeiro' : 'O segundo'}: {nameOf(record)}<br /><small>{record.says.emails[0] ?? 'Sem e-mail'}, criado em {comparedLine('created', record.says.created[0])}</small></span>
							</label>
						{/each}
					</fieldset>
					{#if pair.records.every(({ has_cpf }) => has_cpf)}
						<label class="wrong"><input type="checkbox" bind:checked={isCpfWrong} /><span>Os dois têm CPF, e os números são diferentes. Sei que o do cadastro que <strong>não</strong> fica está errado: ele será apagado.</span></label>
					{/if}
					{#if pair.records.every(({ has_account }) => has_account)}<p>Os dois têm conta do fórum. Só a do cadastro que fica continua valendo: avise a pessoa.</p>{/if}
					<p>Se os dois se inscreveram no mesmo evento, vale uma inscrição só.</p>
				</ConfirmDialog>
			{/if}
		{/snippet}
	</LoadedPage>
{/if}

<style>
	.back a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	h1 {
		margin-bottom: var(--space-2);
		font: 700 32px/40px var(--font-display);
	}
	h1:focus {
		outline: none;
	}
	.signs {
		margin-bottom: var(--space-4);
	}
	table {
		width: 100%;
		border-collapse: collapse;
		table-layout: fixed;
	}
	th,
	td {
		padding: var(--space-3) var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
		text-align: left;
		vertical-align: top;
	}
	thead > tr > * {
		border-color: var(--line-strong);
		font: 600 18px/24px var(--font-data);
	}
	thead td {
		width: 22%;
	}
	thead a {
		color: var(--link);
	}
	tbody th {
		color: var(--ink-muted);
		font-size: 15px;
		font-weight: 400;
	}
	.equal td {
		font-weight: 600;
	}
	.blank,
	small {
		color: var(--ink-muted);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-3);
		min-height: var(--size-touch);
		margin-top: var(--space-6);
	}
	fieldset {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0;
		margin-bottom: var(--space-2);
	}
	fieldset label,
	.wrong {
		display: grid;
		grid-template-columns: auto 1fr;
		gap: var(--space-3);
		align-items: center;
		min-height: var(--size-touch);
		cursor: pointer;
	}
	input {
		width: 20px;
		height: 20px;
		margin: 0;
		accent-color: var(--action);
	}
	@media (max-width: 599px) {
		/* What it says after the decision takes two lines. */
		h1 {
			min-height: 80px;
		}
		/* The name of each line goes above it, so the two have room side by side. */
		table,
		thead,
		tbody {
			display: block;
		}
		tr {
			display: grid;
			grid-template-columns: 1fr 1fr;
			border-bottom: 1px solid var(--line);
		}
		tbody th {
			grid-column: 1 / -1;
			padding-bottom: 0;
		}
		tbody th,
		tbody td {
			border: 0;
		}
		thead td {
			display: none;
		}
	}
</style>
