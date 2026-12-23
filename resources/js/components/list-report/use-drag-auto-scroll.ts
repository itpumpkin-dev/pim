import { useEffect, type RefObject } from 'react';

/** how close to the table's left / right edge (px) the pointer starts scrolling it */
const EDGE = 80;
/** the most it scrolls per frame (px), right at the edge */
const MAX_STEP = 24;

/**
 * Auto-scroll on drag for the grid table (AnalyticalTable): while a column header is dragged to
 * reorder it, the table scrolls sideways as the pointer nears its left or right edge — faster the
 * closer it gets — so a column can be dropped anywhere, not only where the table shows now. The
 * columns' drag is the browser's own (HTML drag and drop), which scrolls only the page, never a
 * box inside it.
 *
 * @param areaRef  the element the table is in
 * @param enabled  only for the grid table type
 */
export function useDragAutoScroll(areaRef: RefObject<HTMLElement | null>, enabled: boolean): void {
    useEffect(() => {
        const area = areaRef.current;
        if (!enabled || !area) return;

        let scroller: HTMLElement | null = null;
        let pointerX: number | null = null;
        let frame = 0;

        const step = () => {
            frame = 0;
            if (!scroller || pointerX === null) return;
            const rect = scroller.getBoundingClientRect();
            const fromLeft = pointerX - rect.left;
            const fromRight = rect.right - pointerX;
            let delta = 0;
            if (fromLeft < EDGE) delta = -Math.ceil(MAX_STEP * (1 - Math.max(fromLeft, 0) / EDGE));
            else if (fromRight < EDGE) delta = Math.ceil(MAX_STEP * (1 - Math.max(fromRight, 0) / EDGE));
            if (delta !== 0) {
                scroller.scrollLeft += delta;
                frame = requestAnimationFrame(step);
            }
        };

        const onDragOver = (e: DragEvent) => {
            if (!scroller) return;
            pointerX = e.clientX;
            if (!frame) frame = requestAnimationFrame(step);
        };
        const stop = () => {
            scroller = null;
            pointerX = null;
            if (frame) cancelAnimationFrame(frame);
            frame = 0;
            document.removeEventListener('dragover', onDragOver);
            document.removeEventListener('dragend', stop);
            document.removeEventListener('drop', stop);
        };
        const onDragStart = (e: DragEvent) => {
            const target = e.target as HTMLElement | null;
            // a column header being dragged — not text, an image or a file
            if (!target?.closest?.('[role="columnheader"]')) return;
            scroller = target.closest<HTMLElement>('[data-component-name="AnalyticalTableContainer"]');
            if (!scroller) return;
            document.addEventListener('dragover', onDragOver);
            document.addEventListener('dragend', stop);
            document.addEventListener('drop', stop);
        };

        area.addEventListener('dragstart', onDragStart, true);
        return () => {
            area.removeEventListener('dragstart', onDragStart, true);
            stop();
        };
    }, [areaRef, enabled]);
}
