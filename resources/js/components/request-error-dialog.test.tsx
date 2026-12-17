// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RequestErrorDialog } from './request-error-dialog';

const { handlers, visitMock } = vi.hoisted(() => ({
    handlers: {} as Record<string, (event: unknown) => void>,
    visitMock: vi.fn(),
}));

vi.mock('@inertiajs/react', () => ({
    router: {
        on: (name: string, handler: (event: unknown) => void) => {
            handlers[name] = handler;
            return () => delete handlers[name];
        },
        visit: visitMock,
    },
}));
vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: (key: string) => key }) }));
vi.mock('@ui5/webcomponents-fiori/dist/illustrations/UnableToLoad.js', () => ({}));
vi.mock('@ui5/webcomponents-icons/dist/refresh.js', () => ({}));
vi.mock('@ui5/webcomponents-react', async () => {
    const { useEffect, useRef } = await import('react');
    return {
        Bar: ({ endContent }: { endContent: ReactNode }) => <div>{endContent}</div>,
        Button: ({ children, onClick }: { children: ReactNode; onClick: () => void }) => <button onClick={onClick}>{children}</button>,
        // like the real one, fires close when `open` goes from true to false
        Dialog: ({ open, footer, onClose }: { open: boolean; footer: ReactNode; onClose: () => void }) => {
            const wasOpen = useRef(false);
            useEffect(() => {
                if (wasOpen.current && !open) onClose();
                wasOpen.current = open;
            });
            return open ? <div role="dialog">{footer}</div> : null;
        },
        IllustratedMessage: () => null,
    };
});

const url = 'http://localhost/products/1';
const makeVisit = (overrides = {}) => ({
    url: new URL(url),
    method: 'get',
    only: [],
    reset: [],
    headers: {},
    async: false,
    prefetch: false,
    completed: false,
    ...overrides,
});
const fire = (name: string, detail: object) => act(() => handlers[name]({ detail, preventDefault: () => {} }));
const failRequest = (config: object) => fire('exception', { exception: { config } });
const retryButton = () => screen.queryByText('messageBox.retry');

beforeEach(() => {
    visitMock.mockReset();
    render(<RequestErrorDialog />);
});
afterEach(cleanup);

describe('RequestErrorDialog', () => {
    it('sends the failed GET visit again, past the prefetch cache', () => {
        const onSuccess = vi.fn();
        const visit = makeVisit({ onSuccess });
        fire('start', { visit });
        failRequest({ url, method: 'get', headers: {} });
        fire('finish', { visit: Object.assign(visit, { completed: true }) });

        fireEvent.click(retryButton()!);

        expect(visitMock).toHaveBeenCalledTimes(1);
        expect(visitMock.mock.calls[0][0].href).toBe(url);
        expect(visitMock.mock.calls[0][1]).toMatchObject({ onSuccess, completed: false, headers: { 'X-Retry': '1' } });
        expect(screen.queryByRole('dialog')).toBeNull();
    });

    it('opens again when the retry fails at once', () => {
        visitMock.mockImplementation(() => handlers.exception({ detail: { exception: {} }, preventDefault: () => {} }));
        fire('start', { visit: makeVisit() });
        failRequest({ url, method: 'get' });
        fireEvent.click(retryButton()!);
        expect(screen.queryByRole('dialog')).not.toBeNull();
    });

    it('retries a click that was waiting for a failed prefetch', () => {
        fire('start', { visit: makeVisit({ prefetch: true }) });
        fire('before', { visit: makeVisit() });
        failRequest({ url, method: 'get' });
        fireEvent.click(retryButton()!);
        expect(visitMock).toHaveBeenCalledTimes(1);
    });

    it('retries every partial reload that failed', () => {
        for (const prop of ['a', 'b']) fire('start', { visit: makeVisit({ only: [prop], async: true }) });
        for (const prop of ['a', 'b']) failRequest({ url, method: 'get', headers: { 'X-Inertia-Partial-Data': prop } });
        fireEvent.click(retryButton()!);
        expect(visitMock.mock.calls.map(([, options]) => options.only)).toEqual([['a'], ['b']]);
    });

    it('does not retry when closed', () => {
        fire('start', { visit: makeVisit() });
        failRequest({ url, method: 'get' });
        fireEvent.click(screen.getByText('requestError.close'));
        expect(visitMock).not.toHaveBeenCalled();
    });

    it('offers no retry for a failed save', () => {
        fire('start', { visit: makeVisit({ method: 'post' }) });
        failRequest({ url, method: 'post' });
        expect(screen.queryByRole('dialog')).not.toBeNull();
        expect(retryButton()).toBeNull();
    });
});
