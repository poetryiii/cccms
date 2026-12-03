<?php

declare(strict_types=1);

/** Unified import (template / validate / execute / result) messages. */
return [
    'unknown_type' => 'Unknown import type: {type}',
    'definition_invalid' => 'Import definition is missing its type key',
    'handler_missing' => 'Import type {type} has no handler implementing Handler',
    'type_dict_item' => 'Dictionary items',

    'col_dict_type' => 'Dictionary type code',
    'col_label' => 'Label',
    'col_value' => 'Value',
    'col_sort' => 'Sort',
    'col_status' => 'Status',
    'status_on' => 'Enabled',
    'status_off' => 'Disabled',
    'sample_male' => 'Male',

    'file_required' => 'Please choose a file to import',
    'file_empty' => 'Uploaded file is empty or unreadable',
    'file_too_large' => 'File too large (max {mb}MB)',
    'file_type_invalid' => 'Only CSV files are supported (save the template as CSV)',

    'too_many_rows' => 'Too many rows (max {max}), please split the file',
    'missing_columns' => 'Missing required columns: {columns}',
    'header_mismatch' => 'Unrecognized header, please use the downloaded template',
    'err_required' => '"{label}" is required',
    'err_too_long' => '"{label}" is too long (max {max} characters)',
    'err_not_int' => '"{label}" must be an integer, got {value}',
    'err_not_bool' => '"{label}" must be yes/no, got {value}',
    'err_not_enum' => '"{label}" has an invalid value: {value} (allowed: {options})',
    'err_duplicate' => '"{label}" is duplicated in the file (same as row {row})',

    'task_not_found' => 'Import task not found',
    'source_expired' => 'Uploaded file has expired, please upload again',
    'report_write_failed' => 'Failed to write the import result, please retry later',
    'report_not_ready' => 'Import result is not ready yet, please retry later',
    'report_row' => 'Row',
    'report_column' => 'Column',
    'report_value' => 'Value',
    'report_reason' => 'Reason',

    'dict_type_missing' => 'Dictionary type code {code} does not exist',
];
