<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Feedback;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Factory as ViewFactory;
use Ruvelo\Errors\Capture\Recorder;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Throwable;

/**
 * The feedback form (errors.feedback): what @errorsFeedback writes in an
 * error page, and what the default 500 page gets without one.
 *
 * @internal
 */
final class Form
{
    public static function render(): string
    {
        try {
            if (! config('errors.feedback.enabled', false) || ! Route::has('errors.feedback')) {
                return '';
            }

            $token = app(Recorder::class)->lastEventToken();

            return $token === null ? '' : app(ViewFactory::class)->file(dirname(__DIR__, 2).'/resources/views/feedback.blade.php', ['token' => $token])->render();
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * A 500 page without the form gets it before </body>: not in debug,
     * where the page is the stack trace, and not twice.
     */
    public static function inject(BaseResponse $response): void
    {
        try {
            if (! $response instanceof Response || $response->getStatusCode() !== 500 || config('app.debug')
                || ! config('errors.feedback.enabled', false) || ! config('errors.feedback.inject', true)
                || ! str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                return;
            }

            $content = (string) $response->getContent();
            $at = strripos($content, '</body>');

            if ($at === false || str_contains($content, 'data-errors-feedback')) {
                return;
            }

            $form = self::render();

            if ($form !== '') {
                $response->setContent(substr($content, 0, $at).$form.substr($content, $at));
            }
        } catch (Throwable) {
            // The error page as it was.
        }
    }
}
