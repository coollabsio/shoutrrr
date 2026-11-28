import { usePage } from '@inertiajs/react';
import { useLayoutEffect, useRef } from 'react';
import type { ComponentProps } from 'react';

import {
    installInputModalityTracking,
    isKeyboardDriven,
    PAGE_ENTER_DURATION_MS,
    PAGE_ENTER_EASING,
    pageEnterKeyframes,
    shouldAnimatePageTransition,
} from '@/lib/navigation/page-transition';

type Props = ComponentProps<'div'> & {
    scope?: string;
};

export function PageTransition({ scope, children, ...props }: Props) {
    const { component } = usePage();
    const ref = useRef<HTMLDivElement>(null);
    const previousComponent = useRef<string | null>(null);

    useLayoutEffect(() => {
        installInputModalityTracking();

        const previous = previousComponent.current;
        previousComponent.current = component;

        const element = ref.current;

        if (
            !element ||
            isKeyboardDriven() ||
            !shouldAnimatePageTransition({ previous, next: component, scope })
        ) {
            return;
        }

        const reducedMotion = window.matchMedia(
            '(prefers-reduced-motion: reduce)',
        ).matches;

        const animation = element.animate(pageEnterKeyframes(reducedMotion), {
            duration: PAGE_ENTER_DURATION_MS,
            easing: PAGE_ENTER_EASING,
            fill: 'backwards',
        });

        return () => animation.cancel();
    }, [component, scope]);

    return (
        <div ref={ref} {...props}>
            {children}
        </div>
    );
}
