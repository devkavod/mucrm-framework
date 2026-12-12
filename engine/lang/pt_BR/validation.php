<?php

/**
 * Mensagens de validação do motor (português do Brasil).
 * Placeholders: :attribute, :min, :max, :other, :values, :digits.
 */
return [
    'required'       => 'O campo :attribute é obrigatório e não pode ficar vazio.',
    'email'          => 'O e-mail digitado no campo :attribute não parece válido.',
    'min'            => 'O campo :attribute está muito curto. Use pelo menos :min caracteres.',
    'max'            => 'o campo :attribute passou do limite. Use no máximo :max caracteres.',
    'numeric'        => 'O campo :attribute só aceita números.',
    'integer'        => 'O campo :attribute deve ser um número inteiro.',
    'float'          => 'O campo :attribute deve ser um número.',
    'boolean'        => 'O campo :attribute deve ser verdadeiro ou falso.',
    'alphanumeric'   => 'O campo :attribute deve conter apenas letras e números.',
    'alpha'          => 'O campo :attribute deve conter apenas letras.',
    'match'          => 'Os campos não conferem. O campo :attribute deve ser igual ao campo :other.',
    'confirmed'      => 'O campo :attribute não confere com a confirmação.',
    'url'            => 'O endereço digitado no campo :attribute não é um link válido.',
    'in'             => 'O valor selecionado para o campo :attribute é inválido.',
    'string'         => 'O campo :attribute deve ser um texto válido.',
    'exists'         => 'O valor selecionado para o campo :attribute não foi encontrado no sistema.',
    'unique'         => 'Este :attribute já está sendo utilizado. Por favor, escolha outro.',
    'digits_between' => 'O campo :attribute deve conter entre :min e :max dígitos.',
    'between'        => 'O campo :attribute deve estar entre :min e :max.',
    'array'          => 'O campo :attribute deve ser um array.',
    'default'        => 'O campo :attribute contém um erro de validação.',
    'items'          => '{0} Nenhum item|{1} Um item|[2,*] :count itens',
];
