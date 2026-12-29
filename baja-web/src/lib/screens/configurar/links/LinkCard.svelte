<!-- One link being edited. -->
<script lang="ts">
	import { problemOfAddress, problemOfName } from '#lib/eventLinks/rules.ts';
	import { SECTIONS, type Section } from '#lib/eventLinks/sections.ts';
	import type { EditedLink } from './editing.ts';
	import type { StoredLink } from './linksApi.ts';

	let {
		link,
		isFirst,
		isLast,
		showsProblems,
		onchange,
		onmove,
		onremove
	}: {
		link: EditedLink;
		/** In its section. */
		isFirst: boolean;
		isLast: boolean;
		/** Not before the person has tried to save: an empty form is not a mistake yet. */
		showsProblems: boolean;
		onchange: (changes: Partial<StoredLink>) => void;
		onmove: (by: -1 | 1) => void;
		onremove: () => void;
	} = $props();

	const id = $props.id();
	const name = $derived(link.name.trim() || 'link sem nome');
	const nameProblem = $derived(showsProblems ? problemOfName(link.name) : '');
	const addressProblem = $derived(showsProblems ? problemOfAddress(link.address) : '');
</script>

<li class:hidden-link={!link.visible} data-link={link.key}>
	<div class="fields">
		<label for="{id}-name">Nome</label>
		<input id="{id}-name" value={link.name} oninput={(event) => onchange({ name: event.currentTarget.value })} autocomplete="off" aria-invalid={nameProblem !== ''} aria-describedby="{id}-name-problem" />
		<p class="problem" id="{id}-name-problem">{nameProblem}</p>

		<label for="{id}-address">Endereço</label>
		<input id="{id}-address" type="url" value={link.address} oninput={(event) => onchange({ address: event.currentTarget.value })} placeholder="https://" autocomplete="off" aria-invalid={addressProblem !== ''} aria-describedby="{id}-address-problem" />
		<p class="problem" id="{id}-address-problem">{addressProblem}</p>
	</div>
	<div class="row">
		<label class="section">
			<span>Seção</span>
			<select value={link.section} onchange={(event) => onchange({ section: event.currentTarget.value as Section })}>
				{#each SECTIONS as { section, title } (section)}<option value={section}>{title}</option>{/each}
			</select>
		</label>
		<label class="visible">
			<input type="checkbox" role="switch" checked={link.visible} onchange={(event) => onchange({ visible: event.currentTarget.checked })} />
			Mostrar na página
		</label>
	</div>
	<div class="row">
		<!-- aria-disabled and not disabled: the keyboard stays on the button at the end of the list. -->
		<button type="button" class="button" data-move="up" aria-disabled={isFirst} aria-label="Subir {name}" onclick={() => !isFirst && onmove(-1)}>↑ Subir</button>
		<button type="button" class="button" data-move="down" aria-disabled={isLast} aria-label="Descer {name}" onclick={() => !isLast && onmove(1)}>↓ Descer</button>
		<button type="button" class="button quiet" aria-label="Remover {name}" onclick={onremove}>Remover</button>
	</div>
</li>

<style>
	li {
		padding: var(--space-3) var(--space-4) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	.hidden-link {
		border-style: dashed;
		background: transparent;
	}
	/* The bar with "Salvar" stays over the bottom of the window: what gets the
	   keyboard scrolls to above it. */
	li :is(input, select, button) {
		scroll-margin: var(--space-8) 0 160px;
	}
	label {
		font: 600 15px/24px var(--font-data);
	}
	.fields input,
	select {
		display: block;
		width: 100%;
		min-height: 44px;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--bg);
		color: var(--ink);
		font: 400 16px/24px var(--font-body);
	}
	input[aria-invalid='true'] {
		border-color: var(--danger);
	}
	/* One line, always there. Two on a narrow phone. */
	.problem {
		min-height: 24px;
		color: var(--danger);
		font-size: 14px;
		line-height: 20px;
	}
	@media (max-width: 599px) {
		.problem {
			min-height: 42px;
		}
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		align-items: end;
		gap: var(--space-2) var(--space-4);
		margin-top: var(--space-2);
	}
	.section {
		flex: 1 1 180px;
	}
	.visible {
		display: flex;
		flex: 1 1 180px;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
		cursor: pointer;
	}
	.visible input {
		width: 22px;
		height: 22px;
		accent-color: var(--action);
	}
	.button[aria-disabled='true'] {
		opacity: 0.6;
		cursor: default;
	}
</style>
