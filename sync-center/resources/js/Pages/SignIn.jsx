import { Head, useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';

export default function SignIn({ accountLabel }) {
    const { flash } = usePage().props;
    const { data, setData, post, processing, errors } = useForm({
        identifier: '',
        password: '',
    });

    const onSubmit = (event) => {
        event.preventDefault();
        post('/signin');
    };

    return (
        <>
            <Head title="Sign In - SyncDeck" />

            <main className="flex min-h-screen items-center justify-center bg-slate-100 px-4 py-10">
                <div className="w-full max-w-sm rounded-xl border border-slate-200 bg-white p-7 shadow-sm">
                    <div className="mb-6">
                        <div className="mb-4 flex items-center gap-2.5">
                            <span className="inline-flex h-7 w-7 items-center justify-center rounded-md bg-slate-900 text-[11px] font-bold tracking-tight text-white">
                                SD
                            </span>
                            <span className="text-base font-bold tracking-tight text-slate-900">SyncDeck</span>
                        </div>
                        <h1 className="text-lg font-bold text-slate-900">Sign in to Control Center</h1>
                        <p className="mt-1 text-xs text-slate-500">
                            Use the operator credentials configured in your environment.
                        </p>
                    </div>

                    {flash?.success ? (
                        <div className="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800">
                            {flash.success}
                        </div>
                    ) : null}

                    <form onSubmit={onSubmit} className="space-y-4">
                        <div>
                            <label htmlFor="identifier" className="mb-1.5 block text-xs font-semibold text-slate-700">
                                Username or Email
                            </label>
                            <input
                                id="identifier"
                                type="text"
                                value={data.identifier}
                                onChange={(event) => setData('identifier', event.target.value)}
                                placeholder={accountLabel || 'admin'}
                                autoComplete="username"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 outline-none transition focus:border-blue-600 focus:ring-2 focus:ring-blue-600/15"
                            />
                            {errors.identifier ? (
                                <p className="mt-1 text-xs font-medium text-red-600">{errors.identifier}</p>
                            ) : null}
                        </div>

                        <div>
                            <label htmlFor="password" className="mb-1.5 block text-xs font-semibold text-slate-700">
                                Password
                            </label>
                            <input
                                id="password"
                                type="password"
                                value={data.password}
                                onChange={(event) => setData('password', event.target.value)}
                                autoComplete="current-password"
                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 outline-none transition focus:border-blue-600 focus:ring-2 focus:ring-blue-600/15"
                            />
                            {errors.password ? (
                                <p className="mt-1 text-xs font-medium text-red-600">{errors.password}</p>
                            ) : null}
                        </div>

                        <Button type="submit" className="w-full" disabled={processing}>
                            {processing ? 'Signing in...' : 'Sign In'}
                        </Button>
                    </form>
                </div>
            </main>
        </>
    );
}
