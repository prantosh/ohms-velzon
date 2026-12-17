@extends('layouts.master')

@section('title')
    Doctor Booking Dashboard
@endsection

@section('css')
<style>
    .date-chip { display:inline-flex; flex-direction:column; align-items:center; min-width:74px;
        padding:6px 10px; margin:0 6px 8px 0; border:1px solid var(--vz-border-color); border-radius:8px;
        background:var(--vz-card-bg); line-height:1.2; }
    .date-chip .d  { font-weight:600; font-size:.9rem; }
    .date-chip .w  { font-size:.7rem; color:var(--vz-secondary-color); text-transform:uppercase; }
    .date-chip .n  { font-size:.75rem; margin-top:2px; }
    .date-chip.today { border-color:var(--vz-success); background:rgba(10,179,156,.08); }
    .doc-avatar { width:44px; height:44px; border-radius:50%; display:flex; align-items:center;
        justify-content:center; font-weight:600; background:rgba(64,81,137,.12); color:#405189; }
</style>
@endsection

@section('content')

@component('components.breadcrumb')
    @slot('li_1') Appointment @endslot
    @slot('title') Doctor Booking Dashboard @endslot
@endcomponent

<div class="alert alert-info">
    <i class="ri-dashboard-line"></i>
    Doctors with booked patients and the dates on which they sit. Cancelled appointments are not counted.
    Future includes today; Past covers the last 3 months
    ({{ $pastFrom->format('d M Y') }} – {{ $today->copy()->subDay()->format('d M Y') }}).
</div>

<ul class="nav nav-tabs nav-tabs-custom mb-3" role="tablist">
    <li class="nav-item">
        <a class="nav-link active" data-bs-toggle="tab" href="#tab-future" role="tab">
            Future (incl. today) <span class="badge bg-primary ms-1">{{ $upcoming->count() }}</span>
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link" data-bs-toggle="tab" href="#tab-past" role="tab">
            Past (3 months) <span class="badge bg-secondary ms-1">{{ $past->count() }}</span>
        </a>
    </li>
</ul>

<div class="tab-content">
    <div class="tab-pane active" id="tab-future" role="tabpanel">
        @include('partials.doctor-booking-cards', ['groups' => $upcoming, 'empty' => 'No upcoming bookings.'])
    </div>
    <div class="tab-pane" id="tab-past" role="tabpanel">
        @include('partials.doctor-booking-cards', ['groups' => $past, 'empty' => 'No bookings in the last 3 months.'])
    </div>
</div>

@endsection
