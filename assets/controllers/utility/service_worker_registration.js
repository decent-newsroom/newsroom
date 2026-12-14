// Turbo reconnects and chat push must use the same origin-wide registration.
let registrationPromise;

export function registerServiceWorker() {
  registrationPromise ??= navigator.serviceWorker.register('/service-worker.js').catch(error => {
    registrationPromise = undefined;
    throw error;
  });
  return registrationPromise;
}
