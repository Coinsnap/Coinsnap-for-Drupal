<?php
namespace Drupal\drupalcommerce_coinsnap\PluginForm\OffsiteRedirect;

require_once __DIR__ . '/../../Coinsnap/library/loader.php';

use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

class CoinsnapForm extends PaymentOffsiteForm {

    /**
     * {@inheritdoc}
     */
    public function buildConfigurationForm(array $form, FormStateInterface $form_state){
		
        $form = parent::buildConfigurationForm($form, $form_state);        
        $payment = $this->entity;
        $paymentGatewayPlugin = $payment->getPaymentGateway()->getPlugin();				
        $order = $payment->getOrder();						
        // Without the webhook the shop is never told about the payment: no invoice is created.
        if (!$paymentGatewayPlugin->webhookConnected()) {
            \Drupal::logger('commerce_payment')->error('Coinsnap: payment refused, the webhook is not connected. Save the payment gateway to connect it.');
            throw new PaymentGatewayException('The payment could not be started. Please try again later.');
        }
	$order_id = $payment->getOrderID();
        $address = $order->getBillingProfile()->get('address')->first();
        
        $amount = round($payment->getAmount()->getNumber(), 8);
        $buyerEmail = $order->getEmail();
	$buyerName =  $address->getGivenName().' '.$address->getFamilyName();
	$currency = $payment->getAmount()->getCurrencyCode();
                
        $client = new \Coinsnap\Client\Invoice($paymentGatewayPlugin->getApiUrl(), $paymentGatewayPlugin->getApiKey());
        $checkInvoice = $this->checkAmount($amount, strtoupper($currency));
        
        if ($checkInvoice['result'] === true) {
            
            $redirectUrl = (!empty($paymentGatewayPlugin->getReturnUrl()))? $paymentGatewayPlugin->getReturnUrl() : $form['#return_url'];
            // metadata.orderId (BTCPay) and the top-level orderId (Coinsnap) stay the order ID: onNotify() matches on them.
            $metadata = $this->invoiceMetadata($order);
            $metadata['orderId'] = (string) $order_id;
            if (trim($buyerName) !== '') {
                $metadata['customerName'] = $buyerName;
            }

            $redirectAutomatically = ($paymentGatewayPlugin->getAutoredirect() > 0) ? true : false;
            $walletMessage = '';

            // Handle currencies non-supported by BTCPay Server, we need to change them BTC and adjust the amount.
            if ($currency !== 'BTC' && $paymentGatewayPlugin->getProvider() === 'btcpay') {
                $store = new \Coinsnap\Client\Store($paymentGatewayPlugin->getApiUrl(), $paymentGatewayPlugin->getApiKey());
                $btcpayCurrencies = $store -> getStoreCurrenciesRates($paymentGatewayPlugin->getStoreId(),array($currency));
                $isCurrency = true;
                if(!isset($btcpayCurrencies['result']['error']) && count($btcpayCurrencies['result']['currencies'])>0){
                    if(!isset($btcpayCurrencies['result']['currencies']['BTC_'.$currency])){
                        $isCurrency = false;
                    }
                }
                else {
                    $isCurrency = false;
                }
                    
                // Handle currencies non-supported by BTCPay Server, we need to change them BTC and adjust the amount.
                if( !$isCurrency ){
                    $currency = 'BTC';
                    $rate = 1/$checkInvoice['rate'];
                    $amountBTC = bcdiv(strval($amount), strval($rate), 8);
                    $amount = (float)$amountBTC;
                }
            }
        
            $camount = ($currency === 'BTC')? \Coinsnap\Util\PreciseNumber::parseFloat($amount,8) : \Coinsnap\Util\PreciseNumber::parseFloat($amount,2);
            
            try {
                $invoiceData = $client->createInvoice(
                    $paymentGatewayPlugin->getStoreId(),
                    $currency,
                    $camount,
                    $order_id,
                    $buyerEmail,
                    $buyerName,
                    $redirectUrl,
                    COINSNAP_DRUPAL_REFERRAL_CODE,
                    $metadata,
                    $redirectAutomatically,
                    $walletMessage
                )->getData();
            } catch (\Throwable $e) {
                \Drupal::logger('commerce_payment')->error('Coinsnap: invoice creation failed for order @id (status @status): @reason', ['@id' => $order_id, '@status' => (int) $e->getCode(), '@reason' => \Drupal\drupalcommerce_coinsnap\Webhook\ApiReason::of($e) ?: '-']);
                $invoiceData = [];
            }

            if (empty($invoiceData['checkoutLink']) || empty($invoiceData['id'])) {
                throw new PaymentGatewayException('The payment could not be started. Please try again later.');
            }

            // Only invoices recorded on the order can pay it, and only for the amount and currency sent.
            $invoices = $order->getData('coinsnap_invoices') ?? [];
            $invoices[(string) $invoiceData['id']] = [
                'amount' => $camount->__toString(),
                'currency' => $currency,
                'order_total' => (string) $order->getTotalPrice()->getNumber(),
                'order_currency' => $order->getTotalPrice()->getCurrencyCode(),
            ];
            $order->setData('coinsnap_invoices', $invoices)->save();

            return $this->buildRedirectForm($form, $form_state, $invoiceData['checkoutLink'], [], PaymentOffsiteForm::REDIRECT_GET);
        }
        else {

            if ($checkInvoice['error'] === 'currencyError') {
                $errorMessage = 'Currency '.strtoupper($currency).' is not supported by Coinsnap';
            } elseif ($checkInvoice['error'] === 'amountError') {
                $errorMessage = 'Invoice amount cannot be less than '.$checkInvoice['min_value'].' '.strtoupper($currency);
            } else {
                $errorMessage = $checkInvoice['error'];
            }
            \Drupal::logger('commerce_payment')->error('Invoice request error: '.$errorMessage);
            throw new PaymentGatewayException('Invoice request error: '.$errorMessage);
        }
    }
	
    // Order, customer and line-item data for the invoice; never stops the checkout.
    protected function invoiceMetadata($order): array {
        try {
            // On the site address saved with the gateway (as the webhook URL), not the request's Host.
            $config = $this->entity->getPaymentGateway()->getPlugin()->getConfiguration();
            $base = \Drupal\drupalcommerce_coinsnap\Plugin\Commerce\PaymentGateway\CoinsnapRedirect::normalizeBaseUrl((string) ($config['webhook_base_url'] ?? ''));
            $path = Url::fromRoute('entity.commerce_order.canonical', ['commerce_order' => $order->id()])->getInternalPath();
            $orderUrl = $base !== null ? $base . '/' . ltrim($path, '/') : '';
        } catch (\Throwable $e) {
            $orderUrl = '';
        }
        try {
            return \Drupal\drupalcommerce_coinsnap\InvoiceMetadata::fromOrder($order, (string) $orderUrl, defined('COINSNAP_DRUPAL_VERSION') ? COINSNAP_DRUPAL_VERSION : '');
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function checkAmount($amount, $currency){
        
        $payment = $this->entity;
        $paymentGatewayPlugin = $payment->getPaymentGateway()->getPlugin();
        
        $client = new \Coinsnap\Client\Invoice($paymentGatewayPlugin->getApiUrl(), $paymentGatewayPlugin->getApiKey());
        $store = new \Coinsnap\Client\Store($paymentGatewayPlugin->getApiUrl(), $paymentGatewayPlugin->getApiKey());
        $checkInvoice = [];

        try {
            if ($paymentGatewayPlugin->getProvider() === 'btcpay') {
                try {
                    $storePaymentMethods = $store->getStorePaymentMethods($paymentGatewayPlugin->getStoreId());
                    
                    
                    if ($storePaymentMethods['code'] === 200 && !isset($storePaymentMethods['result']['error'])){
                        if (!$storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']) {
                            $errorMessage = 'No payment method is configured on BTCPay server';
                            $checkInvoice = array('result' => false,'error' => $errorMessage);
                        }
                    }
                    else {
                        $errorMessage = 'Error store loading. Wrong or empty Store ID';
                        $checkInvoice = array('result' => false,'error' => $errorMessage);
                    }

                    if( isset($storePaymentMethods['result']['error']) ){
                        $errorMessage = 'Error data handling ('.$storePaymentMethods['result']['error'].')';
                        $checkInvoice = array('result' => false,'error' => $errorMessage);
                    }
                    elseif ($storePaymentMethods['result']['onchain'] && !$storePaymentMethods['result']['lightning']) {
                        $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency), 'bitcoin');
                    } elseif ($storePaymentMethods['result']['lightning']) {
                        $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency), 'lightning');
                    }
                } catch (\Throwable $e) {
                    $errorMessage = 'API connection is not established';
                    $checkInvoice = array('result' => false,'error' => $errorMessage);
                }
            } else {
                $checkInvoice = $client->checkPaymentData((float)$amount, strtoupper($currency));
            }
        } catch (\Throwable $e) {
            $errorMessage = 'API connection is not established';
            $checkInvoice = array('result' => false,'error' => $errorMessage);
        }
        return $checkInvoice;
    }
}
