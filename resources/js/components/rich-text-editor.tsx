import { useResolvedAppearance } from '@/hooks/use-appearance';
import { xsrfToken } from '@/lib/csrf';
import { useEffect, useMemo, useRef, useState, type ComponentType, type RefObject } from 'react';
import type { Editor as TinyEditor } from 'tinymce';

import { RichTextToolbar } from './rich-text-toolbar';

import styles from './rich-text-editor.module.css';

interface RichTextEditorProps {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    readOnly?: boolean;
    /** เมื่อกำหนดไว้ ปุ่มแทรกรูปภาพจะ POST ไฟล์ไปที่ URL นี้ (multipart, field
     *  ชื่อ `image`) แล้วแทรก URL ที่ตอบกลับมา (`{ url: string }`) เข้าเนื้อหา
     *  ทันที — ไม่กำหนดไว้แปลว่าซ่อนปุ่มรูปภาพไป (เช่นตอนที่ยังไม่มี product id
     *  ให้ผูก endpoint ด้วย) */
    imageUploadUrl?: string;
    /** 'error' วาดกรอบ + พื้นแบบ value-state แดง ให้เข้าชุดกับ UI5 Input valueState="Negative" */
    valueState?: 'none' | 'error';
}

// ตรงกับ stack ที่ theme.ts ตั้งให้ <body> ของทั้งแอป — iframe ไม่ได้รับ CSS ของหน้าแอป
// เลยต้อง @import Roboto/Sarabun เองใน contentStyle() ด้านล่าง
const CONTENT_FONT_FAMILY = '"Roboto","Sarabun",sans-serif';

// TinyMCE เรนเดอร์เนื้อหาที่แก้ไขได้ใน <iframe> ของมันเอง (คนละ document กับ
// หน้าแอป) — CSS custom property (--sap* ของธีม UI5) ที่ประกาศไว้ที่ :root ของ
// หน้าแอปเลยข้ามเข้าไปใน iframe ไม่ได้ ต้องฝังค่าสีจริง (hex) ที่ตรงกับแต่ละธีม
// เข้าไปใน content_style เองแทน (ตรงกับ sap_horizon / sap_horizon_dark:
// sapField_Background / sapTextColor / sapField_PlaceholderTextColor /
// sapLinkColor / sapGroup_ContentBorderColor)
const CONTENT_PALETTE = {
    light: { bg: '#ffffff', text: '#131e29', muted: '#556b82', link: '#0064d9', border: '#d9d9d9' },
    dark: { bg: '#161c22', text: '#f5f6f7', muted: '#8396a8', link: '#008fff', border: '#323c40' },
} as const;

function contentStyle(mode: 'light' | 'dark'): string {
    const p = CONTENT_PALETTE[mode];
    return `
        @import url('https://fonts.bunny.net/css?family=roboto:300,400,500,700,900|sarabun:300,400,500,600,700,800');
        body {
            margin: 0;
            padding: 10px 12px;
            background: ${p.bg};
            color: ${p.text};
            font-family: ${CONTENT_FONT_FAMILY};
            font-size: 0.875rem;
            line-height: 1.5;
        }
        body.mce-content-body[data-mce-placeholder]::before { color: ${p.muted}; font-style: normal; }
        p { margin: 0 0 0.75em; }
        p:last-child { margin-bottom: 0; }
        ul, ol { margin: 0 0 0.75em; padding-left: 1.5em; }
        h1, h2, h3 { margin: 0.5em 0; font-weight: 700; }
        a { color: ${p.link}; }
        img { max-width: 100%; height: auto; }
        hr { border: none; border-top: 1px solid ${p.border}; }
    `;
}

// ---- mounting: near the viewport only, one TinyMCE init at a time ----
// A product edit page can hold 15+ textarea attributes. Mounting every TinyMCE at once (an iframe,
// its document, autoresize, plus a UI5 toolbar each) blocked the main thread for a long stretch
// right after the page opened, and each editor popping in at its own height pushed the page
// around. Editors now wait until they scroll near the screen, then start one after another.
const NEAR_VIEWPORT = '600px 0px';
const INIT_SLOT_TIMEOUT_MS = 1500; // an editor that never reports init must not stall the queue
const initQueue: Array<() => void> = [];
let initRunning = false;

function pumpInitQueue() {
    if (initRunning) return;
    const next = initQueue.shift();
    if (!next) return;
    initRunning = true;
    next();
}

/** true once the element has come near the viewport (stays true) */
function useNearViewport(ref: RefObject<HTMLElement | null>): boolean {
    const [near, setNear] = useState(false);
    useEffect(() => {
        const el = ref.current;
        if (near || !el) return;
        if (typeof IntersectionObserver === 'undefined') {
            setNear(true);
            return;
        }
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((e) => e.isIntersecting)) {
                    setNear(true);
                    observer.disconnect();
                }
            },
            { rootMargin: NEAR_VIEWPORT },
        );
        observer.observe(el);
        return () => observer.disconnect();
    }, [ref, near]);
    return near;
}

/**
 * Waits for a turn in the page-wide init queue once `wanted`. Returns whether this editor may
 * mount, and `done` to call when its TinyMCE has finished init (frees the turn for the next one).
 */
function useInitSlot(wanted: boolean): { granted: boolean; done: () => void } {
    const [granted, setGranted] = useState(false);
    const holding = useRef(false);
    const timer = useRef<number | undefined>(undefined);
    const release = useRef(() => {});
    release.current = () => {
        window.clearTimeout(timer.current);
        if (!holding.current) return;
        holding.current = false;
        initRunning = false;
        // next frame: let this editor's first paint land before the next init starts
        window.requestAnimationFrame(pumpInitQueue);
    };

    useEffect(() => {
        if (!wanted || granted) return;
        const start = () => {
            holding.current = true;
            setGranted(true);
            timer.current = window.setTimeout(() => release.current(), INIT_SLOT_TIMEOUT_MS);
        };
        initQueue.push(start);
        pumpInitQueue();
        return () => {
            const i = initQueue.indexOf(start);
            if (i >= 0) initQueue.splice(i, 1);
        };
    }, [wanted, granted]);

    // unmounted mid-init (group collapsed, page left): give the turn back
    useEffect(() => () => release.current(), []);

    return { granted, done: () => release.current() };
}

// SAP Fiori (Horizon) "Rich Text Editor" look for TinyMCE's oxide skin lives in
// rich-text-editor.module.css: one bordered field-like control, flat toolbar
// strip with grouped icon buttons, brand-tinted active state. TinyMCE's outer
// chrome (.tox-*) lives in the main document (not the iframe), so it can use
// the --sap* theme variables and stays theme-reactive automatically — only
// the *inner* iframe content needs the hardcoded contentStyle() above.

/**
 * WYSIWYG editor for `textarea`-type attributes (product description, etc.)
 * — ตัวเดียวที่ใช้ทั้งแอป (ดู RichTextControl ใน products/edit.tsx) แต่ก่อนเป็น
 * react-quill-new (Quill) ตอนนี้เปลี่ยนมาเป็น TinyMCE ตามที่ user ขอ (self-hosted,
 * ไม่ต้องมี API key/เรียกออกอินเทอร์เน็ต — import จาก node_modules ตรงๆ) เก็บ
 * external contract (value/onChange เป็น HTML string ตรงๆ) ไว้เหมือนเดิมทุก
 * ประการ เลยไม่กระทบข้อมูลเก่าที่ Quill เคยเขียนไว้ หรือโค้ดฝั่งที่เรียกใช้เลย
 */
export default function RichTextEditor({ value, onChange, placeholder, readOnly, imageUploadUrl, valueState = 'none' }: RichTextEditorProps) {
    // โหลดแบบ dynamic import ทั้งก้อน (core + icon/theme/model + ปลั๊กอินที่ใช้
    // + ตัว React wrapper เอง) เหมือนที่ react-quill-new เคยทำ — TinyMCE หนักกว่า
    // Quill พอสมควร ไม่อยากให้ไปพ่วงกับ initial bundle ของหน้า Edit Product ทั้งที่
    // ไม่ใช่ทุกสินค้าจะมี attribute แบบ textarea ให้ใช้จริง
    const [Editor, setEditor] = useState<ComponentType<any> | null>(null);
    const boxRef = useRef<HTMLDivElement>(null);
    const near = useNearViewport(boxRef);
    const slot = useInitSlot(near);

    useEffect(() => {
        if (!near) return;
        let cancelled = false;

        // ต้อง import ทีละตัวตามลำดับ (await เรียงกัน) ห้ามยิงพร้อมกันด้วย
        // Promise.all — ไฟล์พวกนี้ (icons/theme/model/ปลั๊กอิน) ไม่ได้ import
        // 'tinymce/tinymce' เป็น dependency ของตัวเองแบบ ES module ปกติ แค่
        // คาดหวังว่า global `window.tinymce` จาก core จะมีอยู่แล้วตอนโค้ดระดับบนสุด
        // ของมันรัน (เขียนไว้สำหรับโหลดแบบ <script> เรียงลำดับ/require ทีละบรรทัด
        // แบบเดิม) Promise.all ไม่การันตีลำดับ evaluation ของ dynamic import แต่ละตัว
        // เลยเจอ "tinymce is not defined" ได้ถ้า icons/theme/model โหลดเสร็จ (จบ
        // การ evaluate) ก่อน core
        (async () => {
            await import('tinymce/tinymce');
            await import('tinymce/icons/default');
            await import('tinymce/themes/silver');
            await import('tinymce/models/dom');
            await import('tinymce/skins/ui/oxide/skin.css');
            await import('tinymce/plugins/link');
            await import('tinymce/plugins/lists');
            await import('tinymce/plugins/image');
            await import('tinymce/plugins/code');
            await import('tinymce/plugins/autoresize');
            await import('tinymce/plugins/table');
            const tinymceReact = await import('@tinymce/tinymce-react');
            if (!cancelled) setEditor(() => tinymceReact.Editor);
        })();

        return () => {
            cancelled = true;
        };
    }, [near]);

    // ตัว toolbar/menu chrome (.tox-*) อยู่ใน document หลัก เลย re-theme ตาม
    // light/dark ผ่าน var(--sap*) ใน CSS module ได้ปกติ (ไม่ต้อง remount) — แต่เนื้อหา
    // ที่แก้ไขได้จริงอยู่ใน iframe แยก document ซึ่ง var() ข้ามเข้าไปไม่ถึง เลยต้อง
    // อาศัย contentStyle() (hex ตรงๆ) แทน ผูกกับ key ด้านล่างเพื่อบังคับ remount
    // ตอนสลับธีม (content_style เป็นค่าที่ TinyMCE อ่านแค่ตอน init เท่านั้น ไม่ใช่
    // reactive prop)
    const { resolved } = useResolvedAppearance();
    // the live TinyMCE instance — RichTextToolbar drives it (a new one after each theme remount)
    const [instance, setInstance] = useState<TinyEditor | null>(null);

    const imagesUploadHandler = useMemo(
        () =>
            imageUploadUrl
                ? (blobInfo: { blob: () => Blob; filename: () => string }) =>
                      new Promise<string>((resolve, reject) => {
                          const formData = new FormData();
                          formData.append('image', blobInfo.blob(), blobInfo.filename());

                          fetch(imageUploadUrl, {
                              method: 'POST',
                              headers: { 'X-XSRF-TOKEN': xsrfToken(), Accept: 'application/json' },
                              body: formData,
                          })
                              .then((response) => {
                                  if (!response.ok) throw new Error('upload failed');
                                  return response.json();
                              })
                              .then(({ url }) => resolve(url))
                              // อัปโหลดไม่สำเร็จ (เช่นเน็ตหลุด) — reject ด้วยข้อความให้ TinyMCE
                              // โชว์ error เอง ไม่แทรกอะไรเข้าเนื้อหา ผู้ใช้กดปุ่มลองใหม่ได้เอง
                              .catch(() => reject('Image upload failed.'));
                      })
                : undefined,
        [imageUploadUrl],
    );

    // until TinyMCE is up: the same box at the editor's final height (toolbar strip + min_height),
    // so nothing below moves when it arrives
    if (!Editor || !slot.granted) {
        return (
            <div ref={boxRef} className={[styles.editor, readOnly ? styles.readOnly : ''].filter(Boolean).join(' ')} aria-busy="true">
                {!readOnly && <div className={styles.toolbarSpacer} />}
                <div className={styles.bodySpacer} />
            </div>
        );
    }

    return (
        <div
            ref={boxRef}
            className={[styles.editor, valueState === 'error' ? styles.error : '', readOnly ? styles.readOnly : '', instance ? '' : styles.pending]
                .filter(Boolean)
                .join(' ')}
        >
            {/* sap.ui.richtexteditor "customToolbar": a UI5 Toolbar instead of TinyMCE's own */}
            {!readOnly &&
                (instance ? <RichTextToolbar editor={instance} allowImages={Boolean(imageUploadUrl)} /> : <div className={styles.toolbarSpacer} />)}
            <Editor
                key={resolved}
                onInit={(_event: unknown, editor: TinyEditor) => {
                    setInstance(editor);
                    slot.done();
                }}
                licenseKey="gpl"
                value={value}
                disabled={Boolean(readOnly)}
                onEditorChange={(content: string) => onChange(content)}
                init={{
                    branding: false,
                    promotion: false,
                    menubar: false,
                    statusbar: false,
                    // ปิด TinyMCE's "toolbar sticks to the viewport top while scrolling"
                    // เอง — หน้านี้มีหลาย field แบบ textarea วางเรียงกันในกล่อง scroll
                    // เดียวกัน (scrollBodyRef) ถ้าเปิดไว้ toolbar ของแต่ละ instance จะแย่งกัน
                    // "ติด" ที่ขอบบนสุดของกล่อง scroll นั้น ลอยทับแท็บ/ฟิลด์อื่นด้านบนแทนที่
                    // จะเลื่อนไปกับกล่องของตัวเองตามปกติ
                    toolbar_sticky: false,
                    // the toolbar is RichTextToolbar (UI5) above — TinyMCE's own stays off
                    toolbar: false,
                    // autoresize: iframe สูงขึ้นตามเนื้อหาแล้วให้หน้า scroll เอง (แทนที่
                    // จะเกิด scrollbar ซ้อนในกรอบเล็กๆ) min_height ด้านล่างเป็นแค่ความสูง
                    // เริ่มต้น/ต่ำสุด — พฤติกรรมเดียวกับ .ql-editor { min-height } ของ Quill เดิม
                    plugins: ['link', 'lists', 'image', 'code', 'table', 'autoresize'],
                    // TinyMCE's floating table toolbar would bring its own buttons back — row/column edits via the context menu
                    table_toolbar: '',
                    placeholder,
                    min_height: 280,
                    // skin.css ถูก import มือไว้ข้างบนแล้ว (ครั้งเดียว, ไม่ผูกกับธีม —
                    // ดู rich-text-editor.module.css) ปิด auto-load ของ TinyMCE เอง
                    // ไปเลยเพื่อไม่ให้มันพยายามยิง fetch หา URL ที่ไม่มีจริงในโปรเจกต์นี้
                    skin: false,
                    // เช่นเดียวกับ skin — ปิด default content CSS ของ TinyMCE เอง (ก็
                    // เป็น URL-based เหมือนกัน) แล้วเขียน content_style เองแทนทั้งหมด
                    content_css: false,
                    content_style: contentStyle(resolved),
                    images_upload_handler: imagesUploadHandler,
                }}
            />
        </div>
    );
}
