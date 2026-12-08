/**
 * Dropdown row in the sap.m StandardListItem "title + description" layout —
 * the title on the first line, a smaller grey description under it. Put it
 * inside a UI5 `ComboBoxItemCustom` (whose `text` stays what the field shows
 * and filters on).
 */
export function TwoLineListItem({ title, description }: { title: string; description?: string | null }) {
    return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', minWidth: 0, lineHeight: 1.3 }}>
            <span style={{ color: 'var(--sapList_TextColor, var(--sapTextColor))', fontSize: 'var(--sapFontSize)' }}>{title}</span>
            {description && <span style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>{description}</span>}
        </div>
    );
}
