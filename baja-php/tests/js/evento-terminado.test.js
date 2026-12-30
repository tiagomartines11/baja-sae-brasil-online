// THE EVENT HAS ENDED: a phone that still has records to send.
//
// Background: once an event ends its results are official and the server
// stores nothing of it any more. A phone that was out of reach at that moment
// may still hold passes nobody else has. The server answers its uploads with
// 409 {"erro": "evento_finalizado"} and the time.
//
// What must hold: nothing leaves the phone's queue, nothing becomes "refused",
// the counter is told in so many words, and when the event is reopened (or a
// correction of it is opened) the records go up by themselves, once.
//
// Recording is NOT blocked: an event may be ended by mistake during a race.

import { test } from 'node:test';
import assert from 'node:assert/strict';

import { CONEXAO, RESULTADO } from '../../default/js/contagem/sync-queue.js';
import { describeBanner, describeConnection } from '../../default/js/contagem/status-messages.js';
import { ARMAZENAMENTO } from '../../default/js/contagem/storage-open.js';
import { endShift, resumeShift, TURNO } from '../../default/js/contagem/shift-control.js';
import { createTokenSource, MOTIVO } from '../../default/js/contagem/device-token.js';
import { wireShiftButtons } from '../../default/js/contagem/page-extras.js';
import { TIPO_PARADA } from '../../default/js/contagem/pit-session.js';
import { createDevice } from './helpers/fakes.js';

const PROBLEMAS = { tokenProblem: null, armazenamento: ARMAZENAMENTO.DISCO, bloqueio: null };

function bannerOf(device, problems = PROBLEMAS) {
    return describeBanner(device.queue.getState(), problems);
}

/** A phone that typed these cars while the event ended without it knowing. */
async function phoneWithUnsentPasses(...cars) {
    const device = await createDevice();
    for (const car of cars) {
        await device.type(car);
    }
    device.server.behaviour = 'event_ended';
    await device.queue.flush();
    return device;
}

test('the passes stay in the queue, are not "refused", and the counter reads why', async () => {
    const device = await phoneWithUnsentPasses(7, 41);

    const outcome = await device.queue.syncOnce();
    const state = device.queue.getState();

    assert.equal(outcome.resultado, RESULTADO.EVENTO_FINALIZADO);
    assert.equal(state.conexao, CONEXAO.EVENTO_FINALIZADO);
    assert.equal(state.pendentes, 2);
    assert.deepEqual(state.recusados, []);
    assert.equal(describeConnection(state, PROBLEMAS), 'Evento terminou');
    const banner = bannerOf(device);
    assert.deepEqual(banner.avisos, ['O evento terminou. 2 registros deste aparelho NÃO foram enviados. '
        + 'Eles continuam guardados aqui e vão sozinhos se o evento for reaberto ou se uma correção for aberta. '
        + 'Deixe esta página aberta e não limpe os dados do navegador. Avise o responsável pela prova.']);
    assert.equal(banner.oferecerNovaTentativa, false, 'it is tried again at every heartbeat anyway');
});

test('one record is spoken of in the singular, and none as "everything was sent"', async () => {
    const one = await phoneWithUnsentPasses(7);
    assert.deepEqual(bannerOf(one).avisos, ['O evento terminou. 1 registro deste aparelho NÃO foi enviado. '
        + 'Ele continua guardado aqui e vai sozinho se o evento for reaberto ou se uma correção for aberta. '
        + 'Deixe esta página aberta e não limpe os dados do navegador. Avise o responsável pela prova.']);

    const none = await phoneWithUnsentPasses();
    assert.deepEqual(bannerOf(none).avisos, ['O evento terminou. Tudo o que foi registrado neste aparelho já foi enviado.']);
});

test('"everything was sent" is not said where it may be false', async () => {
    const device = await phoneWithUnsentPasses();
    const state = device.queue.getState();

    const withRefused = describeBanner({ ...state, recusados: ['simulacao_nao_permitida'] }, PROBLEMAS);
    const memoryOnly = describeBanner(state, { ...PROBLEMAS, armazenamento: ARMAZENAMENTO.NAO_ABRIU });
    for (const { avisos } of [withRefused, memoryOnly]) {
        assert.ok(avisos.some((aviso) => /não tem nada esperando envio/.test(aviso)));
        assert.ok(avisos.every((aviso) => !/já foi enviado/.test(aviso)));
    }
    // Records that live only in the page are not "saved on this device".
    const [, unsent] = describeBanner({ ...state, pendentes: 3 }, { ...PROBLEMAS, armazenamento: ARMAZENAMENTO.SEM_SUPORTE }).avisos;
    assert.match(unsent, /guardados só nesta página .*NÃO recarregue nem feche esta página/);
});

test('a phone that was shut out is not told that its records go by themselves', async () => {
    const device = await phoneWithUnsentPasses(7);
    device.server.behaviour = 'revoked';
    await device.queue.syncOnce();

    const { avisos } = bannerOf(device);
    assert.equal(avisos.length, 1);
    assert.match(avisos[0], /desconectado desta contagem/);
});

test('recording goes on, on the count page and in the pit log', async () => {
    const device = await phoneWithUnsentPasses(7);

    assert.equal(device.recordingBlocked(), null);
    await device.type(41);
    await device.pit.recordEvent({ car: 7, tipo: TIPO_PARADA.BOX_ENTRADA });
    await device.queue.flush();

    assert.equal(device.queue.getState().pendentes, 3);
    assert.match(bannerOf(device).avisos[0], /3 registros/);
});

test('reopened: everything goes up by itself at the next heartbeat, once, and the notice goes away', async () => {
    const device = await phoneWithUnsentPasses(7, 41);
    await device.pit.recordEvent({ car: 7, tipo: TIPO_PARADA.BOX_ENTRADA });
    for (let beat = 0; beat < 3; beat++) {
        device.clock.advance(5000);
        await device.queue.flush();
    }
    assert.equal(device.server.storedEntries.size, 0);
    assert.equal(device.server.offersToEndedEvent.at(-1).entries.length, 2, 'offered at every heartbeat');

    device.server.behaviour = 'ok';
    device.clock.advance(5000);
    await device.queue.flush();
    await device.queue.flush();

    assert.deepEqual(device.server.storedCars(), [7, 41]);
    assert.equal(device.server.storedPitEvents.size, 1);
    assert.equal(device.server.worstInsertCount(), 1);
    assert.equal(device.queue.getState().eventoFinalizado, false);
    assert.equal(device.queue.getState().conexao, CONEXAO.ONLINE);
    assert.deepEqual(bannerOf(device).avisos, []);
    await device.reload();
    assert.equal(device.queue.getState().eventoFinalizado, false, 'the mark on the disk is gone too');
});

test('a reload keeps the records and the notice, also without a connection', async () => {
    const device = await phoneWithUnsentPasses(7, 41);
    device.server.behaviour = 'offline';

    await device.reload();
    assert.equal(device.queue.getState().pendentes, 2);
    assert.match(bannerOf(device).avisos[0], /2 registros deste aparelho NÃO foram enviados/);
    assert.equal(describeConnection(device.queue.getState(), PROBLEMAS), 'Evento terminou', 'before the first answer');
    await device.queue.flush();
    assert.equal(describeConnection(device.queue.getState(), PROBLEMAS), 'Sem conexão', 'which is then the truth');
    assert.match(bannerOf(device).avisos[0], /O evento terminou/);

    device.server.behaviour = 'ok';
    await device.queue.flush();
    assert.deepEqual(device.server.storedCars(), [7, 41]);
});

test('a pass typed before the page knew the time gets its exact time from that answer', async () => {
    // SITUATION: the page is opened after the end, and car 7 is typed before
    // the first answer. That answer is "the event has ended".
    const device = await createDevice({ anchored: false });
    device.server.behaviour = 'event_ended';
    await device.type(7);
    const typedAtMs = device.clock.serverNow();
    assert.equal(device.queue.getState().aguardandoHorario, 1);
    device.clock.advance(3000);

    const outcome = await device.queue.syncOnce();

    assert.equal(outcome.carimbados, 1);
    assert.equal(device.queue.getState().aguardandoHorario, 0);
    device.server.behaviour = 'ok';
    await device.queue.flush();
    const [stored] = device.server.storedEntries.values();
    assert.equal(stored.ts_ms, typedAtMs);
    assert.equal(stored.time_quality, 'exato');
});

test('"Encerrar turno" does not end with records waiting, and ends without the server when there are none', async () => {
    const waiting = await phoneWithUnsentPasses(7);
    assert.equal(await endShift(waiting.queue), TURNO.EVENTO_PENDENTE);
    assert.equal(waiting.queue.getState().turnoEncerrado, false);

    const done = await phoneWithUnsentPasses();
    assert.equal(await endShift(done.queue), TURNO.ENCERRADO);
    assert.equal(done.queue.getState().turnoEncerrado, true);

    // The event is reopened and the counter comes back.
    done.server.behaviour = 'ok';
    await resumeShift(done.queue);
    await done.queue.flush();
    assert.equal(done.queue.getState().eventoFinalizado, false);
});

test('a record that appears after the shift ended is still offered, and goes up', async () => {
    const device = await phoneWithUnsentPasses();
    await endShift(device.queue);
    await device.type(41);

    await device.queue.flush();
    assert.equal(device.server.offersToEndedEvent.at(-1).entries.length, 1);
    device.server.behaviour = 'ok';
    await device.queue.flush();
    assert.deepEqual(device.server.storedCars(), [41]);
});

test('the shift buttons say what is true in an ended event', async () => {
    const elements = {};
    const documentRef = {
        body: { classList: { toggle() {} } },
        getElementById: (id) => {
            elements[id] ??= { textContent: '', hidden: false, addEventListener(name, run) { this[name] = run; } };
            return elements[id];
        },
    };
    const asked = [];
    const windowRef = { confirm: (question) => asked.push(question) > 0, addEventListener() {}, navigator: {} };
    const wire = (device) => wireShiftButtons({ windowRef, documentRef, queue: device.queue, store: device.store, syncUrl: '' });

    const waiting = await phoneWithUnsentPasses(7);
    wire(waiting);
    await elements['btn-encerrar-turno'].click();
    assert.match(asked[0], /O evento terminou/);
    assert.equal(elements['turno-mensagem'].textContent, 'O turno NÃO foi encerrado: o evento terminou e 1 registro não foi enviado. '
        + 'Deixe esta página aberta e avise o responsável pela prova.');

    const done = await phoneWithUnsentPasses();
    const buttons = wire(done);
    await elements['btn-encerrar-turno'].click();
    buttons.render(done.queue.getState());
    assert.equal(elements['turno-encerrado'].hidden, false);
    assert.match(elements['turno-encerrado-texto'].textContent, /^O evento terminou e este aparelho não tem nada esperando envio/);
    assert.doesNotMatch(elements['turno-encerrado-texto'].textContent, /avisou/, 'the server was told nothing');
});

test('no new token is issued in an ended event: the same state, asked again without a pause', async () => {
    // SITUATION: this phone lost its token (or never had one) and holds car 7.
    const answers = { ended: { status: 409, body: { erro: 'evento_finalizado' } }, ok: { status: 200, body: { token: 'novo' } } };
    let answer = answers.ended;
    let asked = 0;
    const device = await createDevice();
    await device.type(7);
    let problem = null;
    const tokens = createTokenSource({
        store: device.store,
        requestToken: async () => { asked++; return answer; },
        usuario: 'equipe1',
        monotonicNow: device.serverClock.monotonicNow,
        onOutcome: (motivo) => { problem = motivo; },
    });
    device.queue.send = async (body) => {
        await tokens.get();
        return device.server.send(body);
    };

    await device.queue.flush();
    assert.equal(device.queue.getState().conexao, CONEXAO.EVENTO_FINALIZADO);
    assert.equal(problem, MOTIVO.EVENTO_FINALIZADO);
    assert.equal(bannerOf(device, { ...PROBLEMAS, tokenProblem: problem }).avisos.length, 1);

    device.clock.advance(5000);
    answer = answers.ok;
    await device.queue.flush();
    assert.equal(asked, 2, 'asked at the very next heartbeat');
    assert.deepEqual(device.server.storedCars(), [7]);
});
