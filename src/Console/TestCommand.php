<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Exceptions\TestException;
use Ruvelo\Errors\Models\Issue;
use Throwable;

final class TestCommand extends Command
{
    /** @var string */
    protected $signature = 'errors:test';

    /** @var string */
    protected $description = 'Report a test error through Laravel, and check it was recorded';

    public function handle(Errors $errors): int
    {
        if (! config('errors.enabled', true)) {
            $this->components->error('Recording is off: ERRORS_ENABLED is false.');

            return self::FAILURE;
        }

        try {
            $before = (int) Issue::query()->where('exception', TestException::class)->sum('occurrences');
        } catch (Throwable $e) {
            $this->components->error('The error tables aren’t there: run php artisan migrate. ('.$e->getMessage().')');

            return self::FAILURE;
        }

        report(new TestException('This is a test error from php artisan errors:test.'));
        $errors->flush();

        $issue = Issue::query()->where('exception', TestException::class)->first();

        if ($issue === null || $issue->occurrences <= $before) {
            $this->components->error('The test error was not recorded. Is it in your dontReport list, or the errors.ignore setting? Is the rate limit reached?');

            return self::FAILURE;
        }

        $this->components->info('Recorded'.(($url = Errors::url($issue)) ? ': '.$url : ', as error #'.$issue->id.'.'));
        $this->components->bulletList(['Ignore it with php artisan errors:ignore '.$issue->id.', or resolve it.']);

        return self::SUCCESS;
    }
}
