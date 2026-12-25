<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;

final class MergeCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:merge {into : The error to keep, by id or fingerprint} {others* : The errors to merge into it}';

    /** @var string */
    protected $description = 'Merge errors into one; errors like them are counted there from now on';

    public function handle(Errors $errors): int
    {
        $into = $this->findIssue($errors, $this->stringArgument('into'));

        if ($into === null) {
            return self::FAILURE;
        }

        $others = [];

        foreach ((array) $this->argument('others') as $id) {
            $other = $this->findIssue($errors, (string) $id);

            if ($other === null) {
                return self::FAILURE;
            }

            $others[] = $other;
        }

        $others = array_filter($others, fn (Issue $other): bool => $other->id !== $into->id);
        $errors->merge($into, ...$others);

        $this->components->info(sprintf('Merged %d %s into #%d %s.', count($others), count($others) === 1 ? 'error' : 'errors', $into->id, $into->shortException()));

        return self::SUCCESS;
    }
}
