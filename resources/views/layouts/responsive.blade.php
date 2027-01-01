.backup-mobile-nav { display: none; }
.backup-nav-link { display: inline-block; white-space: nowrap; }

@media screen and (max-width: 991px) {
    .backup-shell > .col-sm-12 { padding-inline: 0; }
    .backup-shell .backup-desktop-nav { display: none; }
    .backup-mobile-nav { display: block; width: 100%; }
    .backup-mobile-nav summary {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 4px;
        min-height: 44px;
        list-style: none;
        cursor: pointer;
    }
    .backup-mobile-nav summary::-webkit-details-marker { display: none; }
    .backup-mobile-nav summary span { font-weight: 600; color: #337ab7; }
    .backup-mobile-nav summary i { margin-left: 5px; }
    .backup-mobile-nav[open] summary i { transform: rotate(180deg); }
    .backup-mobile-nav > div {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 4px;
        margin: 5px 0;
    }
    .backup-mobile-nav a {
        display: flex;
        align-items: center;
        padding: 6px 10px;
        min-height: 44px;
        border: 1px solid #ccc;
        border-radius: 4px;
    }
    .backup-mobile-nav a[aria-current] { background: #337ab7; border-color: #337ab7; color: white; }
    .backup-shell .panel-heading { padding-block: 5px; }
    .backup-shell [data-refresh-view] { padding-bottom: 6px; }
    .device-backups-panel { overflow-wrap: anywhere; }
    .device-backups-panel fieldset, .backup-author > div { min-width: 0; }
    .device-backups-panel .btn { white-space: normal; max-width: 100%; }
}

@media screen and (max-width: 767px) {
    .backup-shell.container-fluid { padding-inline: 8px; }
    .backup-shell .device-backups-panel { padding: 12px; --section-space: 22px; }
    .device-backups-panel > .row { margin-inline: -12px; }
    .device-backups-panel .form-control { font-size: 16px; min-height: 40px; }
    .device-backups-panel .form-inline .form-control { height: auto; }
    .device-backups-panel .btn { min-height: 40px; }
    .device-backups-panel a.btn { display: inline-flex; align-items: center; justify-content: center; }
    .device-backups-panel .form-inline input[type=search] { flex: 1 1 155px; }
    .device-backups-panel label:has(+ input[type=search]),
    .device-backups-panel #backup-attempts > form label { flex-basis: 100%; }
    .device-backups-panel .backup-history-actions > form { margin: 0; }
    .device-backups-panel .backup-history-actions .btn { min-width: 40px; }
    .device-backups-panel .pagination > li > * { padding-block: 11px; }
    .device-backups-panel .table-responsive { border: 0; overflow: visible; }
    .device-backups-panel .backup-list,
    .device-backups-panel .backup-list :is(thead, tbody, tr, td) { display: block; width: 100%; }
    .device-backups-panel .backup-list tr[hidden] { display: none; }
    .device-backups-panel .backup-list thead tr { display: flex; flex-wrap: wrap; gap: 4px; }
    .device-backups-panel .backup-list thead th { display: none; }
    .device-backups-panel .backup-list thead .backup-sort {
        display: block;
        padding: 0;
        border: 0;
        font-size: 13px;
    }
    .backup-list thead tr:has(.backup-sort)::before {
        content: "Sort by";
        align-self: center;
        font-size: 13px;
    }
    .backup-list .backup-sort a { display: inline-block; padding: 10px 6px; }
    .backup-list .backup-sort[aria-sort] a { text-decoration: underline; }
    .device-backups-panel .backup-list tbody tr {
        margin: 0 0 12px;
        border: 1px solid #d1d6dc;
        border-radius: 6px;
        background: transparent;
    }
    .device-backups-panel .backup-list.table > tbody > tr > td {
        position: relative;
        padding: 8px 10px;
        white-space: normal;
        text-align: left;
        overflow-wrap: anywhere;
        border-color: rgba(128,128,128,.22);
    }
    .device-backups-panel .backup-list.table > tbody > tr > td:first-child { border-top: 0; }
    .device-backups-panel .backup-list.table > tbody > tr > td[data-label] { padding-left: 38%; min-height: 38px; }
    .backup-list td[data-label]::before {
        content: attr(data-label);
        position: absolute;
        left: 10px;
        width: calc(38% - 14px);
        font-size: 13px;
        font-weight: 600;
        line-height: 1.3;
    }
    .device-backups-panel .backup-list.table > tbody > tr > td[data-label="Device"] {
        padding: 11px 10px;
        font-weight: 600;
        background: rgba(51,122,183,.07);
    }
    .backup-list td[data-label="Device"]::before { content: none; }
    .device-backups-panel .backup-list.table > tbody > tr > td[data-label="Actions"],
    .device-backups-panel .backup-list.table > tbody > tr > td[data-label="Archive"]:has(.btn) {
        display: flex;
        gap: 8px;
        flex-wrap: wrap;
        align-items: center;
        padding: 10px;
    }
    .backup-list td[data-label="Actions"]::before,
    .backup-list td[data-label="Archive"]:has(.btn)::before { position: static; width: auto; margin-right: auto; }
    .backup-list td[data-label="Actions"] > * { margin: 0; }
    .backup-list td[data-label="Actions"] .help-block { flex-basis: 100%; }
    .backup-list td[data-label] .btn { min-width: 40px; }
    .device-backups-panel .backup-runs tbody tr {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
    }
    .backup-runs td { grid-column: 1 / -1; }
    .device-backups-panel .backup-runs.table > tbody > tr > td:is(.run-count, .run-delivery) {
        grid-column: span 3;
        text-align: center;
        padding: 8px 2px;
    }
    .device-backups-panel .backup-runs.table > tbody > tr > td.run-count { grid-column: span 2; }
    .backup-runs td:is(.run-count, .run-delivery)::before {
        display: block;
        position: static;
        width: auto;
        margin-bottom: 6px;
    }
    .backup-runs td.run-delivery .fa { display: block; margin: 10px auto 6px; width: fit-content; }
    .backup-runs .run-count a { padding: 5px 15px; }
}

@media screen and (max-width: 390px) {
    .device-backups-panel .backup-list td:is([data-label="Latest attempt"], [data-label="Last SSH result"], [data-label="Last checked"],
        [data-label="Previous capture"], [data-label="Latest capture"], [data-label="Share of total"]) {
        min-height: 52px;
    }
}
