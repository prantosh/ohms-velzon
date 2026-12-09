<?php

namespace App\Http\Controllers;

use App\Services\SandboxRefresher;
use App\Support\Sandbox;
use App\Support\SandboxState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Admin-only control page for the test sandbox (see App\Support\Sandbox):
 * who is a test user, refreshing the sandbox from production, the Admin's
 * own "Sandbox view" switch, and the CSV exports of test activity saved
 * before each refresh.
 *
 * Its routes (system/sandbox/...) are exempt from the SandboxMode
 * middleware, so this page always works on production -- including for an
 * Admin whose Sandbox view is on.
 */
class SandboxController extends Controller
{
    private function ensureAdmin(): void
    {
        if (optional(Auth::user())->role !== 'Admin') {
            abort(403, 'Only an Admin can manage the test sandbox.');
        }
    }

    /** Production users table, explicitly -- never the sandbox copy. */
    private function productionUsers()
    {
        return DB::connection('mysql')->table('users');
    }

    public function index()
    {
        $this->ensureAdmin();

        $state = SandboxState::all();

        $exports = collect(File::exists(SandboxState::exportsDir()) ? File::files(SandboxState::exportsDir()) : [])
            ->filter(fn ($f) => $f->getExtension() === 'csv')
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->map(fn ($f) => [
                'name' => $f->getFilename(),
                'size_kb' => max(1, (int) round($f->getSize() / 1024)),
                'modified' => date('d-m-Y h:i A', $f->getMTime()),
            ])
            ->values();

        $hasColumn = \Illuminate\Support\Facades\Schema::connection('mysql')->hasColumn('users', 'is_test_user');

        $users = $hasColumn
            ? $this->productionUsers()
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'status', 'is_test_user'])
            : collect();

        return view('apps-sandbox', [
            'configured' => Sandbox::isConfigured(),
            'sandboxDatabase' => config('database.connections.sandbox.database'),
            'hasColumn' => $hasColumn,
            'lastRefreshedAt' => SandboxState::lastRefreshedAt(),
            'refreshing' => SandboxState::refreshing(),
            'lastError' => $state['last_error'] ?? null,
            'lastExport' => $state['last_export'] ?? [],
            'exports' => $exports,
            'testUsers' => $users->where('is_test_user', 1)->values(),
            'otherUsers' => $users->where('is_test_user', '!=', 1)->where('role', '!=', 'Admin')->values(),
            'viewOn' => (bool) session(Sandbox::SESSION_VIEW_KEY, false),
        ]);
    }

    /** Polled by the page while a refresh runs. */
    public function status()
    {
        $this->ensureAdmin();

        $state = SandboxState::all();

        return response()->json([
            'refreshing' => SandboxState::refreshing(),
            'last_refreshed_at' => optional(SandboxState::lastRefreshedAt())->format('d-m-Y h:i A'),
            'last_error' => $state['last_error'] ?? null,
        ]);
    }

    public function refresh()
    {
        $this->ensureAdmin();

        $refresher = app(SandboxRefresher::class);

        try {
            $refresher->begin(Auth::id());
        } catch (Throwable $e) {
            return redirect()->route('sandbox.index')->with('sandbox_error', $e->getMessage());
        }

        Log::info('Sandbox refresh started from web', ['user_id' => Auth::id()]);

        // Copying a few hundred MB takes minutes -- far past a browser or
        // proxy timeout -- so it runs after the response is sent and the
        // page polls status() for progress.
        dispatch(fn () => app(SandboxRefresher::class)->run())->afterResponse();

        return redirect()->route('sandbox.index')
            ->with('sandbox_message', 'Refresh started. Test users are blocked until it finishes.');
    }

    public function toggleView(Request $request)
    {
        $this->ensureAdmin();

        $turnOn = !session(Sandbox::SESSION_VIEW_KEY, false);

        if ($turnOn && ($reason = Sandbox::unavailableReason()) !== null) {
            return redirect()->route('sandbox.index')->with('sandbox_error', $reason);
        }

        session([Sandbox::SESSION_VIEW_KEY => $turnOn]);

        Log::info('Sandbox view ' . ($turnOn ? 'on' : 'off'), ['user_id' => Auth::id()]);

        return $turnOn
            ? redirect()->route('root')
            : redirect()->route('sandbox.index')->with('sandbox_message', 'Sandbox view is off -- you are back on live data.');
    }

    public function setTestUser(Request $request)
    {
        $this->ensureAdmin();

        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'is_test_user' => ['required', 'boolean'],
        ]);

        $user = $this->productionUsers()->where('id', $validated['user_id'])->first(['id', 'name', 'role']);

        if (!$user) {
            return redirect()->route('sandbox.index')->with('sandbox_error', 'User not found.');
        }

        // An Admin flagged as a tester would lose access to live data and
        // to this page's protections -- Admins use Sandbox view instead.
        if ($user->role === 'Admin') {
            return redirect()->route('sandbox.index')
                ->with('sandbox_error', 'An Admin cannot be a test user. Use "Sandbox view" instead.');
        }

        $this->productionUsers()
            ->where('id', $user->id)
            ->update(['is_test_user' => $validated['is_test_user'] ? 1 : 0]);

        Log::info('Sandbox test user ' . ($validated['is_test_user'] ? 'added' : 'removed'), [
            'by' => Auth::id(),
            'user_id' => $user->id,
        ]);

        return redirect()->route('sandbox.index')->with(
            'sandbox_message',
            $validated['is_test_user']
                ? "{$user->name} is now a test user: from their next click everything they do stays in the sandbox."
                : "{$user->name} is no longer a test user and works on live data again."
        );
    }

    public function download(string $file)
    {
        $this->ensureAdmin();

        $name = basename($file);
        $path = SandboxState::exportsDir() . DIRECTORY_SEPARATOR . $name;

        if ($name !== $file || !str_ends_with($name, '.csv') || !File::exists($path)) {
            abort(404);
        }

        return response()->download($path);
    }
}
