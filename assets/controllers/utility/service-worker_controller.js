import { Controller } from '@hotwired/stimulus';
import { registerServiceWorker } from './service_worker_registration.js';

export default class extends Controller {
  static targets = ['status'];

  connect() {
    if (!('serviceWorker' in navigator)) {
      this.updateStatus('Service Worker not supported');
      return;
    }

    this.listeners = new AbortController();
    const options = { signal: this.listeners.signal };
    if (this.hasStatusTarget) {
      navigator.serviceWorker.addEventListener('message', (event) => {
        if (event.data?.type === 'CACHE_UPDATED') this.updateStatus('Cache updated successfully');
        if (event.data?.type === 'CACHE_ERROR') this.updateStatus('Cache update failed');
      }, options);
      navigator.serviceWorker.addEventListener('controllerchange', () => this.displayCacheInfoAction(), options);
    }
    if (document.readyState === 'complete') {
      this.register();
    } else {
      window.addEventListener('load', () => this.register(), { ...options, once: true });
    }
  }

  disconnect() {
    this.listeners?.abort();
  }

  async register() {
    try {
      await registerServiceWorker();
      if (this.hasStatusTarget && this.element.isConnected) this.displayCacheInfoAction();
    } catch (error) {
      this.updateStatus('Service Worker registration failed');
      console.warn('Service worker registration failed', error);
    }
  }

  updateStatus(message) {
    if (this.hasStatusTarget) this.statusTarget.textContent = message;
  }

  displayCacheInfoAction() {
    const worker = navigator.serviceWorker?.controller;
    if (!worker) {
      this.updateStatus('Service Worker registered successfully');
      return;
    }
    const channel = new MessageChannel();
    channel.port1.onmessage = ({ data }) => {
      channel.port1.close();
      if (data.type === 'CACHE_STATUS') {
        const counts = Object.entries(data.status).map(([name, count]) => `${name}: ${count} items`);
        this.updateStatus(counts.join('\n'));
      }
    };
    worker.postMessage({ type: 'GET_CACHE_STATUS' }, [channel.port2]);
  }

  preloadCriticalAssetsAction() {
    navigator.serviceWorker?.controller?.postMessage({ type: 'PRELOAD_CORE_ASSETS' });
  }

  refreshCacheAction() {
    navigator.serviceWorker?.controller?.postMessage({ type: 'REFRESH_ASSET_CACHE' });
  }

  async clearAssetsCacheAction() {
    try {
      await caches.delete('newsroom-assets-v3');
      this.updateStatus('Assets cache cleared');
    } catch {
      this.updateStatus('Failed to clear assets cache');
    }
  }
}
