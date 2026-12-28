<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Modules\Shared\Services\PlatformBrand;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class SendAdminMailboxEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [15, 60, 180];

    /**
     * @param  array<string, mixed>  $config
     * @param  array{to: string, cc?: string|null, subject: string, body: string, in_reply_to?: string|null}  $payload
     */
    public function __construct(
        public readonly array $config,
        public readonly array $payload,
    ) {}

    public function handle(): void
    {
        $tls = strtolower((string) ($this->config['smtp_encryption'] ?? 'tls')) === 'ssl';
        $transport = new EsmtpTransport(
            (string) $this->config['smtp_host'],
            (int) $this->config['smtp_port'],
            $tls,
        );
        $transport->setUsername((string) $this->config['smtp_username']);
        $encrypted = $this->config['smtp_password_enc'] ?? null;
        $transport->setPassword($encrypted ? Crypt::decryptString((string) $encrypted) : '');

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(10);
        }

        $mailer = new Mailer($transport);
        $email = (new Email())
            ->from(new Address((string) $this->config['from_address'], (string) ($this->config['from_name'] ?? PlatformBrand::name())))
            ->to((string) $this->payload['to'])
            ->subject((string) $this->payload['subject'])
            ->text((string) $this->payload['body'])
            ->html(nl2br(e((string) $this->payload['body'])));

        if (! empty($this->payload['cc'])) {
            $email->cc((string) $this->payload['cc']);
        }
        if (! empty($this->payload['in_reply_to'])) {
            $email->getHeaders()->addTextHeader('In-Reply-To', (string) $this->payload['in_reply_to']);
        }

        $mailer->send($email);
    }
}
