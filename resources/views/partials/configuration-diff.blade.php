@push('styles')
    <style>
        .backup-diff .diff-tools { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 18px; margin: 16px 0; }
        .backup-diff label { margin: 0; cursor: pointer; }
        .backup-diff .diff-block { border: 1px solid #cbd5df; border-radius: 5px; overflow: hidden; margin-bottom: 16px; }
        .backup-diff .diff-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .backup-diff .diff-row > :first-child { border-right: 1px solid #cbd5df; }
        .backup-diff .diff-heading { background: #edf2f7; color: #35465b; }
        .backup-diff .diff-heading strong { padding: 8px 12px; }
        .backup-diff .diff-line { display: grid; grid-template-columns: 5ch 3ch minmax(0, 1fr); padding: 3px 10px;
            font: 14px/1.55 ui-monospace, Consolas, monospace; }
        .backup-diff .diff-number { text-align: right; opacity: .75; user-select: none; }
        .backup-diff .diff-mark { text-align: center; user-select: none; }
        .backup-diff .diff-text { white-space: pre-wrap; overflow-wrap: anywhere; tab-size: 4; }
        .backup-diff .diff-added { background: #dafbe1; color: #14532d; }
        .backup-diff .diff-removed { background: #ffebe9; color: #871b25; }
        .backup-diff .diff-tools strong { padding: 3px 9px; border-radius: 4px; }
        .backup-diff:has(#diff-changes:checked) .diff-context { display: none; }
        .backup-diff:has(#diff-stack:checked) .diff-row { grid-template-columns: minmax(0, 1fr); }
        .backup-diff:has(#diff-stack:checked) .diff-row > :first-child { border-right: 0; }
        .backup-diff:has(#diff-stack:checked) .diff-context > :first-child,
        .backup-diff:has(#diff-stack:checked) .diff-empty { display: none; }
        .backup-diff:has(#diff-stack:checked) .diff-heading { display: flex; flex-wrap: wrap; }
        .backup-diff pre { white-space: pre-wrap; overflow-wrap: anywhere; }
        .backup-diff summary { cursor: pointer; }
        @media print {
            .backup-diff .diff-tools label, .backup-diff details:not([open]) { display: none; }
            .backup-diff .diff-row { break-inside: avoid; }
            .backup-diff .diff-block { overflow: visible; }
            .backup-diff .diff-heading { break-after: avoid; }
            .backup-diff .diff-added, .backup-diff .diff-removed { print-color-adjust: exact; }
        }
        @media screen and (max-width: 767px) {
            .backup-diff .diff-tools { gap: 6px; }
            .backup-diff .diff-tools label { display: flex; align-items: center; gap: 8px; min-height: 44px; width: 100%; }
            .backup-diff .diff-tools input { margin: 0; width: 18px; height: 18px; }
            .backup-diff .diff-tools .stack-option { display: none; }
            .backup-diff .diff-line { padding: 5px 4px; grid-template-columns: 5ch 2ch minmax(0, 1fr); font-size: 13px; }
            .backup-diff summary { padding: 12px 0; }
            .backup-diff .diff-row { grid-template-columns: minmax(0, 1fr); }
            .backup-diff .diff-row > :first-child { border-right: 0; }
            .backup-diff .diff-context > :first-child, .backup-diff .diff-empty { display: none; }
            .backup-diff .diff-heading { display: flex; flex-wrap: wrap; }
        }
    </style>
@endpush

@php
    $added = $removed = 0;
    foreach ($comparison['hunks'] as $block) {
        foreach ($block as $row) {
            if ($row['changed']) {
                $added += (int) isset($row['new']);
                $removed += (int) isset($row['old']);
            }
        }
    }
@endphp
<div class="backup-diff">
    @if ($comparison['truncated'])
        <p class="alert alert-warning">The preview and counts cover the first 3,001 diff lines. Open the full diff below for all changes.</p>
    @endif
    <div class="diff-tools">
        <strong class="diff-added">+ {{ $added }} added</strong>
        <strong class="diff-removed">− {{ $removed }} removed</strong>
        <label><input type="checkbox" id="diff-changes"> Changes only</label>
        <label class="stack-option"><input type="checkbox" id="diff-stack"> Stack lines</label>
    </div>
    <p>Recognized secrets appear as <code>[redacted]</code>. Line numbers refer to the filtered configurations.</p>
    @foreach ($comparison['hunks'] as $block)
        <section class="diff-block">
            <div class="diff-row diff-heading">
                <strong>− From #{{ $previous->id }}</strong>
                <strong>+ To #{{ $latest->id }}</strong>
            </div>
            @foreach ($block as $row)
                <div @class(['diff-row', 'diff-context' => !$row['changed']])>
                    @foreach (['old' => 'removed', 'new' => 'added'] as $side => $kind)
                        @if (isset($row[$side]))
                            <div class="diff-line {{ $row['changed'] ? 'diff-' . $kind : '' }}">
                                <span class="diff-number">{{ $row[$side]['number'] }}</span>
                                <strong class="diff-mark">{{ $row['changed'] ? ($side === 'old' ? '−' : '+') : '' }}</strong>
                                <span class="diff-text">{{ $row[$side]['text'] }}</span>
                            </div>
                        @else
                            <div class="diff-empty" aria-hidden="true"></div>
                        @endif
                    @endforeach
                </div>
            @endforeach
        </section>
    @endforeach
    <details>
        <summary>Full unified diff</summary>
        <pre>{{ $diff }}</pre>
    </details>
</div>
