@if (\Illuminate\Support\Facades\Route::has('device-backups.settings'))
    <a class="btn btn-primary" href="{{ route('device-backups.settings') }}">Open Device Backups Settings</a>
@else
    <p class="alert alert-warning">The Device Backups settings route is unavailable. Run <code>./lnms route:clear</code> from the LibreNMS directory as the LibreNMS service user, then reload this page.</p>
@endif
