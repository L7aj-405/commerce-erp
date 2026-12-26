<?php

return [
    'locale' => 'fr',
    'invoice_template_version' => 'v1',
    'delivery_note_template_version' => 'v1',
    'quotation_template_version' => 'v1',
    'purchase_order_template_version' => 'v1',
    'supplier_consultation_template_version' => 'v1',
    'goods_receipt_template_version' => 'v1',
    'supplier_return_template_version' => 'v1',
    'supplier_invoice_template_version' => 'v1',
    'supplier_credit_note_template_version' => 'v1',
    'email_recipient_limit' => 25,

    /*
     * Fallback Devis options, used only until an organisation configures its own
     * under Paramètres → Documents → Devis (organization.settings.quotation_profile).
     */
    /*
     * Invoice payment term (W4.4): an invoice's due_date is stamped once, when
     * it is issued, as invoice_date + this many calendar days (a correction
     * keeps the due date of the invoice it replaces). Changing it never moves
     * the due date of an already issued invoice.
     */
    'invoice' => [
        'payment_term_days' => (int) env('INVOICE_PAYMENT_TERM_DAYS', 30),
    ],

    'quotation' => [
        'default_validity_days' => 30,
        'default_terms' => null,
        'default_notes' => null,
        'footer_text' => null,
    ],
    'pdf' => [
        'paper' => 'a4',
        'orientation' => 'portrait',
        'default_font' => 'DejaVu Sans',
        'remote_enabled' => false,
    ],

    /*
     * Company stamp ("cachet de l'entreprise"). All measurements are in
     * millimetres, resolved against the A4 content box (the PDF templates all
     * use `@page { margin: 20mm 13mm ~28mm }`, so the printable area is
     * ~184mm x ~247mm) — never browser pixels, so the same configuration
     * renders identically regardless of viewport.
     */
    'stamp' => [
        // Stamp files are private-by-route even though they live on the
        // persistent public disk. PDFs always receive embedded bytes and
        // never fetch the public URL.
        'disk' => 'public',
        'default_anchor' => 'bottom_left',
        'default_offset_x_mm' => 0,
        'default_offset_y_mm' => 5,
        'default_display_width_mm' => 35,
        'default_rotation_deg' => 0,
        // A wide rectangular stamp needs real headroom; 100mm is generous for
        // an A4 whose content box is ~184mm wide. The per-field max below is
        // only a sanity cap on the raw value — the true authority is
        // DocumentStampBoundary::assertFitsSafeArea(), which rejects any
        // width/offset/rotation combination that would actually overflow the
        // page, regardless of these bounds.
        'min_display_width_mm' => 20,
        'max_display_width_mm' => 100,
        // Keeps the stamp inside the content box regardless of anchor/offset —
        // clamped in DocumentStampBoundary rather than trusted from input.
        'max_offset_x_mm' => 120,
        'max_offset_y_mm' => 180,
        // 0° = horizontal. Negative = counter-clockwise, positive = clockwise.
        'min_rotation_deg' => -20,
        'max_rotation_deg' => 20,
        'max_upload_kb' => 2048,
        'min_image_dimension' => 100,
        'max_image_dimension' => 3000,
        // The printable content box every document template's @page margin
        // produces (Invoice/Devis: 210-13-13 x 297-20-30). Used only by
        // DocumentStampBoundary::assertFitsSafeArea() to reject a
        // width/offset/rotation combination that would clip off the page.
        'content_box_width_mm' => 184,
        'content_box_height_mm' => 247,
        'safety_margin_mm' => 3,
    ],

    /*
     * Lifetime of the temporary signed link that lets an issued Invoice PDF be
     * shared (e.g. pasted into WhatsApp). The link carries an HMAC signature over
     * the exact invoice id + expiry — it grants read-only access to that one PDF
     * and cannot be altered to reach another invoice.
     */
    'share_link_ttl_days' => 14,
];
