<?php

// Token CSRF inválido ou expirado.
layout('errors.minimal', [
    'title'   => 'Página expirada',
    'code'    => 419,
    'message' => 'Por segurança, o formulário expirou. Atualize a página e envie de novo.',
]);
