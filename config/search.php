<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Search (ADR 0011)
|--------------------------------------------------------------------------
|
| engine        "meilisearch", or "memory": an in-process engine for the
|               test suite. Tests that need the real engine switch to it.
| prefix        prepended to every index name, so environments (and test
|               runs) sharing one Meilisearch never see each other's indexes.
|
| Index settings are code. Change one, bump the index's version, and run
| `php artisan search:configure` (deploys do). Changing settings without a
| version bump fails the command, like editing a migration that already ran.
| Changing what a document contains needs `search:rebuild` instead.
|
*/

/*
 * One typo from five letters, two from nine. Shorter words match exactly, so
 * order numbers ("1042") and SKU segments ("CUP-1200" is "cup" and "1200")
 * never match a neighbour. Not disableOnAttributes: on Meilisearch 1.12 it
 * makes the listed attributes unsearchable altogether (ADR 0011).
 */
$typos = [
    'enabled' => true,
    'minWordSizeForTypos' => ['oneTypo' => 5, 'twoTypos' => 9],
];

return [

    'engine' => env('SEARCH_ENGINE', 'meilisearch'),

    'prefix' => env('SEARCH_INDEX_PREFIX', 'vendra_'),

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://meilisearch:7700'),
        // Admin key: indexing and configuration. Never sent to clients.
        'key' => env('MEILISEARCH_KEY'),
        // Searches run with a short-lived tenant token derived from this
        // search-only key, which search:configure creates with this uid.
        'search_key_uid' => env('MEILISEARCH_SEARCH_KEY_UID', '7e0b6e0c-5a1f-4c4e-9a52-3c1d2b8f4e61'),
        'token_ttl_seconds' => 600,
        'timeout_seconds' => 5,
    ],

    // Documents sent to the engine per request during a rebuild.
    'batch_size' => 500,

    'indexes' => [

        'products' => [
            'version' => 1,
            'settings' => [
                // In ranking order: a match in the name beats one in a SKU.
                'searchableAttributes' => ['name', 'skus', 'variant_names', 'option_values', 'description'],
                'filterableAttributes' => ['tenant_id', 'status', 'currencies', 'indexed_at'],
                'sortableAttributes' => ['name', 'updated_at'],
                'typoTolerance' => $typos,
                'pagination' => ['maxTotalHits' => 1000],
                'faceting' => ['maxValuesPerFacet' => 50],
            ],
        ],

        'orders' => [
            'version' => 1,
            'settings' => [
                'searchableAttributes' => ['reference', 'customer_email', 'customer_name', 'skus', 'line_names'],
                'filterableAttributes' => ['tenant_id', 'status', 'currency', 'placed_at', 'indexed_at'],
                'sortableAttributes' => ['placed_at', 'number', 'total_minor'],
                'typoTolerance' => $typos,
                'pagination' => ['maxTotalHits' => 1000],
                'faceting' => ['maxValuesPerFacet' => 50],
            ],
        ],

    ],

];
