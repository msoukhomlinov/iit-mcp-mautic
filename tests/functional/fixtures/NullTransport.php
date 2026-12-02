<?php

declare(strict_types=1);

namespace Symfony\Component\Mailer\Transport;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;

// Test-only replacement for Symfony's null transport. All delivery stays in-process.
final class NullTransport extends AbstractTransport
{
    protected function doSend(SentMessage $message): void
    {
        foreach ($message->getEnvelope()->getRecipients() as $recipient) {
            if ('send-test-transport-failure@example.com' === $recipient->getAddress()) {
                throw new TransportException('Synthetic mail transport failure');
            }
        }
    }

    public function __toString(): string
    {
        return 'null://';
    }
}
