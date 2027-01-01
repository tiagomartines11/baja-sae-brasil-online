import type { Official } from '#lib/api/types.ts';

const day = new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'America/Sao_Paulo' });

/** What the page says above a result of an event that has ended. */
export function officialText(official: Official | null | undefined): string {
	const correctedAt = official?.corrected_at_ms ?? null;
	return correctedAt === null ? 'Resultado oficial' : `Resultado oficial, corrigido em ${day.format(correctedAt)}`;
}
