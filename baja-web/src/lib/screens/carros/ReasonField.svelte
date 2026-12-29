<!-- Why a finished event is being changed. It goes to the history. -->
<script lang="ts">
	import FormField from '#lib/screens/equipes/FormField.svelte';

	let { reason = $bindable(), wrong }: { reason: string; wrong?: string } = $props();
	const id = $props.id();
</script>

<FormField {id} label="Motivo" help="O evento terminou. Diga por que está mudando: fica no histórico." {wrong}>
	<input {id} type="text" bind:value={reason} maxlength="500" autocomplete="off" aria-describedby="{id}-about" />
</FormField>
