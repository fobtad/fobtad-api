<?php
// app/Mail/BackupMail.php
namespace App\Mail;

use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The nightly encrypted backup, sent off the server. Unreadable without the backup passphrase. */
class BackupMail extends Mailable
{
    public function __construct(public string $path, public string $name, public int $size) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'FOBTAD database backup ' . now()->format('j M Y'));
    }

    public function content(): Content
    {
        return new Content(htmlString: sprintf(
            '<p>Tonight\'s database backup is attached (%s KB). It is encrypted: only the backup passphrase opens it.</p>'
            . '<p>To restore, run <code>php artisan fobtad:backup-decrypt %s</code> and import the .sql file.</p>'
            . '<p>If this email stops arriving, the nightly backup has stopped.</p>',
            number_format($this->size / 1024, 1),
            e($this->name),
        ));
    }

    public function attachments(): array
    {
        return [Attachment::fromPath($this->path)->as($this->name)->withMime('application/octet-stream')];
    }
}
