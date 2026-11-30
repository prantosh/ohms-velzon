<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class ReportEntryReceiptDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array<int,array> $receipts decoded receipt rows (fields as array) */
    public function __construct(public string $employee, public array $receipts)
    {
    }

    public function build()
    {
        $n = count($this->receipts);

        return $this->subject("Report entries digest - {$n} " . ($n === 1 ? 'entry' : 'entries'))
            ->view('emails.report-entry-receipt-digest');
    }
}
