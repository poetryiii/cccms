<?php

declare(strict_types=1);

/** Two-factor (TOTP) messages. */
return [
    'already_enabled'    => 'Two-factor authentication is already enabled; disable it before re-binding',
    'not_enabled'        => 'Two-factor authentication is not enabled',
    'setup_required'     => 'Generate a secret and scan it before entering a code',
    'code_invalid'       => 'Invalid or already used code; please wait for the next one',
    'cipher_unavailable' => 'DATA_ENCRYPT_KEY is not configured, so binding 2FA is refused (the secret must not be stored in plaintext)',
    'enabled'            => 'Two-factor authentication enabled',
    'disabled'           => 'Two-factor authentication disabled',
    'setup_done'         => 'Secret generated; scan it with your authenticator and enter the 6-digit code to finish',
];
