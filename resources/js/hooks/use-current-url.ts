import type { InertiaLinkProps } from '@inertiajs/react';
import { router, usePage } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

import { toUrl } from '@/lib/utils';

export type IsCurrentUrlFn = (
    urlToCheck: NonNullable<InertiaLinkProps['href']>,
    currentUrl?: string,
    startsWith?: boolean,
) => boolean;

export type IsCurrentOrParentUrlFn = (
    urlToCheck: NonNullable<InertiaLinkProps['href']>,
    currentUrl?: string,
) => boolean;

export type WhenCurrentUrlFn = <TIfTrue, TIfFalse = null>(
    urlToCheck: NonNullable<InertiaLinkProps['href']>,
    ifTrue: TIfTrue,
    ifFalse?: TIfFalse,
) => TIfTrue | TIfFalse;

export type UseCurrentUrlReturn = {
    currentUrl: string;
    isCurrentUrl: IsCurrentUrlFn;
    isCurrentOrParentUrl: IsCurrentOrParentUrlFn;
    whenCurrentUrl: WhenCurrentUrlFn;
};

let pendingPath: string | null = null;
const pendingListeners = new Set<() => void>();
let stopListening: (() => void) | null = null;

function setPendingPath(path: string | null): void {
    if (path === pendingPath) {
        return;
    }

    pendingPath = path;
    pendingListeners.forEach((listener) => listener());
}

function subscribePendingPath(listener: () => void): () => void {
    pendingListeners.add(listener);

    if (pendingListeners.size === 1) {
        const offStart = router.on('start', (event) => {
            const { visit } = event.detail;

            if (visit.method !== 'get' || visit.only.length > 0) {
                return;
            }

            setPendingPath(visit.url.pathname);
        });
        const offFinish = router.on('finish', (event) => {
            if (event.detail.visit.url.pathname === pendingPath) {
                setPendingPath(null);
            }
        });

        stopListening = () => {
            offStart();
            offFinish();
        };
    }

    return () => {
        pendingListeners.delete(listener);

        if (pendingListeners.size === 0) {
            stopListening?.();
            stopListening = null;
            pendingPath = null;
        }
    };
}

export function useCurrentUrl(): UseCurrentUrlReturn {
    const page = usePage();
    const pendingUrlPath = useSyncExternalStore(
        subscribePendingPath,
        () => pendingPath,
        () => null,
    );
    const currentUrlPath =
        pendingUrlPath ??
        new URL(
            page.url,
            typeof window !== 'undefined'
                ? window.location.origin
                : 'http://localhost',
        ).pathname;

    const isCurrentUrl: IsCurrentUrlFn = (
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
        startsWith: boolean = false,
    ) => {
        const urlToCompare = currentUrl ?? currentUrlPath;
        const urlString = toUrl(urlToCheck);

        const comparePath = (path: string): boolean =>
            startsWith ? urlToCompare.startsWith(path) : path === urlToCompare;

        if (!urlString.startsWith('http')) {
            return comparePath(urlString);
        }

        try {
            const absoluteUrl = new URL(urlString);

            return comparePath(absoluteUrl.pathname);
        } catch {
            return false;
        }
    };

    const isCurrentOrParentUrl: IsCurrentOrParentUrlFn = (
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        currentUrl?: string,
    ) => {
        return isCurrentUrl(urlToCheck, currentUrl, true);
    };

    const whenCurrentUrl: WhenCurrentUrlFn = <TIfTrue, TIfFalse = null>(
        urlToCheck: NonNullable<InertiaLinkProps['href']>,
        ifTrue: TIfTrue,
        ifFalse: TIfFalse = null as TIfFalse,
    ): TIfTrue | TIfFalse => {
        return isCurrentUrl(urlToCheck) ? ifTrue : ifFalse;
    };

    return {
        currentUrl: currentUrlPath,
        isCurrentUrl,
        isCurrentOrParentUrl,
        whenCurrentUrl,
    };
}
