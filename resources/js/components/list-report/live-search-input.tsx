import { FilterBarSearchIcon, Input } from '@ui5/webcomponents-react';
import { startTransition, useEffect, useRef, useState } from 'react';

/**
 * The filter bar's live search field. Each keystroke used to re-render the whole list page (and
 * its table) before the browser could paint the typed letter, so typing felt sticky on heavier
 * pages. The field now shows what's typed from its own state right away, and hands the text to the
 * page in a transition — a render React can pause to take the next keystroke first.
 */
export function LiveSearchInput({
    value,
    onChange,
    placeholder,
    onSubmit,
}: {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    /** Enter / the search icon */
    onSubmit?: () => void;
}) {
    const [text, setText] = useState(value);
    // what this field last handed to the page — a `value` that differs came from elsewhere
    // (a variant applied, Clear), and replaces the text
    const sent = useRef(value);
    useEffect(() => {
        if (value !== sent.current) {
            sent.current = value;
            setText(value);
        }
    }, [value]);

    return (
        <Input
            value={text}
            placeholder={placeholder}
            accessibleName={placeholder}
            showClearIcon
            icon={onSubmit ? <FilterBarSearchIcon onClick={onSubmit} /> : undefined}
            onInput={(e) => {
                const next = e.target.value;
                setText(next);
                sent.current = next;
                startTransition(() => onChange(next));
            }}
            onKeyDown={(e) => {
                if (e.key === 'Enter') onSubmit?.();
            }}
        />
    );
}
