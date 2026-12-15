<?php

namespace App\Mail;

use App\Enums\ReportFormat;
use App\Services\Reports\SpreadsheetExport;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * A scheduled report, attached as Excel or CSV. The attachment is held in
 * memory: scheduled reports are summary tables, never the lead list.
 */
class ScheduledReport extends Mailable
{
    public function __construct(
        public string $scheduleName,
        public string $reportLabel,
        public string $period,
        public string $organizationName,
        public string $contents,
        public string $filename,
        public ReportFormat $format,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->organizationName !== '' ? $this->organizationName.' via FynnHub' : (string) config('mail.from.name')),
            subject: $this->scheduleName.': '.$this->period,
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.scheduled-report-text');
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->contents, $this->filename)
                ->withMime($this->format === ReportFormat::Excel ? SpreadsheetExport::MimeType : 'text/csv'),
        ];
    }
}
