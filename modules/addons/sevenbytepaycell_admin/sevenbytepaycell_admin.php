<?php
/**
 * Paycell Payment Module -- admin addon (credentials, environment, reporting).
 * Copyright (c) 7byte.dev
 */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
require_once dirname(__DIR__, 2) . '/gateways/sevenbytepaycell/lib/Support.php';
require_once dirname(__DIR__, 2) . '/gateways/sevenbytepaycell/lib/Payments.php';

function sevenbytepaycell_admin_config()
{
    return array(
        'name' => 'Paycell Payment Module v1.0',
        'description' => 'Turkcell Paycell payment configuration, reporting and transaction management by 7byte.dev',
        'version' => '1.0.0', 'author' => '7byte.dev', 'language' => 'english',
        'fields' => array(
            'credential_admin_ids' => array('FriendlyName' => 'Credential Manager Admin IDs', 'Type' => 'text', 'Size' => '50', 'Description' => 'Comma-separated WHMCS admin IDs allowed to change credentials, environment, and gateway configuration.'),
        ),
    );
}

function sevenbytepaycell_admin_activate()
{
    try {
        sevenbytepaycell_install_schema();
        $capsule = 'WHMCS\\Database\\Capsule';
        $defaults = array('test_mode' => '1', 'live_enabled' => '0', 'allow_non3d' => '0', 'installment_count' => '1', 'commission_rates' => '{}', 'supported_currencies' => 'TRY');
        foreach ($defaults as $key => $value) {
            if (!$capsule::table(sevenbytepaycell_table('settings'))->where('setting_key', $key)->exists()) {
                $capsule::table(sevenbytepaycell_table('settings'))->insert(array('setting_key' => $key, 'setting_value' => $value, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')));
            }
        }
        return array('status' => 'success', 'description' => 'Paycell Payment Module activated. Test mode is enabled; live charging is disabled.');
    } catch (Throwable $e) { return array('status' => 'error', 'description' => $e->getMessage()); }
}

function sevenbytepaycell_admin_deactivate() { return array('status' => 'success', 'description' => 'Module deactivated. Financial records were preserved.'); }

function sevenbytepaycell_admin_output($vars)
{
    sevenbytepaycell_install_schema();
    $lang = sevenbytepaycell_admin_language();
    $strings = sevenbytepaycell_admin_strings($lang);
    $action = isset($_REQUEST['action']) ? preg_replace('/[^a-z_]/', '', $_REQUEST['action']) : 'dashboard';
    $message = ''; $messageType = 'info';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (function_exists('check_token')) { check_token('WHMCS.admin.default'); }
        $postAction = isset($_POST['form_action']) ? $_POST['form_action'] : '';
        try {
            if ($postAction === 'settings') {
                sevenbytepaycell_require_admin_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '', 'credential');
                $appName = trim(isset($_POST['application_name']) ? $_POST['application_name'] : '');
                $merchant = trim(isset($_POST['merchant_code']) ? $_POST['merchant_code'] : '');
                $clientId = trim(isset($_POST['client_id']) ? $_POST['client_id'] : '');
                $appPwd = trim(isset($_POST['application_pwd']) ? $_POST['application_pwd'] : '');
                $secure = trim(isset($_POST['secure_code']) ? $_POST['secure_code'] : '');
                $clientSecret = trim(isset($_POST['client_secret']) ? $_POST['client_secret'] : '');
                $prefix = trim(isset($_POST['reference_prefix']) ? $_POST['reference_prefix'] : '');
                $msisdn = trim(isset($_POST['default_msisdn']) ? $_POST['default_msisdn'] : '');
                $currencies = trim(isset($_POST['supported_currencies']) ? $_POST['supported_currencies'] : 'TRY');

                if ($appName !== '') { sevenbytepaycell_save_setting('application_name', $appName); }
                if ($merchant !== '') { if (!ctype_digit($merchant)) { throw new RuntimeException('Merchant code must be numeric'); } sevenbytepaycell_save_setting('merchant_code', $merchant); }
                if ($clientId !== '') { sevenbytepaycell_save_setting('client_id', $clientId); }
                if ($appPwd !== '') { sevenbytepaycell_save_setting('application_pwd', sevenbytepaycell_encrypt($appPwd)); }
                if ($secure !== '') { sevenbytepaycell_save_setting('secure_code', sevenbytepaycell_encrypt($secure)); }
                if ($clientSecret !== '') { sevenbytepaycell_save_setting('client_secret', sevenbytepaycell_encrypt($clientSecret)); }
                if ($prefix !== '' && !ctype_digit($prefix)) { throw new RuntimeException('Reference prefix must be numeric'); }
                sevenbytepaycell_save_setting('reference_prefix', preg_replace('/\D+/', '', $prefix));
                sevenbytepaycell_save_setting('default_msisdn', preg_replace('/\D+/', '', $msisdn));
                $currList = array_filter(array_map(function ($c) { return strtoupper(trim($c)); }, explode(',', $currencies)));
                foreach ($currList as $c) { if (!preg_match('/^[A-Z]{3}$/', $c)) { throw new RuntimeException('Currencies must be 3-letter ISO codes'); } }
                sevenbytepaycell_save_setting('supported_currencies', implode(',', $currList ? $currList : array('TRY')));

                sevenbytepaycell_save_setting('allow_non3d', isset($_POST['allow_non3d']) && $_POST['allow_non3d'] === '1' ? '1' : '0');
                $ic = (int) (isset($_POST['installment_count']) ? $_POST['installment_count'] : 1);
                sevenbytepaycell_save_setting('installment_count', (string) (in_array($ic, array(1, 2, 3, 6, 9, 12), true) ? $ic : 1));
                $rates = array();
                foreach (array(2, 3, 6, 9, 12) as $n) { $value = isset($_POST['commission'][$n]) ? trim($_POST['commission'][$n]) : '0'; if (!preg_match('/^\d{1,3}(\.\d{1,4})?$/', $value) || (float) $value > 100) { throw new RuntimeException('Commission rate must be between 0 and 100'); } $rates[$n] = $value; }
                sevenbytepaycell_save_setting('commission_rates', json_encode($rates));

                $live = isset($_POST['enable_live']) && $_POST['enable_live'] === '1';
                sevenbytepaycell_save_setting('test_mode', $live ? '0' : '1');
                sevenbytepaycell_save_setting('live_enabled', $live ? '1' : '0');
                $message = $live ? $strings['live_enabled'] : $strings['saved']; $messageType = $live ? 'warn' : 'ok';
            }
        } catch (Throwable $e) { $message = $e->getMessage(); $messageType = 'warn'; }
    }

    echo sevenbytepaycell_admin_styles();
    echo '<div class="pca">';
    $envRaw = sevenbytepaycell_setting('test_mode', '1') === '1' ? 'test' : (sevenbytepaycell_setting('live_enabled', '0') === '1' ? 'live' : 'disabled');
    $badge = $envRaw === 'test' ? '<span class="pca-badge pca-badge-sandbox">Test</span>' : ($envRaw === 'live' ? '<span class="pca-badge pca-badge-live">Live</span>' : '<span class="pca-badge pca-badge-disabled">Disabled</span>');
    $logo = '<svg class="pca-logo" viewBox="0 0 32 32" xmlns="http://www.w3.org/2000/svg" aria-label="7byte.dev"><defs><linearGradient id="pca7g" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#1f8bff"/><stop offset="1" stop-color="#6a5be0"/></linearGradient></defs><rect width="32" height="32" rx="7" fill="#0d0e12"/><rect x="1" y="1" width="30" height="30" rx="6" fill="none" stroke="#23262f"/><text x="16.5" y="23.5" text-anchor="middle" font-family="ui-monospace,monospace" font-weight="700" font-size="22" fill="url(#pca7g)">7</text></svg>';
    echo '<div class="pca-head">' . $logo . '<div><div class="pca-title">Paycell Payment Module</div><div class="pca-sub">v1.0 &middot; 7byte.dev</div></div>' . $badge . '</div>';
    if ($message !== '') { echo '<div class="pca-alert pca-alert-' . $messageType . '">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>'; }
    $base = htmlspecialchars($vars['modulelink'], ENT_QUOTES, 'UTF-8');
    $cur = in_array($action, array('settings', 'transactions', 'detail'), true) ? ($action === 'detail' ? 'transactions' : $action) : 'dashboard';
    $tabs = array('dashboard' => $strings['dashboard'], 'settings' => $strings['settings'], 'transactions' => $strings['transactions']);
    echo '<div class="pca-tabs">';
    foreach ($tabs as $k => $label) { echo '<a class="pca-tab' . ($cur === $k ? ' on' : '') . '" href="' . $base . '&action=' . $k . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>'; }
    echo '</div>';

    if ($action === 'settings') {
        if (sevenbytepaycell_admin_has_capability(isset($vars['credential_admin_ids']) ? $vars['credential_admin_ids'] : '')) { sevenbytepaycell_render_settings($strings); }
        else { echo '<div class="pca-alert pca-alert-danger">Credential manager permission is required.</div>'; }
    } elseif ($action === 'transactions') { sevenbytepaycell_render_transactions($strings, $base); }
    elseif ($action === 'detail') { sevenbytepaycell_render_detail($strings, isset($_GET['id']) ? (int) $_GET['id'] : 0, $base); }
    else { sevenbytepaycell_render_dashboard($strings); }
    echo '</div>';
}

function sevenbytepaycell_admin_has_capability($configuredIds)
{
    $adminId = isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    $capsule = 'WHMCS\\Database\\Capsule';
    $roleId = (int) $capsule::table('tbladmins')->where('id', $adminId)->value('roleid');
    if ($roleId === 1) { return true; }
    $allowed = array_filter(array_map('intval', explode(',', (string) $configuredIds)));
    return in_array($adminId, $allowed, true);
}

function sevenbytepaycell_require_admin_capability($configuredIds, $capability)
{
    if (!sevenbytepaycell_admin_has_capability($configuredIds)) { throw new RuntimeException('This admin account is not authorized for ' . $capability . ' actions'); }
}

function sevenbytepaycell_save_setting($key, $value)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaycell_table('settings');
    $capsule::table($table)->updateOrInsert(array('setting_key' => $key), array('setting_value' => $value, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')));
}

function sevenbytepaycell_admin_language()
{
    $language = isset($_SESSION['adminlang']) ? strtolower((string) $_SESSION['adminlang']) : 'en';
    if (substr($language, 0, 2) === 'tr' || strpos($language, 'turk') === 0) { return 'tr'; }
    if (substr($language, 0, 2) === 'de' || strpos($language, 'german') === 0) { return 'de'; }
    return 'en';
}

function sevenbytepaycell_admin_strings($lang)
{
    $data = array(
        'en' => array('dashboard' => 'Dashboard', 'settings' => 'Gateway Settings', 'transactions' => 'Transaction History', 'saved' => 'Settings saved.', 'live_enabled' => 'Live mode enabled. Verify your Paycell credentials, that the server IP is whitelisted, and that the callback URL is reachable before accepting payments.', 'volume' => 'Successful payment volume', 'count' => 'Successful transactions', 'pending' => 'Pending payments', 'commission' => 'Estimated merchant commission', 'installments' => 'Instalments (TRY only)', 'transaction' => 'Reference', 'client' => 'Client', 'invoice' => 'Invoice', 'amount' => 'Invoice amount', 'paid' => 'Collected', 'status' => 'Status', 'date' => 'Date', 'empty' => 'No transactions found.', 'notice' => 'Payments settle after the Paycell 3-D result + provisionAll. Register the callback URL below with Paycell, whitelist your server IP for the provision API, and authorise your domain for getCardTokenSecure (CORS).', 'save' => 'Save'),
        'tr' => array('dashboard' => 'Ana Sayfa', 'settings' => 'Ödeme Ayarları', 'transactions' => 'Ödeme Geçmişi', 'saved' => 'Ayarlar kaydedildi.', 'live_enabled' => 'Canlı mod açıldı. Canlı tahsilattan önce Paycell bilgilerinizi, sunucu IP yetkisini ve callback adresinin erişilebilirliğini doğrulayın.', 'volume' => 'Başarılı ödeme hacmi', 'count' => 'Başarılı işlem', 'pending' => 'Bekleyen ödeme', 'commission' => 'Tahmini üye işyeri komisyonu', 'installments' => 'Taksit (yalnızca TL)', 'transaction' => 'Referans', 'client' => 'Müşteri', 'invoice' => 'Fatura', 'amount' => 'Fatura tutarı', 'paid' => 'Tahsil edilen', 'status' => 'Durum', 'date' => 'Tarih', 'empty' => 'İşlem bulunamadı.', 'notice' => 'Ödemeler Paycell 3D sonucu + provisionAll sonrası tamamlanır. Asagidaki callback adresini Paycell e tanimlayin, sunucu IP nizi provision API icin whitelist e ekletin ve domaininizi getCardTokenSecure (CORS) icin yetkilendirin.', 'save' => 'Kaydet'),
        'de' => array('dashboard' => 'Übersicht', 'settings' => 'Gateway-Einstellungen', 'transactions' => 'Transaktionsverlauf', 'saved' => 'Einstellungen gespeichert.', 'live_enabled' => 'Live-Modus aktiviert. Paycell-Zugangsdaten, IP-Freischaltung und Erreichbarkeit der Callback-URL vor Live-Zahlungen prüfen.', 'volume' => 'Erfolgreiches Zahlungsvolumen', 'count' => 'Erfolgreiche Transaktionen', 'pending' => 'Ausstehende Zahlungen', 'commission' => 'Geschätzte Händlerprovision', 'installments' => 'Raten (nur TRY)', 'transaction' => 'Referenz', 'client' => 'Kunde', 'invoice' => 'Rechnung', 'amount' => 'Rechnungsbetrag', 'paid' => 'Eingezogen', 'status' => 'Status', 'date' => 'Datum', 'empty' => 'Keine Transaktionen gefunden.', 'notice' => 'Zahlungen werden nach dem Paycell-3D-Ergebnis + provisionAll abgeschlossen. Registriere die untenstehende Callback-URL bei Paycell, lass die Server-IP für die Provision-API freischalten und autorisiere deine Domain für getCardTokenSecure (CORS).', 'save' => 'Speichern'),
    );
    return $data[$lang];
}

function sevenbytepaycell_status_pill($status)
{
    $map = array('paid' => 'ok', 'refunded' => 'muted', 'partially_refunded' => 'warn', 'reconciliation_required' => 'danger', 'pending_payment' => 'info', 'failed' => 'danger', 'processing' => 'info', 'complete' => 'ok');
    $cls = isset($map[$status]) ? $map[$status] : 'muted';
    $label = ucwords(str_replace('_', ' ', (string) $status));
    return '<span class="pca-pill pca-pill-' . $cls . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
}

function sevenbytepaycell_render_settings($s)
{
    $rates = json_decode(sevenbytepaycell_setting('commission_rates', '{}'), true); if (!is_array($rates)) { $rates = array(); }
    $liveOn = sevenbytepaycell_setting('live_enabled', '0') === '1';
    $non3d = sevenbytepaycell_setting('allow_non3d', '0') === '1';
    $ic = (int) sevenbytepaycell_setting('installment_count', '1');
    $g = function ($k) { return htmlspecialchars((string) sevenbytepaycell_setting($k, ''), ENT_QUOTES, 'UTF-8'); };
    echo '<div class="pca-panel"><h2>' . htmlspecialchars($s['settings'], ENT_QUOTES, 'UTF-8') . '</h2>';
    echo '<div class="pca-alert pca-alert-warn">' . htmlspecialchars($s['notice'], ENT_QUOTES, 'UTF-8') . '</div>';
    echo '<form method="post" class="pca-form">';
    if (function_exists('generate_token')) { echo generate_token('form'); }
    echo '<div class="pca-two"><div class="pca-field"><label>Application Name</label><input class="pca-input" type="text" name="application_name" value="' . $g('application_name') . '" autocomplete="off"></div>';
    echo '<div class="pca-field"><label>Merchant Code</label><input class="pca-input" type="text" name="merchant_code" value="' . $g('merchant_code') . '" autocomplete="off"></div></div>';
    echo '<div class="pca-two"><div class="pca-field"><label>Application Password (blank = keep saved)</label><input class="pca-input" type="password" name="application_pwd" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div>';
    echo '<div class="pca-field"><label>Secure Code (blank = keep saved)</label><input class="pca-input" type="password" name="secure_code" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div></div>';
    echo '<div class="pca-two"><div class="pca-field"><label>APIGW Client ID (optional)</label><input class="pca-input" type="text" name="client_id" value="' . $g('client_id') . '" autocomplete="off"></div>';
    echo '<div class="pca-field"><label>APIGW Client Secret (blank = keep saved)</label><input class="pca-input" type="password" name="client_secret" autocomplete="new-password" placeholder="&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;"></div></div>';
    echo '<div class="pca-help" style="margin:-6px 0 16px">APIGW Client ID/Secret are used only if your Paycell provision access requires an OAuth Bearer token. Leave blank if not required.</div>';
    echo '<div class="pca-two"><div class="pca-field"><label>Reference Prefix (numeric, optional)</label><input class="pca-input" type="text" name="reference_prefix" value="' . $g('reference_prefix') . '" inputmode="numeric"></div>';
    echo '<div class="pca-field"><label>Default MSISDN (fallback phone, digits)</label><input class="pca-input" type="text" name="default_msisdn" value="' . $g('default_msisdn') . '" inputmode="numeric"></div></div>';
    echo '<div class="pca-field"><label>Supported currencies (comma-separated ISO codes)</label><input class="pca-input" type="text" name="supported_currencies" value="' . htmlspecialchars((string) sevenbytepaycell_setting('supported_currencies', 'TRY'), ENT_QUOTES, 'UTF-8') . '" style="max-width:260px"><div class="pca-help">Your Paycell account must be enabled for each currency. Default: TRY.</div></div>';
    echo '<div class="pca-field"><label>' . htmlspecialchars($s['installments'], ENT_QUOTES, 'UTF-8') . '</label><select class="pca-input" name="installment_count" style="max-width:220px">';
    foreach (array(1 => 'Single payment', 2 => '2 instalments', 3 => '3 instalments', 6 => '6 instalments', 9 => '9 instalments', 12 => '12 instalments') as $k => $lbl) { echo '<option value="' . $k . '"' . ($ic === $k ? ' selected' : '') . '>' . $lbl . '</option>'; }
    echo '</select><div class="pca-inst" style="margin-top:12px">';
    foreach (array(2, 3, 6, 9, 12) as $n) { echo '<label><span>' . $n . 'x</span> <input type="number" min="0" max="100" step="0.0001" name="commission[' . $n . ']" value="' . htmlspecialchars(isset($rates[$n]) ? $rates[$n] : '0', ENT_QUOTES, 'UTF-8') . '" aria-label="commission ' . $n . '"> %</label>'; }
    echo '</div><div class="pca-help">Commission % is an estimate for reporting only; it is never added to the WHMCS invoice.</div></div>';
    echo '<label class="pca-toggle"><input type="checkbox" name="allow_non3d" value="1"' . ($non3d ? ' checked' : '') . '> <span>Allow <strong>Non-3D</strong> card payments (default is 3-D Secure only). Requires a Paycell non-3D limit.</span></label>';
    echo '<label class="pca-live"><input type="checkbox" name="enable_live" value="1"' . ($liveOn ? ' checked' : '') . '> <span>I explicitly enable <strong>LIVE</strong> charging (disables test mode). Verify credentials, IP whitelist and the callback URL first.</span></label>';
    echo '<div class="pca-btns"><button class="pca-btn pca-btn-primary" type="submit" name="form_action" value="settings">' . htmlspecialchars($s['save'], ENT_QUOTES, 'UTF-8') . '</button></div>';
    echo '</form></div>';

    $cbBase = sevenbytepaycell_public_origin();
    echo '<div class="pca-panel"><h3>Paycell integration endpoints</h3><div class="pca-urls">';
    echo '<div><span class="pca-help">Call Back URL (register with Paycell; the bank returns the customer here)</span><br><code>' . htmlspecialchars($cbBase . '/modules/gateways/callback/sevenbytepaycell.php', ENT_QUOTES, 'UTF-8') . '</code></div>';
    echo '<div style="margin-top:12px"><span class="pca-help">Authorise this domain for getCardTokenSecure (CORS)</span><br><code>' . htmlspecialchars($cbBase, ENT_QUOTES, 'UTF-8') . '</code></div>';
    echo '</div></div>';
}

function sevenbytepaycell_render_dashboard($s)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $table = sevenbytepaycell_table('transactions');
    $successful = $capsule::table($table)->where('status', 'paid')->get(); $count = count($successful); $volumes = array(); $commissions = array();
    foreach ($successful as $row) { $cur = $row->currency; $volumes[$cur] = (isset($volumes[$cur]) ? $volumes[$cur] : 0) + (float) $row->invoice_amount; $commissions[$cur] = (isset($commissions[$cur]) ? $commissions[$cur] : 0) + (float) $row->merchant_commission; }
    $pending = $capsule::table(sevenbytepaycell_table('attempts'))->whereIn('status', array('pending_payment'))->count();
    echo '<div class="pca-grid">';
    echo '<div class="pca-card pca-stat"><div class="k">' . htmlspecialchars($s['count'], ENT_QUOTES, 'UTF-8') . '</div><div class="v">' . (int) $count . '</div></div>';
    echo '<div class="pca-card pca-stat"><div class="k">' . htmlspecialchars($s['pending'], ENT_QUOTES, 'UTF-8') . '</div><div class="v">' . (int) $pending . '</div></div>';
    echo '<div class="pca-card pca-stat"><div class="k">' . htmlspecialchars($s['volume'], ENT_QUOTES, 'UTF-8') . '</div>';
    if ($volumes) { echo '<div class="rows">'; foreach ($volumes as $c => $a) { echo '<div><span>' . htmlspecialchars($c, ENT_QUOTES, 'UTF-8') . '</span><span class="pca-num">' . number_format($a, 2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v pca-dim">&mdash;</div>'; }
    echo '</div>';
    echo '<div class="pca-card pca-stat"><div class="k">' . htmlspecialchars($s['commission'], ENT_QUOTES, 'UTF-8') . '</div>';
    if (array_filter($commissions)) { echo '<div class="rows">'; foreach ($commissions as $c => $a) { echo '<div><span>' . htmlspecialchars($c, ENT_QUOTES, 'UTF-8') . '</span><span class="pca-num">' . number_format($a, 2) . '</span></div>'; } echo '</div>'; } else { echo '<div class="v pca-dim">&mdash;</div>'; }
    echo '</div></div>';
    echo '<div class="pca-panel"><h2>' . htmlspecialchars($s['transactions'], ENT_QUOTES, 'UTF-8') . '</h2>'; sevenbytepaycell_render_rows($s, $capsule::table($table)->orderBy('id', 'desc')->limit(5)->get(), 'addonmodules.php?module=sevenbytepaycell_admin'); echo '</div>';
}

function sevenbytepaycell_render_transactions($s, $base)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $query = $capsule::table(sevenbytepaycell_table('transactions'));
    $search = trim(isset($_GET['search']) ? $_GET['search'] : ''); $status = trim(isset($_GET['status']) ? $_GET['status'] : '');
    $currency = strtoupper(trim(isset($_GET['currency']) ? $_GET['currency'] : '')); $environment = trim(isset($_GET['environment']) ? $_GET['environment'] : '');
    if ($search !== '') { $query->where(function ($q) use ($search) { $q->where('reference_number', 'like', '%' . substr($search, 0, 24) . '%')->orWhere('order_id', 'like', '%' . substr($search, 0, 32) . '%'); if (ctype_digit($search)) { $q->orWhere('invoice_id', (int) $search)->orWhere('client_id', (int) $search); } }); }
    if ($status !== '' && in_array($status, array('paid', 'partially_refunded', 'refunded', 'reconciliation_required'), true)) { $query->where('status', $status); }
    if (in_array($environment, array('test', 'live'), true)) { $query->where('environment', $environment); }
    if (preg_match('/^[A-Z]{3}$/', $currency)) { $query->where('currency', $currency); }
    $total = $query->count(); $page = max(1, (int) (isset($_GET['page']) ? $_GET['page'] : 1)); $pages = max(1, (int) ceil($total / 25)); $page = min($page, $pages);
    $rows = $query->orderBy('id', 'desc')->offset(($page - 1) * 25)->limit(25)->get();
    echo '<div class="pca-panel"><h2>' . htmlspecialchars($s['transactions'], ENT_QUOTES, 'UTF-8') . ' <span class="pca-count">' . (int) $total . '</span></h2>';
    echo '<form method="get" class="pca-filter"><input type="hidden" name="module" value="sevenbytepaycell_admin"><input type="hidden" name="action" value="transactions"><input class="pca-input" name="search" value="' . htmlspecialchars($search, ENT_QUOTES, 'UTF-8') . '" placeholder="Reference, order, invoice or client"><select class="pca-input" name="status"><option value="">All statuses</option>';
    foreach (array('paid', 'partially_refunded', 'refunded', 'reconciliation_required') as $opt) { echo '<option' . ($status === $opt ? ' selected' : '') . '>' . $opt . '</option>'; }
    echo '</select><select class="pca-input" name="environment"><option value="">All environments</option><option value="test"' . ($environment === 'test' ? ' selected' : '') . '>Test</option><option value="live"' . ($environment === 'live' ? ' selected' : '') . '>Live</option></select><button class="pca-btn pca-btn-ghost">Filter</button></form>';
    sevenbytepaycell_render_rows($s, $rows, $base);
    if ($pages > 1) { echo '<div class="pca-pager">'; for ($i = 1; $i <= $pages; $i++) { $url = $base . '&action=transactions&page=' . $i . '&search=' . rawurlencode($search) . '&status=' . rawurlencode($status) . '&environment=' . rawurlencode($environment); echo '<a' . ($i === $page ? ' class="on"' : '') . ' href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . $i . '</a>'; } echo '</div>'; }
    echo '<div class="pca-alert pca-alert-info" style="margin-top:16px">Use the native WHMCS invoice transaction refund action to refund via Paycell (reverse same-day / refundAll afterwards).</div>';
    echo '</div>';
}

function sevenbytepaycell_render_rows($s, $rows, $base)
{
    echo '<div class="pca-scroll"><table class="pca-table"><thead><tr><th>' . htmlspecialchars($s['transaction'], ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars($s['client'], ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars($s['invoice'], ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars($s['amount'], ENT_QUOTES, 'UTF-8') . '</th><th>Flow / env</th><th>' . htmlspecialchars($s['status'], ENT_QUOTES, 'UTF-8') . '</th><th>' . htmlspecialchars($s['date'], ENT_QUOTES, 'UTF-8') . '</th></tr></thead><tbody>';
    if (count($rows) === 0) { echo '<tr><td colspan="7"><div class="pca-empty">' . htmlspecialchars($s['empty'], ENT_QUOTES, 'UTF-8') . '</div></td></tr>'; }
    foreach ($rows as $row) {
        echo '<tr><td><a class="pca-link pca-mono" href="' . htmlspecialchars($base . '&action=detail&id=' . (int) $row->id, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($row->reference_number, ENT_QUOTES, 'UTF-8') . '</a></td>'
            . '<td><a class="pca-link" href="clientssummary.php?userid=' . (int) $row->client_id . '">#' . (int) $row->client_id . '</a></td>'
            . '<td><a class="pca-link" href="invoices.php?action=edit&id=' . (int) $row->invoice_id . '">#' . (int) $row->invoice_id . '</a></td>'
            . '<td class="pca-num">' . htmlspecialchars($row->currency, ENT_QUOTES, 'UTF-8') . ' ' . number_format((float) $row->invoice_amount, 2) . '</td>'
            . '<td>' . htmlspecialchars($row->flow === 'non3d' ? 'Non-3D' : '3-D', ENT_QUOTES, 'UTF-8') . ' &middot; ' . htmlspecialchars($row->environment, ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . sevenbytepaycell_status_pill($row->status) . '</td>'
            . '<td class="pca-dim">' . htmlspecialchars($row->created_at, ENT_QUOTES, 'UTF-8') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

function sevenbytepaycell_render_detail($s, $id, $base)
{
    $capsule = 'WHMCS\\Database\\Capsule'; $row = $capsule::table(sevenbytepaycell_table('transactions'))->where('id', $id)->first();
    if (!$row) { echo '<div class="pca-alert pca-alert-warn">Transaction not found.</div>'; return; }
    $c = htmlspecialchars($row->currency, ENT_QUOTES, 'UTF-8');
    echo '<div class="pca-panel"><div class="pca-detail-head"><div><div class="pca-help">Reference (settlement key)</div><div class="pca-mono pca-detail-id">' . htmlspecialchars($row->reference_number, ENT_QUOTES, 'UTF-8') . '</div></div>' . sevenbytepaycell_status_pill($row->status) . '</div>';
    echo '<p><a class="pca-link" href="' . htmlspecialchars($base . '&action=transactions', ENT_QUOTES, 'UTF-8') . '">&larr; Back to history</a></p>';
    echo '<dl class="pca-dl">'
        . '<dt>Invoice</dt><dd><a class="pca-link" href="invoices.php?action=edit&id=' . (int) $row->invoice_id . '">#' . (int) $row->invoice_id . '</a></dd>'
        . '<dt>Client</dt><dd><a class="pca-link" href="clientssummary.php?userid=' . (int) $row->client_id . '">#' . (int) $row->client_id . '</a></dd>'
        . '<dt>Paycell orderId</dt><dd class="pca-mono">' . htmlspecialchars($row->order_id !== null ? $row->order_id : '-', ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Invoice settlement</dt><dd class="pca-num">' . $c . ' ' . htmlspecialchars($row->invoice_amount, ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Estimated commission</dt><dd class="pca-num">' . $c . ' ' . htmlspecialchars($row->merchant_commission, ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Approval code</dt><dd>' . htmlspecialchars($row->approval_code !== null ? $row->approval_code : '-', ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Flow</dt><dd>' . htmlspecialchars($row->flow === 'non3d' ? 'Non-3D' : '3-D Secure', ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Instalment</dt><dd>' . (int) $row->installment . 'x</dd>'
        . '<dt>Environment</dt><dd>' . htmlspecialchars($row->environment, ENT_QUOTES, 'UTF-8') . '</dd>'
        . '<dt>Created</dt><dd class="pca-dim">' . htmlspecialchars($row->created_at, ENT_QUOTES, 'UTF-8') . '</dd>'
        . '</dl></div>';
    $reversals = $capsule::table(sevenbytepaycell_table('reversals'))->where('transaction_row_id', $id)->orderBy('id')->get();
    echo '<div class="pca-panel"><h3>Reversals</h3><div class="pca-scroll"><table class="pca-table"><thead><tr><th>Operation</th><th>Amount</th><th>Status</th><th>Admin</th><th>Reference</th><th>Date</th></tr></thead><tbody>';
    if (!count($reversals)) { echo '<tr><td colspan="6"><div class="pca-empty">None</div></td></tr>'; }
    foreach ($reversals as $rev) { echo '<tr><td>' . htmlspecialchars($rev->operation, ENT_QUOTES, 'UTF-8') . '</td><td class="pca-num">' . htmlspecialchars($rev->currency, ENT_QUOTES, 'UTF-8') . ' ' . htmlspecialchars($rev->amount, ENT_QUOTES, 'UTF-8') . '</td><td>' . sevenbytepaycell_status_pill($rev->status) . '</td><td>' . (int) $rev->admin_id . '</td><td class="pca-mono">' . htmlspecialchars($rev->request_ref, ENT_QUOTES, 'UTF-8') . '</td><td class="pca-dim">' . htmlspecialchars($rev->created_at, ENT_QUOTES, 'UTF-8') . '</td></tr>'; }
    echo '</tbody></table></div></div>';
}

function sevenbytepaycell_admin_styles()
{
    return <<<'CSS'
<style>
.pca{--pca-ink:#0f1b2d;--pca-muted:#64748b;--pca-line:#e6ecf3;--pca-accent:#1f8bff;--pca-accent2:#6a5be0;--pca-bg:#f6f9fc;--pca-ok:#0f8a66;--pca-okbg:#e6f6ef;--pca-warn:#9a6a04;--pca-warnbg:#fbf2d8;--pca-danger:#d62a4d;--pca-dangerbg:#fde7ec;--pca-info:#1366d6;--pca-infobg:#e8f1fd;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Helvetica,Arial,sans-serif;color:var(--pca-ink);line-height:1.45;max-width:1180px}
.pca *{box-sizing:border-box}.pca a{text-decoration:none}
.pca-head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;margin:2px 0 20px}
.pca-logo{width:44px;height:44px;border-radius:10px;flex:none;box-shadow:0 10px 22px -10px rgba(37,99,235,.6);display:block}
.pca-title{font-size:21px;font-weight:800;line-height:1.1}
.pca-sub{font-size:12.5px;color:var(--pca-muted);margin-top:2px}
.pca-badge{margin-left:auto;font-size:11.5px;font-weight:700;letter-spacing:.09em;padding:7px 14px;border-radius:999px;text-transform:uppercase}
.pca-badge-sandbox{color:var(--pca-warn);background:var(--pca-warnbg)}
.pca-badge-live{color:#fff;background:var(--pca-danger);box-shadow:0 8px 18px -8px var(--pca-danger)}
.pca-badge-disabled{color:var(--pca-muted);background:#eef2f7}
.pca-tabs{display:flex;gap:6px;border-bottom:1px solid var(--pca-line);margin-bottom:22px;flex-wrap:wrap}
.pca-tab{padding:10px 18px;border-radius:10px 10px 0 0;color:var(--pca-muted);font-weight:600;font-size:14px;border:1px solid transparent;border-bottom:none;position:relative;top:1px}
.pca-tab:hover{color:var(--pca-ink);background:#fff}
.pca-tab.on{color:var(--pca-accent);background:#fff;border-color:var(--pca-line);box-shadow:inset 0 -3px 0 var(--pca-accent)}
.pca-alert{border-radius:12px;padding:12px 16px;margin-bottom:18px;font-size:14px;border:1px solid}
.pca-alert-info{background:var(--pca-infobg);border-color:#cfe0fb;color:#0d4ea6}
.pca-alert-ok{background:var(--pca-okbg);border-color:#bfe8d6;color:#0b6e51}
.pca-alert-warn{background:var(--pca-warnbg);border-color:#efdfab;color:#86600a}
.pca-alert-danger{background:var(--pca-dangerbg);border-color:#f6ccd6;color:#a11733}
.pca-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:22px}
.pca-card{background:#fff;border:1px solid var(--pca-line);border-radius:16px;padding:16px 18px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5)}
.pca-stat .k{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--pca-muted)}
.pca-stat .v{font-size:30px;font-weight:800;margin-top:7px;line-height:1}
.pca-stat .rows{margin-top:9px;font-size:13.5px}
.pca-stat .rows div{display:flex;justify-content:space-between;gap:12px;padding:4px 0;border-top:1px dashed var(--pca-line)}
.pca-stat .rows div:first-child{border-top:none}
.pca-panel{background:#fff;border:1px solid var(--pca-line);border-radius:16px;padding:20px 22px;box-shadow:0 14px 34px -26px rgba(20,48,92,.5);margin-bottom:20px}
.pca-panel h2,.pca-panel h3{margin:0 0 16px;font-size:16px;font-weight:700}
.pca-count{display:inline-block;font-size:12px;font-weight:700;color:var(--pca-accent);background:var(--pca-infobg);border-radius:999px;padding:2px 10px;margin-left:6px}
.pca-scroll{overflow-x:auto}
.pca-table{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;min-width:620px}
.pca-table th{text-align:left;font-size:10.5px;letter-spacing:.06em;text-transform:uppercase;color:var(--pca-muted);font-weight:700;padding:9px 12px;border-bottom:1px solid var(--pca-line);white-space:nowrap}
.pca-table td{padding:11px 12px;border-bottom:1px solid var(--pca-line);vertical-align:middle}
.pca-table tbody tr:last-child td{border-bottom:none}
.pca-table tbody tr:hover{background:var(--pca-bg)}
.pca-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.pca-mono{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px}
.pca-dim{color:var(--pca-muted)}
.pca-pill{display:inline-block;font-size:11px;font-weight:700;padding:3px 10px;border-radius:999px;white-space:nowrap}
.pca-pill-ok{color:var(--pca-ok);background:var(--pca-okbg)}
.pca-pill-warn{color:var(--pca-warn);background:var(--pca-warnbg)}
.pca-pill-danger{color:var(--pca-danger);background:var(--pca-dangerbg)}
.pca-pill-info{color:var(--pca-info);background:var(--pca-infobg)}
.pca-pill-muted{color:var(--pca-muted);background:#eef2f7}
.pca-empty{text-align:center;color:var(--pca-muted);padding:26px 10px;font-size:14px}
.pca-form label{font-weight:600;font-size:13px;display:block;margin-bottom:7px}
.pca-field{margin-bottom:17px}
.pca-two{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.pca-input{width:100%;max-width:440px;border:1px solid var(--pca-line);border-radius:10px;padding:9px 12px;font-size:14px;background:#fff;color:var(--pca-ink)}
.pca-input:focus{outline:none;border-color:var(--pca-accent);box-shadow:0 0 0 3px rgba(31,139,255,.16)}
.pca-help{color:var(--pca-muted);font-size:12px;margin-top:5px;font-weight:400}
.pca-inst{display:flex;flex-wrap:wrap;gap:10px}
.pca-inst label{display:flex;align-items:center;gap:7px;border:1px solid var(--pca-line);border-radius:11px;padding:8px 12px;font-weight:600;font-size:13px;background:#fff;margin:0}
.pca-inst input[type=number]{width:72px;border:1px solid var(--pca-line);border-radius:8px;padding:4px 8px;font-size:13px}
.pca-toggle{display:flex;align-items:flex-start;gap:10px;border:1px solid var(--pca-line);background:var(--pca-bg);border-radius:12px;padding:13px 15px;margin:4px 0 14px;font-weight:500;font-size:13.5px}
.pca-toggle input{margin-top:3px}
.pca-live{display:flex;align-items:flex-start;gap:10px;border:1px solid #f6ccd6;background:var(--pca-dangerbg);border-radius:12px;padding:13px 15px;margin:4px 0 18px;font-weight:500;color:#7a1024;font-size:13.5px}
.pca-live input{margin-top:3px}
.pca-btns{display:flex;gap:10px;flex-wrap:wrap}
.pca-btn{display:inline-flex;align-items:center;gap:8px;border:none;border-radius:11px;padding:10px 20px;font-weight:700;font-size:14px;cursor:pointer}
.pca-btn-primary{background:linear-gradient(135deg,var(--pca-accent),var(--pca-accent2));color:#fff;box-shadow:0 12px 26px -12px var(--pca-accent2)}
.pca-btn-primary:hover{filter:brightness(1.05)}
.pca-btn-ghost{background:#fff;border:1px solid var(--pca-line);color:var(--pca-ink)}
.pca-btn-ghost:hover{border-color:var(--pca-accent);color:var(--pca-accent)}
.pca-urls code{display:inline-block;background:var(--pca-bg);border:1px solid var(--pca-line);border-radius:8px;padding:5px 10px;font-size:12.5px;word-break:break-all;margin-top:3px}
.pca-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:18px}
.pca-filter .pca-input{max-width:220px}
.pca-pager{display:flex;gap:6px;flex-wrap:wrap;margin-top:16px}
.pca-pager a{border:1px solid var(--pca-line);border-radius:9px;padding:6px 12px;color:var(--pca-ink);font-size:13px;font-weight:600}
.pca-pager a:hover{border-color:var(--pca-accent);color:var(--pca-accent)}
.pca-pager a.on{background:var(--pca-accent);color:#fff;border-color:var(--pca-accent)}
.pca-link{color:var(--pca-accent);font-weight:600}
.pca-link:hover{text-decoration:underline}
.pca-detail-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:10px}
.pca-detail-id{font-size:18px;font-weight:700;margin-top:3px;word-break:break-all}
.pca-dl{display:grid;grid-template-columns:230px 1fr;gap:0;margin:0}
.pca-dl dt{color:var(--pca-muted);font-size:13px;padding:9px 0;border-bottom:1px solid var(--pca-line);font-weight:600}
.pca-dl dd{margin:0;padding:9px 0;border-bottom:1px solid var(--pca-line);font-size:14px}
.pca-dl dt:last-of-type,.pca-dl dd:last-of-type{border-bottom:none}
@media(max-width:1100px){.pca-grid{grid-template-columns:repeat(2,1fr)}}
@media(max-width:620px){.pca-grid{grid-template-columns:1fr}.pca-two{grid-template-columns:1fr}.pca-dl{grid-template-columns:1fr}.pca-dl dt{border-bottom:none;padding-bottom:0}.pca-dl dd{padding-top:2px}}
</style>
CSS;
}
