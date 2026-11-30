<?php
// Router for `php -S`: the webhook endpoints of the Coinsnap API as the real one answers them, for
// tests/drupal/webhook-after-save-test.php. State and switches are in /tmp/fake-webhooks.json:
//   {"webhooks": [...], "refuse": "" | "<message for a 403>", "probes": [<status the webhook URL answered>, ...]}
// Like the real API it answers an empty webhook list with 400 "No webhooks found." and, before creating a webhook,
// posts an unsigned test request to the webhook URL and accepts only 2xx, 401 or 403. The test request goes to
// FAKE_PROBE_BASE (the test site itself) instead of the URL's own scheme and host.
$file = '/tmp/fake-webhooks.json';
$state = (is_file($file) ? json_decode((string) file_get_contents($file), true) : null) ?: [];
$state += ['webhooks' => [], 'refuse' => '', 'probes' => []];
$save = function () use (&$state, $file) { file_put_contents($file, json_encode($state)); };
$answer = function (int $status, $body) { http_response_code($status); header('Content-Type: application/json'); echo json_encode($body); return true; };
$public = fn (array $w) => ['id' => $w['id'], 'enabled' => true, 'url' => $w['url'], 'events' => $w['events']];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST' && preg_match('#/api/v1/stores/[^/]+/invoices$#', $path)) {
    return $answer(200, ['id' => 'INV-1', 'checkoutLink' => 'https://pay.example/i/INV-1']);
}
if (!preg_match('#^/api/v1/stores/[^/]+/webhooks(?:/([^/]+))?/?$#', $path, $m)) {
    return $answer(404, []);
}
$id = $m[1] ?? '';
if ($method === 'GET' && $id === '') {
    return $state['webhooks'] ? $answer(200, array_map($public, $state['webhooks'])) : $answer(400, ['message' => 'No webhooks found.']);
}
if ($method === 'GET') {
    foreach ($state['webhooks'] as $w) {
        if ($w['id'] === $id) { return $answer(200, $public($w)); }
    }
    return $answer(400, ['message' => "Webhook doesn't exist"]);
}
if ($method === 'DELETE') {
    $state['webhooks'] = array_values(array_filter($state['webhooks'], fn ($w) => $w['id'] !== $id));
    $save();
    return $answer(204, []);
}
if ($method === 'POST' && $id === '') {
    $body = json_decode((string) file_get_contents('php://input'), true) ?: [];
    $url = (string) ($body['url'] ?? '');
    if ($state['refuse'] !== '') {
        return $answer(403, ['message' => $state['refuse']]);
    }
    $probe = curl_init(rtrim((string) getenv('FAKE_PROBE_BASE'), '/') . parse_url($url, PHP_URL_PATH));
    curl_setopt_array($probe, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"purpose":"webhook_url_validation"}', CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: Coinsnap/1.0'], CURLOPT_TIMEOUT => 5]);
    curl_exec($probe);
    $status = (int) curl_getinfo($probe, CURLINFO_RESPONSE_CODE);
    $state['probes'][] = $status;
    if (!(($status >= 200 && $status < 300) || $status === 401 || $status === 403)) {
        $save();
        return $answer(400, ['message' => "The provided URL ($url) is not reachable. Please ensure that the URL is correct and that the server is accepting requests."]);
    }
    $webhook = ['id' => (string) (count($state['webhooks']) + 1), 'url' => $url, 'events' => $body['events'] ?? [], 'secret' => bin2hex(random_bytes(16))];
    $state['webhooks'][] = $webhook;
    $save();
    return $answer(200, ['id' => $webhook['id'], 'secret' => $webhook['secret'], 'url' => $url, 'events' => $webhook['events']]);
}
return $answer(404, []);
