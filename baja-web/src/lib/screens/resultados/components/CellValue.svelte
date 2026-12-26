<!--
	Draws a cell's lines of text: struck-through and strong pieces, the three
	status tones, and the cone and gate icons of the dynamic events.
	Everything is inserted as text or drawn here; nothing comes in as HTML.
	See src/lib/screens/resultados/displayText.ts.
-->
<script lang="ts">
	import { singlesOutAValue, type TextLine } from '#lib/screens/resultados/displayText.ts';

	let { lines }: { lines: TextLine[] } = $props();

	/**
	 * True when the organisers marked one value among several (the best
	 * attempt): that value is then drawn in colour. See singlesOutAValue.
	 */
	const hasHighlight = $derived(singlesOutAValue(lines));
</script>

<!-- eslint-disable svelte/no-useless-mustaches -- {' '} is a space the compiler would otherwise remove -->
<!-- The pieces are written without line breaks between them on purpose: a
     break here would become an unwanted space on screen. -->
{#each lines as line, lineIndex (lineIndex)}
	<span class="line">{#each line as piece, pieceIndex (pieceIndex)}{#if piece.hasSpaceBefore}{' '}{/if}{#if piece.icon === 'cone'}<svg class="icon cone" viewBox="0 0 14 14" role="img" aria-label="cones"><path d="M5.6 1.5h2.8l2.9 9.5H2.7z" /><path class="stripe" d="M4.6 6.2h4.8l.5 1.8H4.1z" /><rect x="1" y="11" width="12" height="1.8" rx=".5" /></svg>{:else if piece.icon === 'gate'}<svg class="icon gate" viewBox="0 0 14 14" role="img" aria-label="portões"><path d="M2 1.5h1.6v11H2zM10.4 1.5H12v11h-1.6zM3.6 3.2h6.8v1.4H3.6zM3.6 7.4h6.8v1.4H3.6z" /></svg>{:else if piece.isStruck}<s title="Não conta para a pontuação">{piece.text}</s>{:else}<span class:strong={piece.isStrong} class:best={piece.isStrong && hasHighlight && piece.tone === null} class={piece.tone}>{piece.text}</span>{/if}{/each}</span>
{/each}

<style>
	.line {
		display: block;
		white-space: nowrap;
	}
	s {
		color: var(--ink-faint);
	}
	.strong {
		font-weight: 600;
	}
	/* The value singled out among several, such as a team's best attempt.
	   Green as on race timing screens, where it marks a personal best. */
	.best {
		color: var(--ok);
	}
	.ok {
		color: var(--ok);
	}
	.warn {
		color: var(--warn);
	}
	.danger {
		color: var(--danger);
	}
	.icon {
		width: 14px;
		height: 14px;
		margin: 0 1px;
		vertical-align: -2px;
		fill: var(--ink-muted);
	}
	.icon.cone {
		fill: var(--warn);
	}
	.icon.cone .stripe {
		fill: var(--surface);
	}
</style>
