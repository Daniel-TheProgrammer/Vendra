<?php

declare(strict_types=1);

namespace App\Modules\Search\Application\Indexing;

use InvalidArgumentException;

/**
 * One index's settings as the code declares them (config/search.php).
 */
final readonly class IndexDefinition
{
    /**
     * @param  array<string, mixed>  $settings
     */
    public function __construct(
        public string $index,
        public int $version,
        public array $settings,
    ) {
        if ($version < 1) {
            throw new InvalidArgumentException(sprintf('Index "%s" needs a version of 1 or more.', $index));
        }
    }

    /**
     * @param  array<array-key, mixed>  $config
     */
    public static function fromConfig(string $index, array $config): self
    {
        $version = $config['version'] ?? null;
        $settings = $config['settings'] ?? null;

        if (! is_int($version) || ! is_array($settings)) {
            throw new InvalidArgumentException(sprintf('config/search.php: index "%s" needs an integer "version" and a "settings" array.', $index));
        }

        /** @var array<string, mixed> $settings */
        return new self($index, $version, $settings);
    }

    /**
     * Identifies the settings, whatever order their keys are written in.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode(self::sorted($this->settings), JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $item): mixed => is_array($item) ? self::sorted($item) : $item, $value);
    }
}
