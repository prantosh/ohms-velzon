{{--
    HEADER (shared across all PDF reports/invoices)
    Usage: @include('partials.pdf-header', ['reportTitle' => 'TEST REPORT'])
    Optional 'headerColor' (default '#000') -- pass '#003399' for the
    patient-facing colour invoices.
    Optional 'compact' (default false) -- shrinks the badge images and
    drops the web/phone line, for PDFs (e.g. the prescription pad) that
    need to save vertical space for content below the header.
    Optional 'badgeHeight' -- explicit override in px for the badge image
    height, for pages tighter than 'compact' alone accounts for (e.g. the
    diagnostic invoice's SHORT/half-A4 page). Defaults to 35 (compact) or
    55 (normal) when not passed.
    Optional 'watermarkWidth' / 'watermarkTop' (default 380 / 280, tuned
    for A4) -- override for smaller page sizes, e.g. the diagnostic
    invoice's SHORT page, so the watermark stays proportionate instead of
    dominating the page.
--}}
@php
    $isCompact = $compact ?? false;
    $badgeHeight = $badgeHeight ?? ($isCompact ? 35 : 55);
    $watermarkWidth = $watermarkWidth ?? 380;
    $watermarkTop = $watermarkTop ?? 280;
@endphp

{{-- WATERMARK -- position:fixed repeats this on every page. Placed before
     the header table so it paints behind everything that follows.
     Pass 'omitWatermark' => true when the caller wraps this header in its own
     position:fixed block and draws the watermark itself. --}}
@unless($omitWatermark ?? false)
<div style="
    position: fixed;
    top: {{ $watermarkTop }}px;
    left: 0;
    right: 0;
    text-align: center;
    opacity: 0.08;
">
    <img
        src="{{ public_path('images/abssrk_logo_pdf.png') }}"
        style="width: {{ $watermarkWidth }}px;">
</div>
@endunless

<table style="border:none; margin:0;">

    <tr>

        <td
            style="
                width:15%;
                border:none;
                text-align:left;
                vertical-align:middle;
            ">

            <img
                src="{{ public_path('images/iso_pdf.jpg') }}"
                style="height:{{ $badgeHeight }}px;">

        </td>

        <td
            style="
                width:70%;
                border:none;
                text-align:center;
                vertical-align:middle;
            ">

            <h3
                style="
                    margin:0;
                    color:{{ $headerColor ?? '#000' }};
                ">

                Dr. Amitava Basu Smriti Swastha Raksha Kendra

            </h3>

            <h4
                style="
                    margin:2px 0;
                    color:{{ $headerColor ?? '#000' }};
                ">

                Srayan Apartment, 19, M B Road,
                Kolkata - 700049

            </h4>

            @unless($isCompact)
            <h6 style="margin:2px 0;">

                Web: www.abssrk.online; Phone: (033)2513-7070/7439, 2539-2009  Mob:&nbsp;8585882287/9051132429/9051129713/9038721959

            </h6>
            @endunless

        </td>

        <td
            style="
                width:15%;
                border:none;
                text-align:right;
                vertical-align:middle;
            ">

            <img
                src="{{ public_path('images/nabl_pdf.jpg') }}"
                style="height:{{ $badgeHeight }}px;">

        </td>

    </tr>

    <tr>

        <td colspan="3"
            style="
                border:none;
                text-align:center;
                padding-top:2px;
                padding-bottom:0;
            ">

            <h3
                style="
                    margin:0;
                    color:{{ $headerColor ?? '#000' }};
                ">

                {{ $reportTitle }}

            </h3>

        </td>

    </tr>

    <tr>

        <td colspan="3"
            style="
                border:none;
                text-align:right;
                padding-top:2px;
                padding-bottom:0;
                font-size:9px;
                color:#555;
            ">

            @if(!empty($reportSubtitle))
            <table style="width:100%; margin:0; border:none;">
                <tr>
                    <td style="width:30%; border:none; padding:0;"></td>
                    <td style="width:40%; border:none; padding:0; text-align:center; color:#000;">{{ $reportSubtitle }}</td>
                    <td style="width:30%; border:none; padding:0; text-align:right; color:#555;">Printed On: {{ now()->format('d-m-Y h:i A') }}</td>
                </tr>
            </table>
            @else
            Printed On: {{ now()->format('d-m-Y h:i A') }}
            @endif

        </td>

    </tr>

</table>
