// @vitest-environment jsdom
import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { usePermissionsWatcher } from './use-permissions-watcher';

const { channelMock, echoPrivateMock, echoLeaveMock, reloadMock, routerOnMock, offNavigateMock, usePageMock } = vi.hoisted(() => {
    const channelMock = { listen: vi.fn() };
    const offNavigateMock = vi.fn();
    return {
        channelMock,
        echoPrivateMock: vi.fn(() => channelMock),
        echoLeaveMock: vi.fn(),
        reloadMock: vi.fn(),
        offNavigateMock,
        routerOnMock: vi.fn(() => offNavigateMock),
        usePageMock: vi.fn(),
    };
});

vi.mock('@/echo', () => ({
    default: { private: echoPrivateMock, leave: echoLeaveMock },
}));

vi.mock('@inertiajs/react', () => ({
    router: { reload: reloadMock, on: routerOnMock },
    usePage: usePageMock,
}));

function mockUser(id: number | undefined) {
    usePageMock.mockReturnValue({ props: { auth: id ? { user: { id } } : {} } });
}

beforeEach(() => {
    echoPrivateMock.mockClear();
    echoLeaveMock.mockClear();
    channelMock.listen.mockClear();
    reloadMock.mockClear();
    routerOnMock.mockClear();
    offNavigateMock.mockClear();
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('usePermissionsWatcher', () => {
    it('does nothing when there is no signed-in user', () => {
        mockUser(undefined);
        renderHook(() => usePermissionsWatcher());

        expect(echoPrivateMock).not.toHaveBeenCalled();
    });

    it("subscribes to this user's private channel and listens for .permissions.changed", () => {
        mockUser(42);
        renderHook(() => usePermissionsWatcher());

        expect(echoPrivateMock).toHaveBeenCalledWith('user.42');
        expect(channelMock.listen).toHaveBeenCalledWith('.permissions.changed', expect.any(Function));
    });

    it('leaves the channel on unmount', () => {
        mockUser(42);
        const { unmount } = renderHook(() => usePermissionsWatcher());

        unmount();

        expect(echoLeaveMock).toHaveBeenCalledWith('user.42');
        expect(offNavigateMock).toHaveBeenCalled();
    });

    it('on receipt: shows the refresh notice and dispatches app:permissions-changed — never reloads or signs out by itself', () => {
        mockUser(42);
        const dispatchSpy = vi.spyOn(window, 'dispatchEvent');
        const { result } = renderHook(() => usePermissionsWatcher());

        expect(result.current[0]).toBe(false);

        const handler = channelMock.listen.mock.calls[0][1];
        act(() => handler());

        expect(result.current[0]).toBe(true);
        expect(dispatchSpy).toHaveBeenCalledWith(expect.objectContaining({ type: 'app:permissions-changed' }));

        act(() => vi.advanceTimersByTime(60_000));

        expect(reloadMock).not.toHaveBeenCalled();
        expect(result.current[0]).toBe(true);
    });

    it('the notice can be dismissed, and goes away on the next page visit', () => {
        mockUser(42);
        const { result } = renderHook(() => usePermissionsWatcher());
        const handler = channelMock.listen.mock.calls[0][1];

        act(() => handler());
        act(() => result.current[1]());
        expect(result.current[0]).toBe(false);

        act(() => handler());
        expect(result.current[0]).toBe(true);
        const [event, onFinish] = routerOnMock.mock.calls[0] as unknown as [string, (e: unknown) => void];
        expect(event).toBe('finish');
        const finish = (visit: Record<string, unknown>) =>
            act(() => onFinish({ detail: { visit: { completed: true, only: [], prefetch: false, ...visit } } }));

        // a polling partial reload, a prefetch or a failed visit doesn't bring the new permissions
        finish({ only: ['jobs'] });
        finish({ prefetch: true });
        finish({ completed: false });
        expect(result.current[0]).toBe(true);

        finish({});
        expect(result.current[0]).toBe(false);
    });
});
