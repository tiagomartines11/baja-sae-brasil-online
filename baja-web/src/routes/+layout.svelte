<!--
	Every page of a site with login: the frame, and in it who is logged in
	(session.svelte.ts), which is asked again for every page.
-->
<script lang="ts">
	import { page } from '$app/state';
	import { onMount, untrack } from 'svelte';
	import { browser } from '$app/env';
	import { outbox } from '#lib/attendance/outbox.svelte.ts';
	import AccountArea from '#lib/components/AccountArea.svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import MenuAccount from '#lib/components/MenuAccount.svelte';
	import PendingSaves from '#lib/screens/notas/PendingSaves.svelte';
	import SessionDialog from '#lib/session/SessionDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import SiteFrame from '#lib/site/SiteFrame.svelte';
	import type { LayoutProps } from './$types';

	let { children }: LayoutProps = $props();

	const currentPath = $derived(page.url.pathname);
	// What comes after "?" does not exist while the pages are being built.
	const currentAddress = $derived(browser ? page.url.pathname + page.url.search : page.url.pathname);

	onMount(() => session.watch());
	$effect(() => {
		void currentPath; // again for every page opened
		const mayLeave = page.data.mayLeaveToResume === true;
		untrack(() => session.openPage(mayLeave));
	});

	// Marks of who came that wait for a signal go out from any page, and only
	// while the person who made them is logged in.
	onMount(() => outbox.watch());
	const code = $derived(session.status === 'loggedIn' ? (session.user?.code ?? null) : null);
	const hasProblem = $derived(session.problem !== null);
	$effect(() => {
		const owner = code;
		const isBack = !hasProblem;
		untrack(() => {
			outbox.belongTo(owner);
			if (isBack && outbox.unsent.length > 0) outbox.sendNow();
		});
	});

	/** How many marks were there when they pressed "Sair". */
	let unsent = $state(0);
	function logOut() {
		unsent = outbox.list.length;
		if (unsent === 0) void session.logOut();
		else outbox.sendNow(); // Perhaps there is a signal now.
	}
</script>

<!-- What a phone needs to put the app on its Home Screen (static-baja/manifest.json). -->
<svelte:head><link rel="manifest" href="/manifest.json" /></svelte:head>

<SiteFrame {children}>
	{#snippet account()}<AccountArea {currentAddress} {logOut} />{/snippet}
	{#snippet menuAccount(closeMenu: () => void)}<MenuAccount {closeMenu} {logOut} />{/snippet}
</SiteFrame>

<SessionDialog />
<PendingSaves />
{#if unsent > 0}
	<ConfirmDialog title={unsent === 1 ? '1 marca de presença não foi enviada' : `${unsent} marcas de presença não foram enviadas`} confirmLabel="Sair mesmo assim" cancelLabel="Ficar" confirm={() => session.logOut()} onclose={() => (unsent = 0)}>
		{#if outbox.isKept}
			<p>Se você sair, elas ficam guardadas neste aparelho, só com códigos e sem nomes. Só vão ser enviadas quando você entrar de novo aqui, com a sua conta.</p>
		{:else}<p>Este aparelho não guarda as marcas: se você sair agora, elas se perdem.</p>{/if}
	</ConfirmDialog>
{/if}
