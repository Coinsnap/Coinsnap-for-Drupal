<?php
// A new payment gateway on a Coinsnap store without webhooks, saved through the real settings form, against a fake
// API that behaves like the real one: an empty webhook list is 400 "No webhooks found.", and a webhook is only
// created when its URL answers an unsigned test request with 2xx, 401 or 403.
//   FAKE_PROBE_BASE=http://127.0.0.1 php -S 127.0.0.1:8099 modules/custom/drupalcommerce_coinsnap/tests/drupal/fake-webhook-api.php &
//   # settings.php: define("COINSNAP_SERVER_URL", "http://127.0.0.1:8099");
//   drush php:script modules/custom/drupalcommerce_coinsnap/tests/drupal/webhook-after-save-test.php
// Run as the web server's user, with the site answering on FAKE_PROBE_BASE. Test site only: it creates gateways.
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Entity\Payment;
use Drupal\Core\Form\FormState;

define('COINSNAP_CURRENCY_RATES', ['result' => true, 'data' => ['eur' => ['value' => 90000], 'usd' => ['value' => 100000], 'btc' => ['value' => 1]]]);
$passed = 0; $failed = 0;
$check = function (string $name, bool $ok, $detail = null) use (&$passed, &$failed) {
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $detail === null ? '' : ' -- got ' . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
};
$api = function (array $set = null): array {
    if ($set !== null) {
        file_put_contents('/tmp/fake-webhooks.json', json_encode($set + ['webhooks' => [], 'refuse' => '', 'probes' => []]));
    }
    return json_decode((string) file_get_contents('/tmp/fake-webhooks.json'), true);
};
$submit = function (string $id) {
    \Drupal::messenger()->deleteAll();
    \Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->resetCache();
    $gateway = PaymentGateway::load($id) ?? PaymentGateway::create(['id' => $id, 'label' => $id, 'plugin' => 'coinsnap']);
    $formObject = \Drupal::entityTypeManager()->getFormObject('commerce_payment_gateway', $gateway->isNew() ? 'add' : 'edit');
    $formObject->setEntity($gateway);
    $formState = (new FormState())->setValues(['id' => $id, 'label' => $id, 'plugin' => 'coinsnap', 'status' => 1, 'op' => 'Save',
        'configuration' => ['coinsnap' => ['provider' => 'coinsnap', 'store_id' => 'STORE-NEW', 'api_key' => 'key-new-store-1234',
            'webhook_base_url' => 'https://shop.example', 'display_label' => 'Bitcoin', 'discount_type' => 'fixed']]]);
    \Drupal::formBuilder()->submitForm($formObject, $formState);
    \Drupal::entityTypeManager()->getStorage('commerce_payment_gateway')->resetCache();
    $saved = PaymentGateway::load($id);
    return ['errors' => array_map('strval', $formState->getErrors()), 'saved' => $saved,
        'messages' => array_map(fn ($list) => array_map('strval', $list), \Drupal::messenger()->all())];
};
$suffix = substr(md5((string) microtime(true)), 0, 6);

// 1. A new gateway: its webhook URL answers only once the gateway is saved.
$api([]);
$a = 'coinsnap_new_' . $suffix;
$r = $submit($a);
$state = $api();
$check('new gateway on a store without webhooks: the form saves', $r['errors'] === [] && $r['saved'] !== null, $r['errors']);
$check('new gateway: the webhook URL answered the server\'s test request with 401', $state['probes'] === [401], $state['probes']);
$check('new gateway: one webhook registered for /payment/notify/<gateway>', count($state['webhooks']) === 1
    && $state['webhooks'][0]['url'] === 'https://shop.example/payment/notify/' . $a, $state['webhooks']);
$stored = $r['saved'] ? json_decode((string) ($r['saved']->getPluginConfiguration()['webhook'] ?? ''), true) : null;
$check('new gateway: the webhook secret is stored and the gateway is connected', is_array($stored) && ($stored['secret'] ?? '') === ($state['webhooks'][0]['secret'] ?? null)
    && $r['saved']->getPlugin()->webhookConnected());
$check('new gateway: no error message', empty($r['messages']['error']), $r['messages']);
$r = $submit($a);
$check('saving again keeps the webhook', count($api()['webhooks']) === 1 && $r['saved']->getPlugin()->webhookConnected() && empty($r['messages']['error']), $r['messages']);

// 2. The server refuses the webhook: the gateway is saved, not connected, and the merchant is told why.
$api(['refuse' => 'This store has reached its webhook limit. Please contact support to raise it.']);
$b = 'coinsnap_refused_' . $suffix;
$r = $submit($b);
$errors = implode(' | ', $r['messages']['error'] ?? []);
$check('refused webhook: the gateway is still saved', $r['errors'] === [] && $r['saved'] !== null, $r['errors']);
$check('refused webhook: not connected', $r['saved'] !== null && !$r['saved']->getPlugin()->webhookConnected());
$check('refused webhook: the merchant sees "not connected", the server\'s reason and that payments are refused',
    strpos($errors, 'the webhook is not connected: This store has reached its webhook limit.') !== false && strpos($errors, 'Payments with this gateway are refused') !== false, $errors);
$check('refused webhook: no "is connected" message next to it', !preg_grep('/is connected/', $r['messages']['status'] ?? []), $r['messages']);

// 3. No payment starts on a gateway that is not connected (stored state only: no API call).
$before = $api();
$form = \Drupal::service('plugin_form.factory')->createInstance($r['saved']->getPlugin(), 'offsite-payment');
$form->setEntity(Payment::create(['state' => 'new', 'payment_gateway' => $b]));
$refused = '';
try {
    $form->buildConfigurationForm(['#return_url' => 'https://shop.example/return', '#cancel_url' => 'https://shop.example/cancel', '#capture' => TRUE], new FormState());
} catch (PaymentGatewayException $e) {
    $refused = $e->getMessage();
} catch (\Throwable $e) {
    $refused = get_class($e);
}
$check('not connected: the payment is refused with the generic text', $refused === 'The payment could not be started. Please try again later.', $refused);
$check('not connected: no API call was made', $api() === $before);

// 4. Saving again retries.
$api([]);
$r = $submit($b);
$check('saving again connects the webhook', $r['saved']->getPlugin()->webhookConnected() && count($api()['webhooks']) === 1 && empty($r['messages']['error']), $r['messages']);

// 5. A gateway connected before this version (webhook stored, never re-saved) keeps taking payments.
$c = PaymentGateway::create(['id' => 'coinsnap_old_' . $suffix, 'label' => 'Bitcoin', 'plugin' => 'coinsnap', 'configuration' => [
    'provider' => 'coinsnap', 'store_id' => 'STORE-OLD', 'api_key' => 'k', 'webhook_base_url' => 'https://shop.example',
    'webhook' => json_encode(['id' => 'wh-old', 'secret' => 'old-secret', 'url' => 'https://shop.example/payment/notify/x'])]]);
$check('gateway with a stored webhook counts as connected', $c->getPlugin()->webhookConnected());

foreach ([$a, $b] as $id) {
    if ($g = PaymentGateway::load($id)) { $g->delete(); }
}
echo "passed=$passed failed=$failed\n";
exit($failed > 0 ? 1 : 0);
