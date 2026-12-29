import type { NotificationTeam as Team } from '#lib/api/appClient.ts';

/** Without accents or capitals, so that "sao" finds "São". */
const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/** The teams whose number starts with what was typed, or whose name or school has every word of it. */
export function findTeams(teams: Team[], typed: string): Team[] {
	const words = plain(typed).replace(/#/g, '').split(/\s+/).filter(Boolean);
	if (words.length === 0) return teams;
	return teams.filter(({ number, name, school }) => {
		const text = plain(`${name} ${school}`);
		return words.every((word) => (/^\d+$/.test(word) && String(number).startsWith(word)) || text.includes(word));
	});
}

/** Those the device follows come first, each part by number. */
export function followedFirst(teams: Team[], isFollowed: (team: Team) => boolean): Team[] {
	return [...teams.filter(isFollowed), ...teams.filter((team) => !isFollowed(team))];
}
