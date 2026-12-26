@php
    $manageUrl = route('device-backups.backups.manage', ['device' => $result->device_id, 'backup' => $result->id]);
@endphp
<details>
    <summary style="cursor: pointer">Manage archive</summary>
    <form method="post" action="{{ $manageUrl }}">
        @csrf
        <label for="tags-{{ $result->id }}">Tags (comma-separated)</label>
        <input class="form-control" id="tags-{{ $result->id }}" name="tags" maxlength="255"
            value="{{ $result->archive_tags }}" placeholder="baseline, pre-upgrade">
        <button class="btn btn-primary btn-sm" name="action" value="tags">Save tags</button>
    </form>
    <form method="post" action="{{ $manageUrl }}">
        @csrf
        <button class="btn btn-default btn-sm" name="action" value="{{ $result->archive_protected ? 'unprotect' : 'protect' }}">
            {{ $result->archive_protected ? 'Remove protection' : 'Protect archive' }}
        </button>
        <p class="help-block">Protect this archive independently of baseline status.</p>
    </form>
    <form method="post" action="{{ $manageUrl }}">
        @csrf
        <label for="notes-{{ $result->id }}">Notes</label>
        <textarea class="form-control" rows="3" id="notes-{{ $result->id }}" name="notes" maxlength="2000">{{ $result->archive_notes }}</textarea>
        <button class="btn btn-default btn-sm" name="action" value="notes">Save notes</button>
    </form>
    <form method="post" action="{{ $manageUrl }}">
        @csrf
        @if ($result->baseline_device_id)
            <button class="btn btn-default btn-sm" name="action" value="clear-baseline">Clear baseline</button>
        @else
            <button class="btn btn-default btn-sm" name="action" value="baseline">
                {{ isset($baseline) ? 'Replace baseline #' . $baseline->id : 'Set known-good baseline' }}
            </button>
        @endif
        <p class="help-block">The current baseline is always protected. Separate protection stays in effect after replacement.</p>
    </form>
    @unless ($result->archive_protected || $result->baseline_device_id)
        <details>
            <summary class="text-danger" style="cursor: pointer">Delete archive…</summary>
            <form method="post" action="{{ $manageUrl }}">
                @csrf
                <label><input type="checkbox" name="confirm" value="1" required>
                    Permanently delete archive #{{ $result->id }} for {{ $result->hostname }} and keep the history entry.
                </label>
                <button class="btn btn-danger btn-sm" name="action" value="delete">Delete permanently</button>
            </form>
        </details>
    @endunless
</details>
