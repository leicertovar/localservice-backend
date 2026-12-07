<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * La verificación automática (IA) no aprobó al proveedor. A diferencia del rechazo del
 * administrador, la cuenta no se elimina y el motivo es genérico: no se revela qué detectó la IA.
 */
class ProveedorNoVerificadoMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $correoSoporte;

    public function __construct(public string $nombre)
    {
        $this->correoSoporte = (string) config('legal.correo');
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'No pudimos verificar tus documentos en LocalService');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.proveedor_no_verificado');
    }
}
