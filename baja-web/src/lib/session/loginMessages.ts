/**
 * What the login page says for each error the forum sends back
 * (/entrar/retorno?error=<code>). The codes are those of the forum's
 * /baja/login; juiz/login.php has its own copy of the sentences.
 */
export interface LoginMessage {
	title: string;
	text: string;
	/** True when only the forum's own login page can solve it: a link to it is shown. */
	needsForum?: boolean;
}

const MESSAGES: Record<string, LoginMessage> = {
	missing: { title: 'Preencha usuário e senha', text: 'Os dois campos são necessários.' },
	// The same words for a user that does not exist and for a wrong password.
	// Telling them apart would let anybody find out which names exist.
	bad_credentials: { title: 'Usuário ou senha incorretos', text: 'Confira os dois e tente de novo.' },
	// Waiting does not help: only a login on the forum itself clears it.
	too_many_attempts: {
		title: 'Muitas tentativas de login',
		text: 'O fórum bloqueou a conta por segurança. Entre uma vez pelo fórum para desbloquear.',
		needsForum: true
	},
	// The forum does not say which of the two it was. For a newcomer it is
	// nearly always the address they have not confirmed yet.
	unknown: {
		title: 'O fórum não deixou entrar',
		text: 'Se a conta é nova, abra antes o link de confirmação que o fórum mandou por e-mail.'
	},
	csrf: { title: 'A página ficou aberta tempo demais', text: 'Digite usuário e senha de novo.' }
};

export const COOKIES_REFUSED: LoginMessage = {
	title: 'O login não foi guardado',
	text: 'Permita os cookies deste site no navegador e tente de novo.'
};

/** The message for a code of the forum, or null when the address has none. */
export function loginMessage(code: string | null): LoginMessage | null {
	if (code === null) return null;
	// Object.hasOwn: "constructor" and the like exist in every object.
	return Object.hasOwn(MESSAGES, code)
		? MESSAGES[code]
		: { title: 'Não foi possível entrar', text: 'Tente de novo em instantes.' };
}
