<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;

final class ResolveCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:resolve {issues* : Ids or fingerprints} {--next : In the next release: occurrences on the release running now don\'t reopen it}';

    /** @var string */
    protected $description = 'Mark errors resolved; they reopen if they happen again';

    public function handle(Errors $errors): int
    {
        $failed = false;

        foreach ((array) $this->argument('issues') as $id) {
            $issue = $this->findIssue($errors, (string) $id);

            if ($issue === null) {
                $failed = true;

                continue;
            }

            $this->option('next') ? $errors->resolveInNextRelease($issue) : $errors->resolve($issue);
            $this->components->info(sprintf('#%d %s: resolved%s.', $issue->id, $issue->shortException(), $this->option('next') ? ' in the next release' : ''));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
