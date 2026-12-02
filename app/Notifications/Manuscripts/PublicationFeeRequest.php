<?php

namespace App\Notifications\Manuscripts;

use App\Mail\TemplatedMail;
use App\Models\Manuscript;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent with the acceptance: the publication fee and the account to pay it
 * to (config journal.apc), so the article can be published.
 */
class PublicationFeeRequest extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public Manuscript $manuscript)
    {
        $this->afterCommit();
    }

    /** Whether the journal charges a fee (and has an account to pay it to). */
    public static function charged(): bool
    {
        return (float) config('journal.apc.amount', 0) > 0 && filled(config('journal.apc.payment.account'));
    }

    /**
     * The payment placeholders in a language.
     *
     * @return array{amount: string, recipient: string, account: string, bank: string}
     */
    public static function details(string $locale): array
    {
        $amount = (float) config('journal.apc.amount', 0);

        return [
            'amount' => rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.').' '.config('journal.apc.currency', 'EUR'),
            'recipient' => (string) config('journal.apc.payment.recipient'),
            'account' => (string) config('journal.apc.payment.account'),
            'bank' => (string) config($locale === 'mk' ? 'journal.apc.payment.bank_mk' : 'journal.apc.payment.bank_en'),
        ];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $m = $this->manuscript;

        return TemplatedMail::make('publication_fee', [
            'name' => $notifiable->name ?? '',
            'title' => $m->title,
            'reference' => $m->reference,
            ...self::details(app()->getLocale() === 'mk' ? 'mk' : 'en'),
        ], route('author.manuscripts.show', $m));
    }
}
