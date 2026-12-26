<?php

declare(strict_types=1);

namespace Ruvelo\Errors\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The same notification, sent by a queue worker: what's used when
 * errors.notifications.queue is set (true for the default queue, or a
 * queue's name).
 */
class QueuedErrorNotification extends ErrorNotification implements ShouldQueue
{
    use Queueable;
}
