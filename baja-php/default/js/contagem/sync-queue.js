// Uploads the local log to contagem_sync.php and keeps the status bar honest.
//
// How duplicates are made impossible: the queue never invents anything. It
// only re-reads the local store, and sends whatever is not marked as sent,
// always under the uuid the entry was born with. The server stores each uuid
// once. An entry is marked sent only when the server NAMES its uuid in the
// answer; a lost answer, a timeout or an error leaves it unmarked and it simply
// goes again on the next attempt.
//
// Dependencies arrive as arguments (store, send, clock) so the whole thing
// runs under `node --test` with a fake server. What is done with a good
// answer is in sync-answer.js.

import { buildSyncRequest, nothingIsWaiting } from './sync-request.js';
import { applyServerTimes, applySyncAnswer, META_LAST_SYNC, META_SERVER_INFO, META_ANCHOR } from './sync-answer.js';
import { resolveHeldRecords, resolveRecordsOfEarlierLoads } from './held-records.js';
import { MOTIVO } from './device-token.js';
import { refusedRecords, retryUnconfirmed, UnacknowledgedTracker } from './refused-records.js';

export const CONEXAO = {
    CONECTANDO: 'conectando',
    ONLINE: 'online',
    OFFLINE: 'offline',
    REVOGADO: 'revogado',
    // The server refuses uploads from this device's user (403 sem_permissao).
    SEM_PERMISSAO: 'sem_permissao',
    // The event has ended: the server stores nothing of it (409 evento_finalizado).
    EVENTO_FINALIZADO: 'evento_finalizado',
};

export const RESULTADO = {
    OK: 'ok',
    FALHA: 'falha',
    REVOGADO: 'revogado',
    OCUPADO: 'ocupado',
    SEM_PERMISSAO: 'sem_permissao',
    EVENTO_FINALIZADO: 'evento_finalizado',
    // Nothing was sent because this page has nothing it is allowed to say
    // (shift ended, or memory-only storage with nothing waiting).
    SILENCIO: 'silencio',
};

// The one answer that means "this token is no longer accepted".
const ERRO_TOKEN_INVALIDO = 'token_invalido';
// 403 with this: the token is fine, but its user may not record here any more.
const ERRO_SEM_PERMISSAO = 'sem_permissao';
// 409 with this: nothing of an ended event changes. Nothing was stored.
const ERRO_EVENTO_FINALIZADO = 'evento_finalizado';

// Upper bound per request, so that a device coming back after an hour offline
// sends several moderate requests instead of one enormous one.
const DEFAULT_MAX_BATCH = 200;

// A flush keeps sending while each request confirms something. This bound only
// protects against an endless loop if a server misbehaves.
const MAX_REQUESTS_PER_FLUSH = 50;

const META_REVOKED = 'token_revogado';
const META_SHIFT_ENDED = 'turno_encerrado';
const META_NO_PERMISSION = 'sem_permissao';
const META_EVENT_ENDED = 'evento_finalizado';

function nothingDone(resultado) {
    return { resultado, confirmados: 0, carimbados: 0, encerrado: false };
}

export class SyncQueue {
    /**
     * @param {object}   options
     * @param {object}   options.store  LocalStore
     * @param {function} options.send   async (requestBody) => {status, body, sentMonoMs?, receivedMonoMs?};
     *        throws when the network fails
     * @param {object}   options.clock  ServerClock
     * @param {function} [options.onChange] called with the new state after anything changes
     * @param {number}   [options.maxBatch]
     * @param {boolean}  [options.vouchesForHistory] false when the store is memory only
     */
    constructor({
        store, send, clock, onChange = null, maxBatch = DEFAULT_MAX_BATCH, vouchesForHistory = true,
    }) {
        this.store = store;
        this.send = send;
        this.clock = clock;
        this.onChange = onChange;
        this.maxBatch = maxBatch;
        this.vouchesForHistory = vouchesForHistory;

        this.requestInFlight = false;
        this.flushPromise = null;
        this.flushRequestedMeanwhile = false;
        // See suprimirMarcaDeFila().
        this.marcaDeFilaSuprimida = false;
        // Set by the heartbeat (sync-heartbeat.js): called the moment the
        // server refuses this device's token.
        this.onRevoked = null;

        // A revoked token stays revoked across reloads: the mark is on disk.
        this.conexao = store.getMeta(META_REVOKED, false) ? CONEXAO.REVOGADO : CONEXAO.CONECTANDO;
        // So does an ended shift: reopening the page must not quietly tell
        // the server "I am counting again" before the person says so.
        this.turnoEncerrado = store.getMeta(META_SHIFT_ENDED, false) === true;
        // So does "the server refuses this user": a reload must not open a
        // window in which new records can be typed before the first answer.
        this.semPermissao = store.getMeta(META_NO_PERMISSION, false) === true;
        // And "the event has ended": who reopens the page with records still
        // waiting must read why at once, also without a connection.
        this.eventoFinalizado = store.getMeta(META_EVENT_ENDED, false) === true;
        this.outrosUsuarios = [];
        this.unacknowledged = new UnacknowledgedTracker();

        // The anchor remembered from an earlier page load. It is used for one
        // thing only: see prepare().
        clock.restorePersisted(store.getMeta(META_ANCHOR, null));
        this.prepared = null;
    }

    /**
     * Must finish before the first request (syncOnce waits for it). Records
     * that an EARLIER page load left without a time get one now, estimated
     * from the system clock and marked as such (brief 6.4).
     */
    prepare() {
        if (this.prepared === null) {
            this.prepared = resolveRecordsOfEarlierLoads(this.store, this.clock);
        }
        return this.prepared;
    }

    /** Everything the status bar needs, in one object. */
    getState() {
        return {
            conexao: this.conexao,
            pendentes: this.store.pendingCount(),
            // Typed before this page knew the server's time; they go up
            // right after the next answer (already counted in `pendentes`).
            aguardandoHorario: this.store.heldCount(),
            recusados: refusedRecords(this.store).map((refused) => refused.motivo),
            ultimoSyncMs: this.store.getMeta(META_LAST_SYNC, null),
            servidor: this.store.getMeta(META_SERVER_INFO, null),
            outrosUsuarios: this.outrosUsuarios,
            turnoEncerrado: this.turnoEncerrado,
            semPermissao: this.semPermissao,
            eventoFinalizado: this.eventoFinalizado,
        };
    }

    notifyChange() {
        if (this.onChange) {
            this.onChange(this.getState());
        }
    }

    buildRequest({ encerrando = false } = {}) {
        return buildSyncRequest({
            store: this.store,
            clock: this.clock,
            maxBatch: this.maxBatch,
            vouchesForHistory: this.vouchesForHistory,
            encerrando,
            suppressQueueEmpty: this.marcaDeFilaSuprimida,
        });
    }

    /**
     * For the race simulation only. While switched on, no request says
     * `queue_empty: true`, whatever the queue holds.
     *
     * Why: `queue_empty` moves this device's "synced through" mark on the
     * server to now. A replay injects passes that lie in the PAST, in
     * bursts; an empty queue between two bursts does not mean "you have
     * everything up to now", and saying so would turn the passes still to
     * come into misses.
     *
     * @param {boolean} suprimir
     */
    suprimirMarcaDeFila(suprimir) {
        this.marcaDeFilaSuprimida = suprimir === true;
    }

    /**
     * Whether this page should stay quiet. An empty request is itself a
     * statement ("I am here, counting, and this is all I have"), so it is
     * not sent after the shift ended, nor from a memory-only page, which
     * cannot know what this device recorded before. Data is never held back:
     * as soon as something is waiting, it goes.
     */
    mustStaySilent() {
        return (this.turnoEncerrado || !this.vouchesForHistory) && nothingIsWaiting(this.store);
    }

    /**
     * One request, one answer.
     * @param {object}  [options]
     * @param {boolean} [options.encerrando] ask the server to stop waiting for
     *        this device (only honoured when nothing is left to upload)
     * @returns {Promise<{resultado: string, confirmados: number, carimbados: number, encerrado: boolean}>}
     *          `carimbados`: held records that got their time from this answer.
     *          `encerrado`: the SERVER said it closed this device (brief 2.3).
     */
    async syncOnce({ encerrando = false } = {}) {
        if (this.conexao === CONEXAO.REVOGADO) {
            return nothingDone(RESULTADO.REVOGADO);
        }
        if (!encerrando && this.mustStaySilent()) {
            return nothingDone(RESULTADO.SILENCIO);
        }
        if (this.requestInFlight) {
            // Two overlapping requests would be harmless for the data (uuids),
            // but would waste a weak connection.
            return nothingDone(RESULTADO.OCUPADO);
        }

        this.requestInFlight = true;
        try {
            await this.prepare();
            // A record typed while the previous request was in the air may
            // have missed that answer's anchor by an instant.
            await resolveHeldRecords(this.store, this.clock);
            if (this.turnoEncerrado && !encerrando) {
                // Something to upload appeared after the shift ended. Data
                // is never held back: it goes, and the shift is open again.
                await this.setShiftEnded(false);
            }
            const request = this.buildRequest({ encerrando });
            let response;
            const segmentAtSend = this.clock.segment;
            // Fallback timing for a `send` that does not measure its own.
            const calledSendAtMs = this.clock.monotonicNow();
            try {
                response = await this.send(request);
            } catch (sendError) {
                if (sendError && sendError.motivo === MOTIVO.EVENTO_FINALIZADO) {
                    // This device has no token it may use, and none is
                    // issued in an ended event. No times came with it.
                    return await this.registerEventEnded(null);
                }
                return this.registerFailure();
            }
            const answerSeenAtMs = this.clock.monotonicNow();
            // A phone that slept while the request was in the air: the two
            // monotonic readings around it then say nothing about the trip.
            this.clock.checkMonotonic();
            // The real transport reports the monotonic instants right around
            // the fetch itself. Between "calledSendAtMs" and the fetch it may
            // have spent seconds fetching a device token, and counting those
            // as travel time would spoil the anchor.
            const timing = {
                sentMonoMs: Number.isFinite(response.sentMonoMs) ? response.sentMonoMs : calledSendAtMs,
                receivedMonoMs: Number.isFinite(response.receivedMonoMs) ? response.receivedMonoMs : answerSeenAtMs,
                usable: this.clock.segment === segmentAtSend,
            };

            const body = response.body;
            if (response.status === 401 && body && body.erro === ERRO_TOKEN_INVALIDO) {
                return await this.registerRevoked();
            }
            if (response.status === 403 && body && body.erro === ERRO_SEM_PERMISSAO) {
                return await this.registerNoPermission();
            }
            if (response.status === 409 && body && body.erro === ERRO_EVENTO_FINALIZADO) {
                return await this.registerEventEnded({ body, timing });
            }
            // Every other answer that is not a proper 200, INCLUDING any
            // other 401 (a proxy or a captive Wi-Fi portal can produce one),
            // is trouble on the way, not a decision about this device.
            if (response.status !== 200 || !body || !Array.isArray(body.stored_uuids)) {
                return this.registerFailure();
            }
            const applied = await applySyncAnswer({
                store: this.store, clock: this.clock, tracker: this.unacknowledged, request, body, timing,
            });
            this.outrosUsuarios = Array.isArray(body.outros_usuarios) ? body.outros_usuarios : [];
            this.conexao = CONEXAO.ONLINE;
            if (this.semPermissao) {
                // Accepted again: the user was given access back.
                await this.setNoPermission(false);
            }
            // The event was reopened, or a correction of it was opened.
            await this.setEventEnded(false);
            // Only the server's own word counts: a request that carried
            // "encerrando" and got a 200 proves nothing by itself.
            return { resultado: RESULTADO.OK, ...applied, encerrado: body.encerrado === true };
        } finally {
            this.requestInFlight = false;
            this.notifyChange();
        }
    }

    /**
     * The server refuses this device's user (brief round 4g). Nothing local
     * is touched: the queue stays as it is and keeps being offered at every
     * heartbeat, so it goes up by itself if access is given back. Meanwhile
     * the page records nothing new (access.js).
     */
    async registerNoPermission() {
        this.conexao = CONEXAO.SEM_PERMISSAO;
        await this.setNoPermission(true);
        return nothingDone(RESULTADO.SEM_PERMISSAO);
    }

    async setNoPermission(refused) {
        await this.store.setMeta(META_NO_PERMISSION, refused);
        this.semPermissao = refused;
    }

    /**
     * The event has ended and the server stores nothing of it any more. As
     * with a refused user, nothing local is touched and the queue goes on
     * being offered at every heartbeat, so it goes up by itself when the
     * event is reopened or a correction is opened. Unlike there, recording
     * stays possible: an event ended by mistake in the middle of a race must
     * not cost the passes of those minutes.
     *
     * @param {?{body: object, timing: object}} answer the server's answer,
     *        whose times anchor the clock like any other's; null without one
     */
    async registerEventEnded(answer) {
        this.conexao = CONEXAO.EVENTO_FINALIZADO;
        await this.setEventEnded(true);
        let carimbados = 0;
        if (answer !== null) {
            ({ carimbados } = await applyServerTimes({ store: this.store, clock: this.clock, ...answer }));
        }
        return { ...nothingDone(RESULTADO.EVENTO_FINALIZADO), carimbados };
    }

    async setEventEnded(ended) {
        if (this.eventoFinalizado !== ended) {
            await this.store.setMeta(META_EVENT_ENDED, ended);
            this.eventoFinalizado = ended;
        }
    }

    registerFailure() {
        this.conexao = CONEXAO.OFFLINE;
        return nothingDone(RESULTADO.FALHA);
    }

    /**
     * The server said this token is no longer accepted: uploads stop. Nothing
     * local is touched except the mark itself. From now on the heartbeat
     * only asks whether the device has been let back in: once right away
     * (the answer also says WHY it was shut out), then slowly (see
     * sync-heartbeat.js).
     */
    async registerRevoked() {
        this.conexao = CONEXAO.REVOGADO;
        await this.store.setMeta(META_REVOKED, true);
        if (this.onRevoked) {
            this.onRevoked();
        }
        return nothingDone(RESULTADO.REVOGADO);
    }

    /**
     * Sends until nothing more gets confirmed. After the last entries are
     * confirmed one more request goes out; that one carries queue_empty.
     * Safe to call at any time and from anywhere: calls made while a flush is
     * running are folded into it.
     */
    flush() {
        if (this.flushPromise !== null) {
            // The running flush does one more pass when it finishes, and the
            // caller waits for that same flush.
            this.flushRequestedMeanwhile = true;
            return this.flushPromise;
        }
        this.flushPromise = this.runFlush().finally(() => {
            this.flushPromise = null;
        });
        return this.flushPromise;
    }

    async runFlush() {
        do {
            this.flushRequestedMeanwhile = false;
            for (let requests = 0; requests < MAX_REQUESTS_PER_FLUSH; requests++) {
                const outcome = await this.syncOnce();
                // Another request is worth it while the last one moved
                // something: confirmed records, or gave held ones their time
                // (they could not be in that request and go up in the next).
                const madeProgress = outcome.confirmados > 0 || outcome.carimbados > 0;
                if (outcome.resultado !== RESULTADO.OK || !madeProgress) {
                    break;
                }
            }
        } while (this.flushRequestedMeanwhile && this.conexao !== CONEXAO.REVOGADO);
    }

    /** Fire-and-forget flush for event handlers (new entry, back online...). */
    requestSync() {
        this.flush().catch(() => {
            // A storage error while marking is not fatal: the entry stays
            // unmarked and is sent again by the next heartbeat.
        });
        this.notifyChange();
    }

    /**
     * "Tentar de novo" for records the safety net gave up on (brief 2.1):
     * they go back in the queue for another round of attempts.
     */
    async retryRefused() {
        if (await retryUnconfirmed(this.store) > 0) {
            this.requestSync();
        }
    }

    /**
     * Called only after the server issued a NEW device token (which needs a
     * logged-in user who is still allowed on this source). The entries that
     * were waiting are then uploaded under the new token.
     */
    async resumeWithNewToken() {
        await this.store.setMeta(META_REVOKED, false);
        this.conexao = CONEXAO.CONECTANDO;
        this.notifyChange();
    }

    /**
     * Marks the shift as ended or open again (shift-control.js has the whole
     * procedure). While it is ended, mustStaySilent() keeps every heartbeat
     * from reaching the server. The mark is on disk: it survives a reload.
     */
    async setShiftEnded(ended) {
        await this.store.setMeta(META_SHIFT_ENDED, ended);
        this.turnoEncerrado = ended;
        this.notifyChange();
    }
}
