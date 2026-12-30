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
{:else if service.state === 'nobody_allowed'}
	<Notice kind="warn" title="Este site ainda não pode mandar e-mails para ninguém">Falta dizer no servidor quem pode receber. Avise quem cuida do sistema. Nenhum se perde: eles esperam na fila e saem depois disso.</Notice>
{:else if service.state === 'refused'}
	<Notice kind="warn" title="O servidor de e-mail recusa as mensagens{since}">O sistema continua tentando, e elas saem quando ele voltar a aceitar. Se passar de uma hora, avise quem cuida do sistema.</Notice>
{:else if service.state === 'day_limit'}
	<Notice kind="warn" title="O limite de e-mails do dia foi atingido">
		Eles esperam na fila{since}, e saem sozinhos depois, em até 24 horas. Não precisa mandar de novo. Se for urgente, ligue para a pessoa.
	</Notice>
{:else if service.state === 'only_urgent'}
	<Notice kind="info" title="Por enquanto, só saem os e-mails urgentes">
		O limite de e-mails do dia está perto. Avisos de atividades e chamadas da lista de espera continuam saindo na hora. Convites, lembretes e resultados esperam na fila e saem sozinhos depois, em até 24 horas.
	</Notice>
{/if}
