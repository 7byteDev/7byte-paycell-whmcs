<?php
/**
 * Dependency-free smoke test for the Paycell module.
 * Exercises the static helpers and the documented getCardTokenSecure hash
 * scheme. It does NOT touch the database or contact Paycell.
 *
 * Run:  php tests/run.php
 */
define('WHMCS', true);
require_once __DIR__ . '/../modules/gateways/sevenbytepaycell/lib/Paycell.php';

$tests = 0; $failed = 0;
function check($label, $condition) {
    global $tests, $failed;
    $tests++;
    if ($condition) { echo "  ok   $label\n"; }
    else { $failed++; echo "  FAIL $label\n"; }
}

echo "Paycell module smoke test\n";

/* --- static helpers --- */
$txId = SevenbytePaycellApi::transactionId();
check('transactionId is 20 numeric digits', is_string($txId) && preg_match('/^\d{20}$/', $txId) === 1);
check('transactionId values differ', SevenbytePaycellApi::transactionId() !== SevenbytePaycellApi::transactionId());

$dt = SevenbytePaycellApi::transactionDateTime();
check('transactionDateTime is 17 digits (YmdHis + ms)', preg_match('/^\d{17}$/', $dt) === 1);

$ref = SevenbytePaycellApi::referenceNumber('777');
check('referenceNumber is numeric and <= 20 chars', preg_match('/^\d{1,20}$/', $ref) === 1);
check('referenceNumber keeps the prefix', strpos($ref, '777') === 0);

check('isSuccess true on responseCode 0', SevenbytePaycellApi::isSuccess(array('responseHeader' => array('responseCode' => '0'))));
check('isSuccess false on responseCode 1', !SevenbytePaycellApi::isSuccess(array('responseHeader' => array('responseCode' => '1'))));
check('isSuccess reads header{} for getCardTokenSecure', SevenbytePaycellApi::isSuccess(array('header' => array('responseCode' => '0'))));

$good3d = array(
    'responseHeader' => array('responseCode' => '0'),
    'threeDOperationResult' => array('threeDResult' => '0'),
    'mdStatus' => '1',
);
check('threeDVerified true on 0/0/1', SevenbytePaycellApi::threeDVerified($good3d));
$bad3d = $good3d; $bad3d['mdStatus'] = '0';
check('threeDVerified false on mdStatus 0', !SevenbytePaycellApi::threeDVerified($bad3d));

/* --- hash scheme (getCardTokenSecure) --- */
$creds = array(
    'application_name' => 'PAYCELLTEST',
    'application_pwd'  => 'PaycellTestPassword',
    'secure_code'      => 'PAYCELL12345',
    'merchant_code'    => '9998',
);
$api = new SevenbytePaycellApi('test', $creds);

$fixedTxId = '00000000000000000001';
$fixedDt   = '20261225120000000';

// Recompute the expected request hash exactly as the portal documents it.
$hash = function ($v) { return base64_encode(hash('sha256', mb_strtoupper($v, 'UTF-8'), true)); };
$securityData = $hash($creds['application_pwd'] . $creds['application_name']);
$expectedReq  = $hash($creds['application_name'] . $fixedTxId . $fixedDt . $creds['secure_code'] . $securityData);

$actualReq = $api->cardTokenRequestHash($fixedTxId, $fixedDt);
check('cardTokenRequestHash matches documented formula', hash_equals($expectedReq, $actualReq));
check('request hash is Base64 of a 32-byte digest', strlen(base64_decode($actualReq, true)) === 32);

// Build a matching response hash and confirm verification accepts it, rejects a tampered one.
$responseDateTime = '20261225120001000';
$responseCode = '0';
$cardToken = 'TESTCARDTOKEN0001';
$responseHash = $hash($creds['application_name'] . $fixedTxId . $responseDateTime . $responseCode . $cardToken . $creds['secure_code'] . $securityData);
check('verifyCardTokenResponse accepts a valid hash', $api->verifyCardTokenResponse($fixedTxId, $responseDateTime, $responseCode, $cardToken, $responseHash));
check('verifyCardTokenResponse rejects a tampered hash', !$api->verifyCardTokenResponse($fixedTxId, $responseDateTime, $responseCode, $cardToken, 'tampered=='));

echo "\n$tests checks, $failed failed\n";
exit($failed === 0 ? 0 : 1);
