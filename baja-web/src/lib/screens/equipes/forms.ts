/** The registry's forms: what the fields hold, and what is sent. */
import type { Campus, CampusValues, School, SchoolValues, Team, TeamValues } from '#lib/api/appClient.ts';

/** The networks, in the order PHP has them (Baja\Equipes\Fields). */
export const NETWORKS = [
	{ id: 'instagram', label: 'Instagram' },
	{ id: 'facebook', label: 'Facebook' },
	{ id: 'youtube', label: 'YouTube' },
	{ id: 'linkedin', label: 'LinkedIn' },
	{ id: 'tiktok', label: 'TikTok' }
] as const;

export const STATES = ['AC', 'AL', 'AM', 'AP', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MG', 'MS', 'MT', 'PA', 'PB', 'PE', 'PI', 'PR', 'RJ', 'RN', 'RO', 'RR', 'RS', 'SC', 'SE', 'SP', 'TO'];

/** A text field holds '' for what the API calls null. */
type Typed<Values> = { [Field in keyof Values]: Values[Field] extends string | null ? string : Values[Field] };

export type SchoolForm = Typed<SchoolValues>;
export type CampusForm = Typed<CampusValues>;
export type TeamForm = Typed<Omit<TeamValues, 'social' | 'campus_id' | 'founded'>> & {
	/** Null until one is chosen. */
	campus_id: number | null;
	/** Null when the field is empty, as the browser gives a number's field. */
	founded: number | null;
	social: Record<(typeof NETWORKS)[number]['id'], string>;
};

const orNull = (text: string) => (text.trim() === '' ? null : text);

export const schoolForm = (school: School | null): SchoolForm => ({
	name: school?.name ?? '',
	short_name: school?.short_name ?? '',
	initials: school?.initials ?? '',
	site: school?.site ?? '',
	active: school?.active ?? true
});

export const schoolValues = (form: SchoolForm): SchoolValues => ({
	name: form.name,
	short_name: orNull(form.short_name),
	initials: orNull(form.initials),
	site: orNull(form.site),
	active: form.active
});

export const campusForm = (campus: Campus | null): CampusForm => ({
	name: campus?.name ?? '',
	short_name: campus?.short_name ?? '',
	city: campus?.city ?? '',
	state: campus?.state ?? '',
	country: campus?.country ?? 'BR',
	active: campus?.active ?? true
});

/** Without a name, a campus is called what its city is: most schools have only one and never named it. */
export const campusValues = (form: CampusForm): CampusValues => ({
	name: form.name.trim() === '' ? form.city : form.name,
	short_name: orNull(form.short_name),
	city: orNull(form.city),
	state: form.country.trim().toUpperCase() === 'BR' ? orNull(form.state) : null,
	country: form.country.trim().toUpperCase(),
	active: form.active
});

export const teamForm = (team: Team | null): TeamForm => ({
	campus_id: team?.campus_id ?? null,
	name: team?.name ?? '',
	short_name: team?.short_name ?? '',
	founded: team?.founded ?? null,
	text: team?.text ?? '',
	site: team?.site ?? '',
	social: Object.fromEntries(NETWORKS.map(({ id }) => [id, team?.social[id] ?? ''])) as TeamForm['social'],
	active: team?.active ?? true
});

/** "campus_id" is 0 when none was chosen: PHP then says "Escolha o campus." beside the field, like any other problem. */
export const teamValues = (form: TeamForm): TeamValues => ({
	campus_id: form.campus_id ?? 0,
	name: form.name,
	short_name: orNull(form.short_name),
	founded: form.founded,
	text: orNull(form.text),
	site: orNull(form.site),
	social: Object.fromEntries(NETWORKS.map(({ id }) => [id, orNull(form.social[id])])) as TeamValues['social'],
	active: form.active
});
