<!--
	"Is this you?", for an account we could not connect to anybody by itself.
	Asked once. The words never tell whether we know somebody: not the reason
	why we ask, nor whether an address is on file.
-->
<script lang="ts">
	import { site } from '#site';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';

	let { onstarted }: { /** They are new, and wrote their name. */ onstarted: () => void | Promise<void> } = $props();

	let choice = $state<'none' | 'new' | 'returning'>('none');
	let name = $state('');
	let email = $state('');
	let isBusy = $state(false);
	let wasAsked = $state(false);
	let error = $state('');

	async function send(event: SubmitEvent, action: () => Promise<void>, field: string) {
		event.preventDefault();
		if (isBusy) return;
		isBusy = true;
		error = '';
		try {
			await action();
		} catch (cause) {
			error = cause instanceof ApiError ? (cause.fields[field] ?? cause.message) : 'Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
	const start = (event: SubmitEvent) =>
		send(
			event,
			async () => {
				await session.send('POST', '/volunteer/start', { name });
				await onstarted();
			},
			'name'
		);
	const askLink = (event: SubmitEvent) =>
		send(
			event,
			async () => {
				await session.send('POST', '/volunteer/ask-link', { email });
				wasAsked = true;
			},
			'email'
		);

	function choose(value: typeof choice) {
		choice = value;
		error = '';
		wasAsked = false;
	}
</script>

<h2>Você já foi voluntário do {site.shortName}?</h2>
<div class="choices" role="group">
	<button type="button" class="button" aria-pressed={choice === 'new'} onclick={() => choose('new')}>É minha primeira vez</button>
	<button type="button" class="button" aria-pressed={choice === 'returning'} onclick={() => choose('returning')}>Já fui voluntário</button>
</div>

{#if choice === 'new'}
	<form onsubmit={start} novalidate>
		<label for="new-name">Seu nome completo</label>
		<input id="new-name" class="input" type="text" autocomplete="name" maxlength="150" aria-describedby="arrival-error" bind:value={name} />
		<p id="arrival-error" class="error" role="alert">{error}</p>
		<button type="submit" class="button primary" disabled={isBusy}>Continuar</button>
	</form>
{:else if choice === 'returning' && !wasAsked}
	<form onsubmit={askLink} novalidate>
		<p>Que bom ter você de volta! Para usar o cadastro que já existe, escreva o e-mail que você usava nas inscrições.</p>
		<label for="old-email">E-mail das inscrições anteriores</label>
		<input id="old-email" class="input" type="email" autocomplete="email" maxlength="190" aria-describedby="arrival-error" bind:value={email} />
		<p id="arrival-error" class="error" role="alert">{error}</p>
		<button type="submit" class="button primary" disabled={isBusy}>Enviar um link para este e-mail</button>
	</form>
{:else if choice === 'returning'}
	<!-- The same words whether we know the address or not. -->
	<div class="asked" role="status">
		<h3>Confira o seu e-mail</h3>
		<p>Se este e-mail está em um cadastro, um link chega em alguns minutos. Abra o link e entre com esta mesma conta do fórum, <strong>{session.user?.username}</strong>.</p>
		<p>Não chegou? Olhe no spam, ou tente outro e-mail que você usava. Se nada der certo, escolha "É minha primeira vez": nós juntamos os cadastros depois.</p>
		<button type="button" class="button" onclick={() => (wasAsked = false)}>Tentar outro e-mail</button>
	</div>
{/if}

<style>
	h2 {
		margin-bottom: var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: 0;
		font: 600 18px/24px var(--font-data);
	}
	.choices {
		display: grid;
		gap: var(--space-2);
	}
	.choices .button {
		min-height: 56px;
	}
	.button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	form {
		display: grid;
		margin-top: var(--space-6);
	}
	label {
		margin: var(--space-3) 0 var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.error {
		min-height: 48px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		line-height: 20px;
	}
	.asked {
		display: grid;
		justify-items: start;
		gap: var(--space-3);
		margin-top: var(--space-6);
	}
	@media (min-width: 600px) {
		.choices {
			grid-template-columns: 1fr 1fr;
		}
	}
</style>
