<!-- What stops the end of the event, or what to know before it: each with where it is corrected. -->
<script lang="ts">
	import { browser } from '$app/env';
	import { siblingSite } from '#lib/site/siblingSites.ts';
	import { editAddress } from '../configApi.ts';
	import type { FinishNotice } from './finishApi.ts';

	let { title, notices, event, kind }: { title: string; notices: FinishNotice[]; event: string; kind: 'problem' | 'warning' } = $props();

	const id = $props.id();
	const LABELS = { prova: 'Abrir a configuração', resultado: 'Abrir a configuração', count: 'Abrir a revisão', phones: 'Ver os celulares', provas: 'Abrir a lista de provas' };

	function address(fix: NonNullable<FinishNotice['fix']>): string {
		if (fix.kind === 'prova' || fix.kind === 'resultado') return editAddress(event, fix.kind, fix.id);
		if (fix.kind === 'phones') return `/notas?${new URLSearchParams({ evt: event, p: fix.id })}`;
		const backOffice = `${siblingSite('juiz', browser ? window.location : null)}/${event}`;
		return fix.kind === 'provas' ? `${backOffice}/admin_provas.php` : `${backOffice}/contagem_revisao.php?${new URLSearchParams({ p: fix.id })}`;
	}
</script>

<section aria-labelledby={id}>
	<h2 {id}>{title}</h2>
	<ul class={kind}>
		{#each notices as notice, index (index)}
			<li>
				<p>{notice.text}</p>
				{#each notice.details as line, place (place)}<p class="detail">{line}</p>{/each}
				{#if notice.fix !== null}<a href={address(notice.fix)}>{LABELS[notice.fix.kind]}</a>{/if}
			</li>
		{/each}
	</ul>
</section>

<style>
	h2 {
		margin-bottom: var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) var(--space-4);
		border-left: 4px solid var(--warn);
		background: var(--surface);
		overflow-wrap: anywhere;
	}
	.problem li {
		border-color: var(--danger);
	}
	.detail {
		white-space: pre-line;
		color: var(--ink-muted);
		font-size: 15px;
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
</style>
