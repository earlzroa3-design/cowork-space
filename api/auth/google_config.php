<?php
// GET /api/auth/google_config.php
// Tells the web page whether "Continue with Google" is switched on and which client ID to use.
// The client ID is public (Google shows it in the browser anyway), so it is safe to return.
// The only place you ever paste it is config.php.
require __DIR__ . '/../includes/bootstrap.php';
method('GET');
$id = trim((string)cfg('google_client_id'));
ok(['enabled' => $id !== '', 'client_id' => $id]);
