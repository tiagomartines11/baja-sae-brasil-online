/**
 * The sites the browser tests open, and what each one has to try.
 *
 * A new site gets an entry here and two projects in playwright.config.ts: then
 * every test of the results page runs on it too.
 */
export interface SiteUnderTest {
	address: string;
	/** Its competition, as the API writes it. */
	program: string;
	/** Where its results page is. */
	results: string;
	/** An event of the test database that is over, so its numbers do not change. */
	event: string;
	/** Its overall standings. */
	overall: string;
	/** A table of it made of one prova, which is closed. */
	ofOneProva: string;
	/** A tournament that is still running, and its event: baja-infra/tests/app-stack/running-tournaments.sql. */
	tournament: { event: string; resultado: string };
	/** A link on the page of `event`: its title there, its name, and the site it leads to. */
	link: { section: string; name: string; leadsTo: string };
	/** Its invented permanent teams (baja-php/tests/Support/teams-screens-world.php). */
	teams: {
		/** Brought cars 1 and 2 to `event`, and car 1 to the tournament's. */
		known: string;
		/** Of another country, and inactive. */
		abroad: string;
		/** Of another program, so of the other site. */
		foreign: string;
	};
	/** Where the "Fórum" of the bar points to. */
	forum: string;
	/** Where the "Certificados" of the bar points to. Null on a site without that link. */
	certificates: string | null;
	/** The theme that is not the one it opens in: the name of its button, and what the page then says. */
	otherTheme: { button: string; value: string };
	/** Another competition's event: what the page says, and where it sends the visitor. */
	foreign: { event: string; message: string; link: string; address: string };
}

export interface SiteOption {
	site: SiteUnderTest;
}

export const sites = {
	baja: {
		address: 'http://app.baja.local',
		program: 'BAJA',
		results: '/resultados',
		event: '26BR',
		overall: '26BR_GER',
		ofOneProva: '26BR_END',
		tournament: { event: '98BT', resultado: '98BT_SPR' },
		link: { section: 'Almanaque', name: 'Almanaque', leadsTo: 'arquivos.saebrasil.org.br' },
		teams: { known: 'Baja Pública', abroad: 'Baja do Exterior', foreign: 'Fórmula Pública' },
		forum: 'http://forum.baja.local',
		certificates: 'http://certificado.baja.local',
		otherTheme: { button: 'Claro', value: 'light' },
		foreign: {
			event: '98FO',
			message: 'Este evento é da competição Fórmula SAE BRASIL',
			link: 'Fórmula SAE BRASIL',
			address: '/ir/formula?evt=98FO'
		}
	},
	// Its event is invented: baja-infra/tests/app-stack/formula-event.sql.
	formula: {
		address: 'http://resultados.formula.local',
		program: 'FORMULA',
		results: '/',
		event: '98FO',
		overall: '98FO_GEC',
		ofOneProva: '98FO_ENC',
		tournament: { event: '98FT', resultado: '98FT_SPR' },
		link: { section: 'Regulamento', name: 'Regulamento', leadsTo: 'example.org' },
		teams: { known: 'Fórmula Pública', abroad: 'Fórmula do Exterior', foreign: 'Baja Pública' },
		forum: '/ir/forum',
		certificates: null,
		otherTheme: { button: 'Escuro', value: 'dark' },
		foreign: {
			event: '26BR',
			message: 'Este evento não existe no site Fórmula SAE BRASIL',
			link: 'Baja SAE BRASIL',
			address: '/ir/baja?evt=26BR'
		}
	}
} satisfies Record<string, SiteUnderTest>;
