<?php

namespace App\Notifications\TransactionalEmails;

use App\Notifications\Channels\TransactionalEmailChannel;
use App\Notifications\CustomEmailNotification;
use Illuminate\Notifications\Messages\MailMessage;

class PlanRenewalReminder extends CustomEmailNotification
{
    public function __construct(public string $title, public string $body)
    {
        $this->onQueue('high');
    }

    public function via(): array
    {
        return [TransactionalEmailChannel::class];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)
            ->subject(product_name().': '.$this->title)
            ->view('emails.plan-renewal-reminder', [
                'body' => $this->body,
                'url' => route('server.billing'),
            ]);
    }
}
