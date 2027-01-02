<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Reporting (docs/reporting.md)
|--------------------------------------------------------------------------
|
| cache_seconds     how long a report response is cached per tenant. Any
|                   money event of the tenant busts its reports sooner.
|
| exports.disk      a disk from config/filesystems.php. "s3" in every real
|                   environment (MinIO locally); credentials, bucket and
|                   endpoint come from the AWS_* environment variables.
| public_endpoint   the storage endpoint as browsers reach it, for signing
|                   download URLs, when it differs from the one the app uses
|                   (locally: the app reaches "minio:9000", a browser
|                   "localhost:9000"). Empty: sign against the disk itself.
|
*/

return [

    'cache_seconds' => 300,

    'exports' => [
        'disk' => env('REPORTS_EXPORT_DISK', 's3'),
        'public_endpoint' => env('AWS_PUBLIC_ENDPOINT'),
        // Files are deleted after this; links in e-mails stop working sooner.
        'retention_days' => 7,
        'email_link_hours' => 24,
        // Links handed out by GET /reports/exports/{id}.
        'api_link_minutes' => 15,
    ],

];
