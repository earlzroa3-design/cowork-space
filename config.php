<?php
// Edit these values if your MySQL login is different (XAMPP default: user root, no password).
return [
    'db_host'          => '127.0.0.1',
    'db_name'          => 'coworkspace',
    'db_user'          => 'root',
    'db_pass'          => '',
    'jwt_secret'       => 'CHANGE-THIS-TO-A-LONG-RANDOM-TEXT',
    'timezone'         => 'Asia/Manila',
    'token_hours'      => 12,
    // Paste your Google OAuth Client ID here (looks like 123456-abc.apps.googleusercontent.com).
    // This is the ONLY place it goes. Steps: see GOOGLE-SETUP.md
    'google_client_id' => '395568176732-49n2tgdpjco2oi03j2veg9ilud80t5a1.apps.googleusercontent.com',
];
