<?php

declare(strict_types=1);

namespace Tests\Unit\Http\OpenApi;

use App\Http\OpenApi\ProblemCatalog;
use App\Shared\Domain\Exception\DomainException;
use App\Shared\Infrastructure\Http\Idempotency\IdempotencyProblem;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * #[ProblemResponse] documents a failure from its class alone, built without
 * its constructor (ProblemCatalog::describe). Every domain exception must
 * therefore answer status(), type() and title() without the state a real
 * failure carries.
 */
final class ProblemResponseTest extends TestCase
{
    /**
     * One class standing for several problems, each built by a named
     * constructor; documented from the route's "idempotent" middleware.
     */
    private const DESCRIBED_BY_THEIR_ROUTE = [IdempotencyProblem::class];

    #[Test]
    public function every_domain_exception_describes_itself_without_its_state(): void
    {
        $exceptions = $this->domainExceptions();
        self::assertNotEmpty($exceptions);

        foreach ($exceptions as $exception) {
            $problem = ProblemCatalog::describe($exception);

            self::assertGreaterThanOrEqual(400, $problem->status, $exception);
            self::assertLessThan(600, $problem->status, $exception);
            self::assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $problem->type, $exception);
            self::assertNotSame('', $problem->title, $exception);
        }
    }

    /**
     * @return list<class-string<DomainException>>
     */
    private function domainExceptions(): array
    {
        $classes = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php')->notPath('Tests') as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (in_array($class, self::DESCRIBED_BY_THEIR_ROUTE, true)) {
                continue;
            }

            if (class_exists($class) && is_subclass_of($class, DomainException::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }
}
