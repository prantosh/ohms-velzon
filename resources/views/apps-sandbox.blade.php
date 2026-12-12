@extends('layouts.master')

@section('title')
    Test Sandbox
@endsection

@section('content')

@component('components.breadcrumb')
    @slot('li_1')
        Admin
    @endslot
    @slot('title')
        Test Sandbox
    @endslot
@endcomponent

<div class="alert alert-info">
    <i class="ri-information-line"></i>
    Test users work in a <strong>separate copy of the database</strong>. Nothing they do reaches live data, reports or
    accounts, and no WhatsApp or email is sent. Only Admins can see their activity, using <strong>Sandbox view</strong> below.
    Refreshing replaces the sandbox with a fresh copy of live data; test activity since the last refresh is saved as CSV first.
</div>

@if (session('sandbox_message'))
    <div class="alert alert-success">{{ session('sandbox_message') }}</div>
@endif
@if (session('sandbox_error'))
    <div class="alert alert-danger">{{ session('sandbox_error') }}</div>
@endif
@if (isset($errors) && $errors->any())
    <div class="alert alert-danger">{{ implode(' ', $errors->all()) }}</div>
@endif

@if (!$configured)
    <div class="alert alert-warning">
        <strong>Not set up.</strong> Create an empty MySQL database on the server (for example <code>ohms_sandbox</code>),
        give the application's database user full access to it, then add <code>SANDBOX_DB_DATABASE=ohms_sandbox</code>
        to <code>.env</code>.
    </div>
@endif

@if (!$hasColumn)
    <div class="alert alert-warning">
        Run the pending database migration (<a href="{{ route('system-migration.index') }}">Database Migrations</a>)
        to enable test users.
    </div>
@endif

<div class="row">

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Sandbox data</h5></div>
            <div class="card-body">

                <p class="mb-1"><span class="text-muted">Database:</span> <code>{{ $sandboxDatabase ?: '—' }}</code></p>
                <p class="mb-1">
                    <span class="text-muted">Copy of live data as of:</span>
                    <strong id="lastRefreshedAt">{{ $lastRefreshedAt ? $lastRefreshedAt->format('d-m-Y h:i A') : 'never refreshed' }}</strong>
                </p>

                <div id="refreshProgress" class="mt-3" @if (!$refreshing) style="display:none" @endif>
                    <div class="d-flex justify-content-between small mb-1">
                        <span id="refreshStep">{{ $refreshing['step'] ?? 'Starting' }}</span>
                        <span id="refreshCount">
                            @if ($refreshing && ($refreshing['total'] ?? 0) > 0)
                                {{ $refreshing['done'] }} / {{ $refreshing['total'] }} tables
                            @endif
                        </span>
                    </div>
                    <div class="progress" style="height: 8px;">
                        <div id="refreshBar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar"
                             style="width: {{ $refreshing && ($refreshing['total'] ?? 0) > 0 ? round($refreshing['done'] / $refreshing['total'] * 100) : 3 }}%"></div>
                    </div>
                    <div class="small text-muted mt-1">Test users are blocked until the refresh finishes.</div>
                </div>

                @if ($lastError)
                    <div class="alert alert-danger mt-3 mb-0"><strong>Last refresh failed:</strong> {{ $lastError }}</div>
                @endif

                <form method="POST" action="{{ route('sandbox.refresh') }}" class="mt-3"
                      onsubmit="return confirm('Replace the sandbox with a fresh copy of live data?\n\nTest activity since the last refresh is saved as CSV first, then removed from the sandbox. Test users are blocked for a few minutes. Best done when the clinic is quiet.');">
                    @csrf
                    <button class="btn btn-danger" type="submit" @disabled(!$configured || $refreshing)>
                        <i class="ri-refresh-line"></i> Refresh sandbox now
                    </button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Your Sandbox view</h5></div>
            <div class="card-body">
                <p class="text-muted">
                    Turn on to browse and work in the sandbox with your Admin rights -- every screen and report then shows
                    sandbox data, marked by a red bar at the bottom. Turn it off here to return to live data.
                </p>
                <form method="POST" action="{{ route('sandbox.toggle-view') }}">
                    @csrf
                    @if ($viewOn)
                        <button class="btn btn-success" type="submit"><i class="ri-eye-off-line"></i> Turn Sandbox view off (back to live data)</button>
                    @else
                        <button class="btn btn-warning" type="submit" @disabled(!$configured || !$lastRefreshedAt || $refreshing)>
                            <i class="ri-eye-line"></i> Turn Sandbox view on
                        </button>
                    @endif
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Test users ({{ count($testUsers) }})</h5></div>
            <div class="card-body">

                @forelse ($testUsers as $u)
                    <div class="d-flex justify-content-between align-items-center border-bottom py-2">
                        <div>
                            <strong>{{ $u->name }}</strong>
                            <span class="badge bg-secondary ms-1">{{ $u->role }}</span>
                            <div class="small text-muted">{{ $u->email }}</div>
                        </div>
                        <form method="POST" action="{{ route('sandbox.test-user') }}"
                              onsubmit="return confirm('Make {{ addslashes($u->name) }} a normal user again? From their next click they work on LIVE data.');">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $u->id }}">
                            <input type="hidden" name="is_test_user" value="0">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Remove</button>
                        </form>
                    </div>
                @empty
                    <div class="text-muted">No test users yet.</div>
                @endforelse

                @if ($hasColumn)
                    <form method="POST" action="{{ route('sandbox.test-user') }}" class="mt-3 d-flex gap-2"
                          onsubmit="return confirm('Make this user a test user? Everything they do from now on stays in the sandbox and they cannot see live data.');">
                        @csrf
                        <input type="hidden" name="is_test_user" value="1">
                        <select name="user_id" class="form-select" required>
                            <option value="">Select a user to make a test user…</option>
                            @foreach ($otherUsers as $u)
                                <option value="{{ $u->id }}">{{ $u->name }} ({{ $u->role }}) — {{ $u->email }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-primary text-nowrap" type="submit">Add</button>
                    </form>
                    <div class="small text-muted mt-2">
                        Create a separate login for each role you want to test (e.g. "TEST Reception") in User Master first.
                        Admins can't be test users -- they use Sandbox view.
                    </div>
                @endif
            </div>
        </div>

        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">Saved test activity</h5></div>
            <div class="card-body">
                @forelse ($exports as $e)
                    <div class="d-flex justify-content-between align-items-center border-bottom py-2">
                        <div>
                            <a href="{{ route('sandbox.download', $e['name']) }}">{{ $e['name'] }}</a>
                            @if (in_array($e['name'], $lastExport, true))
                                <span class="badge bg-info ms-1">last refresh</span>
                            @endif
                        </div>
                        <span class="small text-muted text-nowrap">{{ $e['modified'] }} · {{ $e['size_kb'] }} KB</span>
                    </div>
                @empty
                    <div class="text-muted">Nothing saved yet. Each refresh saves invoices, invoice lines, transactions,
                        doctor payables and appointments created in the sandbox since the previous refresh.</div>
                @endforelse
            </div>
        </div>
    </div>
</div>

@endsection

@section('script')
<script>
(function () {
    var refreshing = {{ $refreshing ? 'true' : 'false' }};

    if (!refreshing) {
        return;
    }

    var failures = 0;
    var ticks = 0;
    var poll = setInterval(function () {
        ticks++;

        // Safety net: whatever the status calls do, re-read the page every
        // 60s so a finished refresh can never leave a stale progress bar.
        if (ticks % 20 === 0) {
            window.location.reload();
            return;
        }

        $.ajax({
            url: '{{ route('sandbox.status') }}',
            dataType: 'json',
            cache: false,
            timeout: 10000
        }).done(function (s) {
            failures = 0;

            if (!s.refreshing) {
                clearInterval(poll);
                window.location.reload();
                return;
            }

            var r = s.refreshing;
            $('#refreshStep').text(r.step || 'Working');

            if (r.total > 0) {
                $('#refreshCount').text(r.done + ' / ' + r.total + ' tables');
                $('#refreshBar').css('width', Math.max(3, Math.round(r.done / r.total * 100)) + '%');
            }
        }).fail(function () {
            // Status unreachable (timeout, logged out, server error): the
            // refresh itself may well have finished, so reload to find out.
            if (++failures >= 3) {
                clearInterval(poll);
                window.location.reload();
            }
        });
    }, 3000);
})();
</script>
@endsection
