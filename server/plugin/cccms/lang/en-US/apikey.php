<?php

declare(strict_types=1);

/** API key messages. */
return [
    'created'          => 'API key created: copy it now, the secret is shown only once',
    'name_required'    => 'Please describe what this key is used for',
    'password_required'=> 'Re-enter your current password to create an API key',
    'expire_invalid'   => 'Invalid expiry time',
    'too_many'         => 'At most {max} API keys per account; delete unused ones first',
    'not_found'        => 'API key not found',
    'invalid'          => 'Invalid API key',
    'disabled'         => 'API key is disabled',
    'expired'          => 'API key has expired',
    'owner_inactive'   => 'The account owning this API key is disabled or deleted',
    'scope_denied'     => 'You cannot grant permissions you do not have: {scopes}',
];
