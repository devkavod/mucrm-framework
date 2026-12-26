<?php

/**
 * Textos das telas de login, cadastro e senha (php mucrm make:auth).
 * Para mudar um deles, coloque só a chave no lang/pt_BR/auth.php do projeto.
 */
return [
    'failed' => 'Estas credenciais não conferem com nossos registros.',
    'password' => 'A senha informada está incorreta.',
    'throttle' => 'Muitas tentativas de login. Tente novamente em :seconds segundos.',

    // Páginas e botões
    'sign_in' => 'Entrar',
    'sign_out' => 'Sair',
    'create_account' => 'Criar conta',
    'no_account' => 'Não tem conta?',
    'have_account' => 'Já tem conta?',
    'stay_signed_in' => 'Continuar conectado',
    'back_to_sign_in' => 'Voltar para o login',
    'forgot_password' => 'Esqueci a senha',
    'forgot_password_help' => 'Informe o e-mail da conta. Vamos enviar um link para criar uma senha nova.',
    'send_link' => 'Enviar link',
    'new_password' => 'Nova senha',
    'save_password' => 'Salvar senha',
    'confirm_email' => 'Confirme seu e-mail',
    'confirm_email_help' => 'Enviamos um link para :email. Abra o e-mail e clique no link para continuar.',
    'resend_link' => 'Enviar o link de novo',

    // Campos dos formulários
    'labels' => [
        'name' => 'Nome',
        'email' => 'E-mail',
        'password' => 'Senha',
        'password_confirmation' => 'Repita a senha',
    ],

    // Nome dos campos dentro das mensagens de validação (:attribute)
    'attributes' => [
        'name' => 'nome',
        'email' => 'e-mail',
        'password' => 'senha',
        'password_confirmation' => 'confirmação da senha',
    ],

    // Validação
    'name_required' => 'Informe seu nome.',
    'email_required' => 'Informe seu e-mail.',
    'email_invalid' => 'Este e-mail não parece válido.',
    'email_taken' => 'Já existe uma conta com este e-mail.',
    'password_required' => 'Informe sua senha.',
    'password_create' => 'Crie uma senha.',
    'password_mismatch' => 'As senhas não são iguais.',
    'token_required' => 'Abra o link que enviamos por e-mail.',

    // Mensagens depois de cada ação
    'welcome' => 'Olá, :name!',
    'account_created' => 'Conta criada. Enviamos um link para confirmar seu e-mail.',
    'too_many_requests' => 'Muitos pedidos. Tente novamente em :seconds segundos.',
    'link_sent' => 'Se existir uma conta com este e-mail, enviamos um link para criar uma senha nova.',
    'link_expired' => 'Este link venceu. Peça outro em "Esqueci a senha".',
    'link_invalid' => 'Este link não vale mais. Peça outro em "Esqueci a senha".',
    'password_changed' => 'Senha alterada. Entre com a senha nova.',
    'confirmation_invalid' => 'Este link de confirmação não vale mais. Peça outro.',
    'email_confirmed' => 'E-mail confirmado. Obrigado!',
    'too_many_links' => 'Já enviamos alguns links. Tente novamente em :minutes minuto(s).',
    'link_resent' => 'Enviamos um novo link para :email.',

    // E-mails
    'mail' => [
        'hello' => 'Olá, :name.',
        'reset_subject' => 'Crie uma nova senha',
        'reset_intro' => 'Recebemos um pedido para criar uma nova senha para sua conta.',
        'reset_button' => 'Criar nova senha',
        'reset_expires' => 'O link vale por :minutes minutos e funciona uma única vez.',
        'reset_ignore' => 'Se não foi você, ignore este e-mail: a senha atual continua a mesma.',
        'verify_subject' => 'Confirme seu e-mail',
        'verify_intro' => 'Confirme seu e-mail para usar todos os recursos da conta.',
        'verify_button' => 'Confirmar e-mail',
        'verify_ignore' => 'Se você não criou uma conta, ignore este e-mail.',
    ],
];
