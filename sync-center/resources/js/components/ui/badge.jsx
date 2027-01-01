import { cn } from '@/lib/utils';

export function Badge({ className, tone = 'default', ...props }) {
    const tones = {
        default: 'bg-blue-600 text-white',
        success: 'bg-emerald-600 text-white',
        warning: 'bg-amber-500 text-slate-950',
        danger: 'bg-red-600 text-white',
        muted: 'bg-slate-200 text-slate-800',
        dark: 'bg-slate-900 text-white',
    };

    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md px-2.5 py-0.5 text-xs font-semibold leading-5',
                tones[tone] ?? tones.default,
                className,
            )}
            {...props}
        />
    );
}
