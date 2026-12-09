{{-- customer view (user, 25 Oct 2026): tighter rows in the detail cards so the page needs little scrolling --}}
<style>
    .cv-compact .fi-section-content .fi-fo-component-ctn { row-gap: .55rem; }
    .cv-compact .fi-section-content { padding-top: .75rem; padding-bottom: .75rem; }
    /* a card edited in place (user, 10 Dec 2026): the same rows, each value a box */
    .cv-card-form .fi-fo-field-wrp-label span { font-size: .8rem; line-height: 1.2rem; }
    .cv-card-form .fi-fo-component-ctn { row-gap: .45rem; }
    .cv-card-form .fi-fo-component-ctn > div:has(.og-pic-head) { display: none; }
    .cv-card-form .og-pic-table > ul { border-radius: .6rem; }
    .cv-card-form .fi-input, .cv-card-form .fi-select-input, .cv-card-form textarea { font-size: .85rem; padding-top: .3rem; padding-bottom: .3rem; }
    .cv-compact .fi-in-entry-wrp-label, .cv-compact .fi-in-entry-wrp-label span { font-size: .8rem; line-height: 1.2rem; }
    .cv-compact .fi-in-text-item, .cv-compact .fi-in-text-item * { font-size: .85rem; line-height: 1.25rem; }
    /* a Master Data card (EditsCardsInPlace, user 10 Dec 2026): plain rows until its Edit is pressed */
    .md-card .fi-fo-field-wrp-label span { font-size: .8rem; line-height: 1.2rem; }
    .md-card-view .fi-input-wrp, .md-card-view .fi-fo-textarea, .md-card-view .fi-select-input { box-shadow: none !important; background: transparent !important; --tw-ring-shadow: 0 0 #0000; }
    .md-card-view .fi-input, .md-card-view .fi-select-input, .md-card-view textarea { padding: 0 !important; font-size: .85rem; line-height: 1.25rem; color: inherit !important; -webkit-text-fill-color: currentColor; opacity: 1 !important; background: transparent !important; background-image: none !important; resize: none; min-height: 0; cursor: default; }
    .md-card-view textarea { field-sizing: content; }
    .md-card-view .fi-input-wrp-suffix, .md-card-view .fi-input-wrp-prefix { padding: 0 .35rem; border: 0; }
    .md-card-view .fi-fo-field-wrp-helper-text, .md-card-view .fi-fo-field-wrp-hint, .md-card-view .fi-fo-field-wrp-label sup, .md-card-view .choices__list--dropdown, .md-card-view ::placeholder { display: none; color: transparent; }
    .md-card-view .fi-fo-component-ctn { row-gap: .3rem; }
    .md-card-view .choices__inner { padding: 0 !important; min-height: 0; background: transparent; border: 0; }
</style>
