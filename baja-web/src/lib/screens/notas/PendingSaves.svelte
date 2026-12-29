<!--
	In the layout, so on every page: goes on sending the saves this device
	holds, and asks before "Sair" when some are left. Does nothing, and loads
	nothing, in a browser that never opened the score screens.
-->
<script lang="ts">
	import { page } from '$app/state';
	import { session } from '#lib/session/session.svelte.ts';
	import Dialog from './Dialog.svelte';
	import { hasUsedScores, lastUser } from './device.ts';
	import { count } from './texts.ts';

	const isScorePage = $derived(page.url.pathname === '/notas');
	let isStarted = false;
	let left = $state(0);
	let answer = $state.raw<((mayLeave: boolean) => void) | null>(null);

	$effect(() => {
		if (isStarted || !(isScorePage || hasUsedScores())) return;
		isStarted = true;
		void import('./outbox.svelte.ts').then(({ outbox }) => {
			outbox.start();
			session.beforeLogOut = async () => {
				left = outbox.savesOf(session.user?.username ?? null).length;
				if (left > 0 && !(await new Promise<boolean>((resolve) => (answer = resolve)))) return false;
				lastUser.set(null);
				await outbox.store.then((store) => store.forgetSheets()).catch(() => {});
				return true;
			};
		});
	});

	// Whoever was logged out, or away, is back: what waited can go.
	$effect(() => {
		if (session.status === 'loggedIn' && session.problem === null && hasUsedScores()) {
			void import('./outbox.svelte.ts').then(({ outbox }) => outbox.send());
		}
	});

	function decide(mayLeave: boolean) {
		answer?.(mayLeave);
		answer = null;
	}
</script>

<Dialog isOpen={answer !== null} title="Sair com notas não enviadas?" onclose={() => decide(false)}>
	<p>
		{count(left, 'nota sua ainda não está', 'notas suas ainda não estão')} no servidor. Se você sair agora, {left === 1 ? 'ela fica guardada' : 'elas ficam guardadas'} neste aparelho e só
		{left === 1 ? 'vai' : 'vão'} para o servidor quando você entrar de novo aqui.
	</p>
	<div class="actions">
		<button type="button" class="button primary" onclick={() => decide(false)}>Continuar aqui</button>
		<button type="button" class="button" onclick={() => decide(true)}>Sair mesmo assim</button>
	</div>
</Dialog>
