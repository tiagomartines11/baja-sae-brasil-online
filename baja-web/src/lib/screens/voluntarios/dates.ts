/**
 * Dates as people read them. The API sends days as "2027-03-18" and moments
 * with their time zone.
 */

/** "qui., 18/03". A day has no time zone: read as UTC and written as UTC, it never slips to the day before. */
export function dayLabel(day: string): string {
	return new Intl.DateTimeFormat('pt-BR', { weekday: 'short', day: '2-digit', month: '2-digit', timeZone: 'UTC' }).format(atNoon(day));
}

/** "quinta-feira, 18 de março": the title of a day. */
export function longDayLabel(day: string): string {
	return new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(atNoon(day));
}

/** "18 a 21 de março de 2027", "30 de março a 2 de abril de 2027" or "18 de março de 2027". */
export function dayRange(first: string, last: string): string {
	const [yearA, monthA, dayA] = first.split('-').map(Number);
	const [yearB, monthB, dayB] = last.split('-').map(Number);
	const month = (day: string) => new Intl.DateTimeFormat('pt-BR', { month: 'long', timeZone: 'UTC' }).format(atNoon(day));
	const end = `${dayB} de ${month(last)} de ${yearB}`;
	if (first === last) return end;
	if (yearA !== yearB) return `${dayA} de ${month(first)} de ${yearA} a ${end}`;
	return monthA === monthB ? `${dayA} a ${end}` : `${dayA} de ${month(first)} a ${end}`;
}

/** "20/01 às 23:59", on Brasília's clock wherever the person is. */
export function momentLabel(moment: string): string {
	const parts = new Intl.DateTimeFormat('pt-BR', {
		day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo'
	}).formatToParts(new Date(moment));
	const part = (type: string) => parts.find((p) => p.type === type)?.value;
	return `${part('day')}/${part('month')} às ${part('hour')}:${part('minute')}`;
}

/** "14:32", on the person's own clock: for "Salvo às 14:32". */
export function clockLabel(moment: string | number): string {
	return new Intl.DateTimeFormat('pt-BR', { hour: '2-digit', minute: '2-digit' }).format(new Date(moment));
}

/** Every day from the first to the last, both included. */
export function daysBetween(first: string, last: string): string[] {
	const days: string[] = [];
	for (let day = first; day <= last; day = dayAfter(day)) days.push(day);
	return days;
}

export function dayAfter(day: string): string {
	const date = atNoon(day);
	date.setUTCDate(date.getUTCDate() + 1);
	return date.toISOString().slice(0, 10);
}

function atNoon(day: string): Date {
	return new Date(`${day}T12:00:00Z`);
}
