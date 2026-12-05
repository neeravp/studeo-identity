<?php

return [
    'table_prefix' => 'identity_',

    'tables' => [
        'roles' => 'roles',
        'role_user' => 'role_user',
        'user_profiles' => 'user_profiles',
        'username_reservations' => 'username_reservations',
        'role_ability' => 'role_ability',
        'pending_email_changes' => 'pending_email_changes',
    ],

    'user_model' => null,

    'confirmation_timeout' => 900,

    // A sign-in that has passed the password step and waits for the second factor ends after
    // this many wrong codes or this many seconds; the user then enters the password again.
    'two_factor_challenge' => [
        'max_failed_codes' => 5,
        'lifetime_seconds' => 600,
    ],

    // A changed email address becomes the account address this many hours after the new
    // address is confirmed; 0 applies it when it is confirmed. Applied changes are kept as
    // history for this many days.
    'email_change' => [
        'cooling_off_hours' => 24,
        'history_days' => 90,
    ],

    'limiters' => [
        'login' => 'identity-login',
        'register' => 'identity-register',
        'password_confirm' => 'identity-password-confirm',
        'password_reset' => 'identity-password-reset',
        'password_change' => 'identity-password-change',
        'account_update' => 'identity-account-update',
        'username_change' => 'identity-username-change',
        'verification' => 'identity-verification',
        'two_factor' => 'identity-two-factor',
        'sensitive' => 'identity-sensitive',
        'passkeys' => 'identity-passkeys',
        'admin' => 'identity-admin',
        'availability' => 'identity-availability',
    ],

    'rate_limits' => [
        'login' => [
            'attempts' => 20,
            'decay_seconds' => 60,
        ],
        'register' => [
            'attempts' => 5,
            'decay_seconds' => 600,
        ],
        'password_confirm' => [
            'attempts' => 6,
            'decay_seconds' => 60,
        ],
        'password_reset' => [
            'attempts' => 5,
            'decay_seconds' => 600,
        ],
        'password_change' => [
            'attempts' => 5,
            'decay_seconds' => 600,
        ],
        'account_update' => [
            'attempts' => 10,
            'decay_seconds' => 600,
        ],
        'username_change' => [
            'attempts' => 5,
            'decay_seconds' => 600,
        ],
        'verification' => [
            'attempts' => 6,
            'decay_seconds' => 60,
        ],
        'two_factor' => [
            'attempts' => 5,
            'decay_seconds' => 60,
        ],
        'sensitive' => [
            'attempts' => 10,
            'decay_seconds' => 600,
        ],
        'passkeys' => [
            'attempts' => 10,
            'decay_seconds' => 60,
        ],
        'admin' => [
            'attempts' => 10,
            'decay_seconds' => 600,
        ],
        'availability' => [
            'attempts' => 60,
            'decay_seconds' => 60,
        ],
    ],

    /*
    | The groups of HTTP routes the package registers. `credentials` holds the
    | routes of Fortify and Passkeys that process a form (web routes), `account`
    | the two signed links of an email change (web routes), `api.account` and
    | `api.admin` the routes that answer JSON. Switching a group off removes only
    | the registration of its routes; the middleware aliases, the suspension
    | check and the session guard stay in place. A host with no single-page or
    | mobile client may switch both `api` groups off.
    */
    'routes' => [
        'credentials' => true,
        'account' => true,
        'api' => [
            'account' => true,
            'admin' => true,
        ],
    ],

    /*
    | The routes that answer JSON. `prefix` is the first segment of their path
    | (the prefix of the host's own API routes). `guard` is the guard that
    | authenticates them: null takes `fortify.guard`; a host that added Sanctum
    | for tokens writes 'sanctum'.
    */
    'api' => [
        'prefix' => 'api',
        'guard' => null,
    ],

    /*
    | Where a browser request (one that does not ask for JSON) is sent when the
    | account is restricted. Each value is the NAME of a route, not a URL, and
    | that route stays reachable for the restricted account. Null answers the
    | status page (HTTP 428). A JSON request always gets 428 with a `code`.
    */
    'redirect_routes' => [
        'for_password_change' => null,
        'for_second_factor' => null,
        'for_email_verification' => null,
    ],

    /*
    | Whether a signed-in user whose email address is not verified is
    | restricted (HTTP 428, code `email_verification_required`) until the
    | address is verified. It applies only when the user model implements
    | Illuminate\Contracts\Auth\MustVerifyEmail. Must be true or false.
    */
    'require_verified_email' => true,

    /*
    | Whether a signed-in user without a second factor is restricted (HTTP
    | 428, code `two_factor_required`) until a confirmed authenticator secret
    | or a passkey exists. false: nobody. 'admins': the owner, every global admin and every domain admin.
    | true: everybody.
    */
    'require_second_factor' => 'admins',

    'password' => [
        'min_length' => 12,
        'require_letters' => true,
        'require_numbers' => true,
        'require_symbols' => false,
        'uncompromised' => true,
        'uncompromised_threshold' => 0,
        'uncompromised_timeout' => 3,
    ],

    'username' => [
        'min_length' => 8,
        'max_length' => 30,
        'pattern' => '/^[a-z0-9_-]+$/',
        'reserved' => [
            'admin',
            'administrator',
            'root',
            'support',
            'api',
            'login',
            'system',
            'security',
            'help',
            'postmaster',
        ],
        'cooldown_days' => 30,
        'reservation_days' => 30,
    ],

    // A role slug in lower case. A capital letter or a space around it is refused.
    // The avatar that a user uploads is written by `studeo/images` with this preset of its
    // configuration (the sizes, the largest size of the crop, the limits and the disk are the
    // preset's own); a host rebinds `AvatarStorage` to keep it elsewhere.
    'avatar' => [
        'preset' => 'avatar',
    ],

    // The slug of the owner role, in lower case: the one protected role, given only by the
    // handover; its holder ranks above every tier of roles. A capital letter or a space around it
    // is refused.
    'owner_role' => 'admin',

    // The role that a user who registers receives, or null for none: a role slug in lower case (a capital letter or a space around it is refused). The
    // role is made by `IdentityRolesSeeder` and carries no ability until an administrator maps some to it.
    'default_role' => 'identity-user',

    'initial_admin' => [
        'name' => null,
        'email' => null,
        'password' => null,
    ],
];
