<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SyncSessionController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->session()->get('sync_auth_authenticated') === true) {
            return redirect()->route('sync.dashboard');
        }

        return Inertia::render('SignIn', [
            'accountLabel' => $this->accountLabel(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'identifier' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        $identifier = Str::lower(trim((string) $validated['identifier']));
        $password = (string) $validated['password'];

        if (!$this->identifierMatches($identifier) || !$this->passwordMatches($password)) {
            return back()
                ->withErrors([
                    'identifier' => 'Invalid username/email or password.',
                ])
                ->onlyInput('identifier');
        }

        $request->session()->regenerate();
        $request->session()->put([
            'sync_auth_authenticated' => true,
            'sync_auth_user' => [
                'name' => (string) config('sync_auth.name', 'SyncDeck Operator'),
                'identifier' => $this->accountLabel(),
            ],
        ]);

        return redirect()->intended(route('sync.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->session()->forget(['sync_auth_authenticated', 'sync_auth_user']);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('sync.signin')->with('success', 'Signed out successfully.');
    }

    private function identifierMatches(string $identifier): bool
    {
        $expected = collect([
            config('sync_auth.username'),
            config('sync_auth.email'),
        ])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn ($value) => Str::lower(trim((string) $value)))
            ->values()
            ->all();

        if ($expected === []) {
            return false;
        }

        foreach ($expected as $candidate) {
            if (hash_equals($candidate, $identifier)) {
                return true;
            }
        }

        return false;
    }

    private function passwordMatches(string $password): bool
    {
        $configuredHash = trim((string) config('sync_auth.password_hash', ''));

        if ($configuredHash !== '') {
            return Hash::check($password, $configuredHash);
        }

        $configuredPassword = (string) config('sync_auth.password', '');

        if ($configuredPassword === '') {
            return false;
        }

        return hash_equals($configuredPassword, $password);
    }

    private function accountLabel(): string
    {
        $username = trim((string) config('sync_auth.username', ''));
        if ($username !== '') {
            return $username;
        }

        $email = trim((string) config('sync_auth.email', ''));

        return $email !== '' ? $email : 'admin';
    }
}
