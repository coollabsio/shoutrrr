import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * A secret the server flashed for this page load, kept only for as long as the
 * page is open. Inertia saves props in the browser history, where going back
 * would show the secret again, so it is taken out of the props at once.
 */
export function useFlashedSecret(
    key: 'plainTextApiKey' | 'webhookSecret',
): string | null {
    const flashed = usePage().props.flash?.[key] ?? null;
    const [secret, setSecret] = useState(flashed);

    if (flashed !== null && flashed !== secret) {
        setSecret(flashed);
    }

    useEffect(() => {
        if (flashed !== null) {
            router.replaceProp(`flash.${key}`, null);
        }
    }, [flashed, key]);

    return flashed ?? secret;
}
