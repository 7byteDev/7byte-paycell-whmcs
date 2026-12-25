<?php
/**
 * Receives the cardToken from the browser and starts the charge.
 * Responds with JSON: a 3-D redirect form, or a non-3D result.
 */
require_once __DIR__ . '/lib/Support.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
try {
    sevenbytepaycell_bootstrap();
    require_once __DIR__ . '/lib/Payments.php';
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(array('message' => 'Method not allowed')); exit; }

    $reference = isset($_POST['reference']) ? preg_replace('/\D+/', '', (string) $_POST['reference']) : '';
    $cardToken = isset($_POST['cardToken']) ? trim((string) $_POST['cardToken']) : '';
    $postedToken = isset($_POST['token']) ? (string) $_POST['token'] : '';
    if ($reference === '' || $cardToken === '') { http_response_code(400); echo json_encode(array('message' => 'Missing payment data')); exit; }

    $capsule = 'WHMCS\\Database\\Capsule';
    $attempt = $capsule::table(sevenbytepaycell_table('attempts'))->where('reference_number', $reference)->first();
    if (!$attempt) { http_response_code(404); echo json_encode(array('message' => 'Unknown payment reference')); exit; }

    $expected = hash_hmac('sha256', $reference . '|' . (int) $attempt->client_id, sevenbytepaycell_local_key());
    if ($postedToken === '' || !hash_equals($expected, $postedToken)) { http_response_code(403); echo json_encode(array('message' => 'Invalid payment session')); exit; }
    if (empty($_SESSION['uid']) || (int) $_SESSION['uid'] !== (int) $attempt->client_id) { http_response_code(403); echo json_encode(array('message' => 'Please sign in as the invoice owner to continue')); exit; }

    $result = sevenbytepaycell_start_payment($reference, $cardToken);
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(array('message' => $e->getMessage()));
}
