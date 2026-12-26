<?php

return [
    // PUR-04 T06 (R-09): files attached to purchasing documents. Private disk only; streamed back through an authorized route.
    'attachments' => [
        'disk' => env('PROCUREMENT_ATTACHMENTS_DISK', 'local'),
        'max_kb' => (int) env('PROCUREMENT_ATTACHMENT_MAX_KB', 10240),
        'max_files' => 20,
        // Allowed MIME types (detected from content) => stored extension.
        'mime_types' => [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ],
    ],
];
