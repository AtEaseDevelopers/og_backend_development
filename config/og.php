<?php

return [
    /*
    | Days after delivery before a non-returned CSN is marked missing.
    | Missing CSNs hold commission until the original signed CSN is returned.
    */
    'missing_csn_days' => (int) env('OG_MISSING_CSN_DAYS', 7),

    /*
    | Default commission rate (% of CSN freight) when no matching rule applies.
    */
    // drivers' commission when no rule applies: 80% of the CSN total (the other 20% is O&G's, user 20 Oct 2026)
    'default_commission_rate' => (float) env('OG_DEFAULT_COMMISSION_RATE', 80),

    'autocount' => [
        'enabled' => (bool) env('OG_AUTOCOUNT_ENABLED', true),
        'mode' => env('OG_AUTOCOUNT_MODE', 'simulate'), // simulate|live
        'simulate_failure_rate' => (float) env('OG_AUTOCOUNT_FAIL_RATE', 0),
        // Shared secret the AutoCount plugin (autocount_plugin/) sends as the X-Sync-Secret header on every
        // /api/sync/* request. Must match the plugin's App.config SyncSecret. Empty = sync endpoints refuse all.
        'sync_secret' => env('AUTOCOUNT_SYNC_SECRET', ''),
    ],

    'myinvois' => [
        'enabled' => (bool) env('OG_MYINVOIS_ENABLED', true),
        'mode' => env('OG_MYINVOIS_MODE', 'simulate'),
        'auto_submit' => (bool) env('OG_MYINVOIS_AUTO_SUBMIT', false),
    ],

    'portal_whatsapp' => env('OG_PORTAL_WHATSAPP', ''),

    'payment_gateway' => [
        'enabled' => (bool) env('OG_PAYMENT_GATEWAY_ENABLED', true),
        'mode' => env('OG_PAYMENT_GATEWAY_MODE', 'simulate'),
        'name' => env('OG_PAYMENT_GATEWAY_NAME', 'FPX (sandbox)'),
    ],

    'portal_full_menu' => (bool) env('OG_PORTAL_FULL_MENU', true),

    'ocr' => [
        'mode' => env('OG_OCR_MODE', 'document'),
        'tesseract_path' => env('OG_TESSERACT_PATH', 'tesseract'),
        'tesseract_lang' => env('OG_TESSERACT_LANG', 'eng'),
        // Upload Delivery Order read with PaddleOCR (tools/ocr/read_do.py; PaddleOcrReader has the words in braces).
        // Empty: the earlier reader (a PDF with text; a picture with Tesseract).
        // The server: /home/<user>/ocr-venv/bin/python {script} {input} {output}
        'paddle_command' => env('OG_OCR_PADDLE_COMMAND'),
        // Google Cloud Vision reads the Delivery Order instead (GoogleVisionReader) when its API key is set; the
        // document is sent to Google. PaddleOCR, when set up too, reads when Google does not answer.
        'google_vision_key' => env('OG_OCR_GOOGLE_VISION_KEY'),
    ],

    'vehicle' => [
        'expiry_alert_days' => (int) env('OG_VEHICLE_ALERT_DAYS', 30),
    ],


    'invoice' => [
        'disclaimer' => 'Should you find any discrepancy in this invoice, please notify us in writing within 7 days, otherwise this invoice is deemed correct. All cheques should be crossed and made payable to the company stated above.',
        'bank_accounts' => array_values(array_filter([
            env('OG_INVOICE_BANK_1') ? [
                'bank' => env('OG_INVOICE_BANK_1_NAME', 'CIMB Bank Berhad'),
                'account' => env('OG_INVOICE_BANK_1'),
            ] : null,
            env('OG_INVOICE_BANK_2') ? [
                'bank' => env('OG_INVOICE_BANK_2_NAME', 'Alliance Bank Malaysia Berhad'),
                'account' => env('OG_INVOICE_BANK_2'),
            ] : null,
        ])),
    ],

    // SST on the orders of customers ticked "Charge SST" (user, 3 Nov 2026): one rate for the system
    'sst_rate' => (float) env('OG_SST_RATE', 6),

    // the rounding of a Cash / COD amount (client, 9 Dec 2026; App\Support\CashRounding): orders made from this day
    'rounding' => [
        'from' => env('OG_ROUNDING_FROM', '2026-12-09'),
    ],

    // the quotation's standard minimum charges (client, 30 Oct 2026), printed when the quoted rows carry none
    'quotation' => [
        'pickup_min_charge' => 250,
        'construction_min_charge' => 80,
    ],
];
