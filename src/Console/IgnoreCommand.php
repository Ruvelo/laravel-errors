<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;

final class IgnoreCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:ignore {issues* : Ids or fingerprints}';

    /** @var string */
    protected $description = 'Ignore errors: still counted, never notified';

    public function handle(Errors $errors): int
    {
        $failed = false;

        foreach ((array) $this->argument('issues') as $id) {
            $issue = $this->findIssue($errors, (string) $id);

            if ($issue === null) {
                $failed = true;

                continue;
            }

            $errors->status($issue, 'ignored');
            $this->components->info(sprintf('#%d %s: ignored.', $issue->id, $issue->shortException()));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
