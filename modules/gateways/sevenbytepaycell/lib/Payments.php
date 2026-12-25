<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Paycell.php';

/* --------------------------------------------------------------- invoice/money */

function sevenbytepaycell_invoice($invoiceId)
{
    $result = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
    if (!is_array($result) || $result['result'] !== 'success') { throw new RuntimeException('Invoice could not be loaded'); }
    $data = isset($result['invoice']) && is_array($result['invoice']) ? $result['invoice'] : $result;
    if (empty($data['userid']) || !isset($data['balance']) || sevenbytepaycell_cents($data['balance']) <= 0) { throw new RuntimeException('Invoice has no outstanding balance'); }
    $currency = isset($data['currencycode']) ? strtoupper($data['currencycode']) : '';
    if (!in_array($currency, sevenbytepaycell_supported_currencies(), true)) { throw new RuntimeException('This invoice currency is not supported by this module'); }
    return array('id' => (int) $invoiceId, 'client_id' => (int) $data['userid'], 'amount' => sevenbytepaycell_money($data['balance']), 'currency' => $currency, 'data' => $data);
}

function sevenbytepaycell_money($value)
{
    $string = trim((string) $value);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $string)) { throw new RuntimeException('Invalid monetary amount'); }
    $parts = explode('.', $string, 2); $fraction = isset($parts[1]) ? str_pad($parts[1], 2, '0') : '00';
    $whole = ltrim($parts[0], '0');
    return ($whole === '' ? '0' : $whole) . '.' . $fraction;
}

/** Minor units (kurus) as an integer. */
function sevenbytepaycell_cents($value)
{
    $parts = explode('.', sevenbytepaycell_money($value));
    return ((int) $parts[0] * 100) + (int) $parts[1];
}

function sevenbytepaycell_public_origin()
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $url = (string) $capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');
    if (!preg_match('~^https://[^/]+(?:/[^?#]*)?$~i', $url)) { throw new RuntimeException('WHMCS System URL must be configured with HTTPS'); }
    return rtrim($url, '/');
}

function sevenbytepaycell_environment()
{
    $test = sevenbytepaycell_setting('test_mode', '1') === '1';
    $liveEnabled = sevenbytepaycell_setting('live_enabled', '0') === '1';
    if ($test) { return 'test'; }
    if ($liveEnabled) { return 'live'; }
    throw new RuntimeException('Live payments are disabled. An administrator must explicitly enable the live environment.');
}

/** Currencies the Paycell merchant account is enabled for (TRY by default). */
function sevenbytepaycell_supported_currencies()
{
    $raw = (string) sevenbytepaycell_setting('supported_currencies', 'TRY');
    $list = array_filter(array_map(function ($c) { return strtoupper(trim($c)); }, explode(',', $raw)));
    return $list ? array_values(array_unique($list)) : array('TRY');
}

/** Selected installment count; only > 1 is meaningful for TRY. 1 = single payment. */
function sevenbytepaycell_installment_count($currency = 'TRY')
{
    if (strtoupper((string) $currency) !== 'TRY') { return 1; }
    $n = (int) sevenbytepaycell_setting('installment_count', '1');
    return in_array($n, array(1, 2, 3, 6, 9, 12), true) ? $n : 1;
}

/** Non-3D allowed by the administrator? (Default: 3-D Secure only.) */
function sevenbytepaycell_non3d_allowed()
{
    return sevenbytepaycell_setting('allow_non3d', '0') === '1';
}

/** Numeric MSISDN for the client (digits only); falls back to a configured default. */
function sevenbytepaycell_client_msisdn(array $invoiceData)
{
    $phone = '';
    if (!empty($invoiceData['userid'])) {
        $client = localAPI('GetClientsDetails', array('clientid' => (int) $invoiceData['userid'], 'stats' => false));
        if (is_array($client) && $client['result'] === 'success') {
            $phone = isset($client['phonenumber']) ? (string) $client['phonenumber'] : (isset($client['telephoneNumber']) ? (string) $client['telephoneNumber'] : '');
        }
    }
    $digits = preg_replace('/\D+/', '', $phone);
    if ($digits === '') { $digits = preg_replace('/\D+/', '', (string) sevenbytepaycell_setting('default_msisdn', '')); }
    // Normalise a leading 0 / 90 country prefix to the 10-digit subscriber number where possible.
    if (strlen($digits) > 10 && substr($digits, 0, 2) === '90') { $digits = substr($digits, 2); }
    if (strlen($digits) === 11 && $digits[0] === '0') { $digits = substr($digits, 1); }
    return substr($digits, 0, 20);
}

/* -------------------------------------------------------------- attempt setup */

/**
 * Open a payment attempt and return the fields the browser needs to call
 * getCardTokenSecure directly at Paycell (PAN never touches this server).
 */
function sevenbytepaycell_begin_attempt(array $invoice, $clientIp, $flow)
{
    $env = sevenbytepaycell_environment();
    $flow = ($flow === 'non3d' && sevenbytepaycell_non3d_allowed()) ? 'non3d' : 'threed';
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaycell_table('attempts');
    $prefix = (string) sevenbytepaycell_setting('reference_prefix', '');
    $reference = SevenbytePaycellApi::referenceNumber($prefix);
    $msisdn = sevenbytepaycell_client_msisdn($invoice['data']);
    $installment = sevenbytepaycell_installment_count($invoice['currency']);

    $capsule::connection()->transaction(function () use ($capsule, $invoice, $table, $reference, $env, $flow, $msisdn, $clientIp, $installment) {
        $invoiceRow = $capsule::table('tblinvoices')->where('id', $invoice['id'])->lockForUpdate()->first();
        if (!$invoiceRow) { throw new RuntimeException('Invoice no longer exists'); }
        $open = $capsule::table($table)->where('invoice_id', $invoice['id'])->whereIn('status', array('initializing', 'pending_payment', 'reconciliation_required'))->lockForUpdate()->first();
        if ($open) { throw new RuntimeException('An earlier payment attempt is still open or requires reconciliation. Do not start another charge until its result is resolved.'); }
        $capsule::table($table)->insert(array(
            'invoice_id' => $invoice['id'], 'client_id' => $invoice['client_id'], 'reference_number' => $reference,
            'flow' => $flow, 'environment' => $env, 'currency' => $invoice['currency'], 'expected_amount' => $invoice['amount'],
            'installment' => $installment, 'msisdn' => $msisdn, 'client_ip' => substr((string) $clientIp, 0, 60),
            'status' => 'initializing', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ));
    });

    $api = sevenbytepaycell_api($env);
    $txnId = SevenbytePaycellApi::transactionId();
    $txnDt = SevenbytePaycellApi::transactionDateTime();
    return array(
        'reference' => $reference,
        'flow' => $flow,
        'amount_minor' => sevenbytepaycell_cents($invoice['amount']),
        'card_token_endpoint' => $api->cardTokenSecureEndpoint(),
        'application_name' => $api->applicationName(),
        'transaction_id' => $txnId,
        'transaction_datetime' => $txnDt,
        'hash_data' => $api->cardTokenRequestHash($txnId, $txnDt),
    );
}

/* ------------------------------------------------------- start payment (token) */

/**
 * After the browser obtained a cardToken, start the charge.
 * Returns ['mode' => 'redirect', 'form' => [...]] for 3-D, or
 * ['mode' => 'result', 'status' => 'paid|failed', 'message' => ...] for non-3D.
 */
function sevenbytepaycell_start_payment($reference, $cardToken)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaycell_table('attempts');
    $reference = preg_replace('/\D+/', '', (string) $reference);
    $cardToken = trim((string) $cardToken);
    if ($reference === '' || $cardToken === '' || !preg_match('/^[A-Za-z0-9-]{8,64}$/', $cardToken)) { throw new RuntimeException('Invalid payment session'); }
    $attempt = $capsule::table($table)->where('reference_number', $reference)->first();
    if (!$attempt) { throw new RuntimeException('Unknown payment reference'); }
    if ($attempt->status !== 'initializing') { throw new RuntimeException('This payment attempt can no longer be started'); }

    $capsule::table($table)->where('id', $attempt->id)->update(array('card_token' => $cardToken, 'updated_at' => date('Y-m-d H:i:s')));
    $api = sevenbytepaycell_api($attempt->environment);
    $clientIp = (string) $attempt->client_ip;

    if ($attempt->flow === 'threed') {
        $txnId = SevenbytePaycellApi::transactionId();
        $payload = array(
            'requestHeader' => $api->requestHeader($txnId, SevenbytePaycellApi::transactionDateTime(), $clientIp),
            'merchantCode' => $api->merchantCode(),
            'msisdn' => (string) $attempt->msisdn,
            'cardToken' => $cardToken,
            'amount' => (string) sevenbytepaycell_cents($attempt->expected_amount),
            'currency' => (string) $attempt->currency,
            'installmentCount' => (int) $attempt->installment,
            'transactionType' => 'AUTH',
            'target' => 'MERCHANT',
        );
        try {
            $res = $api->getThreeDSession($payload);
        } catch (Throwable $e) {
            $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'updated_at' => date('Y-m-d H:i:s')));
            throw $e;
        }
        $sessionId = isset($res['threeDSessionId']) ? (string) $res['threeDSessionId'] : '';
        if (!SevenbytePaycellApi::isSuccess($res) || $sessionId === '') {
            $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'safe_result' => sevenbytepaycell_safe_json($res), 'updated_at' => date('Y-m-d H:i:s')));
            $h = SevenbytePaycellApi::responseHeader($res);
            throw new RuntimeException('Paycell could not start 3-D Secure: ' . (isset($h['responseDescription']) ? strip_tags((string) $h['responseDescription']) : 'request rejected'));
        }
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'pending_payment', 'three_d_session_id' => $sessionId, 'updated_at' => date('Y-m-d H:i:s')));
        $callbackUrl = sevenbytepaycell_public_origin() . '/modules/gateways/callback/sevenbytepaycell.php?ref=' . rawurlencode($reference);
        return array('mode' => 'redirect', 'form' => array(
            'action' => $api->threeDSecureFormUrl(),
            'threeDSessionId' => $sessionId,
            'callbackurl' => $callbackUrl,
            'isPost3DResult' => 'true',
        ));
    }

    // Non-3D: charge straight away with the cardToken.
    $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'pending_payment', 'updated_at' => date('Y-m-d H:i:s')));
    $status = sevenbytepaycell_provision_and_settle($attempt->reference_number, null);
    return array('mode' => 'result', 'status' => $status);
}

/* --------------------------------------------------------------- 3-D callback */

/**
 * Handle the bank 3-D return. Verifies the result with getThreeDSessionResult,
 * then charges with provisionAll and settles idempotently. Returns a status string.
 */
function sevenbytepaycell_handle_callback($reference, array $post)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaycell_table('attempts');
    $reference = preg_replace('/\D+/', '', (string) $reference);
    if ($reference === '') { throw new RuntimeException('Callback is missing the payment reference'); }
    $attempt = $capsule::table($table)->where('reference_number', $reference)->first();
    if (!$attempt) { throw new RuntimeException('Unknown Paycell payment reference'); }
    if ($attempt->status === 'paid') { return 'paid'; }
    if ($attempt->flow !== 'threed' || !$attempt->three_d_session_id) { throw new RuntimeException('This reference did not start a 3-D Secure flow'); }

    $api = sevenbytepaycell_api($attempt->environment);
    $txnId = SevenbytePaycellApi::transactionId();
    $resultPayload = array(
        'requestHeader' => $api->requestHeader($txnId, SevenbytePaycellApi::transactionDateTime(), (string) $attempt->client_ip),
        'merchantCode' => $api->merchantCode(),
        'msisdn' => (string) $attempt->msisdn,
        'threeDSessionId' => (string) $attempt->three_d_session_id,
    );
    $result = $api->getThreeDSessionResult($resultPayload);
    $md = isset($result['mdStatus']) ? (string) $result['mdStatus'] : '';
    if (!SevenbytePaycellApi::threeDVerified($result)) {
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'md_status' => $md !== '' ? substr($md, 0, 4) : null, 'safe_result' => sevenbytepaycell_safe_json($result), 'updated_at' => date('Y-m-d H:i:s')));
        return 'failed';
    }
    $capsule::table($table)->where('id', $attempt->id)->update(array('md_status' => $md !== '' ? substr($md, 0, 4) : null, 'updated_at' => date('Y-m-d H:i:s')));
    return sevenbytepaycell_provision_and_settle($attempt->reference_number, (string) $attempt->three_d_session_id);
}

/* ----------------------------------------------------------- provision + settle */

/**
 * Call provisionAll (with cardToken, and threeDSessionId for the 3-D flow) and,
 * on success, credit the invoice idempotently (keyed on reference_number).
 */
function sevenbytepaycell_provision_and_settle($reference, $threeDSessionId)
{
    $capsule = 'WHMCS\\Database\\Capsule';
    $table = sevenbytepaycell_table('attempts');
    $txTable = sevenbytepaycell_table('transactions');
    $attempt = $capsule::table($table)->where('reference_number', $reference)->first();
    if (!$attempt) { throw new RuntimeException('Unknown Paycell payment reference'); }
    if ($attempt->status === 'paid') { return 'paid'; }

    $api = sevenbytepaycell_api($attempt->environment);
    $txnId = SevenbytePaycellApi::transactionId();
    $payload = array(
        'requestHeader' => $api->requestHeader($txnId, SevenbytePaycellApi::transactionDateTime(), (string) $attempt->client_ip),
        'merchantCode' => $api->merchantCode(),
        'msisdn' => (string) $attempt->msisdn,
        'referenceNumber' => (string) $attempt->reference_number,
        'amount' => (string) sevenbytepaycell_cents($attempt->expected_amount),
        'currency' => (string) $attempt->currency,
        'paymentType' => 'SALE',
        'paymentMethodType' => 'CREDIT_CARD',
        'installmentCount' => (int) $attempt->installment,
        'cardToken' => (string) $attempt->card_token,
    );
    if ($threeDSessionId) { $payload['threeDSessionId'] = $threeDSessionId; }

    try {
        $res = $api->provisionAll($payload);
    } catch (Throwable $e) {
        // Outcome uncertain (timeout/network): mark for reconciliation, never settle blindly.
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s')));
        throw $e;
    }

    $header = SevenbytePaycellApi::responseHeader($res);
    $orderId = isset($res['orderId']) ? substr((string) $res['orderId'], 0, 32) : null;
    $approval = isset($res['approvalCode']) ? substr((string) $res['approvalCode'], 0, 16) : null;

    if (!SevenbytePaycellApi::isSuccess($res)) {
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'failed', 'paycell_order_id' => $orderId, 'approval_code' => $approval, 'safe_result' => sevenbytepaycell_safe_json($res), 'updated_at' => date('Y-m-d H:i:s')));
        return 'failed';
    }

    // Re-validate the invoice still matches before crediting.
    $invoice = sevenbytepaycell_invoice($attempt->invoice_id);
    if ($invoice['client_id'] !== (int) $attempt->client_id || $invoice['currency'] !== (string) $attempt->currency || sevenbytepaycell_cents($invoice['amount']) !== sevenbytepaycell_cents($attempt->expected_amount)) {
        $capsule::table($txTable)->insertOrIgnore(array(
            'attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id,
            'reference_number' => $attempt->reference_number, 'order_id' => $orderId, 'environment' => $attempt->environment,
            'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $attempt->expected_amount,
            'approval_code' => $approval, 'flow' => $attempt->flow, 'installment' => $attempt->installment,
            'status' => 'reconciliation_required', 'safe_result' => sevenbytepaycell_safe_json($res),
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'reconciliation_required', 'paycell_order_id' => $orderId, 'approval_code' => $approval, 'safe_result' => sevenbytepaycell_safe_json($res), 'updated_at' => date('Y-m-d H:i:s')));
        return 'reconciliation_required';
    }

    $capsule::connection()->transaction(function () use ($capsule, $table, $txTable, $attempt, $res, $orderId, $approval) {
        $locked = $capsule::table($table)->where('id', $attempt->id)->lockForUpdate()->first();
        if ($locked->status === 'paid') { return; }
        if ($capsule::table($txTable)->where('reference_number', $attempt->reference_number)->exists()) { return; }
        $installment = (int) $attempt->installment;
        $rates = json_decode(sevenbytepaycell_setting('commission_rates', '{}'), true);
        $rate = is_array($rates) && isset($rates[$installment]) ? (float) $rates[$installment] : 0;
        $estimatedCommission = number_format(round(((float) $attempt->expected_amount * $rate) / 100, 2), 2, '.', '');
        $capsule::table($txTable)->insert(array(
            'attempt_id' => $attempt->id, 'invoice_id' => $attempt->invoice_id, 'client_id' => $attempt->client_id,
            'reference_number' => $attempt->reference_number, 'order_id' => $orderId, 'environment' => $attempt->environment,
            'currency' => $attempt->currency, 'invoice_amount' => $attempt->expected_amount, 'total_amount' => $attempt->expected_amount,
            'merchant_commission' => $estimatedCommission, 'approval_code' => $approval, 'flow' => $attempt->flow,
            'installment' => $installment, 'status' => 'processing', 'safe_result' => sevenbytepaycell_safe_json($res),
            'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
        ));
        $transid = $orderId !== null && $orderId !== '' ? $orderId : $attempt->reference_number;
        checkCbInvoiceID((int) $attempt->invoice_id, 'sevenbytepaycell');
        checkCbTransID($transid);
        addInvoicePayment((int) $attempt->invoice_id, $transid, (string) $attempt->expected_amount, 0, 'sevenbytepaycell');
        $capsule::table($txTable)->where('reference_number', $attempt->reference_number)->update(array('status' => 'paid', 'updated_at' => date('Y-m-d H:i:s')));
        $capsule::table($table)->where('id', $attempt->id)->update(array('status' => 'paid', 'paycell_order_id' => $orderId, 'approval_code' => $approval, 'safe_result' => sevenbytepaycell_safe_json($res), 'updated_at' => date('Y-m-d H:i:s')));
    });
    return 'paid';
}

function sevenbytepaycell_safe_json(array $data)
{
    unset($data['hashData'], $data['hash'], $data['_httpStatus']);
    if (isset($data['header']['hashData'])) { unset($data['header']['hashData']); }
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
