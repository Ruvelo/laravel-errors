<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Ruvelo\Errors\Links;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Models\Occurrence;
use Ruvelo\Errors\Tests\Fixtures\Failures;
use Ruvelo\Errors\Tests\TestCase;

final class LinksTest extends TestCase
{
    public function test_no_links_until_configured(): void
    {
        $this->assertNull(Links::editor('app/Models/Order.php', 12));
        $this->assertNull(Links::source('app/Models/Order.php', 12, 'abc123'));
    }

    public function test_editor_links_from_the_local_checkout(): void
    {
        config(['errors.links.editor' => 'phpstorm', 'errors.links.editor_path' => '/Users/maya/Code/shop']);

        $this->assertSame('phpstorm://open?file=/Users/maya/Code/shop/app/Models/Order.php&line=12', Links::editor('app/Models/Order.php', 12));

        config(['errors.links.editor' => 'vscode']);
        $this->assertSame('vscode://file//Users/maya/Code/shop/app/My%20Models/Order.php:3', Links::editor('app/My Models/Order.php', 3));

        config(['errors.links.editor' => 'myeditor://{path}#{line}']);
        $this->assertSame('myeditor:///Users/maya/Code/shop/app/Models/Order.php#12', Links::editor('app/Models/Order.php', 12));

        config(['errors.links.editor' => 'notepad']);
        $this->assertNull(Links::editor('app/Models/Order.php', 12));
    }

    public function test_laravels_own_editor_setting_is_used(): void
    {
        config(['app.editor' => 'cursor', 'errors.links.editor_path' => '/home/maya/shop']);

        $this->assertSame('cursor://file//home/maya/shop/app/Jobs/Sync.php:7', Links::editor('app/Jobs/Sync.php', 7));
    }

    public function test_source_links_follow_the_repository_and_release(): void
    {
        config(['errors.links.repository' => 'https://github.com/acme/shop.git']);
        $this->assertSame('https://github.com/acme/shop/blob/9f2c1e0/app/Models/Order.php#L12', Links::source('app/Models/Order.php', 12, '9f2c1e0'));
        $this->assertSame('https://github.com/acme/shop/blob/HEAD/app/Models/Order.php#L12', Links::source('app/Models/Order.php', 12, null));
        $this->assertNull(Links::source('/var/www/vendor/x.php', 12, null));
        $this->assertNull(Links::source('../etc/passwd', 1, null));

        config(['errors.links.repository' => 'https://gitlab.com/acme/shop']);
        $this->assertSame('https://gitlab.com/acme/shop/-/blob/v2.1/app/Models/Order.php#L12', Links::source('app/Models/Order.php', 12, 'v2.1'));

        config(['errors.links.repository' => 'https://bitbucket.org/acme/shop']);
        $this->assertSame('https://bitbucket.org/acme/shop/src/v2.1/app/Models/Order.php#lines-12', Links::source('app/Models/Order.php', 12, 'v2.1'));

        config(['errors.links.source' => 'https://code.acme.test/shop/{release}/{file}?line={line}']);
        $this->assertSame('https://code.acme.test/shop/v2.1/app/Models/Order.php?line=12', Links::source('app/Models/Order.php', 12, 'v2.1'));

        config(['errors.links.source' => null, 'errors.links.repository' => 'javascript:alert(1)']);
        $this->assertNull(Links::source('app/Models/Order.php', 12, 'v2.1'));
    }

    public function test_markdown_and_a_new_issue(): void
    {
        Route::get('/pay', fn () => throw Failures::refund());
        $this->get('/pay?coupon=XMAS');

        $issue = Issue::query()->firstOrFail();
        $occurrence = Occurrence::query()->firstOrFail();
        $markdown = Links::markdown($issue, $occurrence);

        $this->assertStringStartsWith('### RuntimeException: Card declined', $markdown);
        $this->assertStringContainsString('`tests/Fixtures/Failures.php:', $markdown);
        $this->assertStringContainsString('- **Request:** `GET http://localhost/pay?coupon=XMAS`', $markdown);
        $this->assertStringContainsString('[See the error](http://localhost/errors/'.$issue->id.')', $markdown);

        $this->assertNull(Links::newIssue($issue, $occurrence));

        config(['errors.links.repository' => 'https://github.com/acme/shop']);
        $url = (string) Links::newIssue($issue, $occurrence);
        $this->assertStringStartsWith('https://github.com/acme/shop/issues/new?title=RuntimeException%3A%20Card%20declined&body=', $url);
        $this->assertLessThan(8000, strlen($url));

        Gate::define('viewErrors', fn ($user = null): bool => true);
        $this->get('/errors/'.$issue->id)
            ->assertSee('Copy as Markdown')
            ->assertSee('Create issue')
            ->assertSee('https://github.com/acme/shop/blob/HEAD/tests/Fixtures/Failures.php#L', false);
    }

    public function test_a_message_cannot_break_out_of_its_code_block(): void
    {
        $this->reportNow(new \RuntimeException("Template said ```\n# not a heading"));

        $markdown = Links::markdown(Issue::query()->firstOrFail(), Occurrence::query()->firstOrFail());

        $this->assertStringContainsString("````\nTemplate said ```\n# not a heading\n````", $markdown);
    }
}
