<?php

/**
 * API login and tokens. Published by "php mucrm publish:auth". Without this file,
 * the same values below still apply.
 *
 * Docs: https://mucrm.com.br/docs/core/auth
 */

return [
    // Login user model (auth()->user()). Change it only if the app uses another one,
    // for example \MUCRM\shared\models\admin::class.
    'model' => \MUCRM\shared\models\user::class,

    // Who may call /api/*. Accepts IPs ('203.0.113.10'), ranges ('10.0.0.0/8'),
    // origins ('https://app.exemplo.com'), and domains ('*.exemplo.com'). ['*'] = all.
    'allowed' => ['*'],

    // API tokens ($user->create_token(...)). The token shown to the client starts with
    // the prefix; only its hash is stored in the database.
    'token_prefix' => 'mcrm_',
    'token_bytes'  => 40,

    // Login token ($user->create_login_token()): one per user, under this name. A new
    // login deletes the previous one. Days until expiry; null means it does not expire.
    'login_token_name'     => 'login',
    'login_token_ttl_days' => null,

    // Cache (folder and minutes) that keeps the data of each token, so the database is not
    // read on every request.
    'cache_store'                => 'api_tokens',
    'cache_ttl_minutes'          => 5,
    // How often, in minutes, the token's last_used_at is written.
    'last_used_throttle_minutes' => 5,

    // Changing the password (auth::update_password) or using "forgot password" deletes the
    // user's API tokens, so apps sign in again. The token of the current request stays.
    'revoke_tokens_on_password_change' => true,

    // The validator's 'password' rule (sign-up and password change from make:auth).
    // uncompromised: reject a password seen in a breach (Have I Been Pwned; only the
    // first 5 characters of the SHA-1 leave the server). If the service does not answer, accept it.
    'password' => [
        'min'           => 8,
        'max'           => 255,
        'letters'       => true,
        'mixed_case'    => false,
        'numbers'       => true,
        'symbols'       => false,
        'uncompromised' => false,
    ],

    // "Forgot password": token table, minutes the link stays valid, and seconds between
    // two emails for the same account.
    'passwords' => [
        'table'    => 'password_reset_tokens',
        'expire'   => 60,
        'throttle' => 60,
    ],

    // "Stay signed in" (auth::attempt(..., remember: true)): table, days without use until the
    // device has to sign in again (0 turns it off), and the cookie name (the guard goes at the
    // end). The migration comes from make:auth or php mucrm publish:remember.
    'remember' => [
        'table'  => 'remember_tokens',
        'days'   => 30,
        'cookie' => 'mucrm_remember',
    ],

    // Minutes the email confirmation link stays valid.
    'verification' => [
        'expire' => 60,
    ],

    // Database roles (publish:roles + has_roles on the user): how long each user's
    // permissions stay cached, in minutes. Changing a role clears everyone's cache immediately.
    'roles_cache_minutes' => 60,
];
