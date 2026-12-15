<?php

declare(strict_types=1);

use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Request;
use EnrolmentSync\Services;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(503);
    header('Content-Type: application/json');
    echo '{"error":{"code":"not_installed","message":"Dependencies are not installed; run composer install."}}';

    return;
}
require $autoload;

(new Api(static fn (): Services => Services::fromEnvironment()))->handle(Request::fromGlobals())->send();
