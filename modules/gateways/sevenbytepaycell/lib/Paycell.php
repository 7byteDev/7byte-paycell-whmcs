<?php
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }

/**
 * Turkcell Paycell Payment API client.
 *
 * Verified against apiportal.paycell.com.tr (Pay with Paycell / Provision API):
 *  - OAuth2 client-credentials token (Paycellauthorization: Bearer ...), 1h TTL.
 *  - getCardTokenSecure: card -> cardToken. Authenticated by hashData only
 *    (called client-side; the hash is built here, server-side, and handed to the browser).
 *  - getThreeDSession / getThreeDSessionResult / provisionAll / reverse / refundAll / inquireAll:
 *    JSON over POST; requestHeader carries applicationName + applicationPwd + clientIPAddress.
 *  - 3D redirect: browser POSTs threeDSessionId + callbackurl to the bank threeDSecure page.
 *
 * Amounts are integer minor units (kurus) sent as strings. Currency is the 3-letter code (TRY).
 *
 * Hash (getCardTokenSecure), SHA-256 -> Base64, every value upper-cased:
 *   securityData = Base64(SHA256( UPPER(applicationPwd + applicationName) ))
 *   requestHash  = Base64(SHA256( UPPER(applicationName + transactionId + transactionDateTime + secureCode + securityData) ))
 *   responseHash = Base64(SHA256( UPPER(applicationName + transactionId + responseDateTime + responseCode + cardToken + secureCode + securityData) ))
 */
class SevenbytePaycellApi
{
    private $environment;
    private $applicationName;
    private $applicationPwd;
    private $secureCode;
    private $merchantCode;
    private $clientId;
    private $clientSecret;

    public function __construct($environment, array $credentials)
    {
        $this->environment    = $environment === 'live' ? 'live' : 'test';
        $this->applicationName = isset($credentials['application_name']) ? (string) $credentials['application_name'] : '';
        $this->applicationPwd  = isset($credentials['application_pwd']) ? (string) $credentials['application_pwd'] : '';
        $this->secureCode      = isset($credentials['secure_code']) ? (string) $credentials['secure_code'] : '';
        $this->merchantCode    = isset($credentials['merchant_code']) ? (string) $credentials['merchant_code'] : '';
        $this->clientId        = isset($credentials['client_id']) ? (string) $credentials['client_id'] : '';
        $this->clientSecret    = isset($credentials['client_secret']) ? (string) $credentials['client_secret'] : '';
    }

    public function environment() { return $this->environment; }
    public function applicationName() { return $this->applicationName; }
    public function merchantCode() { return $this->merchantCode; }
    public function hasApigwCredentials() { return $this->clientId !== '' && $this->clientSecret !== ''; }

    /* ------------------------------------------------------------------ hosts */

    /** Provision/service host base (OAuth + tpay/provision/*). */
    private function serviceBase()
    {
        return $this->environment === 'live'
            ? 'https://service.paycell.com.tr:8443'
            : 'https://sandbox-service.paycell.com.tr:8443';
    }

    private function provisionBase() { return $this->serviceBase() . '/tpay/provision/'; }

    private function tokenEndpoint() { return $this->serviceBase() . '/auth/oauth/v2/token'; }

    /** getCardTokenSecure endpoint (card data posted here directly by the browser). */
    public function cardTokenSecureEndpoint() { return $this->provisionBase() . 'getCardTokenSecure'; }

    /** Bank 3-D Secure page the customer's browser POSTs threeDSessionId + callbackurl to. */
    public function threeDSecureFormUrl()
    {
        return $this->environment === 'live'
            ? 'https://epayment.turkcell.com.tr/paymentmanagement/rest/threeDSecure'
            : 'https://omccprp.turkcell.com.tr/paymentmanagement/rest/threeDSecure';
    }

    /* ------------------------------------------------------------- generators */

    /** 20-digit numeric, unique per applicationName. */
    public static function transactionId()
    {
        $s = '';
        while (strlen($s) < 20) { $s .= (string) random_int(0, 9); }
        return substr($s, 0, 20);
    }

    /** YYYYMMDDHHmmssSSS (local). */
    public static function transactionDateTime()
    {
        $micro = (int) floor((microtime(true) - floor(microtime(true))) * 1000);
        return date('YmdHis') . str_pad((string) min($micro, 999), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Unique numeric referenceNumber (settlement key). <= 20 digits.
     * Layout: prefix (0-6 digits) + YYMMDDHHmmss + random, truncated to 20.
     */
    public static function referenceNumber($prefix = '')
    {
        $prefix = preg_replace('/\D+/', '', (string) $prefix);
        $core = date('ymdHis') . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $ref = $prefix . $core;
        if (strlen($ref) > 20) { $ref = substr($ref, 0, 20); }
        return $ref;
    }

    /* ------------------------------------------------------------------ hash */

    private function hash($value) { return base64_encode(hash('sha256', mb_strtoupper($value, 'UTF-8'), true)); }

    private function securityData() { return $this->hash($this->applicationPwd . $this->applicationName); }

    /** Request hash for getCardTokenSecure (built server-side, handed to the browser). */
    public function cardTokenRequestHash($transactionId, $transactionDateTime)
    {
        $security = $this->securityData();
        return $this->hash($this->applicationName . $transactionId . $transactionDateTime . $this->secureCode . $security);
    }

    /** Verify the hashData Paycell returns from getCardTokenSecure. */
    public function verifyCardTokenResponse($transactionId, $responseDateTime, $responseCode, $cardToken, $postedHash)
    {
        if (!is_string($postedHash) || $postedHash === '') { return false; }
        $security = $this->securityData();
        $calc = $this->hash($this->applicationName . $transactionId . $responseDateTime . $responseCode . $cardToken . $this->secureCode . $security);
        return hash_equals($calc, $postedHash);
    }

    /* ----------------------------------------------------------------- oauth */

    /**
     * APIGW access token (cached in settings for its TTL). Returns '' when no
     * APIGW credentials are configured (provision calls then run without a Bearer).
     */
    public function accessToken()
    {
        if (!$this->hasApigwCredentials()) { return ''; }
        $capsule = 'WHMCS\\Database\\Capsule';
        $cacheKey = 'apigw_token_' . $this->environment;
        $expiryKey = 'apigw_token_expiry_' . $this->environment;
        $token = sevenbytepaycell_setting($cacheKey, '');
        $expiry = (int) sevenbytepaycell_setting($expiryKey, '0');
        if ($token !== '' && $expiry > time() + 60) {
            return sevenbytepaycell_decrypt($token);
        }
        $fields = http_build_query(array(
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ));
        $res = $this->httpPost($this->tokenEndpoint(), $fields, 'application/x-www-form-urlencoded', '');
        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded) || empty($decoded['access_token'])) {
            throw new RuntimeException('Paycell access token request failed (HTTP ' . $res['status'] . ')');
        }
        $ttl = isset($decoded['expires_in']) ? (int) $decoded['expires_in'] : 3600;
        $this->saveSetting($cacheKey, sevenbytepaycell_encrypt((string) $decoded['access_token']));
        $this->saveSetting($expiryKey, (string) (time() + max(60, $ttl)));
        return (string) $decoded['access_token'];
    }

    private function saveSetting($key, $value)
    {
        $capsule = 'WHMCS\\Database\\Capsule';
        $capsule::table(sevenbytepaycell_table('settings'))->updateOrInsert(
            array('setting_key' => $key),
            array('setting_value' => $value, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s'))
        );
    }

    /* -------------------------------------------------------------- requests */

    /** Common requestHeader block for provision-family calls. */
    public function requestHeader($transactionId, $transactionDateTime, $clientIp)
    {
        return array(
            'applicationName' => $this->applicationName,
            'applicationPwd' => $this->applicationPwd,
            'clientIPAddress' => $clientIp !== '' ? $clientIp : '127.0.0.1',
            'transactionId' => $transactionId,
            'transactionDateTime' => $transactionDateTime,
        );
    }

    public function getThreeDSession(array $payload) { return $this->provision('getThreeDSession', $payload); }
    public function getThreeDSessionResult(array $payload) { return $this->provision('getThreeDSessionResult', $payload); }
    public function provisionAll(array $payload) { return $this->provision('provisionAll', $payload); }
    public function reverse(array $payload) { return $this->provision('reverse', $payload); }
    public function refundAll(array $payload) { return $this->provision('refundAll', $payload); }
    public function inquireAll(array $payload) { return $this->provision('inquireAll', $payload); }

    private function provision($service, array $payload)
    {
        $bearer = $this->accessToken(); // '' when APIGW creds are absent
        $res = $this->httpPost($this->provisionBase() . $service, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json', $bearer);
        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) { throw new RuntimeException('Paycell ' . $service . ' returned an invalid response (HTTP ' . $res['status'] . ')'); }
        $decoded['_httpStatus'] = $res['status'];
        return $decoded;
    }

    /** True when a provision response header reports success (responseCode === "0"). */
    public static function isSuccess(array $response)
    {
        $header = isset($response['responseHeader']) && is_array($response['responseHeader']) ? $response['responseHeader'] : (isset($response['header']) && is_array($response['header']) ? $response['header'] : array());
        return isset($header['responseCode']) && (string) $header['responseCode'] === '0';
    }

    public static function responseHeader(array $response)
    {
        if (isset($response['responseHeader']) && is_array($response['responseHeader'])) { return $response['responseHeader']; }
        if (isset($response['header']) && is_array($response['header'])) { return $response['header']; }
        return array();
    }

    /** 3-D verification passed: responseCode 0 + threeDResult 0 + mdStatus 1. */
    public static function threeDVerified(array $result)
    {
        $op = isset($result['threeDOperationResult']) && is_array($result['threeDOperationResult']) ? $result['threeDOperationResult'] : array();
        $threeDResult = isset($op['threeDResult']) ? (string) $op['threeDResult'] : '';
        $mdStatus = isset($result['mdStatus']) ? (string) $result['mdStatus'] : '';
        $header = isset($op['responseHeader']) && is_array($op['responseHeader']) ? $op['responseHeader'] : self::responseHeader($result);
        $code = isset($header['responseCode']) ? (string) $header['responseCode'] : '';
        return $code === '0' && $threeDResult === '0' && $mdStatus === '1';
    }

    /* ------------------------------------------------------------------ http */

    private function httpPost($url, $body, $contentType, $bearer)
    {
        if (!function_exists('curl_init')) { throw new RuntimeException('PHP cURL extension is required'); }
        $headers = array('Content-Type: ' . $contentType, 'Accept: application/json');
        if ($bearer !== '') { $headers[] = 'Paycellauthorization: Bearer ' . $bearer; }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ));
        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($response === false) { throw new RuntimeException('Paycell request outcome is uncertain: ' . $error); }
        return array('body' => (string) $response, 'status' => $status);
    }
}

/** Build the API client from stored (encrypted) credentials for the given environment. */
function sevenbytepaycell_api($environment = null)
{
    if ($environment === null) {
        $environment = sevenbytepaycell_setting('test_mode', '1') === '1' ? 'test' : 'live';
    }
    $applicationName = (string) sevenbytepaycell_setting('application_name', '');
    $merchantCode = (string) sevenbytepaycell_setting('merchant_code', '');
    $applicationPwdEnc = (string) sevenbytepaycell_setting('application_pwd', '');
    $secureCodeEnc = (string) sevenbytepaycell_setting('secure_code', '');
    $clientId = (string) sevenbytepaycell_setting('client_id', '');
    $clientSecretEnc = (string) sevenbytepaycell_setting('client_secret', '');
    if ($applicationName === '' || $merchantCode === '' || $applicationPwdEnc === '' || $secureCodeEnc === '') {
        throw new RuntimeException('Paycell credentials are not configured');
    }
    return new SevenbytePaycellApi($environment, array(
        'application_name' => $applicationName,
        'application_pwd' => sevenbytepaycell_decrypt($applicationPwdEnc),
        'secure_code' => sevenbytepaycell_decrypt($secureCodeEnc),
        'merchant_code' => $merchantCode,
        'client_id' => $clientId,
        'client_secret' => $clientSecretEnc !== '' ? sevenbytepaycell_decrypt($clientSecretEnc) : '',
    ));
}
