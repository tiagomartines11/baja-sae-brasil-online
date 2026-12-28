<!-- In the place of the numbers while they may be out of date. -->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
	import Notice from '#lib/components/Notice.svelte';

	let { hasLogin = false }: { /** Whether the screen needs a login, which may be what is missing. */ hasLogin?: boolean } = $props();
</script>

{#if hasLogin && session.problem !== null}
	<Notice kind="warn" title="Entre de novo para continuar">A fila só aparece para quem abriu esta página.</Notice>
{:else}
	<Notice kind="warn" title="Sem conexão">
		Os números não aparecem porque podem ter mudado. A página tenta de novo sozinha, e nada do que for apertado agora fica guardado.
	</Notice>
{/if}
