<?php

/**
 * Engine validation messages (English).
 * Placeholders: :attribute, :min, :max, :other, :values, :digits.
 */
return [
    'required'       => 'The :attribute field is required and cannot be empty.',
    'email'          => 'The e-mail in the :attribute field does not look valid.',
    'min'            => 'The :attribute field is too short. Use at least :min characters.',
    'max'            => 'The :attribute field is too long. Use at most :max characters.',
    'numeric'        => 'The :attribute field only accepts numbers.',
    'integer'        => 'The :attribute field must be an integer.',
    'float'          => 'The :attribute field must be a number.',
    'boolean'        => 'The :attribute field must be true or false.',
    'alphanumeric'   => 'The :attribute field must contain only letters and numbers.',
    'alpha'          => 'The :attribute field must contain only letters.',
    'match'          => 'The fields do not match. :attribute must equal :other.',
    'confirmed'      => 'The :attribute field confirmation does not match.',
    'url'            => 'The address in the :attribute field is not a valid link.',
    'in'             => 'The selected value for :attribute is invalid.',
    'string'         => 'The :attribute field must be a valid string.',
    'exists'         => 'The selected value for :attribute was not found.',
    'unique'         => 'This :attribute is already in use. Please choose another.',
    'digits_between' => 'The :attribute field must contain between :min and :max digits.',
    'between'        => 'The :attribute field must be between :min and :max.',
    'array'          => 'The :attribute field must be an array.',
    'default'        => 'The :attribute field has a validation error.',
    'items'          => '{0} No items|{1} One item|[2,*] :count items',
];
