<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use Dedoc\Scramble\Diagnostics\ClassContext;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Yaml\Yaml;

/**
 * Writes docs/openapi.yaml from the code: Scramble infers routes, requests
 * and resources, DocumentRefiner adds what the code implies around them.
 *
 * CI runs it with --check, so an API change cannot merge without the
 * document showing it in the same pull request.
 */
#[AsCommand(name: 'openapi:generate')]
final class GenerateOpenApiDocument extends Command
{
    protected $signature = 'openapi:generate
        {--check : Fail if the committed document differs from the code instead of writing it}';

    protected $description = 'Generate the OpenAPI document (docs/openapi.yaml) from the code';

    public function handle(Generator $generator, DocumentRefiner $refiner, Filesystem $files): int
    {
        $result = $generator->generate(Scramble::getGeneratorConfig(Scramble::DEFAULT_API));

        // Gaps in what the generator could infer; each one is a less precise
        // schema, never a wrong one.
        foreach ($result->diagnostics() as $diagnostic) {
            $context = $diagnostic->context();
            $this->components->warn(sprintf('%s %s%s', $diagnostic->code(), $diagnostic->message(), $context instanceof ClassContext ? ' ('.$context->class.')' : ''));
        }

        $yaml = Yaml::dump(
            $refiner->refine($result->spec()),
            inline: 64,
            indent: 2,
            flags: Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK
                | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
                | Yaml::DUMP_OBJECT_AS_MAP
                | Yaml::DUMP_NUMERIC_KEY_AS_STRING,
        );
        $path = base_path(OpenApiDocument::PATH);

        if ($this->option('check')) {
            if (! $files->exists($path) || $files->get($path) !== $yaml) {
                $this->components->error(sprintf('%s is out of date. Run "php artisan openapi:generate" and commit the result.', OpenApiDocument::PATH));

                return self::FAILURE;
            }

            $this->components->info(sprintf('%s matches the code.', OpenApiDocument::PATH));

            return self::SUCCESS;
        }

        $files->put($path, $yaml);
        $this->components->info(sprintf('Wrote %s.', OpenApiDocument::PATH));

        return self::SUCCESS;
    }
}
