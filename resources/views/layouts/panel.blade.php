@push('styles')
    <style>
        .device-backups-panel .pagination > li > a,
        .device-backups-panel .pagination > li > span {
            box-sizing: border-box;
            width: 106px;
            text-align: center;
        }

        .device-backups-panel {
            --section-space: 28px;
            --form-space: 16px;
            --control-gap: 10px;
        }

        .device-backups-panel>h4,
        .device-backups-panel>fieldset+fieldset,
        .device-backups-panel>section,
        .device-backups-panel fieldset.form-group,
        .device-backups-panel #device-backups-settings {
            margin-top: var(--section-space);
        }

        .device-backups-panel>hr {
            margin: var(--section-space) 0;
        }

        .device-backups-panel>h3,
        .device-backups-panel>h2,
        .device-backups-panel .form-group,
        .device-backups-panel legend,
        .device-backups-panel #bulk-archives>.form-inline {
            margin-bottom: var(--form-space);
        }

        .device-backups-panel .backup-history-actions,
        .device-backups-panel .backup-actions,
        .device-backups-panel>.form-inline,
        .device-backups-panel>fieldset>.form-inline,
        .device-backups-panel #bulk-archives>.form-inline {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: var(--control-gap);
        }

        .device-backups-panel>.form-inline,
        .device-backups-panel>fieldset>.form-inline,
        .device-backups-panel .backup-history-actions,
        .device-backups-panel .backup-actions,
        .device-backups-panel .dl-horizontal {
            margin: var(--form-space) 0;
        }

        .device-backups-panel .form-inline>label,
        .device-backups-panel .backup-history-actions>.help-block {
            margin: 0;
        }

        .device-backups-panel .form-inline>*,
        .device-backups-panel .form-inline .form-control {
            min-width: 0;
            max-width: 100%;
        }
        @include('device-backups::layouts.responsive')
    </style>
@endpush

<div class="container-fluid backup-shell">
    <div class="col-sm-12 col-lg-8">
        <div class="panel panel-default">
            <div class="panel-heading">
                @include($plugin->name . '::partials.breadcrumb')
                @isset($refreshView)
                    @include('device-backups::partials.auto-refresh')
                @endisset
            </div>
            <div class="panel-body device-backups-panel">
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
