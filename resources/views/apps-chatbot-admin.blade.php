@extends('layouts.master')

@section('title')
    Chatbot Tools
@endsection

@section('content')

@component('components.breadcrumb')
    @slot('li_1')
        Admin
    @endslot
    @slot('title')
        Chatbot Tools
    @endslot
@endcomponent

@if($result)
    <div class="card"><div class="card-body">
        <h6>Result</h6>
        <pre class="mb-0" style="white-space:pre-wrap">{{ $result }}</pre>
    </div></div>
@endif

<div class="card">
    <div class="card-header"><h5 class="mb-0">Bot mode</h5></div>
    <div class="card-body">
        <p class="text-muted mb-2">
            <strong>Off</strong>: the bot never replies (messages are still recorded).
            <strong>Test</strong>: replies only to the numbers listed below.
            <strong>Live</strong>: replies to everyone. Switch off or limit the old WATI "Doctor Appointment" chatbot before going Live,
            otherwise patients get two replies.
        </p>
        <form method="POST" action="{{ route('chatbot-admin.settings') }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-auto">
                <label class="form-label">Mode</label>
                <select name="mode" class="form-select">
                    @foreach(['off' => 'Off', 'test' => 'Test numbers only', 'live' => 'Live (everyone)'] as $v => $l)
                        <option value="{{ $v }}" @selected($mode === $v)>{{ $l }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label">Test numbers (10 digits, comma separated)</label>
                <input type="text" name="test_numbers" class="form-control" value="{{ $testNumbers }}">
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" onclick="return confirm('Change the chatbot mode?')">Save</button>
            </div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h5 class="mb-0">AI replies</h5></div>
    <div class="card-body">
        <p class="text-muted">Answers typed questions that the menu does not understand, using only the text below and the doctor timings. The bot mode above still applies. Limits: 10 AI replies a day per number, 300 in all. The patient's message is sent to Anthropic (Claude) to write the reply.</p>
        <form method="POST" action="{{ route('chatbot-admin.ai') }}">
            @csrf
            <div class="mb-2" style="max-width:220px">
                <label class="form-label">AI replies</label>
                <select name="ai_enabled" class="form-select">
                    <option value="0" @selected(!$aiEnabled)>Off</option>
                    <option value="1" @selected($aiEnabled)>On</option>
                </select>
            </div>
            <div class="mb-2">
                <label class="form-label">Clinic information (hours, address, report timing, test preparation, rates)</label>
                <textarea name="clinic_info" class="form-control" rows="10" maxlength="10000">{{ old('clinic_info', $clinicInfo) }}</textarea>
            </div>
            @error('clinic_info') <div class="text-danger mb-2">{{ $message }}</div> @enderror
            <button class="btn btn-primary">Save</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h5 class="mb-0">Blocked numbers</h5></div>
    <div class="card-body">
        <p class="text-muted">The bot ignores these numbers completely (their messages are still recorded). Limits that apply to everyone: 6 upcoming and 3 new bookings a day per number, and 40 messages in 10 minutes.</p>
        <form method="POST" action="{{ route('chatbot-admin.block') }}" class="row g-2 align-items-end mb-3">
            @csrf
            <div class="col-auto">
                <input type="text" name="mobile" class="form-control" maxlength="10" pattern="\d{10}" placeholder="10-digit mobile" required>
            </div>
            <div class="col-auto">
                <button class="btn btn-danger" onclick="return confirm('Block this number from the chatbot?')">Block</button>
            </div>
        </form>
        @forelse($blocked as $b)
            <form method="POST" action="{{ route('chatbot-admin.unblock') }}" class="d-inline-block me-2 mb-2">
                @csrf
                <input type="hidden" name="mobile" value="{{ $b }}">
                <span class="badge bg-danger-subtle text-danger fs-12 me-1">{{ $b }}</span>
                <button class="btn btn-sm btn-outline-secondary">Unblock</button>
            </form>
        @empty
            <span class="text-muted">No blocked numbers.</span>
        @endforelse
    </div>
</div>

<div class="card">
    <div class="card-header"><h5 class="mb-0">Waiting for staff</h5></div>
    <div class="card-body table-responsive">
        <table class="table table-sm table-bordered mb-0">
            <thead><tr><th>Mobile</th><th>Last message</th><th></th></tr></thead>
            <tbody>
            @forelse($waiting as $w)
                <tr>
                    <td>{{ $w->mobile }}</td>
                    <td>{{ $w->last_activity_at }}</td>
                    <td>
                        <form method="POST" action="{{ route('chatbot-admin.release', $w->id) }}" class="d-inline">
                            @csrf
                            <button class="btn btn-sm btn-outline-secondary">Done - let the bot reply again</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="3" class="text-center text-muted">Nobody is waiting.</td></tr>
            @endforelse
            </tbody>
        </table>
        <p class="text-muted small mb-0 mt-2">While a chat is here the bot stays silent. Reply from the WATI inbox, then release it. It also releases itself 12 hours after the hand-off.</p>
    </div>
</div>

<div class="card">
    <div class="card-header"><h5 class="mb-0">WATI send test</h5></div>
    <div class="card-body">
        <p class="text-muted">Sends one test WhatsApp message. The number must have messaged the clinic in the last 24 hours.</p>
        <form method="POST" action="{{ route('chatbot-admin.send-test') }}" class="row g-2 align-items-end">
            @csrf
            <div class="col-auto">
                <label class="form-label">Mobile (10 digits)</label>
                <input type="text" name="mobile" class="form-control" maxlength="10" pattern="\d{10}" required value="{{ old('mobile') }}">
            </div>
            <div class="col-auto">
                <label class="form-label">Message</label>
                <select name="kind" class="form-select">
                    <option value="text">Plain text</option>
                    <option value="buttons">Reply buttons (3)</option>
                    <option value="list">List message</option>
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary" onclick="return confirm('Send a real WhatsApp message to this number?')">Send test</button>
            </div>
        </form>
        @error('mobile') <div class="text-danger mt-2">{{ $message }}</div> @enderror
    </div>
</div>

<div class="card">
    <div class="card-header"><h5 class="mb-0">Recent chat messages (last 50)</h5></div>
    <div class="card-body table-responsive">
        <table class="table table-sm table-bordered mb-0">
            <thead><tr><th>#</th><th>Time</th><th>Mobile</th><th>Dir</th><th>Type</th><th>Text</th><th>Reply id</th></tr></thead>
            <tbody>
            @forelse($messages as $m)
                <tr>
                    <td>{{ $m->id }}</td>
                    <td>{{ $m->created_at }}</td>
                    <td>{{ $m->mobile }}</td>
                    <td>{{ $m->direction }}</td>
                    <td>{{ $m->message_type }}</td>
                    <td>{{ $m->body }}</td>
                    <td>{{ $m->reply_id }}</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-center text-muted">No messages yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@endsection
