<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

use Mcp\Server\Transport\StreamableHttpTransport;

final class McpHttpTransport extends StreamableHttpTransport
{
    public function send(string $data, array $context): void
    {
        // SDK 0.9 misclassifies unknown handshake-era methods before JSON/SSE framing.
        if (str_contains($data, 'Unknown method ')) {
            $message = json_decode($data, true);
            if (isset($message['id']) && -32600 === ($message['error']['code'] ?? null)
                && str_starts_with($message['error']['message'] ?? '', 'Unknown method "')) {
                $message['error']['code'] = -32601;
                $data = json_encode($message, JSON_THROW_ON_ERROR);
            }
        }

        parent::send($data, $context);
    }
}
