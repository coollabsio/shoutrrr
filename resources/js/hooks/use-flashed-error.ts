import { usePage } from '@inertiajs/react';
import { useState } from 'react';

/**
 * The error the server flashed, kept until it is dismissed or something else
 * works. The flash itself is gone with the next background refresh.
 */
export function useFlashedError(): [string | null, () => void] {
    const { flash } = usePage().props;
    const [seen, setSeen] = useState(flash);
    const [error, setError] = useState(flash?.error ?? null);

    if (flash !== seen) {
        setSeen(flash);

        if (flash?.error || flash?.success) {
            setError(flash.error ?? null);
        }
    }

    return [error, () => setError(null)];
}
