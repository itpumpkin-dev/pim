import { describe, expect, it } from 'vitest';
import { youtubeEmbedUrl, youtubeVideoId } from './youtube';

describe('youtubeVideoId', () => {
    it.each([
        ['https://youtu.be/LXX5tdILx7Q?si=f7974wUKMxY25XGu', 'LXX5tdILx7Q'],
        ['https://www.youtube.com/watch?v=uZVqdkxYu9k&t=10s', 'uZVqdkxYu9k'],
        ['https://m.youtube.com/watch?v=uZVqdkxYu9k', 'uZVqdkxYu9k'],
        ['https://www.youtube.com/embed/uZVqdkxYu9k', 'uZVqdkxYu9k'],
        ['https://youtube.com/shorts/uZVqdkxYu9k?feature=share', 'uZVqdkxYu9k'],
        ['  https://youtu.be/LXX5tdILx7Q  ', 'LXX5tdILx7Q'],
    ])('reads %s', (url, id) => {
        expect(youtubeVideoId(url)).toBe(id);
    });

    it.each([['/storage/50259.mp4'], ['https://vimeo.com/123'], ['https://www.youtube.com/channel/abc'], ['not a url'], [''], [null]])(
        'rejects %s',
        (url) => {
            expect(youtubeVideoId(url)).toBeNull();
        },
    );
});

describe('youtubeEmbedUrl', () => {
    it('builds a privacy-enhanced embed URL', () => {
        expect(youtubeEmbedUrl('https://youtu.be/LXX5tdILx7Q?si=x')).toBe('https://www.youtube-nocookie.com/embed/LXX5tdILx7Q?rel=0');
    });

    it('autoplays muted and loops the single video', () => {
        const url = new URL(youtubeEmbedUrl('https://youtu.be/LXX5tdILx7Q', { autoplay: true, loop: true })!);
        expect(Object.fromEntries(url.searchParams)).toEqual({
            rel: '0',
            autoplay: '1',
            mute: '1',
            playsinline: '1',
            loop: '1',
            playlist: 'LXX5tdILx7Q',
        });
    });
});
