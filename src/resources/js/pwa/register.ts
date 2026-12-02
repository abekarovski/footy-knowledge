// Registers the service worker (public/build/sw.js from the footy:service-worker plugin in vite.config.ts) for the whole
// site. Loaded only through a dynamic import from app.ts once the page has loaded, so it stays out of the entry
// (e2e/budget.spec.ts). The app works the same without the worker: a failure is ignored, and so is a register() that
// resolves without a registration (Playwright's serviceWorkers: 'block').
export async function registerServiceWorker(): Promise<void> {
    try {
        await navigator.serviceWorker.register('/build/sw.js', { scope: '/', updateViaCache: 'none' });
    } catch {
        // No worker: a navigation without network shows the browser's own error page.
    }
}
