<!--
	For an account not connected to anybody. First we look by ourselves:
	perhaps the forum confirmed an address we have on file, and the person
	needs to do nothing. Only then we ask (Arrival.svelte).

	Used in /voluntarios and in /perfil.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import Arrival from './Arrival.svelte';

	let {
		onfound,
		onstarted
	}: {
		/** We know who they are after all. */
		onfound: () => void;
		/** They are new, and wrote their name. */
		onstarted: () => void | Promise<void>;
	} = $props();

	let stage = $state<'asking' | 'unknown' | 'failed'>('asking');
	let failure = $state('');

	async function arrive() {
		stage = 'asking';
		try {
			const { first_name } = await session.send<{ first_name: string | null }>('POST', '/volunteer/arrive', {});
			if (first_name === null) stage = 'unknown';
			else onfound();
		} catch (cause) {
			failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
			stage = 'failed';
		}
	}
	$effect(() => void arrive());
</script>

{#if stage === 'unknown'}
	<Arrival {onstarted} />
{:else if stage === 'failed'}
	<Notice kind="danger" title="Não foi possível continuar">{failure}</Notice>
	<p class="again"><button type="button" class="button" onclick={arrive}>Tentar de novo</button></p>
{:else}
	<p role="status">Procurando o seu cadastro…</p>
{/if}

<style>
	.again {
		margin-top: var(--space-6);
	}
</style>
