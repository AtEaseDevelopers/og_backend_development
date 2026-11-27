<style>
    /* Every filter section: Reset and Search sit at the end (right), never in the middle (user, 26 Nov 2026) */
    @media (min-width: 768px) {
        body.fi-panel-admin :is(.js-filter-actions, .bb-filter-actions, .cl-filter-actions, .dm-filter-actions, .fd-filter-actions, .mc-filter-actions, .pl-filter-actions) {
            grid-column: 1 / -1 !important;
            justify-content: flex-end !important;
            margin-left: auto;
        }
    }

    /* Job list: tighter cells so it fits the screen without left-right scrolling (client, 27 Nov 2026) */
    .fi-resource-job-sheets.fi-resource-list-records-page .fi-ta-table td .fi-ta-text,
    .fi-resource-job-sheets.fi-resource-list-records-page .fi-ta-table th.fi-ta-header-cell { padding-left: .5rem; padding-right: .5rem; }

    /* smaller laptop screens (1366px wide): the CSN and Job lists wrap their text and use a smaller font */
    @media (max-width: 1500px) {
        :is(.fi-resource-job-sheets, .fi-resource-consignment-notes).fi-resource-list-records-page .fi-ta-table :is(td, th) { font-size: .75rem; }
        :is(.fi-resource-job-sheets, .fi-resource-consignment-notes).fi-resource-list-records-page .fi-ta-table td .fi-ta-text,
        :is(.fi-resource-job-sheets, .fi-resource-consignment-notes).fi-resource-list-records-page .fi-ta-table th.fi-ta-header-cell { padding-left: .3rem; padding-right: .3rem; }
        :is(.fi-resource-job-sheets, .fi-resource-consignment-notes).fi-resource-list-records-page .fi-ta-table td .fi-ta-text :is(.fi-ta-text-item, .fi-ta-text-item-label, p, span, .fi-badge) { white-space: normal; font-size: .75rem; }
        :is(.fi-resource-job-sheets, .fi-resource-consignment-notes).fi-resource-list-records-page .fi-ta-header-cell-label { white-space: normal; }
        .fi-resource-consignment-notes td.fi-table-cell-items-summary { min-width: 8rem; }
    }

    body.fi-panel-admin .fi-main-sidebar > div:first-child {
        flex-shrink: 0;
        overflow: hidden !important;
    }

    body.fi-panel-admin .fi-sidebar-header {
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        height: 4.5rem !important;
        min-height: 4.5rem !important;
        max-height: 4.5rem !important;
        padding: 0.5rem !important;
        overflow: hidden !important;
        flex-shrink: 0;
    }

    body.fi-panel-admin .fi-sidebar-header > div:first-child {
        display: flex !important;
        align-items: center;
        justify-content: center;
        width: 100%;
        height: 100%;
    }

    body.fi-panel-admin .fi-sidebar-header .fi-icon-btn {
        display: none !important;
    }

    body.fi-panel-admin .fi-sidebar-header .fi-logo,
    body.fi-panel-admin .fi-sidebar-header a {
        display: flex !important;
        align-items: center;
        justify-content: center;
        line-height: 0;
    }

    body.fi-panel-admin .fi-sidebar-header .fi-logo img {
        display: block !important;
        height: 2.5rem !important;
        width: 2.5rem !important;
        max-height: 2.5rem !important;
        max-width: 2.5rem !important;
        object-fit: contain;
    }

    .fi-simple-layout .fi-logo {
        justify-content: center;
        margin-bottom: 0.25rem;
    }

    .fi-simple-layout .fi-logo img {
        height: 3.5rem !important;
        width: 3.5rem !important;
        max-height: 3.5rem !important;
        max-width: 3.5rem !important;
        object-fit: contain;
    }
</style>
