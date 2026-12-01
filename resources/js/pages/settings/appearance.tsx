import { Head } from '@inertiajs/react';

import Heading from '@/components/common/heading';
import AppearanceTabs from '@/components/settings/appearance-tabs';
import { useTimeFormat } from '@/hooks/use-time-format';
import type { TimeFormat } from '@/lib/datetime/time-format';
import { cn } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';

const TIME_FORMAT_OPTIONS: { value: TimeFormat; label: string }[] = [
    { value: '12h', label: '12-hour (2:30 PM)' },
    { value: '24h', label: '24-hour (14:30)' },
];

function TimeFormatTabs() {
    const { timeFormat, updateTimeFormat } = useTimeFormat();

    return (
        <div className="inline-flex gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800">
            {TIME_FORMAT_OPTIONS.map(({ value, label }) => (
                <button
                    key={value}
                    type="button"
                    aria-pressed={timeFormat === value}
                    onClick={() => updateTimeFormat(value)}
                    className={cn(
                        'flex items-center rounded-md px-3.5 py-1.5 text-sm transition-colors',
                        timeFormat === value
                            ? 'bg-white shadow-xs dark:bg-neutral-700 dark:text-neutral-100'
                            : 'text-neutral-500 hover:bg-neutral-200/60 hover:text-black dark:text-neutral-400 dark:hover:bg-neutral-700/60',
                    )}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}

export default function Appearance() {
    return (
        <>
            <Head title="Appearance settings" />

            <h1 className="sr-only">Appearance settings</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Appearance settings"
                    description="Update the appearance settings for your account"
                />
                <AppearanceTabs />
            </div>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Time format"
                    description="Choose how times show across the app"
                />
                <TimeFormatTabs />
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance settings',
            href: editAppearance(),
        },
    ],
};
