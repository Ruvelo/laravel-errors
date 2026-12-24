<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

use Illuminate\Console\Command;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Issue;

/**
 * @internal
 */
abstract class IssueCommand extends Command
{
    use ReadsInput;

    protected function findIssue(Errors $errors, string $id): ?Issue
    {
        $issue = $errors->find($id);

        if ($issue === null) {
            $this->components->error("No error [{$id}]: give its id or fingerprint, from errors:list.");
        }

        return $issue;
    }
}
