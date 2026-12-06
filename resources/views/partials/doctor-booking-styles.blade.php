{{-- Specialisation buttons + doctor card styles, shared by the staff booking screen and the public booking page. --}}
<style>
    .spec-btn {
        width: 285px;
        padding: 9px 15px;
        line-height: 1.2;
        font-size: 1.05rem;
    }
    .spec-btn .spec-icon {
        width: 3rem;
        height: 3rem;
    }
    .spec-btn .spec-icon .avatar-title {
        font-size: 27px;
        transition: transform .1s ease, box-shadow .1s ease;
    }
    .spec-btn:hover {
        transform: translateY(-1px);
        box-shadow: 0 2px 6px rgba(0, 0, 0, .08);
    }
    .spec-btn.active {
        background-color: var(--vz-primary) !important;
        border-color: var(--vz-primary) !important;
        color: #fff !important;
    }
    .spec-btn.active .avatar-title {
        background-color: rgba(255, 255, 255, .2) !important;
        color: #fff !important;
    }
    @media (max-width: 575.98px) {
        .spec-btn { width: calc(50% - .25rem); }
    }

    /* ---------- Doctor cards ---------- */
    .doc-card {
        display: flex;
        flex-direction: column;
        background: #fff;
        border-radius: 14px;
        overflow: hidden;
        box-shadow: 0 4px 18px rgba(64, 81, 137, .10);
        border: 1px solid rgba(64, 81, 137, .08);
        transition: transform .15s ease, box-shadow .15s ease;
    }
    .doc-card:hover {
        transform: translateY(-3px);
        box-shadow: 0 10px 28px rgba(64, 81, 137, .18);
    }
    .doc-card-head {
        position: relative;
        overflow: hidden;
        padding: 20px 20px 18px;
        text-align: center;
        background: linear-gradient(135deg, #6a4fc7 0%, #8c68cd 45%, #3b82c4 100%);
        color: #fff;
    }
    .doc-card-watermark {
        position: absolute;
        right: -10px;
        bottom: -22px;
        font-size: 96px;
        opacity: .12;
        line-height: 1;
        pointer-events: none;
    }
    .doc-card-name {
        position: relative;
        color: #fff;
        font-family: Georgia, 'Times New Roman', serif;
        font-size: 1.2rem;
        font-weight: 700;
        letter-spacing: .3px;
        margin-bottom: 8px;
        text-shadow: 0 1px 2px rgba(0, 0, 0, .15);
    }
    .doc-card-spec {
        position: relative;
        display: inline-block;
        padding: 3px 12px;
        border-radius: 50px;
        background: rgba(255, 255, 255, .2);
        border: 1px solid rgba(255, 255, 255, .35);
        font-size: .72rem;
        font-weight: 600;
        letter-spacing: 1.2px;
        text-transform: uppercase;
    }
    .doc-card-body {
        display: flex;
        flex-direction: column;
        flex: 1;
        padding: 16px 18px 18px;
    }
    .doc-card-qual {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        padding: 8px 12px;
        margin-bottom: 14px;
        border-radius: 8px;
        background: #f6f3fd;
        color: #4a3a8a;
        font-weight: 500;
        font-style: italic;
    }
    .doc-card-qual i {
        font-size: 1.1rem;
        font-style: normal;
        color: #8c68cd;
    }
    .doc-card-label {
        font-size: .7rem;
        font-weight: 700;
        letter-spacing: 1.2px;
        text-transform: uppercase;
        color: #878a99;
        margin-bottom: 6px;
    }
    .doc-card-days {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 16px;
    }
    .doc-day-chip {
        display: inline-flex;
        border-radius: 6px;
        overflow: hidden;
        font-size: .75rem;
        border: 1px solid #d9e4f5;
    }
    .doc-day-name {
        padding: 3px 7px;
        background: #3b82c4;
        color: #fff;
        font-weight: 600;
    }
    .doc-day-time {
        padding: 3px 8px;
        background: #eef4fb;
        color: #2d4f73;
        font-weight: 500;
    }
    .doc-book-chip {
        display: inline-flex;
        border-radius: 6px;
        overflow: hidden;
        font-size: .75rem;
        border: 1px solid #cdebd9;
    }
    .doc-book-date {
        padding: 3px 7px;
        background: #e8f6ee;
        color: #23714a;
        font-weight: 500;
    }
    .doc-book-count {
        padding: 3px 8px;
        background: #2f9e64;
        color: #fff;
        font-weight: 700;
    }
    .doc-book-chip.is-today .doc-book-date {
        background: #fff4e0;
        color: #a85f00;
    }
    .doc-book-chip.is-today {
        border-color: #f7d9a6;
    }
    .doc-book-chip.is-today .doc-book-count {
        background: #f08c00;
    }
    .doc-stat {
        height: 100%;
        padding: 8px 10px;
        border-radius: 10px;
        text-align: center;
    }
    .doc-stat-label {
        font-size: .68rem;
        font-weight: 600;
        letter-spacing: .8px;
        text-transform: uppercase;
        opacity: .8;
    }
    .doc-stat-value {
        font-size: 1.15rem;
        font-weight: 700;
    }
    .doc-stat-exp {
        background: #fff4e5;
        color: #b26a00;
    }
    .doc-stat-fee {
        background: #e7f8f0;
        color: #0a8754;
    }
    .doc-book-btn {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        border: 0;
        border-radius: 12px;
        padding: 14px 16px;
        font-size: 1.05rem;
        font-weight: 700;
        letter-spacing: 1px;
        text-transform: uppercase;
        color: #fff !important;
        text-shadow: 0 1px 2px rgba(0, 0, 0, .2);
        background: linear-gradient(135deg, #ff9f1a 0%, #f06548 100%);
        box-shadow: 0 6px 16px rgba(240, 101, 72, .45);
        transition: transform .12s ease, box-shadow .12s ease, filter .12s ease;
    }
    .doc-book-btn i {
        font-size: 1.35rem;
        text-shadow: none;
    }
    .doc-book-btn .doc-book-arrow {
        transition: transform .15s ease;
    }
    .doc-book-btn:hover,
    .doc-book-btn:focus {
        color: #fff !important;
        filter: brightness(1.06);
        transform: translateY(-2px);
        box-shadow: 0 10px 22px rgba(240, 101, 72, .55);
    }
    .doc-book-btn:hover .doc-book-arrow {
        transform: translateX(5px);
    }
    .doc-book-btn:active {
        transform: translateY(0);
        box-shadow: 0 3px 8px rgba(240, 101, 72, .45);
    }
</style>
