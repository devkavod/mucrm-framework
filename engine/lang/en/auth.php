<?php

/**
 * Texts of the login, registration and password screens (php mucrm make:auth).
 * To change one, put only that key in the project's lang/en/auth.php.
 */
return [
    'failed' => 'These credentials do not match our records.',
    'password' => 'The provided password is incorrect.',
    'throttle' => 'Too many login attempts. Please try again in :seconds seconds.',

    // Pages and buttons
    'sign_in' => 'Sign in',
    'sign_out' => 'Sign out',
    'create_account' => 'Create account',
    'no_account' => 'No account?',
    'have_account' => 'Already have an account?',
    'stay_signed_in' => 'Stay signed in',
    'back_to_sign_in' => 'Back to sign in',
    'forgot_password' => 'Forgot password',
    'forgot_password_help' => 'Enter the account email. We will send a link to create a new password.',
    'send_link' => 'Send link',
    'new_password' => 'New password',
    'save_password' => 'Save password',
    'confirm_email' => 'Confirm your email',
    'confirm_email_help' => 'We sent a link to :email. Open the email and click the link to continue.',
    'resend_link' => 'Send the link again',

    // Form fields
    'labels' => [
        'name' => 'Name',
        'email' => 'Email',
        'password' => 'Password',
        'password_confirmation' => 'Repeat the password',
    ],

    // Field names inside the validation messages (:attribute)
    'attributes' => [
        'name' => 'name',
        'email' => 'email',
        'password' => 'password',
        'password_confirmation' => 'password confirmation',
    ],

    // Validation
    'name_required' => 'Enter your name.',
    'email_required' => 'Enter your email.',
    'email_invalid' => 'This email does not look valid.',
    'email_taken' => 'An account with this email already exists.',
    'password_required' => 'Enter your password.',
    'password_create' => 'Create a password.',
    'password_mismatch' => 'The passwords do not match.',
    'token_required' => 'Open the link we sent by email.',

    // Messages after each action
    'welcome' => 'Welcome, :name!',
    'account_created' => 'Account created. We sent a link to confirm your email.',
    'too_many_requests' => 'Too many requests. Try again in :seconds seconds.',
    'link_sent' => 'If there is an account with this email, we sent a link to create a new password.',
    'link_expired' => 'This link expired. Ask for a new one on "Forgot password".',
    'link_invalid' => 'This link is no longer valid. Ask for a new one on "Forgot password".',
    'password_changed' => 'Password changed. Sign in with the new password.',
    'confirmation_invalid' => 'This confirmation link is no longer valid. Ask for a new one.',
    'email_confirmed' => 'Email confirmed. Thank you!',
    'too_many_links' => 'We already sent a few links. Try again in :minutes minute(s).',
    'link_resent' => 'We sent a new link to :email.',

    // Emails
    'mail' => [
        'hello' => 'Hello, :name.',
        'reset_subject' => 'Create a new password',
        'reset_intro' => 'We received a request to create a new password for your account.',
        'reset_button' => 'Create a new password',
        'reset_expires' => 'The link is valid for :minutes minutes and works only once.',
        'reset_ignore' => 'If it was not you, ignore this email: the current password stays the same.',
        'verify_subject' => 'Confirm your email',
        'verify_intro' => 'Confirm your email to use every feature of the account.',
        'verify_button' => 'Confirm email',
        'verify_ignore' => 'If you did not create an account, ignore this email.',
    ],
];
