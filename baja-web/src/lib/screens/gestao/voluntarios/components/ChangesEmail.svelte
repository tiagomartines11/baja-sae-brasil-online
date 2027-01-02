<!--
	The e-mail that says "the allocation changed": where it goes, or why it does
	not, and the button that turns it off or on. Each person changes only their
	own. HR and who leads an activity have the same one, above their list.

	The list comes as children: it waits for this, or it would slide down when
	the text arrives.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { VOLUNTEER_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { emailLine, type ChangesEmail } from '../changes.ts';
	import { API } from '../words.ts';

	let { query, round, children: list }: { /** "?prog=BAJA", with the activity for who leads one */ query: string; round: number; children: Snippet } = $props();
	const screen = loadScreen<ChangesEmail>(() => `${API}/round/changes/email${query}&round=${round}`);
	let isAsking = $state(false);
	/** What came back, until the window closes: only then the page changes. */
	let news = $state.raw<ChangesEmail | null>(null);
	async function turn(isOn: boolean) {
		news = await session.send<ChangesEmail>('POST', `${API}/round/changes/email${query}`, { round, is_on: isOn });
	}
	function closed() {
		isAsking = false;
		if (news !== null) screen.data = news;
		news = null;
	}
</script>

<LoadedPage {screen} visitorText="">
	{#snippet children(email: ChangesEmail)}
		<p>
			{emailLine(email)}
			{#if email.why_not === 'no_record'}<a href={VOLUNTEER_PATH}>Criar o meu cadastro</a>{/if}
		</p>
		{#if email.why_not === null}
			<button type="button" class="button" onclick={() => (isAsking = true)}>{email.is_on ? 'Não quero este e-mail' : 'Quero receber o e-mail'}</button>
		{/if}
		{@render list()}
		{#if isAsking}
			<ConfirmDialog
				title={email.is_on ? 'Parar de receber este e-mail?' : 'Receber este e-mail?'}
				confirmLabel={email.is_on ? 'Parar' : 'Receber'}
				confirm={() => turn(!email.is_on)}
				receipt={email.is_on ? 'Pronto. Você não recebe mais este e-mail.' : 'Pronto. Você vai receber este e-mail.'}
				onclose={closed}
			>
				<p>Vale só para {email.event}, e só para você. As mudanças continuam nesta lista.</p>
			</ConfirmDialog>
		{/if}
	{/snippet}
</LoadedPage>

<style>
	p {
		max-width: 760px;
		margin: var(--space-3) 0 var(--space-2);
	}
</style>
