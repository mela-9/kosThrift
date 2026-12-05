<?php

declare(strict_types=1);

$runtimeStorage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kostthrift';

$writableDirectories = [
    $runtimeStorage.'/framework/cache/data',
    $runtimeStorage.'/framework/sessions',
    $runtimeStorage.'/framework/views',
    $runtimeStorage.'/app/private',
    $runtimeStorage.'/app/public',
    $runtimeStorage.'/logs',
    $runtimeStorage.'/bootstrap/cache',
];

foreach ($writableDirectories as $directory) {
    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException("Unable to create writable runtime directory: {$directory}");
    }
}

$runtimeEnvironment = [
    'LARAVEL_STORAGE_PATH' => $runtimeStorage,
    'VIEW_COMPILED_PATH' => $runtimeStorage.'/framework/views',
];

// Vercel terminates TLS at its proxy, so restore the original HTTPS context for PHP.
$forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
if (! empty($_SERVER['VERCEL']) || $forwardedProto === 'https' || (getenv('APP_ENV') ?: 'production') === 'production') {
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = '443';
}

if (DIRECTORY_SEPARATOR === '/') {
    $runtimeEnvironment += [
        'APP_CONFIG_CACHE' => $runtimeStorage.'/bootstrap/cache/config.php',
        'APP_EVENTS_CACHE' => $runtimeStorage.'/bootstrap/cache/events.php',
        'APP_PACKAGES_CACHE' => $runtimeStorage.'/bootstrap/cache/packages.php',
        'APP_ROUTES_CACHE' => $runtimeStorage.'/bootstrap/cache/routes.php',
        'APP_SERVICES_CACHE' => $runtimeStorage.'/bootstrap/cache/services.php',
    ];
}

foreach ($runtimeEnvironment as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

$defaults = [
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'LOG_CHANNEL' => 'stderr',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'database',
    'QUEUE_CONNECTION' => 'sync',
];

foreach ($defaults as $name => $value) {
    if (getenv($name) === false) {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

require __DIR__.'/../public/index.php';
