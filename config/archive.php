<?php

return [
    // Deadlines due within this many days (or already overdue) are reported by /api/alerts and the daily email.
    'deadline_alert_days' => (int) env('ARCHIVE_DEADLINE_ALERT_DAYS', 7),

    // An AI agent may soft-delete an item it entered itself only within this many minutes of entry.
    'agent_delete_window_minutes' => (int) env('ARCHIVE_AGENT_DELETE_WINDOW_MINUTES', 10),

    // Default abilities of new API tokens for AI agents.
    // Approval is deliberately NOT a default: grant records:approve per token when needed.
    'default_token_abilities' => ['records:read', 'records:write'],

    // Requests per minute allowed for each API token.
    'token_rate_limit' => (int) env('ARCHIVE_TOKEN_RATE_LIMIT', 60),

    // Where certificates say they were issued when an event does not name a place.
    // Who signs the executive board's voting memos; optional signature/stamp images live in resources/images (deployment-provided, git-ignored).
    'board_secretary' => [
        'name' => env('ARCHIVE_BOARD_SECRETARY_NAME', 'اسم الموقّع'),
        'title' => env('ARCHIVE_BOARD_SECRETARY_TITLE', 'الأمين العام'),
    ],

    'certificate_issue_location' => env('ARCHIVE_CERTIFICATE_ISSUE_LOCATION', ''),

    // Local calendar used for "today" in deadlines and statistics.
    'timezone' => 'Asia/Dubai',

    // pdftotext (Poppler) fills empty record details from the main PDF's text layer.
    'pdf_tools' => [
        'pdftotext' => env('ARCHIVE_PDFTOTEXT', 'pdftotext'),
    ],
];
