<?php

// Router script for `php -S`, used by BoundedStreamHttpClientTest only. Not a .php file on purpose: Flow would scan it.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
switch ($path) {
    case '/ok':
        header('Content-Type: application/json');
        echo '{"ok":true}';
        break;
    case '/redirect':
        header('Location: /ok', true, 302);
        break;
    case '/big':
        header('Content-Type: application/json');
        echo str_repeat('a', 2000000);
        break;
    case '/slow-headers':
        sleep(15);
        header('Content-Type: application/json');
        echo '{}';
        break;
    case '/slow-body':
        header('Content-Type: application/json');
        echo '{';
        flush();
        sleep(15);
        echo '}';
        break;
    case '/echo-user-agent':
        header('Content-Type: application/json');
        echo json_encode(['userAgent' => $_SERVER['HTTP_USER_AGENT'] ?? null]);
        break;
    case '/html':
        header('Content-Type: text/html');
        echo '<p>x</p>';
        break;
}
