<?php

declare(strict_types=1);

/** Category messages. */
return [
    'name_required'  => 'The category name is required',
    'name_duplicated' => 'A category with the same name already exists under this parent',
    'parent_invalid' => 'The parent category cannot be itself or one of its descendants',
    'has_children'   => 'This category has subcategories and cannot be deleted',
    'has_data'       => 'This category still contains data; please move it to another category first',
    'unknown_module' => 'Unknown category module: {module}',
    'not_found'      => 'Category not found',
];
