<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Core\ImportService;
use App\Database\Connection;
use App\Http\Api;

$timezone = getenv('INSTITUTION_TIMEZONE') ?: 'Pacific/Auckland';
$uploadDir = getenv('UPLOAD_DIR') ?: __DIR__ . '/../var/uploads';

$api = new Api(
    static fn (): ImportService => ImportService::create(Connection::fromEnv(), $timezone),
    $uploadDir,
);

$api->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_SERVER['REQUEST_URI'] ?? '/');
