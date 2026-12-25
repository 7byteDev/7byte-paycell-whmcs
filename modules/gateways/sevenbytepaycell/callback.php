<?php
/**
 * Paycell 3-D Secure return handler. The bank posts the browser here (the URL
 * registered as the Call Back URL). We confirm the result with
 * getThreeDSessionResult, charge via provisionAll, settle, then return the
 * customer to the invoice.
 */
require_once __DIR__ . '/lib/Support.php';
try {
    sevenbytepaycell_bootstrap();
    require_once __DIR__ . '/lib/Payments.php';
    sevenbytepaycell_install_schema();

    $reference = isset($_GET['ref']) ? preg_replace('/\D+/', '', (string) $_GET['ref']) : '';
    $capsule = 'WHMCS\\Database\\Capsule';
    $attempt = $reference !== '' ? $capsule::table(sevenbytepaycell_table('attempts'))->where('reference_number', $reference)->first() : null;
    $invoiceId = $attempt ? (int) $attempt->invoice_id : 0;

    $post = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
    $status = 'failed';
    try {
        $status = sevenbytepaycell_handle_callback($reference, is_array($post) ? $post : array());
    } catch (Throwable $inner) {
        $status = 'failed';
    }

    $base = sevenbytepaycell_public_origin();
    if ($invoiceId > 0) {
        $query = $status === 'paid' ? '&paymentsuccess=true' : ($status === 'reconciliation_required' ? '&pendingreview=true' : '&paymentfailed=true');
        header('Location: ' . $base . '/viewinvoice.php?id=' . $invoiceId . $query, true, 303);
        exit;
    }
    header('Location: ' . $base . '/clientarea.php', true, 303);
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Payment callback error';
}
