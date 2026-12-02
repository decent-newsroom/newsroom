import { Controller } from '@hotwired/stimulus';

/**
 * Queues missing publication chapters for async relay fetch and listens for
 * Mercure updates from FetchEventFromRelaysHandler.
 *
 * stimulusFetch: 'lazy'
 */
export default class extends Controller {
    static values = {
        coordinate: String,
        mag: String,
        relayHints: { type: Array, default: [] },
        topic: String,
        reloadUrl: String,
        frameId: String,
        token: String,
        errorMessage: String,
        timeoutMessage: String,
        fetchingMessage: String,
        timeout: { type: Number, default: 30000 },
    };

    static targets = ['button', 'spinner', 'notFound', 'error', 'slowNotice', 'statusHeading', 'statusDetail'];

    disconnect() {
        this._fetchStarted = false;
        this._closeEventSource();
        this._clearTimers();
    }

    async fetch(event) {
        event?.preventDefault();
        if (this._fetchStarted) return;

        this._fetchStarted = true;
        if (this.hasButtonTarget) {
            this._originalButtonHtml ??= this.buttonTarget.innerHTML;
            this.buttonTarget.disabled = true;
        }

        try {
            const payload = {
                coordinate: this.coordinateValue,
                mag: this.hasMagValue ? this.magValue : null,
            };

            if (this.relayHintsValue.length > 0) {
                payload.relayHints = this.relayHintsValue;
            }

            const response = await window.fetch('/api/fetch-chapter', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': this.tokenValue,
                },
                body: JSON.stringify(payload),
            });

            const data = await response.json();
            if (!this._fetchStarted) return;
            if (response.ok && data.status === 'ready') {
                this._reloadTarget();
                return;
            }
            if (!response.ok || !data.queued) {
                this._showError(data.error || 'Chapter fetch could not be queued.');
                return;
            }

            const topic = data.lookupTopic || (data.lookupKey ? `/event-fetch/${data.lookupKey}` : null);
            if (!topic) {
                this._showError('Chapter fetch queued, but no update topic was returned.');
                return;
            }

            this._setLoading();
            this._subscribe(topic);
            this._pollStatus();
        } catch (error) {
            console.error('[chapter-fetch] Queueing failed', error);
            this._showError('An error occurred while queueing the chapter fetch.');
        }
    }

    _subscribe(topic) {
        if (this.es) return;

        const hubUrl = window.MercureHubUrl
            || document.querySelector('meta[name="mercure-hub"]')?.content;

        if (!hubUrl) {
            console.warn('[chapter-fetch] No Mercure hub URL — will use timeout fallback');
            this._startTimers();
            return;
        }

        const url = new URL(hubUrl);
        url.searchParams.append('topic', topic);

        this.es = new EventSource(url.toString());
        this.es.onmessage = (message) => this._onMessage(message);
        this.es.onerror = () => {
            if (this.es?.readyState === EventSource.CLOSED) {
                console.warn('[chapter-fetch] SSE connection closed');
            }
        };

        this._startTimers();
    }

    _onMessage(message) {
        let data;
        try { data = JSON.parse(message.data); } catch { data = {}; }

        if (data.status === 'found') {
            this._closeEventSource();
            this._clearTimers();
            this._reloadTarget();
            return;
        }

        if (data.status === 'not_found') {
            this._showNotFound();
            return;
        }

        if (data.status === 'error') {
            this._showError('The chapter was found, but could not be stored for rendering.');
        }
    }

    _reloadTarget() {
        // Keep the existing home-feed refresh contract used by the generic
        // placeholder. A parent tab controller can prevent the fallback
        // reload and refresh only its active Turbo frame.
        const refreshEvent = new CustomEvent('card-placeholder:fetched', {
            bubbles: true,
            cancelable: true,
        });

        if (!this.element.dispatchEvent(refreshEvent)) {
            return;
        }

        const reloadUrl = this.hasReloadUrlValue && this.reloadUrlValue
            ? this.reloadUrlValue
            : null;

        if (this.hasFrameIdValue && this.frameIdValue) {
            const frame = document.getElementById(this.frameIdValue);
            if (frame) {
                if (reloadUrl) {
                    frame.setAttribute('src', this._cacheBust(reloadUrl));
                }
                if (typeof frame.reload === 'function') {
                    frame.reload();
                }
                return;
            }
        }

        if (reloadUrl && window.Turbo?.visit) {
            window.Turbo.visit(reloadUrl, { action: 'replace' });
        } else if (reloadUrl) {
            window.location.href = reloadUrl;
        } else {
            window.location.reload();
        }
    }

    _cacheBust(url) {
        const resolved = new URL(url, window.location.origin);
        resolved.searchParams.set('_', Date.now().toString());
        return resolved.pathname + resolved.search + resolved.hash;
    }

    _setLoading() {
        if (this.hasButtonTarget) {
            this._originalButtonHtml ??= this.buttonTarget.innerHTML;
            this.buttonTarget.disabled = true;
            this.buttonTarget.textContent = this.fetchingMessageValue;
        }
        if (this.hasSpinnerTarget) this.spinnerTarget.hidden = false;
        if (this.hasNotFoundTarget) this.notFoundTarget.hidden = true;
        if (this.hasErrorTarget) this.errorTarget.hidden = true;
        if (this.hasSlowNoticeTarget) this.slowNoticeTarget.hidden = true;
    }

    _showNotFound() {
        this._fetchStarted = false;
        this._closeEventSource();
        this._clearTimers();
        if (this.hasSpinnerTarget) this.spinnerTarget.hidden = true;
        if (this.hasButtonTarget) {
            this.buttonTarget.disabled = false;
            this.buttonTarget.innerHTML = this._originalButtonHtml;
        }
        if (this.hasErrorTarget) this.errorTarget.hidden = true;
        if (this.hasNotFoundTarget) this.notFoundTarget.hidden = false;
    }

    _showError(message) {
        this._closeEventSource();
        this._clearTimers();
        if (this.hasSpinnerTarget) this.spinnerTarget.hidden = true;
        if (this.hasButtonTarget) {
            this.buttonTarget.disabled = false;
            this.buttonTarget.innerHTML = this._originalButtonHtml || 'Fetch Chapter';
        }
        this._fetchStarted = false;
        if (this.hasNotFoundTarget) this.notFoundTarget.hidden = true;
        if (this.hasErrorTarget) {
            this.errorTarget.textContent = this.errorMessageValue;
            this.errorTarget.hidden = false;
        }
    }

    _showSlowNotice() {
        if (this.hasSlowNoticeTarget) this.slowNoticeTarget.hidden = false;
    }

    _onTimeout() {
        this._fetchStarted = false;
        this._closeEventSource();
        this._clearTimers();
        if (this.hasSpinnerTarget) this.spinnerTarget.hidden = true;
        if (this.hasSlowNoticeTarget) {
            this.slowNoticeTarget.textContent = this.timeoutMessageValue;
            this.slowNoticeTarget.hidden = false;
        }
        if (this.hasButtonTarget) {
            this.buttonTarget.disabled = false;
            this.buttonTarget.innerHTML = this._originalButtonHtml;
        }
    }

    async _pollStatus() {
        try {
            const url = new URL('/api/fetch-chapter/status', window.location.origin);
            url.searchParams.set('coordinate', this.coordinateValue);
            const response = await window.fetch(url);
            const data = await response.json();
            if (!this._fetchStarted) return;
            if (response.ok && data.status === 'ready') {
                this._clearTimers();
                this._closeEventSource();
                this._reloadTarget();
                return;
            }
        } catch {
            // A missed status read does not start another relay request.
        }
        if (this._fetchStarted) {
            this._pollId = window.setTimeout(() => this._pollStatus(), 3000);
        }
    }

    _startTimers() {
        this._clearTimers();
        this._timeoutId = window.setTimeout(() => this._onTimeout(), this.timeoutValue);
        this._slowNoticeId = window.setTimeout(() => this._showSlowNotice(), 6000);
    }

    _clearTimers() {
        if (this._timeoutId) {
            window.clearTimeout(this._timeoutId);
            this._timeoutId = null;
        }
        if (this._slowNoticeId) {
            window.clearTimeout(this._slowNoticeId);
            this._slowNoticeId = null;
        }
        if (this._pollId) {
            window.clearTimeout(this._pollId);
            this._pollId = null;
        }
    }

    _closeEventSource() {
        try { this.es?.close(); } catch {}
        this.es = null;
    }
}
