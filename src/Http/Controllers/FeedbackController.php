<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Ruvelo\Errors\Capture\Text;
use Ruvelo\Errors\Errors;
use Ruvelo\Errors\Models\Feedback;
use Ruvelo\Errors\Models\Issue;
use Ruvelo\Errors\Notifications\FeedbackNotification;
use Ruvelo\Errors\Notifier;
use Ruvelo\Errors\Schema;
use Throwable;

/**
 * What a visitor wrote on the error page (errors.feedback). Public, so the
 * form's token says which error it's about: sealed by the app, good for a
 * day and once. A few a minute from one address.
 */
final class FeedbackController extends Controller
{
    public function store(Request $request, Notifier $notifier): Response
    {
        $event = $this->event((string) $request->input('token', ''));
        $comments = Text::clean(trim((string) $request->input('comments', '')), 2000);
        $saved = false;

        if ($event !== null && $comments !== '' && Schema::has('error_feedback')
            && RateLimiter::attempt('ruvelo-errors:feedback:'.sha1((string) $request->ip()), 5, fn (): bool => true)
            && Cache::add('ruvelo-errors:feedback:'.sha1($event['f'].'|'.$event['n']), true, 86400)
            && ($issue = Issue::forFingerprint($event['f'])) !== null) {
            $email = trim((string) $request->input('email', ''));

            $feedback = Feedback::query()->create([
                'issue_id' => $issue->id,
                'name' => Text::clean(trim((string) $request->input('name', '')), 120) ?: null,
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_substr($email, 0, 190) : null,
                'comments' => $comments,
                'url' => $event['p'] === '' ? null : Text::clean($event['p'], 500),
            ]);
            $saved = true;

            $this->notify($notifier, $issue, $feedback);
        }

        return $request->expectsJson()
            ? response()->noContent($saved ? 201 : 202)
            : response()->view('ruvelo-errors::feedback-sent', ['saved' => $saved]);
    }

    /**
     * @return array{f: string, p: string, e: int, n: string}|null
     */
    private function event(string $token): ?array
    {
        if ($token === '' || strlen($token) > 1024) {
            return null;
        }

        try {
            $event = json_decode(Crypt::decryptString($token), true);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($event) || ! is_string($event['f'] ?? null) || ! is_string($event['n'] ?? null) || ! is_int($event['e'] ?? null) || $event['e'] < Carbon::now()->getTimestamp()) {
            return null;
        }

        return ['f' => $event['f'], 'p' => is_string($event['p'] ?? null) ? $event['p'] : '', 'e' => $event['e'], 'n' => $event['n']];
    }

    /** Once an hour per error at most: a bad deploy can bring many. */
    private function notify(Notifier $notifier, Issue $issue, Feedback $feedback): void
    {
        try {
            if (! Cache::add('ruvelo-errors:feedback-sent:'.$issue->id, true, 3600)) {
                return;
            }

            $notification = new FeedbackNotification($issue, $feedback);
            $notifier->broadcast($notification, $notification->title(), '“'.mb_strimwidth($feedback->comments, 0, 500, '…').'”'.($feedback->name ? ' ('.$feedback->name.')' : ''), Errors::url($issue), [
                'kind' => 'feedback',
                'app' => (string) config('app.name', 'Laravel'),
                'issue' => ['id' => $issue->id, 'fingerprint' => $issue->fingerprint, 'exception' => $issue->exception, 'message' => $issue->message],
                'feedback' => ['name' => $feedback->name, 'email' => $feedback->email, 'comments' => $feedback->comments, 'url' => $feedback->url],
            ]);
        } catch (Throwable) {
            // Kept, even if it can't be sent on.
        }
    }
}
