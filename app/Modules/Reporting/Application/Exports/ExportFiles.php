<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application\Exports;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;

/**
 * Where export files live (config reports.exports.disk: S3, MinIO locally)
 * and how they are handed out: by pre-signed URLs that expire, never by a
 * public bucket.
 */
final readonly class ExportFiles
{
    public function __construct(
        private Filesystems $filesystems,
        private Config $config,
    ) {}

    /**
     * @param  resource  $stream
     */
    public function put(string $path, $stream): void
    {
        if (! $this->disk()->writeStream($path, $stream)) {
            throw new RuntimeException(sprintf('Could not write export file %s.', $path));
        }
    }

    public function delete(string $path): void
    {
        $this->disk()->delete($path);
    }

    public function exists(string $path): bool
    {
        return $this->disk()->exists($path);
    }

    /**
     * A download URL valid until $expiresAt. Signing needs no request to the
     * storage server; it is done against the public endpoint when one is
     * configured (MinIO behind Docker is "minio:9000" to the app but
     * "localhost:9000" to a browser, and the host is part of the signature).
     */
    public function temporaryUrl(string $path, CarbonImmutable $expiresAt, string $downloadName): string
    {
        $disk = $this->signingDisk();

        if (! $disk instanceof FilesystemAdapter) {
            throw new RuntimeException('The export disk cannot sign URLs.');
        }

        return $disk->temporaryUrl($path, $expiresAt, [
            'ResponseContentDisposition' => sprintf('attachment; filename="%s"', $downloadName),
            'ResponseContentType' => 'text/csv; charset=utf-8',
        ]);
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk($this->config->string('reports.exports.disk'));
    }

    private function signingDisk(): Filesystem
    {
        $public = $this->config->get('reports.exports.public_endpoint');
        $name = $this->config->string('reports.exports.disk');

        if (! is_string($public) || $public === '' || ! $this->filesystems instanceof FilesystemManager) {
            return $this->disk();
        }

        /** @var array<string, mixed> $config */
        $config = $this->config->array('filesystems.disks.'.$name);

        return $this->filesystems->build([...$config, 'endpoint' => $public]);
    }
}
