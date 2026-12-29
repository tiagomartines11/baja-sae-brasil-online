<!-- /meus-dados: where the profile used to be. Old links and bookmarks still come here. -->
<script lang="ts">
	import { site } from '#site';
	import { goto } from '$app/navigation';
	import { PROFILE_PATH } from '#lib/screens/perfil/cards.ts';

	$effect(() => void goto(PROFILE_PATH, { replaceState: true }));
</script>

<svelte:head><title>Meu perfil - {site.name}</title></svelte:head>
<p><a href={PROFILE_PATH}>Meu perfil</a></p>
