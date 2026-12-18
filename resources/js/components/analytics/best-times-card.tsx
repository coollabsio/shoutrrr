import { Card, CardContent } from '@/components/ui/card';
import type { BestTimes } from '@/types/metrics';

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

function weekdayLabel(weekday: number) {
    return WEEKDAYS[weekday - 1] ?? String(weekday);
}

function hourLabel(hour: number) {
    return `${String(hour).padStart(2, '0')}:00`;
}

/**
 * The weekday/hour slots that earn the most engagement, in the workspace
 * timezone, with a faint weekday × hour heat grid behind the ranking.
 */
export function BestTimesCard({ bestTimes }: { bestTimes: BestTimes }) {
    if (!bestTimes.enough_data) {
        return (
            <Card size="sm" className="gap-0">
                <CardContent className="flex flex-col gap-1.5">
                    <span className="text-sm font-medium text-muted-foreground">
                        Best times to post
                    </span>
                    <p className="text-sm text-muted-foreground">
                        Not enough published posts with metrics yet —{' '}
                        {bestTimes.sample_size} of {bestTimes.min_sample}
                    </p>
                </CardContent>
            </Card>
        );
    }

    const maxScore = Math.max(
        ...bestTimes.grid.map((cell) => cell.score ?? 0),
        0,
    );

    return (
        <Card size="sm" className="gap-0">
            <CardContent className="flex flex-col gap-3">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <span className="text-sm font-medium text-muted-foreground">
                        Best times to post
                    </span>
                    <span className="text-xs text-muted-foreground">
                        {bestTimes.timezone}
                    </span>
                </div>
                {bestTimes.top.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No hour has enough posts yet to rank.
                    </p>
                ) : (
                    <ol className="flex flex-wrap gap-2">
                        {bestTimes.top.map((slot, index) => (
                            <li
                                key={`${slot.weekday}-${slot.hour}`}
                                className="flex items-baseline gap-2 rounded-xl bg-muted px-3 py-1.5 text-sm"
                            >
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {index + 1}
                                </span>
                                <span className="font-medium">
                                    {weekdayLabel(slot.weekday)}{' '}
                                    {hourLabel(slot.hour)}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {slot.posts} posts
                                </span>
                            </li>
                        ))}
                    </ol>
                )}
                {/* Weekday-major data: one row per weekday, hours left to right. */}
                <div
                    className="grid grid-cols-24 gap-px"
                    role="img"
                    aria-label="Engagement by weekday and hour"
                >
                    {bestTimes.grid.map((cell) => (
                        <div
                            key={`${cell.weekday}-${cell.hour}`}
                            className="h-2 rounded-[2px] bg-primary"
                            style={{
                                opacity:
                                    cell.score === null || maxScore === 0
                                        ? 0.06
                                        : 0.15 + 0.85 * (cell.score / maxScore),
                            }}
                            title={`${weekdayLabel(cell.weekday)} ${hourLabel(cell.hour)}`}
                        />
                    ))}
                </div>
            </CardContent>
        </Card>
    );
}
