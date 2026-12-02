<?php

declare(strict_types=1);

use MauticPlugin\IntellectItMcpBundle\Controller\McpController;
use Symfony\Component\HttpFoundation\Request;

// Mautic 7.2.3 handles OPTIONS outside the kernel. Exercise the bundle at its controller boundary.
define('MAUTIC_ROOT_DIR', $argv[1].'/docroot');
chdir(MAUTIC_ROOT_DIR);
require MAUTIC_ROOT_DIR.'/app/config/bootstrap.php';

$kernel = new AppKernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$request = Request::create($argv[2], 'OPTIONS', server: [
    'HTTP_ORIGIN'                         => $argv[3],
    'HTTP_ACCESS_CONTROL_REQUEST_METHOD'  => 'POST',
    'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization, content-type, mcp-protocol-version, mcp-session-id',
]);

echo $kernel->getContainer()->get(McpController::class)->mcpAction($request);
