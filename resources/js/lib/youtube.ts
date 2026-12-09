/**
 * The YouTube video id in a link — youtu.be/ID, youtube.com/watch?v=ID,
 * /embed/ID, /shorts/ID, /live/ID (www., m. and music. hosts too). null when
 * the link is not a YouTube video.
 */
export function youtubeVideoId(url: string | null | undefined): string | null {
    if (!url) return null;
    let parsed: URL;
    try {
        parsed = new URL(url.trim());
    } catch {
        return null;
    }
    const host = parsed.hostname.replace(/^(www|m|music)\./, '');
    const valid = (id: string | null | undefined) => (id && /^[\w-]{11}$/.test(id) ? id : null);

    if (host === 'youtu.be') return valid(parsed.pathname.split('/')[1]);
    if (host !== 'youtube.com' && host !== 'youtube-nocookie.com') return null;
    if (parsed.pathname === '/watch') return valid(parsed.searchParams.get('v'));

    const [, kind, id] = parsed.pathname.split('/');
    return ['embed', 'shorts', 'live', 'v'].includes(kind) ? valid(id) : null;
}

/**
 * Embeddable player URL for a YouTube link (privacy-enhanced domain), or null.
 * `autoplay` starts it muted (browsers only allow muted autoplay); `loop` replays
 * it forever (YouTube loops a single video only when it is also its own playlist).
 */
export function youtubeEmbedUrl(url: string | null | undefined, options: { autoplay?: boolean; loop?: boolean } = {}): string | null {
    const id = youtubeVideoId(url);
    if (!id) return null;

    const params = new URLSearchParams({ rel: '0' });
    if (options.autoplay) {
        params.set('autoplay', '1');
        params.set('mute', '1');
        params.set('playsinline', '1');
    }
    if (options.loop) {
        params.set('loop', '1');
        params.set('playlist', id);
    }
    return `https://www.youtube-nocookie.com/embed/${id}?${params.toString()}`;
}
