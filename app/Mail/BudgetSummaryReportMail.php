<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class BudgetSummaryReportMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $summary
     */
    public function __construct(
        public readonly User $user,
        public readonly array $summary,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('budget.reports.email_subject', [
                'from' => $this->summary['period_from'],
                'to' => $this->summary['period_to'],
            ]),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.budget-summary-report',
        );
    }
}
