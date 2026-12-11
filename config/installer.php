<?php

return [
    'env_path' => base_path('.env'),
    'installed_path' => storage_path('installed'),
    'setup_lock_path' => storage_path('installer-setup-lock'),
    'in_progress_path' => storage_path('installer-in-progress'),
    'setup_token_path' => storage_path('installer-setup-token'),
    'setup_token_ttl' => 3600,
    // Off by default: the first visit to the site shows the setup page, which
    // asks only for the database and administrator details. Set
    // INSTALLER_REQUIRE_SETUP_TOKEN=true to also require the private token
    // from storage/installer-setup-token, so nobody else can complete setup
    // before the owner does.
    'require_setup_token' => (bool) env('INSTALLER_REQUIRE_SETUP_TOKEN', false),
    'allow_remote_db' => (bool) env('INSTALLER_ALLOW_REMOTE_DB', false),
];
