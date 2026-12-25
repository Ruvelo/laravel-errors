<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Tests\TestCase;

final class OffByDefaultTest extends TestCase
{
    public function test_off_by_default_there_is_no_endpoint_and_no_script(): void
    {
        $this->assertFalse(Route::has('errors.browser'));
        $this->assertSame('<head></head>', Blade::render('<head>@errorsBrowser</head>'));
        $this->postJson('/errors/browser', ['m' => 'x'])->assertNotFound();
    }

    public function test_feedback_is_off_by_default_too(): void
    {
        $this->assertFalse(Route::has('errors.feedback'));
        $this->assertSame('<body></body>', Blade::render('<body>@errorsFeedback</body>'));
    }
}
