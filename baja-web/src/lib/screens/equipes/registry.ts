/** Reads the registry's answers for its screens. No drawing and no requests. */
import type { Campus, School, TeamCar, TeamHistoryLine, TeamSummary } from '#lib/api/appClient.ts';

/** A campus and the school it is of. */
export interface CampusPlace {
	school: School;
	campus: Campus;
}

export function campusesById(schools: School[]): Map<number, CampusPlace> {
	return new Map(schools.flatMap((school) => school.campuses.map((campus) => [campus.id, { school, campus }] as const)));
}

/** The school's name, and the campus only when there is more than one to tell apart. */
export function schoolText({ school, campus }: CampusPlace): string {
	return school.campuses.length > 1 ? `${school.name}, campus ${campus.name}` : school.name;
}

/** "Itajubá, MG", or "Córdoba, AR" with the country for one abroad. */
export function cityText({ city, state, country }: Pick<Campus, 'city' | 'state' | 'country'>): string {
	return [city, country === 'BR' ? state : country].filter((part) => part !== null).join(', ');
}

// ---- Searching ----------------------------------------------------------------

/** Without accents and capitals: who types "itajuba" wants "Itajubá". */
const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/** The rows with every word typed, in any order and anywhere in their text. */
export function search<Row>(rows: Row[], typed: string, textOf: (row: Row) => string): Row[] {
	const words = plain(typed).split(/\s+/).filter(Boolean);
	if (words.length === 0) return rows;
	return rows.filter((row) => {
		const text = plain(textOf(row));
		return words.every((word) => text.includes(word));
	});
}

/** What the choice of a team needs of each. */
export interface TeamChoice {
	id: number;
	name: string;
	active: boolean;
	school: string;
	/** Everything it can be found by. */
	text: string;
}

/** A team with its place, as the tables and the choice of a team show it. */
export interface TeamRow extends TeamSummary {
	school: string;
	city: string;
	/** Everything it can be found by. */
	text: string;
}

export function teamRows(teams: TeamSummary[], schools: School[]): TeamRow[] {
	const places = campusesById(schools);
	return teams.map((team) => {
		const place = places.get(team.campus_id);
		const school = place ? schoolText(place) : '';
		const city = place ? cityText(place.campus) : '';
		return { ...team, school, city, text: [team.name, team.short_name, school, place?.school.short_name, place?.school.initials, city].join(' ') };
	});
}

/** Everything a school can be found by. */
export const schoolSearchText = ({ name, short_name, initials, campuses }: School) =>
	[name, short_name, initials, ...campuses.flatMap((campus) => [campus.name, cityText(campus)])].join(' ');

/** A car is known by its event and number. */
export const carKey = ({ event, car }: TeamCar) => `${event.id}/${car}`;

export const carSearchText = ({ event, car, name, school, city }: TeamCar) => [event.id, event.title, car, name, school, city].join(' ');

// ---- The history ----------------------------------------------------------------

/** What each field is called on the screens. */
export const FIELD_NAMES: Record<TeamHistoryLine['changes'][number]['field'], string> = {
	name: 'Nome',
	short_name: 'Nome curto',
	initials: 'Sigla',
	site: 'Site',
	active: 'Ativa',
	school_id: 'Escola',
	city: 'Cidade',
	state: 'Estado',
	country: 'País',
	program: 'Programa',
	campus_id: 'Campus',
	founded: 'Ano de fundação',
	text: 'Texto',
	social: 'Redes sociais',
	school: 'Escola',
	short_school: 'Nome curto da escola',
	team_id: 'Equipe permanente',
	present: 'Presente',
	disqualified: 'Desclassificado'
};

/** A stored value for a person: a campus comes as its number. */
export function storedText(field: keyof typeof FIELD_NAMES, value: string | null, schools: School[]): string {
	if (value === null) return '(vazio)';
	if (field !== 'campus_id') return value;
	const place = campusesById(schools).get(Number(value));
	return place ? `${place.school.name}, campus ${place.campus.name}` : 'um campus que não existe mais';
}

/** What a line of the history says was done. */
export function actionText({ action, car }: TeamHistoryLine): string {
	const [event, number] = car?.split('/') ?? [];
	switch (action) {
		case 'criar':
			return 'criou a equipe';
		case 'apagar':
			return 'apagou a equipe';
		case 'vincular':
			return `ligou o carro ${number} de ${event}`;
		case 'desvincular':
			return `tirou o carro ${number} de ${event}`;
		case 'importar':
			return car === null ? 'criou a equipe' : `ligou o carro ${number} de ${event}`;
		default:
			return 'mudou os dados';
	}
}

/** "29/12/2026 10:32" from "2026-12-29 10:32:05". */
export const timeText = (at: string) => `${at.slice(8, 10)}/${at.slice(5, 7)}/${at.slice(0, 4)} ${at.slice(11, 16)}`;
