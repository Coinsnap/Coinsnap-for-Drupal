<?php
// Run: php tests/rates-independent-test.php
// With Coinsnap as the provider the amount check must not depend on the coingecko rates service: Coinsnap converts
// the amount itself. Before, a rates service that was down or rate-limited (429) made every Coinsnap payment fail.
// BTCPay still needs the rates.
if (PHP_SAPI !== 'cli') { exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
if (!defined('COINSNAP_SERVER_PATH')) { define('COINSNAP_SERVER_PATH', 'stores'); }
if (!defined('COINSNAP_CURRENCIES')) { define('COINSNAP_CURRENCIES', ['EUR', 'USD', 'SATS', 'BTC', 'CAD', 'JPY', 'GBP', 'CHF', 'RUB']); }
require __DIR__ . '/../src/Coinsnap/library/loader.php';

// The rates service: 'down' (no answer), 'limited' (HTTP 429) or 'up'. Every request is counted.
class RatesHttp implements \Coinsnap\Http\ClientInterface {
    public $mode = 'down';
    public $requests = 0;
    public function request(string $method, string $url, array $headers = [], string $body = ''): \Coinsnap\Http\ResponseInterface {
        $this->requests++;
        if ($this->mode === 'down') {
            throw new \Coinsnap\Exception\ConnectException('cURL error 28: Operation timed out', 0);
        }
        if ($this->mode === 'limited') {
            return new \Coinsnap\Http\Response(429, '{"status":{"error_code":429}}', []);
        }
        return new \Coinsnap\Http\Response(200, json_encode(['rates' => ['btc' => ['value' => 1], 'eur' => ['value' => 80000]]]), []);
    }
}
// No waiting between the retries of a rate-limited rates call.
if (!function_exists('Coinsnap\Client\sleep')) { eval('namespace Coinsnap\Client; function sleep($s) { return 0; }'); }

$passed = 0; $failed = 0;
$check = function ($ok, $label) use (&$passed, &$failed) { $ok ? $passed++ : $failed++; echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n"; };
$run = function (RatesHttp $http, ...$args) {
    try {
        return (new \Coinsnap\Client\Invoice('https://app.coinsnap.io', 'key', $http))->checkPaymentData(...$args);
    } catch (\Throwable $e) {
        return get_class($e);
    }
};

foreach (['down', 'limited'] as $mode) {
    $http = new RatesHttp();
    $http->mode = $mode;
    $r = $run($http, 10.0, 'EUR');
    $check(is_array($r) && $r['result'] === true, "rates service $mode: a Coinsnap payment of 10 EUR is accepted");
    $r = $run($http, 0, 'EUR', 'coinsnap', 'calculation');
    $check(is_array($r) && $r['result'] === true && $r['min_value'] === 0.01, "rates service $mode: the connection check still reports the minimum amount");
    $r = $run($http, 0.001, 'EUR');
    $check(is_array($r) && $r['result'] === false && $r['error'] === 'amountError', "rates service $mode: an amount below the minimum is still refused");
    $r = $run($http, 10.0, 'XYZ');
    $check(is_array($r) && $r['result'] === false && $r['error'] === 'currencyError', "rates service $mode: an unsupported currency is still refused");
    $check($http->requests === 0, "rates service $mode: the Coinsnap check makes no request to it");
}

// BTCPay needs the rates: unchanged.
$http = new RatesHttp();
$http->mode = 'up';
$r = $run($http, 10.0, 'EUR', 'lightning');
$check(is_array($r) && $r['result'] === true && $r['rate'] > 0 && $http->requests === 1, 'BTCPay (lightning): rates are loaded and the rate is returned');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
