<?php

$defaultFromAddress = env('MAIL_FROM_ADDRESS', 'no-reply@example.com');
$rawSubject = env('VAPID_SUBJECT', env('APP_URL', ''));

if (is_string($rawSubject) && str_starts_with($rawSubject, 'https://')) {
    $resolvedSubject = $rawSubject;
} elseif (is_string($rawSubject) && str_starts_with($rawSubject, 'mailto:')) {
    $resolvedSubject = $rawSubject;
} else {
    $resolvedSubject = 'mailto:' . ($defaultFromAddress ?: 'no-reply@example.com');
}

return [
    'vapid' => [
        'subject' => $resolvedSubject,
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'storage_path' => storage_path('app/private/vapid-keys.json'),
    ],
    'ttl' => (int) env('WEBPUSH_TTL', 86400),
    'timeout' => (int) env('WEBPUSH_TIMEOUT', 8),
];
