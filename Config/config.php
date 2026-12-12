<?php

return [
    'name'        => 'Mautic Housekeeping',
    'description' => 'Deletes old rows from Mautic\'s largest tables, so the database stays small.',
    'version'     => '1.0.1',
    'author'      => 'Metricool',
    'parameters'  => [
        'housekeeping_skip_email_stats_tokens' => false,
    ],
];
