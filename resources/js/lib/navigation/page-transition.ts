export const PAGE_ENTER_EASING = 'cubic-bezier(0.23, 1, 0.32, 1)';
export const PAGE_ENTER_DURATION_MS = 260;
/** Must stay negative: a positive translateY overflows the scrolling `main` and flashes a scrollbar. */
export const PAGE_ENTER_OFFSET_PX = -8;

export function transitionScope(component: string): string | null {
    if (component.startsWith('settings/instance')) {
        return 'instance-settings';
    }

    if (component.startsWith('settings/workspace')) {
        return 'workspace-settings';
    }

    if (component.startsWith('settings/')) {
        return 'settings';
    }

    return null;
}

type ShouldAnimateInput = {
    previous: string | null;
    next: string;
    scope?: string;
};

export function shouldAnimatePageTransition({
    previous,
    next,
    scope,
}: ShouldAnimateInput): boolean {
    if (previous === null || previous === next) {
        return false;
    }

    const previousScope = transitionScope(previous);
    const sameScope =
        previousScope !== null && previousScope === transitionScope(next);

    return scope === undefined
        ? !sameScope
        : sameScope && previousScope === scope;
}

export function pageEnterKeyframes(reducedMotion: boolean): Keyframe[] {
    return reducedMotion
        ? [{ opacity: 0 }, { opacity: 1 }]
        : [
              {
                  opacity: 0,
                  transform: `translateY(${PAGE_ENTER_OFFSET_PX}px)`,
              },
              { opacity: 1, transform: 'translateY(0)' },
          ];
}

type InputModality = 'pointer' | 'keyboard';

let modality: InputModality = 'pointer';
let trackingInstalled = false;

export function installInputModalityTracking(): void {
    if (trackingInstalled || typeof window === 'undefined') {
        return;
    }

    trackingInstalled = true;
    window.addEventListener(
        'keydown',
        () => {
            modality = 'keyboard';
        },
        { capture: true, passive: true },
    );
    window.addEventListener(
        'pointerdown',
        () => {
            modality = 'pointer';
        },
        { capture: true, passive: true },
    );
}

export function isKeyboardDriven(): boolean {
    return modality === 'keyboard';
}
