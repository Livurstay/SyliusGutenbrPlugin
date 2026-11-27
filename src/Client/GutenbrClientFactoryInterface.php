<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Client;

interface GutenbrClientFactoryInterface
{
    public function createClient(string $apiKey, ?string $baseUri = null): GutenbrClientInterface;
}
