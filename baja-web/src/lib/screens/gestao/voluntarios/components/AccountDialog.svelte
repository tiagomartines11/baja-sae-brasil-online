<!--
	The forum account of a person. To connect one, HR writes its username, and
	then sees which account it is before connecting: whoever has the account
	can read and change this person's data.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, type ManagedProgram, type Registration } from '../words.ts';

	let { program, record, ondone, onclose }: { program: ManagedProgram; record: Registration; ondone: () => void; onclose: () => void } = $props();

	interface Found {
		username: string;
		created_on: string | null;
		has_known_email: boolean;
		is_taken: boolean;
	}
	// svelte-ignore state_referenced_locally (the page behind loads again when this is done)
	const connected = record.account.state !== 'none';
	let username = $state('');
	let reason = $state('');
	let found = $state.raw<Found | null>(null);
	const send = <Answer,>(path: string, body: object) => session.send<Answer>('POST', `${API}/registration/${path}?prog=${program.id}`, { id: record.id, ...body });

	async function find() {
		found = await send<Found>('find-account', { username });
		if (found.is_taken) {
			found = null;
			throw new ApiError('Esta conta já está ligada a uma pessoa.', 0, null);
		}
	}
	async function connect() {
		await send('connect-account', { username: found?.username, reason });
		ondone();
	}
	async function disconnect() {
		await send('disconnect-account', { reason });
		ondone();
	}
	let searchError = $state('');
	async function search(event: SubmitEvent) {
		event.preventDefault();
		searchError = '';
		try {
			await find();
		} catch (cause) {
			searchError = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Tente de novo em instantes.';
		}
	}
	const day = (text: string) => text.split('-').reverse().join('/');
</script>

{#snippet why()}
	<label>
		<span>Motivo: <strong>só o RH lê</strong></span>
		<textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea>
	</label>
{/snippet}

{#snippet diet()}<p>As respostas sobre alimentação que estavam guardadas para o próximo evento são apagadas.</p>{/snippet}

{#if connected}
	<ConfirmDialog title="Desligar a conta do fórum?" confirmLabel="Desligar" confirm={disconnect} {onclose}>
		<p>
			{record.account.username === null ? 'A conta' : `A conta ${record.account.username}`} deixa de abrir este cadastro. Ela não volta a se ligar sozinha: só por um link enviado à pessoa, ou por aqui.
		</p>
		{@render diet()}
		{@render why()}
	</ConfirmDialog>
{:else}
	<ConfirmDialog
		title="Ligar uma conta do fórum"
		confirmLabel="Ligar esta conta"
		confirm={async () => {
			if (found === null) throw new ApiError('Primeiro, procure a conta.', 0, null);
			await connect();
		}}
		{onclose}
	>
		<form onsubmit={search}>
			<label>
				<span>Nome de usuário no fórum</span>
				<span class="with-button">
					<input class="input" autocomplete="off" autocapitalize="off" spellcheck="false" bind:value={username} oninput={() => (found = null)} />
					<button type="submit" class="button">Procurar</button>
				</span>
			</label>
			<!-- Always the same height: the answer does not push what is below. -->
			<div class="found" role="status">
				{#if found !== null}
					<strong>{found.username}</strong>{found.created_on === null ? '' : `, criada em ${day(found.created_on)}`}.
					{found.has_known_email ? 'O e-mail dela é um dos que estão neste cadastro.' : 'O e-mail dela não está neste cadastro: tenha certeza de que é da mesma pessoa.'}
				{:else}{searchError}{/if}
			</div>
		</form>
		{@render why()}
		<p>Quem usa esta conta passa a ver e corrigir os dados de {record.name}.</p>
		{@render diet()}
	</ConfirmDialog>
{/if}

<style>
	label {
		display: grid;
		gap: var(--space-1);
	}
	.with-button {
		display: flex;
		gap: var(--space-2);
	}
	.with-button .button {
		flex: none;
	}
	.found {
		min-height: 72px;
		margin-top: var(--space-2);
		font-size: 15px;
	}
</style>
