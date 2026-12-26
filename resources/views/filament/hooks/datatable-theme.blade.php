<style>
    /*
     * File upload boxes (user, 2 Nov 2026): the browser's own "Choose Files" input showed for a moment before
     * FilePond took over. Until FilePond has mounted, the raw input is hidden and a dashed box of the same
     * height stands in for it.
     */
    .fi-fo-file-upload:not(:has(.filepond--root)) { min-height: 4.75rem; border: 1px dashed rgb(203 213 225); border-radius: .5rem; background: rgb(249 250 251); }
    .dark .fi-fo-file-upload:not(:has(.filepond--root)) { border-color: rgb(255 255 255 / .15); background: rgb(255 255 255 / .03); }
    .fi-fo-file-upload input[type="file"]:not(.filepond--browser) { opacity: 0; position: absolute; width: 0; height: 0; }
    /* page headers (user, 28 Oct 2026): the main label only, less space above the content */
    .fi-page .fi-header { margin-bottom: 0; }
    .fi-page .fi-page-header-main-ctn { gap: .25rem; }
    .fi-page .fi-header-heading { font-size: 1.35rem; }
    /* dark mode: a page's own theme sets its title near-black, which could not be read on the dark page (full scan, 18 Dec 2026) */
    .dark .fi-page .fi-header-heading { color: rgb(243 244 246) !important; }
    .fi-page > section, .fi-page .fi-page-content { gap: 1rem; }
    /*
     * Global datatable convention: "Showing x to y of z" on the left, per-page selector and
     * page numbers together on the right. Filament renders a 3-column grid that centres the
     * per-page selector, so switch the bar to a flex row.
     */
    nav.fi-pagination {
        display: flex !important;
        flex-wrap: wrap;
        align-items: center;
        justify-content: flex-end;
        gap: 0.75rem;
    }

    nav.fi-pagination > * {
        grid-column: auto !important;
        justify-self: auto !important;
    }

    nav.fi-pagination > .fi-pagination-previous-btn { order: 0; }
    nav.fi-pagination > .fi-pagination-overview { order: 1; margin-inline-end: auto; }
    nav.fi-pagination > div:has(.fi-pagination-records-per-page-select) { order: 2; margin-inline-start: auto; }
    nav.fi-pagination > .fi-pagination-items { order: 3; }
    nav.fi-pagination > .fi-pagination-next-btn { order: 4; }

    /* when the overview is present it already pushes the rest right */
    nav.fi-pagination > .fi-pagination-overview ~ div:has(.fi-pagination-records-per-page-select) {
        margin-inline-start: 0;
    }

    /* Table header row: search on the left, filters + column toggle on the right. */
    .fi-ta-header-toolbar > .ms-auto {
        margin-inline-start: 0 !important;
        flex: 1 1 auto;
    }

    .fi-ta-header-toolbar > .ms-auto > .fi-ta-search-field {
        margin-inline-end: auto;
        min-width: 16rem;
    }

    /* only the search box pushes; filters + column toggle stay grouped on the right */
    .fi-ta-header-toolbar > .ms-auto > .fi-ta-search-field ~ * {
        margin-inline-start: 0 !important;
    }

    /* CSN tables: the Number column stays fixed while scrolling horizontally. */
    .fi-page-order-operations .fi-ta-table thead th:first-child,
    .fi-page-order-operations .fi-ta-table tbody td:first-child,
    .fi-resource-consignment-notes .fi-ta-table thead th:first-child,
    .fi-resource-consignment-notes .fi-ta-table tbody td:first-child {
        position: sticky;
        left: 0;
        z-index: 2;
        background-color: inherit;
        box-shadow: 1px 0 0 rgb(229 231 235);
    }

    .fi-page-order-operations .fi-ta-table thead th:first-child,
    .fi-resource-consignment-notes .fi-ta-table thead th:first-child {
        z-index: 3;
        background-color: rgb(249 250 251);
    }

    .fi-page-order-operations .fi-ta-table tbody tr,
    .fi-resource-consignment-notes .fi-ta-table tbody tr {
        background-color: #fff;
    }

    .fi-page-order-operations .fi-ta-table tbody tr:nth-child(even),
    .fi-resource-consignment-notes .fi-ta-table tbody tr:nth-child(even) {
        background-color: rgb(249 250 251);
    }

    .fi-page-order-operations .fi-ta-table tbody tr:hover,
    .fi-resource-consignment-notes .fi-ta-table tbody tr:hover {
        background-color: rgb(243 244 246);
    }

    /* Dark mode: the sticky column must use the dark row colours, or white text disappears. */
    .dark .fi-page-order-operations .fi-ta-table thead th:first-child,
    .dark .fi-resource-consignment-notes .fi-ta-table thead th:first-child {
        background-color: rgb(17 24 39);
        box-shadow: 1px 0 0 rgb(55 65 81);
    }

    .dark .fi-page-order-operations .fi-ta-table tbody td:first-child,
    .dark .fi-resource-consignment-notes .fi-ta-table tbody td:first-child {
        box-shadow: 1px 0 0 rgb(55 65 81);
    }

    .dark .fi-page-order-operations .fi-ta-table tbody tr,
    .dark .fi-resource-consignment-notes .fi-ta-table tbody tr {
        background-color: rgb(17 24 39);
    }

    .dark .fi-page-order-operations .fi-ta-table tbody tr:nth-child(even),
    .dark .fi-resource-consignment-notes .fi-ta-table tbody tr:nth-child(even) {
        background-color: rgb(24 32 48);
    }

    .dark .fi-page-order-operations .fi-ta-table tbody tr:hover,
    .dark .fi-resource-consignment-notes .fi-ta-table tbody tr:hover {
        background-color: rgb(31 41 55);
    }

    /*
     * Confirmation modals use a centred two-column grid rendered as [Confirm, Cancel].
     * Flip the reading direction of the row so Cancel is on the left and Confirm on the right,
     * keeping the equal-width buttons.
     */
    .fi-modal-footer-actions.sm\:grid {
        direction: rtl;
    }

    .fi-modal-footer-actions.sm\:grid > * {
        direction: ltr;
    }

    /* Dropdown filter panels never grow past the viewport: scroll inside instead of clipping the top. */
    .fi-dropdown-panel .fi-ta-filters {
        max-height: min(70vh, 640px);
        overflow-y: auto;
    }
    /* "Select all N" and "Deselect all" above a table: buttons, not underlined text (user, 8 Dec 2026) */
    .fi-ta-selection-indicator .fi-link { padding: .25rem .7rem; border: 1px solid rgb(203 213 225); border-radius: .45rem; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / .05); text-decoration: none !important; }
    .fi-ta-selection-indicator .fi-link .fi-link-label, .fi-ta-selection-indicator .fi-link span { text-decoration: none !important; }
    .fi-ta-selection-indicator .fi-link:hover { background: rgb(241 245 249); }
    .fi-ta-selection-indicator .fi-link.fi-color-danger { border-color: rgb(252 165 165); }
    .fi-ta-selection-indicator .fi-link.fi-color-danger:hover { background: rgb(254 242 242); }
    .dark .fi-ta-selection-indicator .fi-link { background: rgb(255 255 255 / .05); border-color: rgb(71 85 105); }
    .dark .fi-ta-selection-indicator .fi-link:not(.fi-color-danger) span { color: rgb(226 232 240); }
    .dark .fi-ta-selection-indicator .fi-link:hover { background: rgb(255 255 255 / .1); }
    .dark .fi-ta-selection-indicator .fi-link.fi-color-danger { border-color: rgb(248 113 113 / .5); }
</style>
{{-- a CSN number that opens the CSN's page (client, 26 Dec 2026: Job Management and the other job pages) --}}
<style>
    a.og-csn-link { color: rgb(37 99 235) !important; text-decoration: underline; text-underline-offset: 2px; }
    .dark a.og-csn-link { color: rgb(96 165 250) !important; }
</style>
