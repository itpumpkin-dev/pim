import { FioriMessageStrip } from '@/components/fiori-form';
import { xsrfToken } from '@/lib/csrf';
import { Bar, Button, Dialog, Input, Label, Title } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState } from 'react';

/**
 * Admin-only download of a Postman collection for one listing: the same read-only API calls the
 * detail fetch makes, signed by the server with the shop's access token (no app secret). The
 * password is asked again on every download; the server checks it, the Administrator role and
 * the shop access, and writes an audit log entry.
 */
export function PostmanExportDialog({
    listing,
    pageUrl,
    onClose,
}: {
    listing: { id: number; item_id: string | number } | null;
    pageUrl: string;
    onClose: () => void;
}) {
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const inFlight = useRef(false);

    // never keep the password around between openings
    useEffect(() => {
        setPassword('');
        setError(null);
    }, [listing]);

    const submit = async () => {
        if (!listing || !password || inFlight.current) return;
        inFlight.current = true;
        setBusy(true);
        setError(null);
        try {
            const res = await fetch(`${pageUrl}/listings/${listing.id}/postman`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ password }),
            });
            if (!res.ok) {
                const body = (await res.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };
                setError(
                    body.errors?.password?.[0] ??
                        (res.status === 429 ? 'ลองหลายครั้งเกินไป รอสักครู่แล้วลองใหม่' : (body.message ?? `ดาวน์โหลดไม่สำเร็จ (${res.status})`)),
                );
                return;
            }
            const blob = await res.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `postman-listing-${listing.item_id}.json`;
            a.click();
            URL.revokeObjectURL(url);
            setPassword('');
            onClose();
        } catch {
            setError('ดาวน์โหลดไม่สำเร็จ ตรวจสอบการเชื่อมต่อแล้วลองใหม่');
        } finally {
            inFlight.current = false;
            setBusy(false);
        }
    };

    return (
        <Dialog
            open={listing !== null}
            onClose={onClose}
            style={{ width: 'min(28rem, 94vw)' }}
            header={<Bar startContent={<Title level="H5">ดาวน์โหลดสำหรับ Postman</Title>} />}
            footer={
                <Bar
                    endContent={
                        <>
                            <Button design="Emphasized" icon="download" disabled={!password || busy} onClick={() => void submit()}>
                                {busy ? 'กำลังสร้างไฟล์…' : 'ดาวน์โหลด'}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                ยกเลิก
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
                <FioriMessageStrip severity="warning">
                    ไฟล์นี้มี access token ของร้าน และ request ที่เซ็นแล้ว ส่งได้ภายในประมาณ 5 นาทีหลังดาวน์โหลด (WooCommerce ใช้ API key ของร้านแทน)
                    เก็บเป็นความลับ อย่าส่งต่อ ทุกการดาวน์โหลดถูกบันทึกไว้
                </FioriMessageStrip>
                <Label for="postman-export-password" required showColon>
                    ยืนยันรหัสผ่านของคุณ
                </Label>
                <Input
                    id="postman-export-password"
                    type="Password"
                    style={{ width: '100%' }}
                    value={password}
                    valueState={error ? 'Negative' : 'None'}
                    valueStateMessage={error ? <div>{error}</div> : undefined}
                    onInput={(e) => setPassword(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') void submit();
                    }}
                />
            </div>
        </Dialog>
    );
}
