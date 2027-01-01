import { Button } from '@/components/ui/button';

export default function ConfirmDialog({
    open,
    title = 'Confirm action',
    description = '',
    confirmLabel = 'Confirm',
    cancelLabel = 'Cancel',
    variant = 'default',
    loading = false,
    onConfirm,
    onCancel,
}) {
    if (!open) return null;

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/70 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="confirm-dialog-title"
        >
            <div className="w-full max-w-md rounded-xl border border-slate-200 bg-white p-6 shadow-xl">
                <h3 id="confirm-dialog-title" className="text-base font-bold text-slate-900">
                    {title}
                </h3>
                {description && (
                    <p className="mt-2 text-xs leading-relaxed text-slate-600">
                        {description}
                    </p>
                )}

                <div className="mt-6 flex items-center justify-end gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={onCancel}
                        disabled={loading}
                    >
                        {cancelLabel}
                    </Button>
                    <Button
                        variant={variant === 'destructive' ? 'destructive' : 'default'}
                        size="sm"
                        onClick={onConfirm}
                        disabled={loading}
                    >
                        {loading ? 'Processing...' : confirmLabel}
                    </Button>
                </div>
            </div>
        </div>
    );
}
