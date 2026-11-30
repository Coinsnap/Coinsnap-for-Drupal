<?php
// Plain PHP checks of the webhook list call, without Drupal: php tests/empty-webhook-list-test.php
// The Coinsnap API answers GET /stores/{id}/webhooks with HTTP 400 {"message":"No webhooks found."} for a store that
// has no webhook yet. That must read as an empty list, so the first save of the gateway can register the webhook;
// every other failure must still throw, so an outage is never taken for "no webhook".
require __DIR__ . '/../src/Coinsnap/library/loader.php';

use Coinsnap\Client\Webhook;
use Coinsnap\Http\ClientInterface;
use Coinsnap\Http\Response;
use Coinsnap\Http\ResponseInterface;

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

// What getWebhooks() does with one API answer: the number of webhooks, or "throws <status>".
function listed(int $status, string $body): string {
    $http = new class($status, $body) implements ClientInterface {
        private $status;
        private $body;
        public function __construct(int $status, string $body) { $this->status = $status; $this->body = $body; }
        public function request(string $method, string $url, array $headers = [], string $body = ''): ResponseInterface {
            return new Response($this->status, $this->body, []);
        }
    };
    try {
        return (string) count((new Webhook('https://api.example', 'key', $http))->getWebhooks('STORE'));
    } catch (\Coinsnap\Exception\RequestException $e) {
        return 'throws ' . $e->getCode();
    } catch (\Throwable $e) {
        return 'throws ' . get_class($e);
    }
}

check('store without webhooks (real Coinsnap answer)', listed(400, '{"message":"No webhooks found."}'), '0');
check('empty list', listed(200, '[]'), '0');
check('one webhook', listed(200, '[{"id":"1","enabled":true,"url":"https://shop.example/hook","events":["New"]}]'), '1');
check('other 400 message', listed(400, '{"message":"Store ID is required."}'), 'throws 400');
check('400 with the text inside another message', listed(400, '{"message":"Error: No webhooks found. Try again"}'), 'throws 400');
check('400 without JSON', listed(400, 'Bad Request'), 'throws 400');
check('400 with empty body', listed(400, ''), 'throws 400');
check('unauthorized', listed(401, '{"message":"Unauthorized"}'), 'throws 401');
check('forbidden', listed(403, '{"message":"No webhooks found."}'), 'throws 403');
check('rate limited', listed(429, '{"message":"Too many requests"}'), 'throws 429');
check('server error', listed(500, '{"error":"An error occurred while trying to get webhooks."}'), 'throws 500');
check('BTCPay unknown store', listed(404, ''), 'throws 404');

echo "passed=$passed failed=$failed\n";
exit($failed > 0 ? 1 : 0);
