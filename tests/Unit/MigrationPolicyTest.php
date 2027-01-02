<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationPolicy;

/**
 * Migrations run while the previous release serves (ADR 0014): from the
 * baseline on, none may break it or lock its tables.
 */
final class MigrationPolicyTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function migrations(): array
    {
        $root = dirname(__DIR__, 2);

        return [
            ...glob($root.'/database/migrations/*.php') ?: [],
            ...glob($root.'/app/Modules/*/Database/Migrations/*.php') ?: [],
        ];
    }

    #[Test]
    public function every_migration_since_the_baseline_is_safe_to_run_under_live_traffic(): void
    {
        $checked = 0;

        foreach (self::migrations() as $path) {
            if (! MigrationPolicy::applies($path)) {
                continue;
            }

            $checked++;
            self::assertSame([], MigrationPolicy::violations((string) file_get_contents($path)), basename($path));
        }

        self::assertGreaterThan(0, $checked, 'The policy checked nothing: is the baseline right?');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsafe(): iterable
    {
        yield 'dropping a column' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->dropColumn('legacy_ref'); });",
            'drops a column',
        ];
        yield 'renaming a column' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->renameColumn('ref', 'reference'); });",
            'renames a column',
        ];
        yield 'changing a type' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->string('note', 500)->nullable()->change(); });",
            'changes a column',
        ];
        yield 'dropping a table' => [
            "Schema::dropIfExists('legacy');",
            'drops or renames a table',
        ];
        yield 'raw type change' => [
            "DB::statement('ALTER TABLE orders ALTER COLUMN total TYPE numeric(20,4)');",
            'changes a column',
        ];
        yield 'indexing an existing table with the builder' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->index('placed_at'); });",
            'blocks writes',
        ];
        yield 'a raw index without CONCURRENTLY' => [
            "DB::statement('CREATE INDEX orders_placed_at ON orders (placed_at)');",
            'without CONCURRENTLY',
        ];
        yield 'CONCURRENTLY inside a transaction' => [
            "DB::statement('CREATE INDEX CONCURRENTLY orders_placed_at ON orders (placed_at)');",
            'withinTransaction = false',
        ];
        yield 'a NOT NULL column without a default' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->string('channel'); });",
            'without a default or nullable()',
        ];
    }

    #[Test]
    #[DataProvider('unsafe')]
    public function it_refuses(string $up, string $because): void
    {
        $violations = MigrationPolicy::violations($this->migration($up));

        self::assertNotEmpty($violations);
        self::assertStringContainsString($because, implode("\n", $violations));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function safe(): iterable
    {
        yield 'a new table, indexed as it is made' => [
            "Schema::create('channels', function (Blueprint \$table) { \$table->uuid('id')->primary(); \$table->string('name'); \$table->index('name'); });",
        ];
        yield 'a nullable column' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->string('channel')->nullable(); });",
        ];
        yield 'a column with a default' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->boolean('gift')->default(false); });",
        ];
        yield 'a foreign key column that may be null' => [
            "Schema::table('orders', function (Blueprint \$table) { \$table->foreignUuid('channel_id')->nullable()->constrained(); });",
        ];
        yield 'an index built concurrently outside a transaction' => [
            "DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS orders_placed_at ON orders (placed_at)');",
            'public $withinTransaction = false;',
        ];
        yield 'replacing a function' => [
            "DB::unprepared('CREATE OR REPLACE FUNCTION f() RETURNS void LANGUAGE sql AS \$\$ SELECT 1 \$\$;');",
        ];
    }

    #[Test]
    #[DataProvider('safe')]
    public function it_allows(string $up, string $property = ''): void
    {
        self::assertSame([], MigrationPolicy::violations($this->migration($up, $property)));
    }

    #[Test]
    public function a_contract_step_passes_when_it_says_so(): void
    {
        $up = "// zero-downtime: contract — orders.legacy_ref unused since 1.3.0\n"
            ."Schema::table('orders', function (Blueprint \$table) { \$table->dropColumn('legacy_ref'); });";

        self::assertSame([], MigrationPolicy::violations($this->migration($up)));
    }

    #[Test]
    public function what_down_does_is_not_its_business(): void
    {
        $source = $this->migration("Schema::table('orders', function (Blueprint \$table) { \$table->string('channel')->nullable(); });")
            ."\n// down(): function down(): void { Schema::table('orders', function (Blueprint \$table) { \$table->dropColumn('channel'); }); }";

        self::assertSame([], MigrationPolicy::violations($source));
    }

    #[Test]
    public function the_baseline_separates_old_migrations_from_new_ones(): void
    {
        self::assertFalse(MigrationPolicy::applies('/x/2026_11_26_000000_create_outbox_messages_table.php'));
        self::assertTrue(MigrationPolicy::applies('/x/2026_11_30_000000_add_context_to_outbox_messages_table.php'));
        self::assertTrue(MigrationPolicy::applies('/x/2027_01_15_120000_add_channel_to_orders.php'));
    }

    private function migration(string $up, string $property = ''): string
    {
        return "<?php\nreturn new class extends Migration\n{\n    {$property}\n\n    public function up(): void\n    {\n        {$up}\n    }\n};\n";
    }
}
