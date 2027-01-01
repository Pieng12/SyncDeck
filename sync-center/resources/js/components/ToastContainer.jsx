import { X } from 'lucide-react';

const TONE_STYLES = {
    success: {
        box: 'border-emerald-600 bg-emerald-600 text-white',
        sub: 'text-emerald-50',
        btn: 'text-emerald-100 hover:bg-emerald-700 hover:text-white',
    },
    error: {
        box: 'border-red-600 bg-red-600 text-white',
        sub: 'text-red-50',
        btn: 'text-red-100 hover:bg-red-700 hover:text-white',
    },
    info: {
        box: 'border-slate-900 bg-slate-900 text-white',
        sub: 'text-slate-200',
        btn: 'text-slate-300 hover:bg-slate-800 hover:text-white',
    },
};

export default function ToastContainer({ toasts, onDismiss }) {
    if (!toasts || toasts.length === 0) return null;

    return (
        <div
            className="fixed right-4 top-20 z-50 flex w-full max-w-sm flex-col gap-2.5"
            aria-live="polite"
        >
            {toasts.map((toast) => {
                const style = TONE_STYLES[toast.tone] ?? TONE_STYLES.info;
                return (
                    <div
                        key={toast.id}
                        className={`flex items-start justify-between gap-3 rounded-lg border px-4 py-3 shadow-lg ${style.box}`}
                    >
                        <div className="min-w-0 flex-1">
                            {toast.title && (
                                <p className="text-xs font-bold leading-snug">{toast.title}</p>
                            )}
                            {toast.message && (
                                <p className={`mt-0.5 text-xs leading-relaxed ${style.sub}`}>
                                    {toast.message}
                                </p>
                            )}
                        </div>
                        <button
                            type="button"
                            onClick={() => onDismiss(toast.id)}
                            className={`shrink-0 cursor-pointer rounded p-1 transition-colors ${style.btn}`}
                            aria-label="Dismiss notification"
                        >
                            <X className="h-3.5 w-3.5" />
                        </button>
                    </div>
                );
            })}
        </div>
    );
}
