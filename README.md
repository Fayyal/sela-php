# Sela Pay PHP library

One file, no dependencies besides cURL. PHP 7.2+.

Docs: https://pay.selapay.ly/docs

## Install

```bash
composer require selapay/sela-php
```

Until the package is listed on Packagist, add this repository first:

```bash
composer config repositories.sela vcs https://github.com/Fayyal/sela-php
composer require selapay/sela-php
```

Or copy `Sela.php` into your project and `require` it.

## Create a payment

```php
$sela = new Sela('sl_test_…');   // sl_live_… for real payments

$payment = $sela->createCheckout([
    'amount'     => '100.00',
    'reference'  => 'ORDER_12345',
    'return_url' => 'https://shop.example.ly/thanks',
], 'ORDER_12345');               // Idempotency-Key

header('Location: ' . $payment['url']);
```

## Confirm it

At your webhook URL:

```php
try {
    $event = Sela::webhook($webhookSecret);   // verifies signature and freshness
} catch (SelaException $e) {
    http_response_code(401);
    exit;
}

if ($event['event'] === 'payment.success') {
    $payment = $sela->getPayment($event['trx_ref']);   // source of truth
    // match $payment['amount'] and $payment['reference'] with your order, then fulfil it
}
http_response_code(200);
```

## Errors

Failed requests throw `SelaException`: `$e->errorCode` is the error name (for example `INVALID_INPUTS`),
`$e->getCode()` the HTTP status, and `$e->fields` the field errors.

## Keep the token on your server

The access token is secret. Never put it in a web page or a mobile app.

العربية: https://pay.selapay.ly/docs/resources/sdks
