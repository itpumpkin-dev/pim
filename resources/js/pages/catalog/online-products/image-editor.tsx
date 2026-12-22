import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/add-photo.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/favorite.js';
import '@ui5/webcomponents-icons/dist/navigation-left-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import { Bar, BusyIndicator, Button, Dialog, Input, Label, Tag, Text } from '@ui5/webcomponents-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './online-product.module.css';

/**
 * The listing's images on the online product edit page: the first one is the main image. Reorder
 * (drag, or the arrows), remove, upload new ones (stored at once — OnlineProductController::
 * uploadImage()) or add one by its URL. Up to `max` (the platform's limit).
 */
export function ImageEditor({
    images,
    onChange,
    max,
    uploadUrl,
}: {
    images: string[];
    /** an update of the list as it is when applied (an upload ends after other changes) */
    onChange: (update: (images: string[]) => string[]) => void;
    max: number;
    uploadUrl: string;
}) {
    const { t } = useTranslation('catalog');
    const fileInput = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [dragFrom, setDragFrom] = useState<number | null>(null);
    const [urlOpen, setUrlOpen] = useState(false);
    const [url, setUrl] = useState('');
    const room = max - images.length;

    const move = (from: number, to: number) => {
        if (to < 0 || to >= images.length || from === to) return;
        onChange((list) => {
            const next = [...list];
            const [item] = next.splice(from, 1);
            next.splice(to, 0, item);
            return next;
        });
    };

    const upload = async (files: FileList | null) => {
        if (!files || files.length === 0) return;
        setError(null);
        const picked = Array.from(files).slice(0, Math.max(room, 0));
        if (picked.length < files.length) setError(t('onlineProduct.imagesTooMany', { max }));
        setUploading((n) => n + picked.length);
        const added: string[] = [];
        for (const file of picked) {
            const body = new FormData();
            body.append('image', file);
            try {
                const res = await fetch(uploadUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
                    body,
                });
                const json = (await res.json().catch(() => ({}))) as { url?: string; message?: string; errors?: Record<string, string[]> };
                if (!res.ok || !json.url) throw new Error(json.errors ? Object.values(json.errors)[0]?.[0] : json.message);
                added.push(json.url);
            } catch (e) {
                setError(t('onlineProduct.imageUploadFailed', { name: file.name, error: e instanceof Error && e.message ? e.message : '' }));
            } finally {
                setUploading((n) => n - 1);
            }
        }
        // within the limit as the list is then (others may have been added meanwhile)
        if (added.length > 0) onChange((list) => [...list, ...added.filter((u) => !list.includes(u))].slice(0, max));
        if (fileInput.current) fileInput.current.value = '';
    };

    const addUrl = () => {
        const value = url.trim();
        if (!/^https?:\/\//i.test(value)) {
            setError(t('onlineProduct.imageUrlInvalid'));
            return;
        }
        onChange((list) => (list.includes(value) ? list : [...list, value].slice(0, max)));
        setUrl('');
        setUrlOpen(false);
        setError(null);
    };

    return (
        <div className={styles.imageEditor}>
            <div className={styles.imageGrid}>
                {images.map((src, i) => (
                    <div
                        key={src}
                        className={`${styles.imageTile} ${dragFrom === i ? styles.dragging : ''}`}
                        draggable
                        onDragStart={() => setDragFrom(i)}
                        onDragOver={(e) => e.preventDefault()}
                        onDrop={() => {
                            if (dragFrom !== null) move(dragFrom, i);
                            setDragFrom(null);
                        }}
                        onDragEnd={() => setDragFrom(null)}
                    >
                        <a href={src} target="_blank" rel="noreferrer" draggable={false}>
                            <img src={src} alt="" loading="lazy" draggable={false} />
                        </a>
                        {i === 0 && (
                            <Tag design="Positive" hideStateIcon className={styles.mainTag}>
                                {t('onlineProduct.mainImage')}
                            </Tag>
                        )}
                        <div className={styles.imageActions}>
                            <Button
                                design="Transparent"
                                icon="navigation-left-arrow"
                                disabled={i === 0}
                                tooltip={t('onlineProduct.imageMoveLeft')}
                                accessibleName={t('onlineProduct.imageMoveLeft')}
                                onClick={() => move(i, i - 1)}
                            />
                            {i > 0 && (
                                <Button
                                    design="Transparent"
                                    icon="favorite"
                                    tooltip={t('onlineProduct.imageMakeMain')}
                                    accessibleName={t('onlineProduct.imageMakeMain')}
                                    onClick={() => move(i, 0)}
                                />
                            )}
                            <Button
                                design="Transparent"
                                icon="navigation-right-arrow"
                                disabled={i === images.length - 1}
                                tooltip={t('onlineProduct.imageMoveRight')}
                                accessibleName={t('onlineProduct.imageMoveRight')}
                                onClick={() => move(i, i + 1)}
                            />
                            <Button
                                design="Transparent"
                                icon="decline"
                                tooltip={t('onlineProduct.imageRemove')}
                                accessibleName={t('onlineProduct.imageRemove')}
                                onClick={() => onChange((list) => list.filter((u) => u !== src))}
                            />
                        </div>
                    </div>
                ))}
                {uploading > 0 && (
                    <div className={`${styles.imageTile} ${styles.imagePlaceholder}`}>
                        <BusyIndicator active size="M" />
                    </div>
                )}
            </div>

            <div className={styles.imageToolbar}>
                <Button icon="add-photo" disabled={room <= 0 || uploading > 0} onClick={() => fileInput.current?.click()}>
                    {t('onlineProduct.imageUpload')}
                </Button>
                <Button icon="chain-link" disabled={room <= 0} onClick={() => setUrlOpen(true)}>
                    {t('onlineProduct.imageAddUrl')}
                </Button>
                <Text className={styles.storeWas}>{t('onlineProduct.imageCount', { count: images.length, max })}</Text>
                <input
                    ref={fileInput}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    hidden
                    onChange={(e) => void upload(e.target.files)}
                />
            </div>
            {error && <div className={styles.fieldChanged}>{error}</div>}
            <div className={styles.storeWas}>{t('onlineProduct.imagesHelp')}</div>

            <Dialog
                open={urlOpen}
                headerText={t('onlineProduct.imageAddUrl')}
                onClose={() => setUrlOpen(false)}
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <>
                                <Button design="Emphasized" onClick={addUrl}>
                                    {t('onlineProduct.imageAdd')}
                                </Button>
                                <Button onClick={() => setUrlOpen(false)}>{t('onlineProduct.cancel')}</Button>
                            </>
                        }
                    />
                }
            >
                <Label for="op-image-url" showColon={false} style={{ display: 'block', marginBottom: '0.25rem' }}>
                    URL
                </Label>
                <Input
                    id="op-image-url"
                    style={{ width: 'min(28rem, 80vw)' }}
                    value={url}
                    placeholder="https://"
                    onInput={(e) => setUrl(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            addUrl();
                        }
                    }}
                />
            </Dialog>
        </div>
    );
}
