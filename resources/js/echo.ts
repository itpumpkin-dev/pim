// The realtime client (laravel-echo + pusher-js, ~160 KB) is loaded in the background the first time
// something subscribes, instead of being part of the app's first download. This facade keeps the
// small API the app uses — private(name).listen(), channel(name).listen(), leave(name) — and
// forwards to the real client (echo-client.ts) once it has arrived.
type Client = (typeof import('./echo-client'))['default'];
type Listener = Parameters<ReturnType<Client['channel']>['listen']>[1];

let clientPromise: Promise<Client> | null = null;
const client = () => (clientPromise ??= import('./echo-client').then((m) => m.default));

// leave(name) before the client arrived cancels the subscriptions still waiting for it
const generation = new Map<string, number>();

function lazyChannel(kind: 'private' | 'channel', name: string) {
    const gen = generation.get(name) ?? 0;
    const channel = {
        listen(event: string, callback: Listener) {
            client()
                .then((c) => {
                    if ((generation.get(name) ?? 0) === gen) c[kind](name).listen(event, callback);
                })
                .catch(() => {
                    // realtime is best-effort: no live updates until the next page load
                });
            return channel;
        },
    };
    return channel;
}

const echo = {
    private: (name: string) => lazyChannel('private', name),
    channel: (name: string) => lazyChannel('channel', name),
    leave(name: string) {
        generation.set(name, (generation.get(name) ?? 0) + 1);
        clientPromise?.then((c) => c.leave(name)).catch(() => {});
    },
};

export default echo;
