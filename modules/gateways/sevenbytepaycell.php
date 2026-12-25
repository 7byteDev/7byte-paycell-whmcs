<?php
/**
 * Paycell Payment Module v1.0  (Turkcell Paycell)
 * Copyright (c) 7byte.dev
 */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

function sevenbytepaycell_MetaData()
{
    return array('DisplayName' => 'Paycell Payment Module v1.0', 'APIVersion' => '1.1');
}

function sevenbytepaycell_config()
{
    return array(
        'FriendlyName' => array('Type' => 'System', 'Value' => 'Pay with Paycell (Credit / Debit Card)'),
        'instructions' => array('Type' => 'textarea', 'FriendlyName' => 'Customer instructions', 'Description' => 'Optional instructions shown on the invoice. Credentials and environment are managed in Addons &rarr; Paycell Payment Module.'),
    );
}

function sevenbytepaycell_link($params)
{
    $root = dirname(__FILE__) . '/sevenbytepaycell/';
    require_once $root . 'lib/Support.php';
    $url = sevenbytepaycell_module_url($params, 'checkout.php');
    $label = htmlspecialchars(sevenbytepaycell_text('pay', $params), ENT_QUOTES, 'UTF-8');
    $invoice = (int) $params['invoiceid'];
    $token = hash_hmac('sha256', $invoice . '|' . (int) $params['clientdetails']['userid'], sevenbytepaycell_local_key());
    return '<form method="post" action="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="invoiceid" value="' . $invoice . '">'
        . '<input type="hidden" name="guard" value="' . $token . '">'
        . '<button class="btn btn-primary" type="submit">' . $label . '</button></form>';
}

/** Native WHMCS refund -> Paycell reverse (same day, full) or refundAll (after day-end / partial). */
function sevenbytepaycell_refund($params)
{
    $root = dirname(__FILE__) . '/sevenbytepaycell/';
    require_once $root . 'lib/Payments.php';
    $capsule = 'WHMCS\\Database\\Capsule';
    try {
        $transid = (string) $params['transid'];
        $row = $capsule::table(sevenbytepaycell_table('transactions'))
            ->where('order_id', $transid)->orWhere('reference_number', $transid)->first();
        if (!$row || !in_array($row->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Original payment was not found or is not refundable'); }
        if ((string) $row->currency !== strtoupper((string) $params['currency'])) { throw new RuntimeException('Refund currency does not match the original payment'); }
        $ledgerAmount = sevenbytepaycell_money($params['amount']);
        $ledgerCents = sevenbytepaycell_cents($ledgerAmount);
        if ($ledgerCents <= 0 || $ledgerCents > sevenbytepaycell_cents($row->invoice_amount)) { throw new RuntimeException('Refund amount must be positive and within the original invoice payment'); }

        // Reverse (iptal) only for a same-day, full-amount cancellation; otherwise refundAll (iade).
        $sameDay = substr((string) $row->created_at, 0, 10) === date('Y-m-d');
        $fullAmount = $ledgerCents === sevenbytepaycell_cents($row->invoice_amount);
        $operation = ($sameDay && $fullAmount) ? 'reverse' : 'refund';

        $attempt = $capsule::table(sevenbytepaycell_table('attempts'))->where('reference_number', $row->reference_number)->first();
        $msisdn = $attempt ? (string) $attempt->msisdn : '';
        $clientIp = $attempt ? (string) $attempt->client_ip : '';

        $requestRef = SevenbytePaycellApi::referenceNumber((string) sevenbytepaycell_setting('reference_prefix', ''));
        $capsule::connection()->transaction(function () use ($capsule, $row, $requestRef, $ledgerAmount, $ledgerCents, $operation) {
            $locked = $capsule::table(sevenbytepaycell_table('transactions'))->where('id', $row->id)->lockForUpdate()->first();
            if (!$locked || !in_array($locked->status, array('paid', 'partially_refunded'), true)) { throw new RuntimeException('Payment is no longer refundable'); }
            $reserved = sevenbytepaycell_cents($capsule::table(sevenbytepaycell_table('reversals'))->where('transaction_row_id', $row->id)->whereNotIn('status', array('failed'))->sum('ledger_amount'));
            if ($ledgerCents > sevenbytepaycell_cents($locked->invoice_amount) - $reserved) { throw new RuntimeException('Refund exceeds the remaining WHMCS refundable balance'); }
            $capsule::table(sevenbytepaycell_table('reversals'))->insert(array(
                'request_ref' => $requestRef, 'transaction_row_id' => $row->id, 'original_reference_number' => $row->reference_number,
                'order_id' => $row->order_id, 'operation' => $operation, 'amount' => $ledgerAmount, 'ledger_amount' => $ledgerAmount,
                'currency' => $row->currency, 'status' => 'processing', 'admin_id' => isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : null,
                'reason' => 'Native WHMCS refund action', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
            ));
        });

        $api = sevenbytepaycell_api($row->environment);
        $payload = array(
            'requestHeader' => $api->requestHeader(SevenbytePaycellApi::transactionId(), SevenbytePaycellApi::transactionDateTime(), $clientIp),
            'merchantCode' => $api->merchantCode(),
            'msisdn' => $msisdn,
            'originalReferenceNumber' => (string) $row->reference_number,
            'referenceNumber' => $requestRef,
            'amount' => (string) $ledgerCents,
        );
        $result = $operation === 'reverse' ? $api->reverse($payload) : $api->refundAll($payload + array('pointAmount' => ''));
        if (!SevenbytePaycellApi::isSuccess($result)) {
            $h = SevenbytePaycellApi::responseHeader($result);
            throw new RuntimeException('Paycell ' . $operation . ' failed: ' . (isset($h['responseDescription']) ? strip_tags((string) $h['responseDescription']) : 'provider rejected the refund'));
        }
        $providerRef = isset($result['approvalCode']) ? substr((string) $result['approvalCode'], 0, 64) : null;
        $capsule::table(sevenbytepaycell_table('reversals'))->where('request_ref', $requestRef)->update(array('status' => 'complete', 'provider_reference' => $providerRef, 'safe_result' => sevenbytepaycell_safe_json($result), 'updated_at' => date('Y-m-d H:i:s')));
        $refunded = sevenbytepaycell_cents($capsule::table(sevenbytepaycell_table('reversals'))->where('transaction_row_id', $row->id)->where('status', 'complete')->sum('ledger_amount'));
        $status = $refunded >= sevenbytepaycell_cents($row->invoice_amount) ? 'refunded' : 'partially_refunded';
        $capsule::table(sevenbytepaycell_table('transactions'))->where('id', $row->id)->update(array('status' => $status, 'updated_at' => date('Y-m-d H:i:s')));
        return array('status' => 'success', 'transid' => $providerRef ? $providerRef : $requestRef, 'fees' => '0.00', 'rawdata' => array('operation' => $operation, 'referenceNumber' => $requestRef, 'originalReferenceNumber' => $row->reference_number, 'amount' => $ledgerAmount, 'currency' => $row->currency));
    } catch (Throwable $e) {
        if (isset($requestRef)) { $capsule::table(sevenbytepaycell_table('reversals'))->where('request_ref', $requestRef)->where('status', 'processing')->update(array('status' => 'reconciliation_required', 'updated_at' => date('Y-m-d H:i:s'))); }
        return array('status' => 'error', 'rawdata' => array('message' => $e->getMessage()));
    }
}
