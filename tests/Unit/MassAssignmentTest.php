<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Request data never reaches a model wholesale (docs/security-checklist.md,
 * API3). Controllers validate into a command (ADR 0003); actions write the
 * fields they mean to. These checks keep it that way.
 */
final class MassAssignmentTest extends TestCase
{
    /** Models filled only by the application itself, never from input. */
    private const UNGUARDED = [
        'app/Shared/Infrastructure/Outbox/OutboxMessage.php' => 'written by the outbox recorder from domain events',
    ];

    /**
     * @return array<string, string> source by path relative to the project, outside tests
     */
    private function sources(): array
    {
        $root = dirname(__DIR__, 2);
        $sources = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app'));

        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));

            if (str_ends_with($path, '.php') && ! str_contains($path, '/Tests/')) {
                $sources[$path] = (string) file_get_contents((string) $file);
            }
        }

        return $sources;
    }

    #[Test]
    public function no_model_opens_every_attribute_unless_input_never_reaches_it(): void
    {
        $unguarded = [];

        foreach ($this->sources() as $path => $source) {
            // $guarded = [] makes every column assignable. A model with no
            // $fillable, or an empty one, stays fully guarded: that is fine.
            if (preg_match('/protected\s+\$guarded\s*=\s*\[\s*\]/', $source) === 1) {
                $unguarded[] = $path;
            }
        }

        self::assertEqualsCanonicalizing(array_keys(self::UNGUARDED), $unguarded, 'A model with $guarded = [] must be listed with why input never reaches it.');
    }

    #[Test]
    public function request_data_is_never_written_to_a_model_wholesale(): void
    {
        $patterns = [
            '/\b(create|fill|forceFill|update|updateOrCreate|firstOrCreate|insert)\(\s*\$request->(all|input|post|json|validated|safe)\(/',
            '/\b(create|fill|forceFill|update|updateOrCreate|firstOrCreate|insert)\(\s*\$this->(all|validated|safe)\(/',
            '/\b(create|fill|forceFill|update|updateOrCreate|firstOrCreate|insert)\(\s*request\(\)/',
            '/Model::unguard\(|->unguard\(\)/',
        ];

        foreach ($this->sources() as $path => $source) {
            foreach ($patterns as $pattern) {
                self::assertSame(0, preg_match($pattern, $source), sprintf('%s writes request data to a model without naming the fields.', $path));
            }
        }
    }
}
