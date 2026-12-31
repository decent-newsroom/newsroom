import { getEventHash, nip19, verifyEvent } from 'nostr-tools';
import { getSigner } from '../nostr/signer_manager.js';

const FALLBACK_RELAYS = ['wss://relay.decentnewsroom.com'].map(normalizeRelay).filter(Boolean);
const PROFILE_RELAY = normalizeRelay('wss://profiles.nostr1.com');
const RELAY_LIST_KIND = 10002;
const MAX_RELAYS = 4;
const MAX_EVENTS = 50;
const TIMEOUT_MS = 15000;
const AUTH_TIMEOUT_MS = 120000;
const HEX = /^[0-9a-f]{64}$/;

export function normalizeRelay(value) {
    try {
        const url = new URL(value);
        const host = url.hostname.toLowerCase().replace(/\.$/, '');
        if (url.protocol !== 'wss:' || url.username || url.password || !host.includes('.')
            || host.startsWith('[') || /^[\d.]+$/.test(host)
            || /(^|\.)(localhost|local|localdomain|internal|lan|home|corp|test|invalid|example|home\.arpa)$/.test(host)) return null;
        url.hash = '';
        return url.href;
    } catch {
        return null;
    }
}

export function decodeTarget(identifier) {
    // Author-scoped article URLs can contain d-tags too long for a NIP-19 TLV.
    const coordinate = /^(3[0-9]{4}):([0-9a-f]{64}):([\s\S]*)$/.exec(identifier);
    if (coordinate) {
        return { kind: Number(coordinate[1]), pubkey: coordinate[2], identifier: coordinate[3], relays: [] };
    }
    const { type, data } = nip19.decode(identifier);
    if (type === 'note' && typeof data === 'string' && HEX.test(data)) {
        return { id: data, relays: [] };
    }
    if (type === 'nevent' && data && HEX.test(data.id)) {
        return { id: data.id, pubkey: HEX.test(data.author || '') ? data.author : null, relays: data.relays || [] };
    }
    if (type === 'naddr' && data && HEX.test(data.pubkey)
        && Number.isSafeInteger(data.kind) && typeof data.identifier === 'string') {
        return { kind: data.kind, pubkey: data.pubkey, identifier: data.identifier, relays: data.relays || [] };
    }
    throw new Error('Invalid event identifier');
}

export function matchesTarget(event, target) {
    if (target.id) return event.id === target.id;
    if (target.relayList) return event.kind === RELAY_LIST_KIND && event.pubkey === target.pubkey;
    if (target.recentKinds) return Array.isArray(event.tags)
        && event.tags.every(tag => Array.isArray(tag) && tag.length > 0 && tag.every(value => typeof value === 'string'))
        && event.pubkey === target.pubkey && target.recentKinds.includes(event.kind)
        && Number.isSafeInteger(event.created_at) && event.created_at >= target.since
        && event.created_at <= Math.floor(Date.now() / 1000) + 60;
    return event.kind === target.kind && event.pubkey === target.pubkey
        && event.tags.find(tag => tag[0] === 'd')?.[1] === target.identifier;
}

function requestFilter(target) {
    if (target.id) return { ids: [target.id], limit: 1 };
    if (target.relayList) return { kinds: [RELAY_LIST_KIND], authors: [target.pubkey], limit: 1 };
    if (target.recentKinds) return { kinds: target.recentKinds, authors: [target.pubkey], since: target.since, limit: MAX_EVENTS };
    return { kinds: [target.kind], authors: [target.pubkey], '#d': [target.identifier], limit: MAX_EVENTS };
}

function isVerified(event) {
    try {
        return event && typeof event === 'object' && HEX.test(event.id)
            && getEventHash(event) === event.id && verifyEvent(event);
    } catch {
        return false;
    }
}

function relaySearch(relay, target, signal, budget) {
    return new Promise(resolve => {
        let socket, timer, finished = false, authPending = false, waitingForAuth = false;
        let authId = null, challenge = null, seen = 0, receivedBytes = 0, events = [];
        const subscription = 'browser-event';
        const filter = requestFilter(target);
        const sendRequest = () => socket.send(JSON.stringify(['REQ', subscription, filter]));
        const finish = status => {
            if (finished) return;
            finished = true;
            clearTimeout(timer);
            signal.removeEventListener('abort', aborted);
            try { socket?.close(); } catch (_) {}
            resolve({ status, events });
        };
        const aborted = () => finish('aborted');
        const startTimer = timeout => {
            clearTimeout(timer);
            timer = setTimeout(() => finish(authPending || waitingForAuth ? 'auth' : 'failed'), timeout);
        };
        const authenticate = async () => {
            if (finished || !waitingForAuth || challenge === null || authPending) return;
            if (budget.prompts >= 2) return finish('auth');
            budget.prompts++;
            authPending = true;
            const requestedChallenge = challenge;
            try {
                const signer = await getSigner();
                if (finished) return;
                const pubkey = await signer.getPublicKey();
                if (finished) return;
                if (!HEX.test(pubkey)) throw new Error('Invalid signer identity');
                const unsigned = {
                    kind: 22242, created_at: Math.floor(Date.now() / 1000), content: '',
                    tags: [['relay', relay], ['challenge', requestedChallenge]],
                };
                const signed = JSON.parse(JSON.stringify(await signer.signEvent(unsigned)));
                if (finished) return;
                if (challenge !== requestedChallenge) {
                    authPending = false;
                    return authenticate();
                }
                if (!isVerified(signed) || signed.pubkey !== pubkey || signed.kind !== 22242
                    || signed.created_at !== unsigned.created_at || signed.content !== ''
                    || JSON.stringify(signed.tags) !== JSON.stringify(unsigned.tags)) throw new Error('Invalid AUTH signature');
                authId = signed.id;
                socket.send(JSON.stringify(['AUTH', signed]));
            } catch {
                finish('auth');
            }
        };
        if (signal.aborted) return aborted();
        signal.addEventListener('abort', aborted, { once: true });
        startTimer(TIMEOUT_MS);
        try {
            socket = new WebSocket(relay);
        } catch {
            return finish('failed');
        }
        socket.onopen = () => {
            try { sendRequest(); } catch { finish('failed'); }
        };
        socket.onerror = () => finish('failed');
        socket.onclose = () => finish(authPending || waitingForAuth ? 'auth' : 'failed');
        socket.onmessage = async message => {
            if (finished || typeof message.data !== 'string' || message.data.length > 1048576) return;
            if (target.recentKinds && (receivedBytes += message.data.length) > 2000000) return finish('failed');
            let frame;
            try { frame = JSON.parse(message.data); } catch { return; }
            if (!Array.isArray(frame)) return;
            if (frame[0] === 'EVENT' && frame[1] === subscription) {
                if (++seen > MAX_EVENTS) return finish('failed');
                const event = frame[2];
                if (isVerified(event) && matchesTarget(event, target)) {
                    if (target.recentKinds) {
                        events.push(event);
                    } else {
                        const current = events[0];
                        if (!current || event.created_at > current.created_at
                            || (event.created_at === current.created_at && event.id < current.id)) events = [event];
                    }
                }
                if (target.id && events.length) finish('ok');
            } else if (frame[0] === 'EOSE' && frame[1] === subscription) {
                if (!authPending && !waitingForAuth) finish('ok');
            } else if (frame[0] === 'CLOSED' && frame[1] === subscription) {
                if (typeof frame[2] === 'string' && frame[2].startsWith('auth-required:')) {
                    if (!waitingForAuth) startTimer(AUTH_TIMEOUT_MS);
                    waitingForAuth = true;
                    authenticate();
                } else {
                    finish('failed');
                }
            } else if (frame[0] === 'AUTH' && typeof frame[1] === 'string' && frame[1].length <= 1024) {
                if (frame[1] !== challenge) {
                    challenge = frame[1];
                    if (authId) {
                        authId = null;
                        authPending = false;
                    }
                }
                authenticate();
            } else if (frame[0] === 'OK' && authId && frame[1] === authId) {
                if (frame[2] !== true) return finish('auth');
                authPending = false;
                if (waitingForAuth) {
                    waitingForAuth = false;
                    startTimer(TIMEOUT_MS);
                    try { sendRequest(); } catch { finish('failed'); }
                }
            }
        };
    });
}

async function searchRelays(target, relays, signal, budget) {
    const relayAbort = new AbortController();
    const abortRelays = () => relayAbort.abort();
    if (signal.aborted) abortRelays();
    else signal.addEventListener('abort', abortRelays, { once: true });
    let results;
    try {
        results = await Promise.all(relays.map(async relay => {
            const result = await relaySearch(relay, target, relayAbort.signal, budget);
            if (target.id && result.events.length) relayAbort.abort();
            return result;
        }));
    } finally {
        signal.removeEventListener('abort', abortRelays);
    }
    if (signal.aborted) return { status: 'aborted' };
    const events = results.flatMap(result => result.events);
    events.sort((a, b) => b.created_at - a.created_at || (a.id < b.id ? -1 : a.id > b.id ? 1 : 0));
    if (events.length) return target.recentKinds
        ? { status: 'found', events }
        : { status: 'found', event: events[0] };
    return missResult(results);
}

function missResult(results) {
    if (results.some(result => result.status === 'aborted')) return { status: 'aborted' };
    if (results.some(result => result.status === 'auth')) return { status: 'auth' };
    if (results.some(result => result.status === 'failed')) return { status: 'failed' };
    return { status: 'empty' };
}

function writeRelays(tags, tried) {
    const relays = new Set();
    for (const [name, url, marker] of tags) {
        if (name !== 'r' || (marker !== undefined && marker !== 'write')) continue;
        const relay = normalizeRelay(url);
        if (relay && !tried.includes(relay)) relays.add(relay);
        if (relays.size === MAX_RELAYS) break;
    }
    return [...relays];
}

async function authorWriteRelays(author, signal, budget) {
    let authorRelays = null;
    let discovery = null;
    if (author) {
        try {
            const response = await fetch('/api/events/author-relays/' + author, {
                credentials: 'same-origin', cache: 'no-store', signal, headers: { Accept: 'application/json' },
            });
            if (response.ok && !response.redirected) {
                const body = await response.json();
                if (Array.isArray(body.relays)) authorRelays = body.relays.map(normalizeRelay).filter(Boolean);
            }
        } catch (error) {
            if (signal.aborted) return { status: 'aborted', relays: [] };
        }
        if (authorRelays === null) {
            discovery = await searchRelays({ relayList: true, pubkey: author }, [PROFILE_RELAY], signal, budget);
            if (discovery.status === 'aborted') return { status: 'aborted', relays: [] };
            authorRelays = discovery.status === 'found' ? writeRelays(discovery.event.tags, []) : [];
        }
    }
    return { relays: authorRelays || [], discovery };
}

export async function fetchEvent(identifier, signal, authorPubkey = null) {
    const target = decodeTarget(identifier);
    const hints = Array.isArray(target.relays) ? target.relays.map(normalizeRelay).filter(Boolean) : [];
    const budget = { prompts: 0 };
    const author = HEX.test(authorPubkey || '') ? authorPubkey : target.pubkey;
    const resolved = await authorWriteRelays(author, signal, budget);
    if (resolved.status === 'aborted') return { status: 'aborted' };
    const { discovery } = resolved;
    const relays = [...new Set([...resolved.relays, ...hints])].slice(0, MAX_RELAYS);
    const result = await searchRelays(target, relays.length ? relays : FALLBACK_RELAYS, signal, budget);
    return result.status === 'empty' && discovery && discovery.status !== 'found'
        ? missResult([result, discovery]) : result;
}

/** Fetch at most 20 recent signed inventory events without prompting for AUTH. */
export async function fetchRecentCollections(author, signal, since) {
    if (!HEX.test(author) || !Number.isSafeInteger(since) || since < 0) throw new Error('Invalid collection request');
    const budget = { prompts: 2 };
    const resolved = await authorWriteRelays(author, signal, budget);
    if (resolved.status === 'aborted') return { status: 'aborted' };
    const target = { pubkey: author, since, recentKinds: [10003, 10015, 30003, 30004, 30005, 30006, 30015, 30040, 30042, 30045, 39089] };
    const result = await searchRelays(target, [...new Set(resolved.relays)].slice(0, MAX_RELAYS), signal, budget);
    if (result.status !== 'found') return result;
    const seen = new Set();
    const events = [];
    for (const event of result.events) {
        const d = event.kind >= 30000 ? event.tags.find(tag => tag[0] === 'd')?.[1] : '';
        if (typeof d !== 'string') continue;
        const key = `${event.kind}:${d}`;
        if (seen.has(key)) continue;
        seen.add(key);
        events.push(event);
        if (events.length === 20) break;
    }
    return events.length ? { status: 'found', events } : { status: 'empty' };
}
