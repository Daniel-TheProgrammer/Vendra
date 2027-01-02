<?php

declare(strict_types=1);

namespace App\Modules\Search\Console;

use App\Modules\Search\Application\Indexing\ConfigureIndexes;
use App\Modules\Search\Domain\IndexSettingsDrift;
use App\Modules\Search\Domain\SearchUnavailable;
use Illuminate\Console\Command;

/**
 * Run on every deploy, after migrations.
 */
final class ConfigureIndexesCommand extends Command
{
    protected $signature = 'search:configure
        {--force : Apply every index\'s settings even if that version was applied, e.g. to a new, empty engine}';

    protected $description = 'Create the search indexes and apply the settings versions declared in config/search.php';

    public function handle(ConfigureIndexes $configure): int
    {
        try {
            foreach ($configure((bool) $this->option('force')) as $index => $outcome) {
                $this->components->twoColumnDetail($index, $outcome);
            }
        } catch (IndexSettingsDrift|SearchUnavailable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
