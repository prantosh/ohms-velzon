@extends('layouts.master')

@section('title')
    USG Report Template Master
@endsection

@section('css')

<link href="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.css') }}"
      rel="stylesheet"
      type="text/css" />

<link href="{{ URL::asset('build/libs/ckeditor5/browser/ckeditor5.css') }}"
      rel="stylesheet"
      type="text/css" />

<style>
/*
    The app-wide .ck-editor__editable rule forces a 245px minimum height on
    every CKEditor field. A smaller default here lets each of Clinical
    History/Findings/Impression fit its actual content instead of three
    tall boxes regardless of length; each still grows automatically past
    this minimum as content is typed. resize:vertical + overflow:auto adds
    a native drag handle (bottom-right corner) so the template author can
    also manually shrink or grow a field's box beyond what its content
    alone would produce. Selector has 2 classes (vs. the global rule's 1),
    so it wins despite both being !important.
*/
.template-field-wrap .ck-editor__editable {
    min-height: 60px !important;
    resize: vertical;
    overflow: auto;
}

/* CKEditor's table row/column toolbar renders as a balloon panel appended
   outside the Bootstrap modal (to a shared ck-body container on <body>),
   with a default z-index of 1000 -- lower than Bootstrap 5's own
   .modal (1055), so the modal painted on top of it, making the balloon
   present but invisible and unclickable. */
.ck-balloon-panel {
    z-index: 10000 !important;
}
</style>

@endsection

@section('content')

@component('components.breadcrumb')

    @slot('li_1')
        Diagnostic Test
    @endslot

    @slot('title')
        USG Report Template Master
    @endslot

@endcomponent

<div class="row">

    <div class="col-lg-12">

        <div class="alert alert-info">
            <i class="ri-information-line"></i>
            These are starting-point templates only -- review and adjust the wording to match your own reporting
            standards before relying on them for real patients. Staff can pick one while entering a USG report and
            edit the pre-filled text as needed.
        </div>

        <div class="card">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">

    <div class="d-flex align-items-center gap-3 flex-wrap">

        <div class="d-flex align-items-center">

            <label class="me-2 mb-0 fw-semibold">
                Show
            </label>

            <select id="perPage"
                    class="form-select form-select-sm w-auto">

                <option value="5">5</option>
                <option value="10" selected>10</option>
                <option value="25">25</option>
                <option value="50">50</option>
                <option value="100">100</option>

            </select>

            <span class="ms-2">
                entries
            </span>

        </div>

        <div>
            <input type="text"
                   id="searchInput"
                   class="form-control form-control-sm"
                   placeholder="Search title / study">
        </div>

    </div>

    <div class="d-flex align-items-center gap-2 flex-wrap">

        <button type="button"
                class="btn btn-primary"
                data-bs-toggle="modal"
                data-bs-target="#showModal"
                id="addTemplateBtn">

            <i class="ri-add-line align-bottom me-1"></i>
            Add Template

        </button>

    </div>

</div>

            <div class="card-body">

                <div class="table-responsive">

                    <table class="table table-bordered align-middle"
                           id="templateTable">

                        <thead class="table-light">

                            <tr>

                            <th width="50">
                                <input type="checkbox">
                            </th>

                            <th>Title</th>
                            <th>Study Type</th>
                            <th width="130">Created By</th>
                            <th width="150">Created Date Time</th>
                            <th width="130">Updated By</th>
                            <th width="150">Updated Date Time</th>
                            <th width="120">Status</th>
                            <th width="120">Action</th>

                            </tr>

                        </thead>

                        <tbody>

                        </tbody>

                    </table>

                    <div class="d-flex justify-content-between align-items-center mt-3">

    <div id="pagination-info"></div>

    <div class="d-flex align-items-center gap-2">

        <button class="btn btn-sm btn-primary" id="prevPage">Previous</button>

        <span id="pageNumber">Page 1</span>

        <button class="btn btn-sm btn-primary" id="nextPage">Next</button>

    </div>

</div>

                </div>

            </div>

        </div>

    </div>

</div>

<!-- MODAL -->

<div class="modal fade"
     id="showModal"
     tabindex="-1"
     aria-hidden="true">

    <div class="modal-dialog modal-dialog-centered modal-lg">

        <div class="modal-content">

            <div class="modal-header bg-light p-3">

                <h5 class="modal-title" id="modal-title">
                    Add Template
                </h5>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal">
                </button>

            </div>

            <form class="tablelist-form" enctype="multipart/form-data">

                @csrf

                <input type="hidden" id="edit-id">

                <div class="modal-body">

                    <div class="row">

                        <div class="col-md-12 mb-3 copy-from-wrap">

                            <label class="form-label">
                                Copy From Existing Template
                            </label>

                            <select id="copy-from-field" class="form-select">
                                <option value="">-- Start Blank --</option>
                            </select>

                            <small class="text-muted">
                                Pre-fills every field below from another template -- pick this first, then adjust
                                the Title and wording for the new template.
                            </small>

                        </div>

                        <div class="col-md-6 mb-3">

                            <label class="form-label">
                                Title
                                <span class="text-danger">*</span>
                            </label>

                            <input type="text"
                                   id="title-field"
                                   class="form-control"
                                   maxlength="150"
                                   placeholder="e.g. Normal Study"
                                   required>

                        </div>

                        <div class="col-md-6 mb-3">

                            <label class="form-label">
                                Study Type(s)
                                <span class="text-danger">*</span>
                            </label>

                            <input type="text" id="study-filter" class="form-control form-control-sm mb-1"
                                   placeholder="Filter studies...">
                            <div id="item_code_subs-field" class="border rounded p-2" style="max-height:240px;overflow-y:auto;">
                                @foreach($studies as $study)
                                <div class="form-check">
                                    <input class="form-check-input study-check"
                                           type="checkbox"
                                           name="item_code_subs[]"
                                           id="study-{{ $study->item_code_sub }}"
                                           value="{{ $study->item_code_sub }}">
                                    <label class="form-check-label" for="study-{{ $study->item_code_sub }}">
                                        {{ $study->item_description_sub }}
                                    </label>
                                </div>
                                @endforeach
                            </div>
                            <small class="text-muted">Select every study this template applies to.</small>

                        </div>

                        <div class="col-md-12 mb-3 template-field-wrap">

                            <label class="form-label">
                                Clinical History
                            </label>

                            <textarea id="clinical_history-field"
                                      class="form-control"></textarea>

                        </div>

                        <div class="col-md-12 mb-3 template-field-wrap">

                            <label class="form-label">
                                Findings
                            </label>

                            <textarea id="findings-field"
                                      class="form-control"></textarea>

                        </div>

                        <div class="col-md-12 mb-3 template-field-wrap">

                            <label class="form-label">
                                Impression
                            </label>

                            <textarea id="impression-field"
                                      class="form-control"></textarea>

                        </div>

                        <div class="col-md-6 mb-3">

                            <label class="form-label">
                                Status
                            </label>

                            <select id="status-field" class="form-select">
                                <option value="ACTIVE">ACTIVE</option>
                                <option value="INACTIVE">INACTIVE</option>
                            </select>

                        </div>

                    </div>

                </div>

                <div class="modal-footer">

                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>

                    <button type="submit" class="btn btn-success" id="add-btn">Save Template</button>

                </div>

            </form>

        </div>

    </div>

</div>

@endsection

@section('script')

<script src="{{ URL::asset('build/libs/sweetalert2/sweetalert2.min.js') }}"></script>

<script src="{{ URL::asset('build/libs/ckeditor5/browser/ckeditor5.umd.js') }}"></script>

<script src="{{ URL::asset('build/js/pages/usg-report-template.init.js') }}"></script>

@endsection
