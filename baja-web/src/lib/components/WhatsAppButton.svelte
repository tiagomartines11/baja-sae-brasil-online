<!-- Beside a phone: opens the conversation in another tab. Nothing at all when the phone is missing or does not work. -->
<script lang="ts">
	import { whatsappAddress } from '#lib/validation/phone.ts';

	let { phone, name }: { phone: string | null; name: string } = $props();
	const address = $derived(whatsappAddress(phone));
</script>

{#if address !== null}
	<a class="button" href={address} target="_blank" rel="noopener noreferrer">WhatsApp<span class="visually-hidden"> de {name} (abre em outra aba)</span></a>
{/if}
