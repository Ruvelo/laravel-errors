<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Ruvelo\Errors\Errors;

final class ReopenCommand extends IssueCommand
{
    /** @var string */
    protected $signature = 'errors:reopen {issues* : Ids or fingerprints}';

    /** @var string */
    protected $description = 'Reopen resolved or ignored errors';

    public function handle(Errors $errors): int
    {
        $failed = false;

        foreach ((array) $this->argument('issues') as $id) {
            $issue = $this->findIssue($errors, (string) $id);

            if ($issue === null) {
                $failed = true;

                continue;
            }

            $errors->status($issue, 'open');
            $this->components->info(sprintf('#%d %s: open.', $issue->id, $issue->shortException()));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
