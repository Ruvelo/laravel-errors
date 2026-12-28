<?php

declare(strict_types=1);

/*
 * Builds the demo published at https://ruvelo.github.io/laravel-errors/.
 *
 * Boots a Laravel app with the package and runs two weeks of Halyard, a
 * made-up billing SaaS whose code is in demo/halyard: web requests that
 * fail in a controller, a Blade view and a call to Stripe, a queued job,
 * a scheduled task. Each error is recorded by the package exactly as in an
 * app (through Laravel's reporting, the HTTP kernel, the queue and the
 * scheduler), then the real pages, the real email and the real console
 * output are rendered into static files.
 *
 *   php demo/build.php <site-dir> [<shots-dir>]
 *
 * <shots-dir>, when given, receives the same pages without the demo banner,
 * for the screenshots in art/.
 */

use App\Console\ReconcilePayouts;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\WebhookController;
use App\Jobs\SendDunningEmail;
use App\Reports\MarginReport;
use App\Support\Money;
use Illuminate\Auth\GenericUser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Orchestra\Testbench\Foundation\Application;
use Ruvelo\Errors\Capture\StackTrace;
use Ruvelo\Errors\ErrorsServiceProvider;
use Ruvelo\Errors\Facades\Errors;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\ErrorNotification;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

require __DIR__.'/../vendor/autoload.php';

foreach (glob(__DIR__.'/halyard/app/*/{,*/}*.php', GLOB_BRACE) ?: [] as $file) {
    require_once $file;
}

const HOST = 'https://ruvelo.github.io';
const PATH = 'laravel-errors';
const REPO = 'https://github.com/Ruvelo/laravel-errors';
const HALYARD = __DIR__.'/halyard';
define('ROOT', (string) realpath(__DIR__.'/..'));
define('ROOT_ESCAPED', str_replace('/', '\\/', ROOT));

$site = rtrim($argv[1] ?? __DIR__.'/../build/site', '/');
$shots = isset($argv[2]) ? rtrim($argv[2], '/') : null;

foreach ([
    'APP_ENV' => 'production',
    'APP_NAME' => 'Halyard',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_URL' => HOST,
    'APP_TIMEZONE' => 'UTC',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'MAIL_MAILER' => 'array',
    'ERRORS_PATH' => PATH,
    'ERRORS_CRONS' => 'true',
    'ERRORS_BROWSER' => 'true',
    'ERRORS_FEEDBACK' => 'true',
] as $key => $value) {
    putenv("{$key}={$value}");
    $_ENV[$key] = $_SERVER[$key] = $value;
}

$app = Application::create(basePath: null, options: ['extra' => ['providers' => [ErrorsServiceProvider::class]]]);

// Halyard's code is "the app": its frames are the ones that group errors and show their source.
$app->singleton(StackTrace::class, fn () => new StackTrace(HALYARD));
View::addLocation(HALYARD.'/resources/views');
View::addNamespace('demo', __DIR__.'/views');

config()->set('database.default', 'sqlite');
config()->set('database.connections.sqlite.database', ':memory:');
config()->set('errors.rate_limit', 0);
config()->set('errors.notifications.mail', []);
config()->set('errors.request.headers', ['user-agent', 'referer', 'accept-language']);
// Halyard's frames link to its code in this repository (an app would set errors.links.repository).
config()->set('errors.links.source', REPO.'/blob/main/demo/halyard/{file}#L{line}');
config()->set('errors.tags', ['tenant']);
config()->set('errors.request.body', true);
config()->set('logging.default', 'null');
Artisan::call('migrate', ['--force' => true]);

// Halyard's own tables, for the queries in its breadcrumbs.
DB::statement('create table invoices (id integer primary key, number varchar, customer_id integer, total integer)');
DB::statement('create table customers (id integer primary key, name varchar, stripe_id varchar)');
foreach (range(4100, 4899) as $id) {
    DB::table('invoices')->insert(['id' => $id, 'number' => 'HAL-'.$id, 'customer_id' => $id % 400 + 1, 'total' => 129_00]);
}
foreach (range(1, 400) as $id) {
    DB::table('customers')->insert(['id' => $id, 'name' => 'Customer '.$id, 'stripe_id' => 'cus_'.substr(md5((string) $id), 0, 12)]);
}
// Stripe answers the customer lookup, then times out on the charge (App\Services\Stripe).
Http::fake(['api.stripe.com/*' => Http::response(['id' => 'cus_demo', 'object' => 'customer'])]);

// The demo is public: everyone may look.
Gate::define('viewErrors', fn ($user = null): bool => true);

// --- Halyard's routes ---------------------------------------------------------

Route::middleware('web')->group(function (): void {
    Route::get('/invoices/{invoice}/download', [InvoiceController::class, 'download'])->name('invoices.download');
    Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
    Route::get('/billing/receipt/{amount}', fn (string $amount) => Money::format($amount))->name('receipt');
    Route::get('/reports/margins', fn () => (new MarginReport)->margins([['revenue' => 129_00, 'cost' => 31_00], ['revenue' => 0, 'cost' => 4_00]]))->name('reports.margins');
});
// Halyard posts the checkout over its API, with a token.
Route::post('/checkout/{plan}', [CheckoutController::class, 'pay'])->name('checkout');
Route::post('/webhooks/stripe/{event}', [WebhookController::class, 'stripe'])->name('webhooks.stripe');

app(Schedule::class)->call(new ReconcilePayouts)->dailyAt('06:00')->name('payouts:reconcile');
// The rest of Halyard's schedule, which runs fine (the work is a short pause).
app(Schedule::class)->call(fn () => usleep(mt_rand(15, 60) * 1000))->hourly()->name('search:reindex');
app(Schedule::class)->call(fn () => usleep(mt_rand(40, 90) * 1000))->dailyAt('03:00')->name('backups:database');
app(Schedule::class)->call(fn () => usleep(mt_rand(10, 30) * 1000))->dailyAt('08:00')->name('invoices:remind');

// --- Two weeks of Halyard -----------------------------------------------------

$http = $app->make(HttpKernel::class);
$tenants = ['acme-shipping', 'northwind', 'blue-harbour', 'kestrel-labs', 'orchard-co'];
$agents = [
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Safari/605.1.15',
    'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
    'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1',
];
mt_srand(2026);

// Halyard's team, as the pages and the activity show them.
$maya = new GenericUser(['id' => 12, 'name' => 'Maya Chen']);
$sam = new GenericUser(['id' => 31, 'name' => 'Sam Okafor']);

$visit = function (string $method, string $uri, ?int $user = null, array $body = []) use ($http, $tenants, $agents): string {
    Context::flush();
    Context::add('tenant', $tenants[mt_rand(0, count($tenants) - 1)]);

    $user === null ? Auth::forgetGuards() : Auth::guard('web')->setUser(new GenericUser(['id' => $user]));

    $request = Request::create(HOST.$uri, $method, $body, server: [
        'HTTP_USER_AGENT' => $agents[mt_rand(0, count($agents) - 1)],
        'HTTP_REFERER' => HOST.'/dashboard',
        'HTTP_ACCEPT_LANGUAGE' => 'en-GB,en;q=0.9',
        'REMOTE_ADDR' => '203.0.113.'.mt_rand(2, 250),
    ]);
    $request->setLaravelSession(app('session')->driver());

    $response = $http->handle($request);
    $http->terminate($request, $response);
    // As in a worker: the jobs and tasks that run next aren't part of this request.
    app()->forgetInstance('request');

    return (string) $response->getContent();
};

// What a page's script sends, as @errorsBrowser does it.
$beacon = function (string $page, array $error) use ($http, $agents): void {
    $request = Request::create(HOST.'/errors/browser', 'POST', server: [
        'HTTP_USER_AGENT' => $agents[[1, 3][mt_rand(0, 1)]],
        'HTTP_ORIGIN' => HOST,
        'CONTENT_TYPE' => 'application/json',
        'REMOTE_ADDR' => '198.51.100.'.mt_rand(2, 250),
    ], content: (string) json_encode($error + ['u' => HOST.$page, 'f' => '', 'l' => 0]));
    $response = $http->handle($request);
    $http->terminate($request, $response);
    app()->forgetInstance('request');
};

// What someone types in the 500 page's form.
$feedback = function (string $html, array $answer) use ($http): void {
    if (preg_match('/name="token" value="([^"]+)"/', $html, $match) !== 1) {
        return;
    }
    $request = Request::create(HOST.'/errors/feedback', 'POST', $answer + ['token' => html_entity_decode($match[1])], server: ['REMOTE_ADDR' => '203.0.113.'.mt_rand(2, 250)]);
    $response = $http->handle($request);
    $http->terminate($request, $response);
    app()->forgetInstance('request');
};

// The demo's clock stops at 09:41 on Monday 21 December.
const NOW = '2026-12-21 09:41:00';

$at = function (string $day, int $hour, int $minute = 0): void {
    $time = Carbon::parse(sprintf('%s %02d:%02d:00', $day, $hour, $minute));
    Carbon::setTestNow($time->min(Carbon::parse(NOW)->subMinutes(mt_rand(2, 30))));
};

$days = [];
for ($date = Carbon::parse('2026-12-08'); $date->lte('2026-12-21'); $date->addDay()) {
    $days[] = $date->toDateString();
}

foreach ($days as $n => $day) {
    // Release 7b13e08 went out on the 16th with the VAT line on invoices.
    config()->set('errors.release', $day >= '2026-12-16' ? '7b13e08' : '4f2c9a1');
    $today = $day === '2026-12-21';

    // The scheduler, every hour on the hour; the server was down from 2:00
    // to 5:00 this morning, so the backup and the reindex were missed.
    foreach (range(0, 23) as $hour) {
        if (($today && $hour >= 2 && $hour <= 5) || Carbon::parse($day)->setTime($hour, 0)->gt(NOW)) {
            continue;
        }
        Carbon::setTestNow(Carbon::parse($day)->setTime($hour, 0));
        Artisan::call('schedule:run');
    }

    // Invoice downloads deadlocking, more as traffic grows.
    foreach (range(1, $today ? 9 : 6 + $n * 2) as $i) {
        $at($day, $today ? mt_rand(7, 9) : mt_rand(7, 22), mt_rand(0, 59));
        $visit('GET', '/invoices/'.mt_rand(4100, 4899).'/download?signature=9f3c'.mt_rand(1000, 9999).'e1&expires=1797'.mt_rand(100000, 999999), mt_rand(1, 400));
    }

    // The VAT line, broken by the release of the 16th.
    if ($day >= '2026-12-16') {
        foreach (range(1, $today ? 4 : 9) as $i) {
            $at($day, $today ? mt_rand(7, 9) : mt_rand(8, 20), mt_rand(0, 59));
            $visit('GET', '/invoices/'.mt_rand(4100, 4899), mt_rand(1, 400));
        }
    }

    // Stripe timing out: resolved on the 13th, back this morning.
    if ($day <= '2026-12-12' || $today) {
        foreach (range(1, $today ? 3 : 4) as $i) {
            $at($day, $today ? 9 : mt_rand(9, 18), mt_rand(0, 59));
            $visit('POST', '/checkout/growth', mt_rand(1, 400), ['plan' => 'growth', 'seats' => mt_rand(2, 12), 'coupon' => 'WINTER26', 'card_token' => 'tok_'.mt_rand()]);
        }
    }
    if ($day === '2026-12-13') {
        $at($day, 10, 12);
        Errors::resolve(Issue::query()->where('exception', 'Illuminate\Http\Client\ConnectionException')->firstOrFail(), $sam);
    }

    // A webhook Halyard doesn't handle: ignored on the 10th, still counted.
    foreach (range(1, mt_rand(1, 3)) as $i) {
        $at($day, mt_rand(0, 23), mt_rand(0, 59));
        $visit('POST', '/webhooks/stripe/invoice.marked_uncollectible');
    }
    if ($day === '2026-12-10') {
        $at($day, 11, 3);
        $webhook = Issue::query()->where('message', 'like', 'Unhandled Stripe webhook%')->firstOrFail();
        Errors::comment($webhook, "We don't use dunning through Stripe: nothing to do with this event.", $sam);
        Errors::ignore($webhook, $sam);
    }

    // Receipts with a string amount, until the fix on the 15th.
    if ($day <= '2026-12-15') {
        foreach (range(1, mt_rand(2, 5)) as $i) {
            $at($day, mt_rand(8, 20), mt_rand(0, 59));
            $visit('GET', '/billing/receipt/129.00', mt_rand(1, 400));
        }
    }
    if ($day === '2026-12-16') {
        $at($day, 9, 30);
        Errors::resolve(Issue::query()->where('exception', TypeError::class)->firstOrFail(), $maya);
    }

    // Dunning emails failing since the mail provider moved, on the 18th.
    if ($day >= '2026-12-18') {
        foreach (range(1, $today ? 2 : 5) as $i) {
            $at($day, $today ? 8 : mt_rand(8, 20), mt_rand(0, 59));
            try {
                SendDunningEmail::dispatch(mt_rand(4100, 4899));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    // The team on the deadlocks and the VAT line.
    if ($day === '2026-12-17') {
        $at($day, 9, 50);
        $deadlock = Issue::query()->where('exception', 'Illuminate\Database\QueryException')->firstOrFail();
        Errors::assign($deadlock, $maya);
        $at($day, 10, 25);
        Errors::comment($deadlock, "Two workers render the same invoice PDF at once and lock the same row.\nMoving the render to a unique queued job, keyed by invoice.", $maya);
        $at($day, 11, 40);
        Errors::comment($deadlock, 'Getting worse every day, so this is first for the sprint.', $sam);
    }
    if ($day === '2026-12-18') {
        $at($day, 14, 5);
        $vat = Issue::query()->where('exception', ErrorException::class)->firstOrFail();
        Errors::assign($vat, $sam);
        Errors::comment($vat, '7b13e08 stopped passing the VAT rate to the invoice view. Fixed in #412, out with the next release.', $sam);
        Errors::resolveInNextRelease($vat, $sam);
    }

    // The seat picker's script, broken on Safari since the release of the 16th.
    if ($day >= '2026-12-16') {
        foreach (range(1, $today ? 3 : mt_rand(4, 8)) as $i) {
            $at($day, $today ? mt_rand(7, 9) : mt_rand(8, 21), mt_rand(0, 59));
            $beacon('/checkout/growth?seats='.mt_rand(2, 12), [
                'n' => 'TypeError',
                'm' => "null is not an object (evaluating 'picker.querySelector')",
                's' => 'initSeatPicker@'.HOST."/build/assets/checkout-Cm3x8QpL.js:41:27\nmountCheckout@".HOST."/build/assets/checkout-Cm3x8QpL.js:118:5\n@".HOST.'/build/assets/app-D4kq0Lzv.js:9:1203',
            ]);
        }
    }
    if ($day === '2026-12-12') {
        $at($day, 15, 20);
        $beacon('/dashboard', ['n' => 'UnhandledRejection', 'm' => '{"message":"Request failed with status code 502"}', 's' => '']);
    }

    // Two customers say what they were doing when the VAT line broke.
    if ($day === '2026-12-17' || $day === '2026-12-19') {
        $at($day, 11, $day === '2026-12-17' ? 4 : 37);
        $html = $visit('GET', '/invoices/'.mt_rand(4100, 4899), mt_rand(1, 400));
        $feedback($html, $day === '2026-12-17'
            ? ['comments' => 'Opening last month’s invoice to forward it to our accountant. It worked last week.', 'name' => 'Priya Nair', 'email' => 'priya@northwind.example']
            : ['comments' => 'Every invoice I open since this week shows this page. We have a VAT return due Friday.', 'name' => 'Tom Becker', 'email' => 'tom@kestrel-labs.example']);
    }

    // The margins report, opened now and then by the finance team.
    if ($n % 3 === 1) {
        $at($day, $today ? 8 : 16, mt_rand(0, 59));
        $visit('GET', '/reports/margins', 7);
    }
}

Errors::flush();

// The scheduler's last run, a minute ago.
Carbon::setTestNow(Carbon::parse(NOW)->subMinute());
Artisan::call('schedule:run');
Carbon::setTestNow(Carbon::parse(NOW));

// Finance knows about the empty-revenue month: quiet for a week.
$at('2026-12-21', 8, 30);
Errors::snooze(Issue::query()->where('exception', DivisionByZeroError::class)->firstOrFail(), Carbon::parse(NOW)->addDays(7), by: $maya);
Errors::comment(Issue::query()->where('exception', DivisionByZeroError::class)->firstOrFail(), 'A plan with no revenue yet. Finance knows; the report gets a guard next week.', $maya);
Carbon::setTestNow(Carbon::parse(NOW));

// --- Render -------------------------------------------------------------------

Auth::forgetGuards();

$fetch = function (string $uri) use ($http): string {
    $request = Request::create(HOST.'/'.PATH.$uri);
    $response = $http->handle($request);
    $http->terminate($request, $response);

    if ($response->getStatusCode() !== 200) {
        Errors::flush();
        $last = Issue::query()->latest('last_seen_at')->latest('id')->first();

        throw new RuntimeException("The demo page {$uri} failed to render: ".$response->getStatusCode().($last === null ? '' : " ({$last->exception}: {$last->message} at {$last->file}:{$last->line})"));
    }

    return (string) $response->getContent();
};

/** The app's links, as the static site's paths. */
// A list URL's static path: its status, then one filter, then its sort.
// The static demo filters by one thing at a time; an app combines them.
function listPath(array $query): string
{
    $slug = fn (string $value): string => trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value)), '-');
    $path = in_array($query['status'] ?? 'open', ['resolved', 'ignored', 'all'], true) ? $query['status'].'/' : '';

    foreach (['period', 'environment', 'release', 'tag'] as $key) {
        if (is_string($query[$key] ?? null) && $query[$key] !== '') {
            $path .= $key.'-'.$slug($query[$key]).'/';

            break;
        }
    }

    return $path.match ($query['sort'] ?? '') {
        'count' => 'by-count/',
        'users' => 'by-people/',
        default => '',
    };
}

// The list's URL for that path, with the one filter it keeps.
function listUri(array $query): string
{
    $kept = array_intersect_key($query, array_flip(['status', 'sort']));

    foreach (['period', 'environment', 'release', 'tag'] as $key) {
        if (is_string($query[$key] ?? null) && $query[$key] !== '') {
            $kept[$key] = $query[$key];

            break;
        }
    }

    return $kept === [] ? '' : '?'.http_build_query($kept);
}

// Pages the links point to, rendered as they're found.
$queue = [];

$staticLinks = function (string $html) use (&$queue): string {
    $html = str_replace(HOST.'/', '/', $html);

    $html = (string) preg_replace_callback('#href="/'.PATH.'(/(\d+))?(\?[^"]*)?"#', function (array $m) use (&$queue): string {
        parse_str(html_entity_decode(ltrim($m[3] ?? '', '?')), $query);

        if (($m[2] ?? '') !== '') {
            return 'href="/'.PATH.'/'.$m[2].'/'.(isset($query['occurrence']) ? 'occurrence-'.$query['occurrence'].'/' : '').'"';
        }

        $path = listPath($query);
        $queue[$path] ??= listUri($query);

        return 'href="/'.PATH.'/'.$path.'"';
    }, $html);

    // Each filter's choices, as the demo's script turns them into paths.
    if (preg_match('#<form[^>]*class="errors-filters".*?</form>#s', $html, $form) === 1) {
        preg_match_all('#<input type="hidden" name="(status|sort|tag)" value="([^"]*)"#', $form[0], $hidden, PREG_SET_ORDER);
        $base = [];
        foreach ($hidden as [, $name, $value]) {
            $base[$name] = html_entity_decode($value);
        }
        unset($base['tag']);

        preg_match_all('#<select name="(\w+)".*?</select>#s', $form[0], $selects, PREG_SET_ORDER);
        foreach ($selects as [$select, $name]) {
            preg_match_all('#<option value="([^"]*)"#', $select, $options);
            foreach ($options[1] as $value) {
                $query = $base + [$name => html_entity_decode($value)];
                $queue[listPath($query)] ??= listUri($query);
            }
        }
    }

    return $html;
};

$bannerHtml = '<div class="demo-banner">'
    .'The demo of <a href="'.REPO.'">ruvelo/laravel-errors</a>: two weeks of a made-up app, recorded and rendered by the package itself. '
    .'<a href="/'.PATH.'/mail/">The alert email</a> · <a href="/'.PATH.'/console/">The console</a> · <a href="'.REPO.'#readme">Docs</a></div>';

$demoCss = '<style>'
    .'.demo-banner{background:#3d4eff;color:#fff;font:500 .875rem/1.45 system-ui,sans-serif;padding:.55rem 16px;text-align:center}'
    .'.demo-banner a{color:inherit;font-weight:700;text-decoration:underline;text-underline-offset:2px}'
    .'form[method=post] [disabled]{cursor:not-allowed;opacity:.6}'
    .'</style>';

// Status buttons and search work in an app; here they're read-only and the search filters the list in place.
$demoScript = <<<'HTML'
<script>
document.querySelectorAll('form[method=post] button, form[method=post] textarea, form[method=post] input:not([type=hidden]), form[method=post] select').forEach(b => { b.disabled = true; b.title = 'Read-only demo'; });
document.querySelectorAll('.item > input').forEach(b => { b.disabled = false; b.removeAttribute('title'); });
const slug = v => v.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
document.querySelectorAll('form.errors-filters select').forEach(select => {
    select.removeAttribute('onchange');
    select.addEventListener('change', () => {
        const form = select.form, status = form.querySelector('[name=status]').value, sort = (form.querySelector('[name=sort]') || {}).value;
        let path = ['resolved', 'ignored', 'all'].includes(status) ? status + '/' : '';
        if (select.value !== '') path += select.name + '-' + slug(select.value) + '/';
        path += sort === 'count' ? 'by-count/' : sort === 'users' ? 'by-people/' : '';
        location.href = '/__PATH__/' + path;
    });
});
const search = document.querySelector('form[role=search]');
if (search) {
    search.addEventListener('submit', e => e.preventDefault());
    search.querySelector('input[type=search]').addEventListener('input', e => {
        const q = e.target.value.trim().toLowerCase();
        document.querySelectorAll('.errors-list a.errors-row').forEach(row => { row.hidden = q !== '' && !row.textContent.toLowerCase().includes(q); });
    });
}
</script>
HTML;
$demoScript = str_replace('__PATH__', PATH, $demoScript);

$write = function (string $root, string $path, string $html, bool $withBanner = true) use ($staticLinks, $demoCss, $demoScript, $bannerHtml): void {
    $html = $staticLinks($html);
    // Halyard's vendor/ is the package's: shown relative, as in an app.
    $html = str_replace([ROOT.'/', ROOT_ESCAPED.'\\/'], '', $html);
    $html = str_replace('<meta name="robots" content="noindex, nofollow">', '', $html);
    $html = str_replace('</head>', $demoCss.'</head>', $html);
    $html = str_replace('</body>', $demoScript.'</body>', $html);

    if ($withBanner) {
        $html = (string) preg_replace('/<body([^>]*)>/', '<body$1>'.$bannerHtml, $html, 1);
    }

    $file = $root.'/'.($path === '' ? '' : trim($path, '/').'/').'index.html';
    is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
    file_put_contents($file, $html);
};

$pages = ['' => '', 'crons/' => '/crons', 'resolved/' => '?status=resolved', 'ignored/' => '?status=ignored', 'all/' => '?status=all'];

foreach (Issue::query()->with('occurrenceRecords')->get() as $issue) {
    $pages[$issue->id.'/'] = '/'.$issue->id;
    foreach ($issue->occurrenceRecords as $occurrence) {
        $pages[$issue->id.'/occurrence-'.$occurrence->id.'/'] = '/'.$issue->id.'?occurrence='.$occurrence->id;
    }
}

$queue = $pages;
$rendered = [];
while ($queue !== []) {
    $path = array_key_first($queue);
    $uri = $queue[$path];
    unset($queue[$path]);

    if (isset($rendered[$path])) {
        continue;
    }
    $rendered[$path] = true;

    $html = $fetch($uri);
    $write($site, $path, $html);
    $shots === null || $write($shots, $path, $html, false);
}
$pages = $rendered;

// The alert for the error that came back, as the package sends it.
$stripe = Issue::query()->where('exception', 'Illuminate\Http\Client\ConnectionException')->firstOrFail();
$mail = (string) (new ErrorNotification($stripe, 'regression'))->toMail(new AnonymousNotifiable)->render();
$write($site, 'mail/', $mail);
$shots === null || $write($shots, 'mail/', $mail, false);

// The console, with its colours.
$console = [];
foreach ([['errors:list', []], ['errors:show', ['issue' => $stripe->id]]] as [$command, $arguments]) {
    $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, decorated: true);
    Artisan::call($command, $arguments, $output);
    $console[] = ['php artisan '.trim($command.' '.implode(' ', $arguments)), ansiToHtml($output->fetch())];
}
$consoleHtml = view('demo::console', ['blocks' => $console, 'repo' => REPO, 'path' => PATH])->render();
$write($site, 'console/', $consoleHtml);
$shots === null || $write($shots, 'console/', $consoleHtml, false);

fwrite(STDOUT, sprintf(
    "Built the demo (%d errors, %s occurrences, %d pages) into %s\n",
    Issue::query()->count(),
    number_format((int) Issue::query()->sum('occurrences')),
    count($pages) + 2,
    $site,
));

/**
 * The few ANSI codes Symfony's console writes, as spans.
 */
function ansiToHtml(string $ansi): string
{
    $html = '';
    $open = 0;

    foreach (preg_split('/(\e\[[\d;]*m)/', $ansi, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $part) {
        if (preg_match('/^\e\[([\d;]*)m$/', $part, $m) !== 1) {
            $html .= htmlspecialchars($part, ENT_QUOTES);

            continue;
        }

        $classes = [];
        foreach (explode(';', $m[1]) as $code) {
            $class = match ($code) {
                '1' => 'b', '2' => 'dim', '31' => 'red', '32' => 'green', '33' => 'yellow', '34' => 'blue', '36' => 'cyan', '90' => 'gray', '37' => 'white',
                '41' => 'bg-red', '42' => 'bg-green', '43' => 'bg-yellow', '44' => 'bg-blue',
                default => null,
            };
            if ($class !== null) {
                $classes[] = $class;
            }
        }

        if ($classes === []) {
            $html .= str_repeat('</span>', $open);
            $open = 0;
        } else {
            $html .= '<span class="'.implode(' ', $classes).'">';
            $open++;
        }
    }

    return rtrim($html.str_repeat('</span>', $open))."\n";
}
