/* Tests for loginMessages.ts: what the person reads when a login fails. */
import { describe, expect, it } from 'vitest';
import { loginMessage } from './loginMessages';

describe('loginMessage', () => {
	it('says nothing when there was no error', () => {
		expect(loginMessage(null)).toBeNull();
	});

	it('does not say which of the two was wrong', () => {
		expect(loginMessage('bad_credentials')?.title).toBe('Usuário ou senha incorretos');
	});

	it('sends a blocked account to the forum, the only place that unblocks it', () => {
		expect(loginMessage('too_many_attempts')?.needsForum).toBe(true);
	});

	it.each(['unknown', 'something-new', '', 'constructor', '<b>oi</b>'])('has an answer for any other code: "%s"', (code) => {
		// The code comes from the address, so it is never shown itself.
		expect(loginMessage(code)).toEqual({ title: 'Não foi possível entrar', text: 'Tente de novo em instantes.' });
	});
});
