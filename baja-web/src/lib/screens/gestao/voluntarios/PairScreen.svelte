<!--
	Two records side by side, and the question: is it the same person?

	Joining does not mix the two: one becomes part of the other, and it can be
	undone. Two different CPFs are two people, unless one was mistyped: then
	HR says which record is right, and the other number is erased.

	When a forum account would start to see the other record, the person has to
	say so too, by a link. Until then the pair waits here, and HR may send
	another link, correct the address, or give up.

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
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import EmailDialog from './components/EmailDialog.svelte';
	import { API, comparedLine, linkLine, registrationAddress, signsLine, type ComparedRecord, type ManagedProgram, type Pair, type WaitingPair } from './words.ts';

	let { program, id }: { program: ManagedProgram; id: string } = $props();
	const screen = loadScreen<Pair>(() => `${API}/duplicate?prog=${program.id}&pair=${encodeURIComponent(id)}`);

	let open = $state<'same' | 'different' | 'send-again' | 'correct-email' | 'give-up' | null>(null);
	let stays = $state('');
	let isCpfWrong = $state(false);
	let done = $state<'same' | 'different' | null>(null);
	/** What they kept for the next event was deleted when the two were joined. */
	let areAnswersGone = $state(false);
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
		const decision = open === 'same' ? (haveCpf ? 'same_wrong_cpf' : 'same') : 'different';
		joinedOrWaiting(await send('decide', pair, { decision, stays: open === 'same' ? stays : null }), decision === 'different' ? 'different' : 'same');
	}
	type Result = { waits_for_person: boolean; kept_answers_deleted: boolean };
	const send = (what: string, pair: Pair, more: object = {}) => session.send<Result>('POST', `${API}/duplicate/${what}?prog=${program.id}`, { pair: pair.id, ...more });
	/** The person may have confirmed it already: then the two are joined, and there is nothing to wait for. */
	function joinedOrWaiting(result: Result, what: 'same' | 'different' = 'same') {
		if (result.waits_for_person) return screen.reload();
		areAnswersGone = result.kept_answers_deleted;
		done = what;
	}
	async function giveUp(pair: Pair) {
		await send('give-up', pair);
		screen.reload();
	}
	/** The record whose address gets the link: the one that the account does not have. */
	const asked = (pair: Pair, waiting: WaitingPair) => {
		const [goes] = pair.records.filter(({ code }) => code !== waiting.stays);
		const [remains] = pair.records.filter(({ code }) => code === waiting.stays);
		return remains.has_account ? goes : remains;
	};
	const chosen = (pair: Pair) => pair.records.find(({ code }) => code === stays)?.asks_person ?? null;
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
			<p class="signs">Os dois têm: {signsLine(pair.signs, pair.cpf_not_checked)}.</p>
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
					<p>{done === 'same' ? 'Foi engano? Quem cuida do sistema pode separar os dois.' : 'Este par não aparece mais na lista.'}{#if areAnswersGone}<br />O que a pessoa tinha guardado para o próximo evento, sobre alimentação, foi apagado: ela responde de novo.{/if}</p>
				{:else if pair.waiting !== null}
					{@const record = asked(pair, pair.waiting)}
					<section class="waiting" aria-label="Esperando a pessoa">
						<h2>Esperando a pessoa confirmar</h2>
						<p>Desde {momentLabel(pair.waiting.since)}{pair.waiting.by === null ? '' : `, por ${pair.waiting.by}`}. Os dois cadastros só se juntam quando a pessoa abrir o link e disser que é ela.</p>
						<p>{linkLine(pair.waiting, nameOf(record))}</p>
						{#if pair.waiting.both_have_accounts}<p>Os dois têm conta do fórum. Ela precisa abrir o link com a conta do cadastro que fica: avise.</p>{/if}
						{#if pair.may_decide && program.may_approve}
							<div class="buttons">
								{#if pair.waiting.email !== null}<button type="button" class="button" onclick={() => (open = 'send-again')}>Mandar outro link</button>{/if}
								{#if !pair.waiting.both_have_accounts}<button type="button" class="button" onclick={() => (open = 'correct-email')}>Corrigir o e-mail</button>{/if}
								<button type="button" class="button" onclick={() => (open = 'give-up')}>Desistir de esperar</button>
							</div>
						{/if}
					</section>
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
				{@const asks = chosen(pair)}
				<ConfirmDialog title="É a mesma pessoa?" confirmLabel={asks === null ? 'Juntar os dois' : 'Pedir para a pessoa confirmar'} errorLines={3} confirm={() => decide(pair)} onclose={closed}>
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
					{#if pair.records.some(({ asks_person }) => asks_person !== null)}
						<p>
							Uma conta do fórum vai passar a ver um cadastro que não era dela. Por isso a pessoa confirma antes, por um link que
							{#if asks !== null && asks.email === null}vai para o e-mail daquele cadastro. Ele não tem nenhum: você escreve um em seguida.{:else if asks !== null}mandamos para <strong>{asks.email}</strong>.{:else}vai para o e-mail daquele cadastro.{/if}
						</p>
					{/if}
				</ConfirmDialog>
			{:else if open === 'send-again'}
				<ConfirmDialog title="Mandar outro link?" confirmLabel="Mandar" confirm={async () => joinedOrWaiting(await send('send-again', pair))} onclose={closed}>
					<p>Ele vai para {pair.waiting?.email}, e o que foi antes deixa de valer.</p>
				</ConfirmDialog>
			{:else if open === 'correct-email' && pair.waiting !== null}
				<EmailDialog name={nameOf(asked(pair, pair.waiting))} current={pair.waiting.email} send={async (change) => joinedOrWaiting(await send('correct-email', pair, change))} onclose={closed} />
			{:else if open === 'give-up'}
				<ConfirmDialog title="Desistir de esperar?" confirmLabel="Desistir de esperar" cancelLabel="Continuar esperando" confirm={() => giveUp(pair)} onclose={closed}>
					<p>O link deixa de valer, os dois cadastros ficam como estão, e o par volta para a lista.</p>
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
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	.waiting {
		display: grid;
		gap: var(--space-2);
		overflow-wrap: anywhere;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-2);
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
