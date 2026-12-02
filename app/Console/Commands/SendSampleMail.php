<?php

namespace App\Console\Commands;

use App\Http\Controllers\Admin\MailTemplateAdminController;
use App\Mail\MailTemplates;
use App\Mail\TemplatedMail;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Notification as Notifier;

/**
 * Sends one e-mail template, filled with sample values, to an address, so
 * the editorial office can see it in a real mailbox:
 * php artisan mail:sample publication_fee someone@example.org
 */
#[Signature('mail:sample {template : Template key, e.g. publication_fee} {email : Where to send it} {--locale=both : mk, en or both}')]
#[Description('Send an e-mail template with sample values to an address')]
class SendSampleMail extends Command
{
    public function handle(): int
    {
        $key = (string) $this->argument('template');
        $email = (string) $this->argument('email');

        if (MailTemplates::get($key) === null) {
            $this->error("Unknown template {$key}. Known: ".implode(', ', array_keys(MailTemplates::all())));

            return self::FAILURE;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("Not an e-mail address: {$email}");

            return self::FAILURE;
        }

        $locales = match ($this->option('locale')) {
            'mk' => ['mk'],
            'en' => ['en'],
            default => ['mk', 'en'],
        };

        foreach ($locales as $locale) {
            $previous = App::getLocale();
            App::setLocale($locale);

            try {
                $mail = TemplatedMail::make($key, MailTemplateAdminController::sample($locale), url('/dashboard'), $locale);
            } finally {
                App::setLocale($previous);
            }

            $notification = new class($mail) extends Notification
            {
                public function __construct(private MailMessage $mail) {}

                /** @return list<string> */
                public function via(object $notifiable): array
                {
                    return ['mail'];
                }

                public function toMail(object $notifiable): MailMessage
                {
                    return $this->mail;
                }
            };

            Notifier::route('mail', $email)->notifyNow($notification->locale($locale));

            $this->info("Sent {$key} ({$locale}) to {$email}: {$mail->subject}");
        }

        return self::SUCCESS;
    }
}
