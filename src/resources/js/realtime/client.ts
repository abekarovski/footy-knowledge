import Echo, { type ConnectionStatus } from 'laravel-echo';
import Pusher from 'pusher-js';

// The only file that imports laravel-echo and pusher-js. realtime/index.ts loads it with `import('./client')` when a
// signed-in page starts, so both libraries stay out of the entry (e2e/budget.spec.ts) and a guest never loads them.

export interface ClientOptions {
    /** The Reverb app key (public in the Pusher protocol; the page shell's reverb-key meta). */
    key: string;
    host: string;
    port: number;
    tls: boolean;
}

/** What realtime/index.ts needs of the connection, so it holds no Echo type. */
export interface RealtimeClient {
    /** Listens to `event` (as the server's broadcastAs() names it) on the private channel `channel` ("users.7"). Returns the unlisten function. */
    listen(channel: string, event: string, callback: (data: unknown) => void): () => void;
    /**
     * Calls `callback` every time the subscription to the private channel `channel` succeeds: the first join and each
     * re-join after a drop (Pusher subscribes again on its own). When the channel is already joined it is called once
     * at once. Returns the function that stops it.
     */
    onSubscribed(channel: string, callback: () => void): () => void;
    status(): ConnectionStatus;
    onStatus(callback: (status: ConnectionStatus) => void): () => void;
    socketId(): string | undefined;
    disconnect(): void;
}

export function createClient(options: ClientOptions): RealtimeClient {
    // The channel authorisation is Echo's default POST /broadcasting/auth with the session cookie (same origin).
    // withoutInterceptors keeps Echo off a global axios: the app's own instance is not global.
    const echo = new Echo({
        broadcaster: 'reverb',
        key: options.key,
        wsHost: options.host,
        wsPort: options.port,
        wssPort: options.port,
        forceTLS: options.tls,
        enabledTransports: ['ws', 'wss'],
        Pusher,
        withoutInterceptors: true,
    });

    return {
        listen(channel, event, callback) {
            const subscription = echo.private(channel);
            // A leading dot: the event name is the one broadcastAs() returns, without Echo's App.Events namespace.
            subscription.listen(`.${event}`, callback);
            return () => {
                subscription.stopListening(`.${event}`, callback);
            };
        },
        onSubscribed(channel, callback) {
            // The Pusher channel under Echo's: Echo's own subscribed() has no way to unbind.
            const pusherChannel = echo.private(channel).subscription;
            pusherChannel.bind('pusher:subscription_succeeded', callback);
            if (pusherChannel.subscribed) queueMicrotask(callback);
            return () => {
                pusherChannel.unbind('pusher:subscription_succeeded', callback);
            };
        },
        status: () => echo.connectionStatus(),
        onStatus: (callback) => echo.connector.onConnectionChange(callback),
        socketId: () => echo.socketId(),
        disconnect: () => echo.disconnect(),
    };
}
