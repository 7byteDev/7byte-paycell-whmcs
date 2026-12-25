<?php
/**
 * Paycell checkout page. Renders a card form and tokenises the card in the
 * browser (getCardTokenSecure) so the PAN never reaches this server, then posts
 * the resulting cardToken to process.php.
 */
require_once __DIR__ . '/lib/Support.php';
try {
    sevenbytepaycell_bootstrap();
    require_once __DIR__ . '/lib/Payments.php';
    sevenbytepaycell_install_schema();
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit('Method not allowed'); }

    $invoiceId = isset($_POST['invoiceid']) ? (int) $_POST['invoiceid'] : 0;
    $invoice = sevenbytepaycell_invoice($invoiceId);
    $guard = hash_hmac('sha256', $invoiceId . '|' . $invoice['client_id'], sevenbytepaycell_local_key());
    if (empty($_POST['guard']) || !hash_equals($guard, (string) $_POST['guard'])) { http_response_code(403); exit('Invalid checkout request'); }
    if (empty($_SESSION['uid']) || (int) $_SESSION['uid'] !== $invoice['client_id']) { http_response_code(403); exit('Please sign in as the invoice owner to continue'); }

    $clientIp = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $flow = (isset($_POST['flow']) && $_POST['flow'] === 'non3d' && sevenbytepaycell_non3d_allowed()) ? 'non3d' : 'threed';
    $begin = sevenbytepaycell_begin_attempt($invoice, $clientIp, $flow);
    $processToken = hash_hmac('sha256', $begin['reference'] . '|' . $invoice['client_id'], sevenbytepaycell_local_key());

    $amountDisplay = htmlspecialchars($invoice['currency'] . ' ' . number_format((float) $invoice['amount'], 2), ENT_QUOTES, 'UTF-8');
    $processUrl = sevenbytepaycell_public_origin() . '/modules/gateways/sevenbytepaycell/process.php';
    $invoiceUrl = sevenbytepaycell_public_origin() . '/viewinvoice.php?id=' . $invoiceId;
    $nonThreed = sevenbytepaycell_non3d_allowed();

    $cfg = array(
        'tokenEndpoint' => $begin['card_token_endpoint'],
        'applicationName' => $begin['application_name'],
        'transactionId' => $begin['transaction_id'],
        'transactionDateTime' => $begin['transaction_datetime'],
        'hashData' => $begin['hash_data'],
        'reference' => $begin['reference'],
        'processToken' => $processToken,
        'processUrl' => $processUrl,
        'invoiceUrl' => $invoiceUrl,
        'flow' => $flow,
    );
    $cfgJson = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="referrer" content="origin">
<title>Paycell &middot; Secure Card Payment</title>
<style>
:root{--pc-ink:#0f1b2d;--pc-muted:#64748b;--pc-line:#e6ecf3;--pc-accent:#1f8bff;--pc-accent2:#6a5be0;--pc-bg:#f6f9fc;--pc-danger:#d62a4d}
*{box-sizing:border-box}body{margin:0;background:var(--pc-bg);color:var(--pc-ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Helvetica,Arial,sans-serif;line-height:1.45}
.pc-wrap{max-width:460px;margin:40px auto;padding:0 16px}
.pc-card{background:#fff;border:1px solid var(--pc-line);border-radius:18px;box-shadow:0 20px 48px -30px rgba(20,48,92,.55);padding:26px 24px}
.pc-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px}
.pc-title{font-size:18px;font-weight:800}
.pc-amount{font-weight:800;font-size:18px;background:linear-gradient(135deg,var(--pc-accent),var(--pc-accent2));-webkit-background-clip:text;background-clip:text;color:transparent}
label{display:block;font-weight:600;font-size:13px;margin:14px 0 6px}
input,select{width:100%;border:1px solid var(--pc-line);border-radius:11px;padding:11px 13px;font-size:15px;background:#fff;color:var(--pc-ink)}
input:focus,select:focus{outline:none;border-color:var(--pc-accent);box-shadow:0 0 0 3px rgba(31,139,255,.16)}
.pc-row{display:flex;gap:10px}.pc-row>div{flex:1}
.pc-btn{width:100%;margin-top:20px;border:none;border-radius:12px;padding:13px;font-weight:800;font-size:15px;color:#fff;background:linear-gradient(135deg,var(--pc-accent),var(--pc-accent2));cursor:pointer}
.pc-btn:disabled{opacity:.6;cursor:not-allowed}
.pc-note{color:var(--pc-muted);font-size:12px;margin-top:14px;text-align:center}
.pc-err{display:none;background:#fde7ec;border:1px solid #f6ccd6;color:#a11733;border-radius:11px;padding:11px 13px;font-size:13.5px;margin-top:14px}
.pc-secure{display:flex;align-items:center;gap:6px;color:var(--pc-muted);font-size:12px;justify-content:center;margin-top:10px}
</style></head>
<body><div class="pc-wrap"><div class="pc-card">
<div class="pc-head"><div class="pc-title">Card Payment</div><div class="pc-amount"><?php echo $amountDisplay; ?></div></div>
<form id="pc-form" autocomplete="on" novalidate>
  <label for="pc-ccno">Card number</label>
  <input id="pc-ccno" inputmode="numeric" autocomplete="cc-number" maxlength="23" placeholder="4355 0843 5508 4358" required>
  <label for="pc-name">Name on card</label>
  <input id="pc-name" autocomplete="cc-name" placeholder="Full name" required>
  <div class="pc-row">
    <div><label for="pc-mm">Month</label><input id="pc-mm" inputmode="numeric" autocomplete="cc-exp-month" maxlength="2" placeholder="12" required></div>
    <div><label for="pc-yy">Year</label><input id="pc-yy" inputmode="numeric" autocomplete="cc-exp-year" maxlength="2" placeholder="26" required></div>
    <div><label for="pc-cvc">CVC</label><input id="pc-cvc" inputmode="numeric" autocomplete="cc-csc" maxlength="4" placeholder="000" required></div>
  </div>
  <?php if ($nonThreed): ?>
  <label style="display:flex;align-items:center;gap:8px;margin-top:16px;font-weight:500"><input type="checkbox" id="pc-non3d" style="width:auto" <?php echo $flow === 'non3d' ? 'checked' : ''; ?>> Pay without 3-D Secure (if your card allows it)</label>
  <?php endif; ?>
  <button class="pc-btn" id="pc-submit" type="submit">Pay <?php echo $amountDisplay; ?></button>
  <div class="pc-err" id="pc-err"></div>
  <div class="pc-secure">&#128274; Your card is tokenised directly by Paycell. This site never stores your card number.</div>
</form>
</div></div>
<script>
(function(){
  var CFG = <?php echo $cfgJson; ?>;
  var form = document.getElementById('pc-form'), btn = document.getElementById('pc-submit'), err = document.getElementById('pc-err');
  var label = btn.textContent;
  function showErr(m){ err.textContent = m; err.style.display = 'block'; btn.disabled = false; btn.textContent = label; }
  function digits(v){ return (v||'').replace(/\D+/g,''); }
  form.addEventListener('submit', function(e){
    e.preventDefault(); err.style.display='none'; btn.disabled = true; btn.textContent = 'Processing…';
    var ccNo = digits(document.getElementById('pc-ccno').value);
    var mm = digits(document.getElementById('pc-mm').value), yy = digits(document.getElementById('pc-yy').value);
    var cvc = digits(document.getElementById('pc-cvc').value), name = (document.getElementById('pc-name').value||'').trim();
    if (ccNo.length < 12 || mm.length<1 || yy.length<2 || cvc.length<3 || !name){ return showErr('Please check your card details.'); }
    if (mm.length===1) mm = '0'+mm;
    var body = { header: { applicationName: CFG.applicationName, transactionId: CFG.transactionId, transactionDateTime: CFG.transactionDateTime },
      creditCardNo: ccNo, expireDateMonth: mm, expireDateYear: yy, cvcNo: cvc, ccAuthor: name, hashData: CFG.hashData };
    fetch(CFG.tokenEndpoint, { method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json'}, body: JSON.stringify(body) })
      .then(function(r){ return r.json(); })
      .then(function(res){
        var code = res && res.header ? String(res.header.responseCode) : '';
        if (code !== '0' || !res.cardToken){ throw new Error(res && res.header && res.header.responseDescription ? res.header.responseDescription : 'The card could not be verified.'); }
        return startPayment(res.cardToken);
      })
      .catch(function(ex){ showErr(ex && ex.message ? ex.message : 'Card tokenisation failed. Please try again.'); });
  });
  function startPayment(cardToken){
    var p = new URLSearchParams();
    p.append('reference', CFG.reference); p.append('token', CFG.processToken); p.append('cardToken', cardToken);
    var non3d = document.getElementById('pc-non3d');
    p.append('flow', (non3d && non3d.checked) ? 'non3d' : 'threed');
    return fetch(CFG.processUrl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'}, credentials:'same-origin', body: p.toString() })
      .then(function(r){ return r.json(); })
      .then(function(res){
        if (res.mode === 'redirect' && res.form){ return postToBank(res.form); }
        if (res.mode === 'result'){ window.location = CFG.invoiceUrl + (res.status === 'paid' ? '&paymentsuccess=true' : '&paymentfailed=true'); return; }
        throw new Error(res.message || 'Payment could not be started.');
      });
  }
  function postToBank(f){
    var frm = document.createElement('form'); frm.method='POST'; frm.action=f.action;
    ['threeDSessionId','callbackurl','isPost3DResult'].forEach(function(k){ var i=document.createElement('input'); i.type='hidden'; i.name=k; i.value=f[k]; frm.appendChild(i); });
    document.body.appendChild(frm); frm.submit();
  }
})();
</script>
</body></html><?php
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $e->getMessage();
}
