import { useSyncExternalStore } from 'react';

import type { TimeFormat } from '@/lib/datetime/time-format';

const STORAGE_KEY = 'time-format';
const listeners = new Set<() => void>();

function readStored(): TimeFormat {
    if (typeof window === 'undefined') {
        return '12h';
    }

    return localStorage.getItem(STORAGE_KEY) === '24h' ? '24h' : '12h';
}

let currentTimeFormat: TimeFormat = readStored();

function subscribe(callback: () => void): () => void {
    listeners.add(callback);

    return () => listeners.delete(callback);
}

/** The user's 12/24-hour clock preference, stored per browser like the theme. */
export function useTimeFormat(): {
    timeFormat: TimeFormat;
    updateTimeFormat: (format: TimeFormat) => void;
} {
    const timeFormat = useSyncExternalStore(
        subscribe,
        () => currentTimeFormat,
        (): TimeFormat => '12h',
    );

    const updateTimeFormat = (format: TimeFormat): void => {
        currentTimeFormat = format;
        localStorage.setItem(STORAGE_KEY, format);
        listeners.forEach((listener) => listener());
    };

    return { timeFormat, updateTimeFormat };
}
