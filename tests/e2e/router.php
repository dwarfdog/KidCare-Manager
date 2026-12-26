<?php

$projectDirectory = dirname(__DIR__, 2);
$publicDirectory = $projectDirectory . DIRECTORY_SEPARATOR . 'public';
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestedFile = realpath($publicDirectory . DIRECTORY_SEPARATOR . ltrim((string) $requestPath, '/'));

if ($requestedFile !== false
    && str_starts_with($requestedFile, $publicDirectory . DIRECTORY_SEPARATOR)
    && is_file($requestedFile)
) {
    return false;
}

// E2E_DATABASE: la base d'une suite lancee a part (playwright.config.js); sans elle, var/e2e.db.
$databasePath = str_replace('\\', '/', getenv('E2E_DATABASE') ?: $projectDirectory . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'e2e.db');
$environment = [
    'APP_ENV' => 'test',
    'APP_DEBUG' => '0',
    'DATABASE_URL' => 'sqlite:///' . $databasePath,
    'BANK_ENCRYPTION_KEY' => 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=',
    'MESSENGER_TRANSPORT_DSN' => 'doctrine://default?auto_setup=0',
];

// Cache de Symfony propre a une suite lancee a part (lu par le noyau dans $_SERVER).
if (getenv('APP_CACHE_DIR')) {
    $environment['APP_CACHE_DIR'] = getenv('APP_CACHE_DIR');
}

// Chemin complet de Tesseract, quand la suite le donne: le PATH du poste n'arrive pas aux programmes lances d'ici.
if (getenv('TESSERACT_BINARY_PATH')) {
    $environment['TESSERACT_BINARY_PATH'] = getenv('TESSERACT_BINARY_PATH');
}

foreach ($environment as $name => $value) {
    putenv($name . '=' . $value);
    $_ENV[$name] = $value;
    $_SERVER[$name] = $value;
}

$frontController = $publicDirectory . DIRECTORY_SEPARATOR . 'index.php';
$_SERVER['SCRIPT_FILENAME'] = $frontController;

require $frontController;
