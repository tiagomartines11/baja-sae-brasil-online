<!--
	The other e-mail addresses of somebody, in the card "Contato". The main one
	is the forum's, and is changed there. A new one counts only after they open
	the link we send to it.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { checkEmail } from '#lib/validation/email.ts';
	import type { CardOf } from '../cards.ts';
	import type { HeldHeight } from '../heldHeight.svelte.ts';

	type ContactCard = CardOf<'contact'>;
	let {
		card,
		box,
		isAdding = $bindable(false),
		onchanged
	}: {
		card: ContactCard;
		/** Around the whole card. */
		box: HeldHeight;
		isAdding?: boolean;
		onchanged: (card: ContactCard) => void;
	} = $props();

	const others = $derived(card.data.emails.filter((email) => !email.is_main));
	let typed = $state('');
	let error = $state('');
	let suggestion = $state<string | null>(null);
	/** What happened, under the list. */
	let news = $state('');
	let isBusy = $state(false);
	let removing = $state<string | null>(null);
	let opener = $state<HTMLButtonElement>();
	let field = $state<HTMLInputElement>();

	async function open() {
		box.press();
		[typed, error, suggestion, news] = ['', '', null, ''];
		isAdding = true;
		await tick();
		field?.focus();
	}
	async function close() {
		isAdding = false;
		await tick();
		opener?.focus({ preventScroll: true });
	}
	function check() {
		const checked = checkEmail(typed);
		error = checked.error ?? '';
		suggestion = checked.suggestion;
		return checked.stored;
	}

	async function change(method: 'POST' | 'DELETE', email: string) {
		const answer = await session.send<{ card: ContactCard }>(method, '/profile/email', { email });
		box.beforeChange();
		onchanged(answer.card);
	}
	const reasonOf = (cause: unknown) => (cause instanceof ApiError ? (cause.fields.email ?? cause.message) : 'Tente de novo em instantes.');

	async function add() {
		box.press();
		const email = check();
		if (email === null) return field?.focus();
		isBusy = true;
		try {
			await change('POST', email);
			news = `Enviamos um link para ${email}. Ele pode levar alguns minutos.`;
			isBusy = false; // or the button that gets the keyboard would be disabled
			await close();
		} catch (cause) {
			error = reasonOf(cause);
		} finally {
			isBusy = false;
		}
	}
	async function sendAgain(email: string) {
		isBusy = true;
		news = '';
		try {
			await change('POST', email);
			news = `Enviamos outro link para ${email}. Ele pode levar alguns minutos.`;
		} catch (cause) {
			news = reasonOf(cause);
		} finally {
			isBusy = false;
		}
	}
	async function remove() {
		if (removing === null) return;
		box.press();
		await change('DELETE', removing);
		news = 'E-mail removido.';
		await tick();
		opener?.focus({ preventScroll: true });
	}
</script>

{#if others.length > 0}
	<ul>
		{#each others as { email, is_waiting } (email)}
			<li>
				<strong>{email}</strong>
				{#if is_waiting}<span class="muted">Falta abrir o link que enviamos para ele</span>{/if}
				<div class="own">
					{#if is_waiting}<button type="button" class="as-link" disabled={isBusy || isAdding} onclick={() => sendAgain(email)}>Enviar outro link<span class="visually-hidden"> para {email}</span></button>{/if}
					<button type="button" class="as-link" disabled={isBusy || isAdding} onclick={() => (removing = email)}>Remover<span class="visually-hidden"> {email}</span></button>
				</div>
			</li>
		{/each}
	</ul>
{/if}
{#if isAdding}
	<form
		novalidate
		onsubmit={(event) => {
			event.preventDefault();
			void add();
		}}
	>
		<label for="other-email">Outro e-mail</label>
		<p class="muted" id="other-email-why">Enviamos um link para ele. O e-mail só vale depois que você abrir o link.</p>
		<input
			id="other-email"
			class="input"
			type="text"
			inputmode="email"
			autocomplete="email"
			autocapitalize="none"
			maxlength="254"
			aria-describedby="other-email-why other-email-message"
			aria-invalid={error !== ''}
			bind:this={field}
			bind:value={typed}
			oninput={() => ([error, suggestion] = ['', null])}
			onblur={() => typed.trim() !== '' && check()}
		/>
		<p id="other-email-message" class="message" class:wrong={error !== ''} role="status">
			{#if error !== ''}{error}{:else if suggestion !== null}
				Você quis dizer <button
					type="button"
					class="as-link"
					onclick={() => {
						typed = suggestion ?? typed;
						suggestion = null;
					}}>{suggestion}</button
				>?
			{/if}
		</p>
		<div class="actions">
			<button type="submit" class="button primary" disabled={isBusy}>Enviar o link</button>
			<button
				type="button"
				class="button quiet"
				disabled={isBusy}
				onclick={() => {
					box.press();
					void close();
				}}>Cancelar</button
			>
		</div>
	</form>
{:else}
	<!-- A shorter list puts new ones in a new place, instead of moving these. -->
	{#key others.length}
		<button type="button" class="as-link" bind:this={opener} disabled={isBusy} onclick={open}>Adicionar outro e-mail</button>
		<!-- Room for two lines, always: nothing moves when it is said. -->
		<p class="news" role="status">{news}</p>
	{/key}
{/if}

{#if removing !== null}
	<ConfirmDialog title="Remover este e-mail?" confirmLabel="Remover" confirm={remove} onclose={() => (removing = null)}>
		<p class="address">{removing}</p>
	</ConfirmDialog>
{/if}

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	li strong {
		font: 600 16px/24px var(--font-data);
	}
	.own {
		display: flex;
		gap: var(--space-6);
	}
	.muted {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	/* Not shorter than the line that takes its place, or the cards below would move. */
	form {
		min-height: 220px;
		margin-top: var(--space-3);
	}
	label {
		font: 600 16px/24px var(--font-data);
	}
	#other-email-why {
		margin-bottom: var(--space-1);
	}
	.message,
	.news {
		height: 44px;
		padding-top: var(--space-1);
		overflow: hidden;
		font-size: 15px;
		line-height: 20px;
	}
	.message.wrong {
		color: var(--danger);
		font-weight: 600;
	}
	.message button {
		min-height: 0;
	}
	.address {
		overflow-wrap: anywhere;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
	@media (min-width: 600px) {
		.actions {
			display: flex;
		}
	}
</style>
