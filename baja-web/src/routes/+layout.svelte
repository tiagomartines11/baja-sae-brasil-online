<!--
	Every page of a site with login: the frame, and in it who is logged in
	(session.svelte.ts), which is asked again for every page.
-->
<script lang="ts">
	import { page } from '$app/state';
	import { onMount, untrack } from 'svelte';
	import { browser } from '$app/env';
	import AccountArea from '#lib/components/AccountArea.svelte';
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
</script>

<!-- What a phone needs to put the app on its Home Screen (static-baja/manifest.json). -->
<svelte:head><link rel="manifest" href="/manifest.json" /></svelte:head>

<SiteFrame {children}>
	{#snippet account()}<AccountArea {currentAddress} />{/snippet}
	{#snippet menuAccount(closeMenu: () => void)}<MenuAccount {closeMenu} />{/snippet}
</SiteFrame>

<SessionDialog />
<PendingSaves />
