/**
 * Hide focus rings after mouse/touch, keep them for keyboard users.
 *
 * UI5 web components draw their focus outline (--sapContent_FocusColor) on
 * any focus, including the one a mouse click gives — e.g. a dark ring around
 * the side-nav item you just clicked. While the last input was a pointer,
 * <html> gets `using-pointer` and app.css makes the focus colours
 * transparent; the first navigation key (Tab / arrows / Home / End / PageUp/Down)
 * drops the class so keyboard focus is visible again.
 */
const NAV_KEYS = new Set(['Tab', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown', 'F6']);

export function initFocusModality() {
    const root = document.documentElement;
    document.addEventListener('pointerdown', () => root.classList.add('using-pointer'), true);
    document.addEventListener(
        'keydown',
        (event) => {
            if (NAV_KEYS.has(event.key)) root.classList.remove('using-pointer');
        },
        true,
    );
}
