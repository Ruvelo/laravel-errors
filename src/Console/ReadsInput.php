<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Console;

/**
 * @internal
 */
trait ReadsInput
{
    protected function stringOption(string $name): string
    {
        $value = $this->option($name);

        return is_scalar($value) ? (string) $value : '';
    }

    protected function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_scalar($value) ? (string) $value : '';
    }
}
