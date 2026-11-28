<?php
// Plain PHP checks of the reason shown to the merchant when the API refuses a request, without Drupal:
//   php tests/api-reason-test.php
require __DIR__ . '/../src/Coinsnap/library/loader.php';
require __DIR__ . '/../src/Webhook/ApiReason.php';

use Coinsnap\Exception\RequestException;
use Drupal\drupalcommerce_coinsnap\Webhook\ApiReason;

$failed = 0;
$passed = 0;
function check(string $name, $actual, $expected): void {
    global $failed, $passed;
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL $name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
}
function refusal(int $status, string $body): RequestException {
    return new RequestException('POST', 'https://api.example/api/v1/stores/STORE/webhooks', $status, $body);
}

check('API message', ApiReason::of(refusal(400, '{"message":"Webhook URL must be a valid HTTPS URL."}')), 'Webhook URL must be a valid HTTPS URL.');
check('webhook limit', ApiReason::of(refusal(403, '{"message":"This store has reached its webhook limit. Please contact support to raise it."}')),
    'This store has reached its webhook limit. Please contact support to raise it.');
check('markup and line breaks removed', ApiReason::of(refusal(400, '{"message":"<b>Not</b>\n reachable\t<script>x</script>"}')), 'Not reachable x');
check('capped at 200 characters', strlen(ApiReason::of(refusal(400, json_encode(['message' => str_repeat('a', 500)])))), 200);
check('no JSON', ApiReason::of(refusal(502, '<html>Bad gateway</html>')), '');
check('no message', ApiReason::of(refusal(500, '{"error":"An error occurred."}')), '');
check('message is not text', ApiReason::of(refusal(400, '{"message":{"secret":"x"}}')), '');
check('empty body', ApiReason::of(refusal(401, '')), '');
check('not an API answer', ApiReason::of(new \RuntimeException('{"message":"local"}')), '');
// The status and host stay in the exception message; the body never does.
check('body not in the exception message', strpos(refusal(400, '{"message":"SECRET-TEXT"}')->getMessage(), 'SECRET-TEXT'), false);

echo "passed=$passed failed=$failed\n";
exit($failed > 0 ? 1 : 0);
