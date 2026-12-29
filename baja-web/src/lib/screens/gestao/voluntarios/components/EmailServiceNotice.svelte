<!-- Says that e-mails are not leaving, on the pages where HR sends some or looks for them. Nothing while all is well. -->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import type { EventProgress } from '../words.ts';

	let { service }: { service: EventProgress['queue']['service'] } = $props();
	const since = $derived(service.since === null ? '' : ` desde ${momentLabel(service.since)}`);
</script>

{#if service.state === 'stopped'}
	<Notice kind="warn" title="Os e-mails estão parados{since}">Avise quem cuida do sistema. Nenhum se perde: eles saem quando o envio voltar.</Notice>
{:else if service.state === 'refused'}
	<Notice kind="warn" title="O servidor de e-mail recusa as mensagens{since}">O sistema continua tentando, e elas saem quando ele voltar a aceitar. Se passar de uma hora, avise quem cuida do sistema.</Notice>
{/if}
