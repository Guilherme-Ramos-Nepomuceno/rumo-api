<?php

namespace App\Mail;

use App\Email\OutgoingEmail;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * O único Mailable do app: desenha um OutgoingEmail com o modelo dele (ADR-020).
 * Quem envia nunca cria Mailable; usa a porta App\Email\EmailGateway.
 */
class TransactionalMail extends Mailable
{
    public function __construct(public readonly OutgoingEmail $email) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->email->subject, tags: [$this->email->kind]);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.'.$this->email->view, with: $this->email->data);
    }
}
