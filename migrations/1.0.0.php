<?php
/** Version 1.0.0 initial schema. Applied idempotently by sevenbytepaycell_install_schema(). */
if (!defined('WHMCS')) { die('This file cannot be accessed directly'); }
return array(
    'tables' => array(
        'mod_sevenbytepaycell_attempts',
        'mod_sevenbytepaycell_transactions',
        'mod_sevenbytepaycell_reversals',
        'mod_sevenbytepaycell_settings',
        'mod_sevenbytepaycell_migrations',
    ),
);
