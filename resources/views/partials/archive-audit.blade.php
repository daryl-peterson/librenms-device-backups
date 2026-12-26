<section id="backup-audit">
    <h4>Audit log</h4>
    <div class="table-responsive">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th scope="col">Time</th>
                    <th scope="col">User</th>
                    <th scope="col">Archive</th>
                    <th scope="col">Action</th>
                    <th scope="col">Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($audit as $entry)
                    <tr>
                        <td>{{ \DRP\DeviceBackups\Helper::localTime($entry->created_at) }}</td>
                        <td>
                            @if ($entry->user_id === null)
                                System
                            @else
                                {{ $entry->username ?? 'User' }} (#{{ $entry->user_id }})
                            @endif
                        </td>
                        <td>#{{ $entry->result_id }}</td>
                        <td>{{ $entry->action }}</td>
                        <td>
                            @if ($entry->previous_baseline_id !== null)
                                Previous baseline #{{ $entry->previous_baseline_id }}
                            @elseif ($entry->old_tags !== null || $entry->new_tags !== null)
                                {{ $entry->old_tags ?? 'No tags' }} → {{ $entry->new_tags ?? 'No tags' }}
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5">No archive changes recorded for this device.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $audit->links('pagination::simple-bootstrap-3') }}
</section>
