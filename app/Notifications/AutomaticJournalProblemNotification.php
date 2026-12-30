<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AutomaticJournalProblemNotification extends Notification
{
    use Queueable;

    protected $problem;

    public function __construct(array $problem)
    {
        $this->problem = $problem;
    }

    public function via($notifiable)
    {
        return ['database'];
    }

    public function toDatabase($notifiable)
    {
        return $this->problem;
    }
}
