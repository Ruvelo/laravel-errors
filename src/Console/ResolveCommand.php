<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;

final class ResolveCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:resolve {issues* : Ids or fingerprints}';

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

            $errors->status($issue, 'resolved');
            $this->components->info(sprintf('#%d %s: resolved.', $issue->id, $issue->shortException()));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
