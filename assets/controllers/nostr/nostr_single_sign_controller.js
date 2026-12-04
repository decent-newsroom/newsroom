import { Controller } from '@hotwired/stimulus';
import { getSigner, getRemoteSignerSession, resendPendingRelayAuthChallenges } from './signer_manager.js';

export default class extends Controller {
  static targets = ['status', 'publishButton', 'computedPreview'];
  static values = {
    event: String,
    publishUrl: String,
    redirectUrl: String  // Optional: redirect URL after successful publish
  };

  // Make targets optional for event-driven usage
  get hasStatusTarget() {
    return this.targets.has('status');
  }
  get hasPublishButtonTarget() {
    return this.targets.has('publishButton');
  }
  get hasComputedPreviewTarget() {
    return this.targets.has('computedPreview');
  }

  async connect() {
    try {
      await this.preparePreview();
    } catch (_) {}
    // Listen for nostr:sign event for editor handoff
    this.handleSignEvent = this.handleSignEvent.bind(this);
    (this.element.closest('.editor-layout') || document).addEventListener('nostr:sign', this.handleSignEvent);
  }

  eventValueChanged() {
    this.preparePreview();
  }

  disconnect() {
    (this.element.closest('.editor-layout') || document).removeEventListener('nostr:sign', this.handleSignEvent);
  }

  handleSignEvent(e) {
    const { nostrEvent, formData, requestFields } = e.detail || {};
    this.signAndPublishEvent(nostrEvent, requestFields, formData)
      .catch((error) => {
        console.error('[nostr_single_sign] Event handoff failed:', error);
        this.showError(error.message || 'Publish failed');
      });
  }

  async signAndPublishEvent(nostrEvent, requestFields = {}, formData = undefined) {
    if (!nostrEvent || typeof nostrEvent !== 'object' || Array.isArray(nostrEvent)) {
      this.showError('Invalid event for signing.');
      return false;
    }

    try {
      const serializedEvent = JSON.stringify(nostrEvent);
      const eventSkeleton = JSON.parse(serializedEvent);
      this.eventValue = serializedEvent;

      this.showStatus('Event received for signing. Ready to sign and publish.');

      return this.signAndPublish(new Event('submit'), requestFields, formData, eventSkeleton);
    } catch (error) {
      console.error('[nostr_single_sign] Failed to serialize event:', error);
      this.showError('Invalid event for signing.');
      return false;
    }
  }

  preparePreview() {
    try {
      const skeleton = JSON.parse(this.eventValue || '{}');
      // Use placeholder for preview - actual pubkey obtained during signing
      const pubkey = '<pubkey>';

      const preview = JSON.parse(JSON.stringify(skeleton));
      preview.pubkey = pubkey;
      // Update content from textarea if present
      const textarea = this.element.querySelector('textarea');
      if (textarea) {
        preview.content = textarea.value;
      }
      if (this.hasComputedPreviewTarget) {
        this.computedPreviewTarget.textContent = JSON.stringify(preview, null, 2);
      }
    } catch (_) {}
  }

  async signAndPublish(event, requestFields = undefined, formData = undefined, eventSkeleton = undefined) {
    event.preventDefault();
    console.log('[nostr_single_sign] Sign and publish triggered');

    let skeleton;
    try {
      skeleton = eventSkeleton || JSON.parse(this.eventValue || '{}');
    } catch (error) {
      console.error('[nostr_single_sign] Failed to parse event:', error);
      this.showError('Invalid event for signing.');
      return false;
    }

    const session = getRemoteSignerSession();
    console.log('[nostr_single_sign] Remote signer session:', session);

    let signer;
    try {
      this.showStatus('Connecting to signer...');
      console.log('[nostr_single_sign] Calling getSigner()...');

      // getSigner() handles caching and reuses existing connection if available
      signer = await getSigner();
      console.log('[nostr_single_sign] Signer obtained successfully');

      // Verify connection works
      const testPubkey = await signer.getPublicKey();
      console.log('[nostr_single_sign] Signer verified, pubkey:', testPubkey);

    } catch (e) {
      console.error('[nostr_single_sign] Failed to get signer:', e);
      const session = getRemoteSignerSession();
      if (session && e.message.includes('unavailable')) {
        this.showError('Amber connection lost. Please use a Nostr browser extension (like nos2x or Alby) to sign, or reconnect Amber from the login page.');
      } else {
        this.showError(`No Nostr signer available: ${e.message}. Please connect Amber or install a Nostr signer extension.`);
      }
      return false;
    }

    if (!this.publishUrlValue) {
      console.error('[nostr_single_sign] Missing config', { publishUrl: this.publishUrlValue});
      this.showError('Missing config');
      return false;
    }

    if (this.hasPublishButtonTarget) {
      this.publishButtonTarget.disabled = true;
    }
    try {
      this.showStatus('Preparing event...');
      const pubkey = await signer.getPublicKey();
      console.log('[nostr_single_sign] Public key obtained:', pubkey);

      // Update content from textarea if present
      const textarea = this.element.querySelector('textarea');
      if (textarea) {
        skeleton.content = textarea.value;
      }
      this.ensureCreatedAt(skeleton);
      this.ensureContent(skeleton);
      skeleton.pubkey = pubkey;

      this.showStatus('Sending event to signer for signature...');
      console.log('[nostr_single_sign] Signing event:', skeleton);
      const signed = await signer.signEvent(skeleton);
      console.log('[nostr_single_sign] Event signed successfully:', signed);

      this.showStatus('Publishing…');
      const result = await this.publishSigned(signed, requestFields, formData);
      console.log('[nostr_single_sign] Publish request completed');

      const savedWithUnverifiedDelivery = result.localCommit && result.relayConfirmationUnverified;
      if (savedWithUnverifiedDelivery) {
        this.showSuccess(result.message);
      } else if (result.isDraft) {
        this.showSuccess('Draft saved successfully!');
      } else {
        this.showSuccess(result.message || 'Published successfully! Redirecting...');
      }

      const fallbackUrl = savedWithUnverifiedDelivery ? null : this.redirectUrlValue || '/reading-list';
      const redirectUrl = result.redirectUrl || fallbackUrl;
      if (!result.isDraft && redirectUrl) {
        setTimeout(() => {
          window.location.href = redirectUrl;
        }, 1500);
      }

      return true;
    } catch (e) {
      console.error('[nostr_single_sign] Error during sign/publish:', e);
      this.showError(e.message || 'Publish failed');
      return false;
    } finally {
      if (this.hasPublishButtonTarget) {
        this.publishButtonTarget.disabled = false;
      }
    }
  }

  async publishSigned(signedEvent, requestFields = undefined, formData = undefined) {
    // Include explicitly supplied top-level fields without changing legacy formData handoffs.
    const body = { event: signedEvent };

    if (requestFields && typeof requestFields === 'object' && !Array.isArray(requestFields)) {
      Object.assign(body, requestFields);
    }
    if (formData) {
      body.formData = formData;
    }

    const res = await fetch(this.publishUrlValue, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify(body)
    });
    if (!res.ok) {
      const data = await res.json().catch(() => ({}));
      throw new Error(data.error || `HTTP ${res.status}`);
    }

    const result = await res.json();

    if (this.hasPendingAuthRelayResults(result.relayResults)) {
      this.replayPendingAuthChallenges();
    }

    // Display relay results if available
    if (result.relayResults && !result.relayConfirmationUnverified) {
      this.displayRelayResults(result.relayResults);
    }

    return result;
  }

  ensureCreatedAt(evt) {
    if (!evt.created_at) evt.created_at = Math.floor(Date.now() / 1000);
  }
  ensureContent(evt) {
    if (typeof evt.content !== 'string') evt.content = '';
  }

  hasPendingAuthRelayResults(relayResults) {
    return Array.isArray(relayResults) && relayResults.some((result) => result?.type === 'auth');
  }

  replayPendingAuthChallenges() {
    resendPendingRelayAuthChallenges()
      .then((data) => {
        console.debug('[nostr_single_sign] Replayed pending relay AUTH challenges', data);
      })
      .catch((error) => {
        console.warn('[nostr_single_sign] Failed to replay pending relay AUTH challenges', error);
      });
  }

  displayRelayResults(relayResults) {
    console.log('[nostr_single_sign] Relay results:', relayResults);

    // Handle error case
    if (relayResults.error) {
      window.showToast(`Relay error: ${relayResults.error}`, 'warning', 6000);
      return;
    }

    // Parse relay results from backend
    if (!Array.isArray(relayResults) || relayResults.length === 0) {
      window.showToast('Published to relays (status unknown)', 'info', 4000);
      return;
    }

    // Count successes, failures, and unknowns
    let successCount = 0;
    let failureCount = 0;
    let unknownCount = 0;
    const failedRelays = [];
    const unknownRelays = [];

    relayResults.forEach((result) => {
      const relayUrl = result.relay || 'Unknown relay';

      if (result.success) {
        successCount++;
      } else if (result.type === 'auth') {
        // AUTH responses are unknown status - not confirmed but not failed
        unknownCount++;
        unknownRelays.push(relayUrl);
      } else {
        // Other non-success responses are failures
        failureCount++;
        failedRelays.push(relayUrl);
      }
    });

    // Show summary toast
    if (successCount > 0 && failureCount === 0 && unknownCount === 0) {
      // Perfect success
      window.showToast(`✓ Published to ${successCount} relay${successCount > 1 ? 's' : ''}`, 'success', 5000);
    } else if (successCount > 0 && unknownCount > 0 && failureCount === 0) {
      // Success with some unknowns
      window.showToast(`✓ Published to ${successCount} relay${successCount > 1 ? 's' : ''}, ${unknownCount} unknown`, 'success', 6000);
      // Show details about unknowns
      if (unknownRelays.length > 0) {
        setTimeout(() => {
          window.showToast(`Unknown status: ${unknownRelays.join(', ')}`, 'info', 8000);
        }, 500);
      }
    } else if (successCount > 0 && failureCount > 0) {
      // Mixed success and failure
      const statusParts = [`${successCount} success`];
      if (unknownCount > 0) statusParts.push(`${unknownCount} unknown`);
      statusParts.push(`${failureCount} failed`);

      window.showToast(`Published: ${statusParts.join(', ')}`, 'warning', 6000);
      // Show details about failures
      setTimeout(() => {
        if (failedRelays.length > 0) {
          window.showToast(`Failed: ${failedRelays.join(', ')}`, 'danger', 8000);
        }
        if (unknownRelays.length > 0) {
          setTimeout(() => {
            window.showToast(`Unknown: ${unknownRelays.join(', ')}`, 'info', 8000);
          }, 500);
        }
      }, 500);
    } else if (failureCount > 0 || unknownCount > 0) {
      // No successes
      window.showToast(`✗ Publishing uncertain (${unknownCount} unknown, ${failureCount} failed)`, 'warning', 8000);
    }
  }

  showStatus(message) {
    // Use toast system if available, otherwise fallback to status target
    if (typeof window.showToast === 'function') {
      window.showToast(message, 'info');
    } else if (this.hasStatusTarget) {
      this.statusTarget.innerHTML = `<div class="alert alert-info">${message}</div>`;
    }
  }
  showSuccess(message) {
    if (typeof window.showToast === 'function') {
      window.showToast(message, 'success');
    } else if (this.hasStatusTarget) {
      this.statusTarget.innerHTML = `<div class="alert alert-success">${message}</div>`;
    }
  }
  showError(message) {
    if (typeof window.showToast === 'function') {
      window.showToast(message, 'danger');
    } else if (this.hasStatusTarget) {
      this.statusTarget.innerHTML = `<div class="alert alert-danger">${message}</div>`;
    }
  }
}
