<?php

declare(strict_types=1);

namespace MauticPlugin\IntellectItMcpBundle\Service;

use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class McpHttpTransport extends StreamableHttpTransport
{
    public function __construct(private readonly ServerRequestInterface $incoming, mixed ...$options)
    {
        parent::__construct($incoming, ...$options);
    }

    public function send(string $data, array $context): void
    {
        // SDK 0.9 looks up unknown handshake-era methods before validating the envelope.
        if (str_contains($data, 'Unknown method ')) {
            $response = json_decode($data, true);
            $request = json_decode((string) $this->incoming->getBody(), true);
            if (-32600 === ($response['error']['code'] ?? null)
                && '2.0' === ($request['jsonrpc'] ?? null)
                && is_string($request['method'] ?? null)
                && isset($request['id']) && $request['id'] === ($response['id'] ?? null)
                && (!array_key_exists('params', $request) || is_array($request['params']))
                && sprintf('Unknown method "%s".', $request['method']) === ($response['error']['message'] ?? null)) {
                $response['error']['code'] = -32601;
                $data = json_encode($response, JSON_THROW_ON_ERROR);
            }
        }

        parent::send($data, $context);
    }
}
