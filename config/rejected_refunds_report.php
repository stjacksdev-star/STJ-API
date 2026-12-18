<?php

return [
    'to' => array_values(array_unique(array_filter(array_map(
        'trim',
        preg_split('/[,;]+/', (string) env('REJECTED_REFUNDS_REPORT_TO', '')) ?: [],
    ), static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false))),
];
