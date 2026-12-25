<!--
	The front page. It does not exist yet: it sends the visitor to the results
	page, keeping what comes after "?" in the address (see navigation.ts).

	On the real server nginx does this before any page is sent
	(baja-infra/baja-web/nginx/), so visitors never see this one. It is here for the
	other ways of running the site (npm run dev, npm run preview).

	When the front page is built, its content replaces this file, and the
	redirect is removed from the nginx file.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import { addressFrontPageSendsTo } from '#lib/site/navigation.ts';

	onMount(() => {
		// "replaceState" swaps this page for the results in the browser's
		// history, so "back" does not return here and bounce forward again.
		goto(addressFrontPageSendsTo(window.location.search), { replaceState: true });
	});
</script>

<svelte:head><title>Baja SAE BRASIL</title></svelte:head>
