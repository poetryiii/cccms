<?php

declare(strict_types=1);

/**
 * Input validation messages (used by the value objects under `support/input`).
 *
 * `{field}` is the request-body key (column naming), so callers can locate the bad parameter.
 */
return [
    'required'       => '{field} is required',
    'invalid_string' => '{field} must be a string',
    'invalid_int'    => '{field} must be an integer',
    'invalid_enum'   => '{field} must be one of {allowed}',
    'invalid_array'  => '{field} must be an array',
    'invalid_item'   => '{field} contains an invalid item',
    'invalid_bool'   => '{field} must be a boolean',
    'invalid_json'   => '{field} must be a JSON object',
];
