<form id="bulk-archives" method="post" class="well well-sm"
    action="{{ route('device-backups.backups.bulk', ['device' => $deviceId]) }}">
    @csrf
    <input type="hidden" name="page" value="{{ $results->currentPage() }}">
    <div class="form-inline">
        <label for="bulk-action">Selected archives</label>
        <select name="action" id="bulk-action" class="form-control">
            <option value="verify">Check integrity</option>
            <option value="add-tags">Add tags</option>
            <option value="remove-tags">Remove tags</option>
            <option value="protect">Protect</option>
            <option value="unprotect">Remove protection</option>
            <option value="delete">Delete permanently</option>
        </select>
        <label id="bulk-tags" style="display:none">Tags
            <input type="text" name="tags" class="form-control" maxlength="255" placeholder="core, pre-upgrade">
        </label>
        <label id="bulk-confirm" style="display:none">Type DELETE to permanently delete the selection
            <input type="text" name="confirm" class="form-control" autocomplete="off">
        </label>
        <span style="display: inline-block" title="Apply the action to the selected archives">
            <button type="submit" class="btn btn-primary">Apply</button>
        </span>
    </div>
    <label><input type="checkbox" id="bulk-all"> Select all archives on this page</label>
    <span id="bulk-count" aria-live="polite"></span>
    <p class="help-block">Checks run in the background. Protected archives and baselines block the entire deletion.</p>
</form>
<script>
    (() => {
        function update() {
            const form = document.getElementById('bulk-archives');
            if (!form) return;
            const action = document.getElementById('bulk-action');
            const all = document.getElementById('bulk-all');
            const rows = Array.from(document.querySelectorAll('input[form="bulk-archives"]'));
            const count = rows.filter(row => row.checked).length;
            const deleting = action.value === 'delete';
            const tagging = action.value.endsWith('-tags');
            all.checked = count > 0 && count === rows.length;
            all.indeterminate = count > 0 && count < rows.length;
            document.getElementById('bulk-count').textContent = '(' + count + ' selected)';
            document.getElementById('bulk-tags').style.display = tagging ? 'inline-block' : 'none';
            document.getElementById('bulk-confirm').style.display = deleting ? 'inline-block' : 'none';
            form.elements.tags.required = tagging;
            form.elements.confirm.required = deleting;
            form.elements.confirm.value = '';
            form.querySelector('button').disabled = count === 0;
            form.querySelector('button').className = deleting ? 'btn btn-danger' : 'btn btn-primary';
        }
        document.addEventListener('change', event => {
            if (event.target.id === 'bulk-all') {
                document.querySelectorAll('input[form="bulk-archives"]').forEach(row => row.checked = event.target.checked);
            }
            if (event.target.matches('#bulk-action, #bulk-all, input[form="bulk-archives"]')) update();
        });
        document.addEventListener('device-backups:refreshed', update);
        window.addEventListener('pageshow', update);
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', update);
        else update();
    })();
</script>
