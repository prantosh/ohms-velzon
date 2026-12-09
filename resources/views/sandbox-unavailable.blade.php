@extends('layouts.master-without-nav')

@section('title')
    Sandbox Unavailable
@endsection

@section('body')

    <body>
    @endsection
    @section('content')
        <div class="auth-page-wrapper pt-5">
            <div class="auth-page-content">
                <div class="container">
                    <div class="row">
                        <div class="col-lg-12">
                            <div class="text-center pt-4">
                                <h1 class="display-5 fw-medium mt-4">Test sandbox unavailable</h1>
                                <p class="text-muted mb-4">{{ $reason }}</p>

                                @if ($isAdmin)
                                    <a href="{{ route('sandbox.index') }}" class="btn btn-primary me-2">
                                        <i class="ri-flask-line me-1"></i>Open Test Sandbox page
                                    </a>
                                @endif

                                <form method="POST" action="{{ route('logout') }}" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-light"><i class="bx bx-power-off me-1"></i>Log out</button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endsection
