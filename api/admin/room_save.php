<?php
// POST /api/admin/room_save.php   (admin only)
// Create: {"name":"...","type":"Boardroom|Training|Huddle|Desk","seats":10,"size_sqm":30,"price_per_hour":1500,"image":"images/room1.jpg","amenities":["WiFi","TV"]}
// Update: same fields plus "id". Send only "id" and "is_active": false to hide a room from the website (old bookings stay).
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/extras.php';
method('POST');
$pdo = db();
require_admin($pdo);
$b = body();
$id = (int)($b['id'] ?? 0);
$old = null;
if ($id > 0) {
    $old = q_one($pdo, 'SELECT * FROM rooms WHERE id = :id', [':id' => $id]);
    if (!$old) { err(404, 'ROOM_NOT_FOUND', 'Room not found.'); }
}

$name = trim((string)($b['name'] ?? ($old['name'] ?? '')));
$type = (string)($b['type'] ?? ($old['type'] ?? ''));
$seats = (int)($b['seats'] ?? ($old['seats'] ?? 0));
$size = (int)($b['size_sqm'] ?? ($old['size_sqm'] ?? 0));
$price = (float)($b['price_per_hour'] ?? ($old['price_per_hour'] ?? 0));
$image = trim((string)($b['image'] ?? ($old['image'] ?? '')));
$gradient = $old['gradient'] ?? 'linear-gradient(135deg,#1f2a44,#c8102e)';
$active = array_key_exists('is_active', $b) ? ($b['is_active'] ? 1 : 0) : (int)($old['is_active'] ?? 1);
$am = $b['amenities'] ?? null;
if ($am === null) { $amJson = $old['amenities'] ?? '[]'; }
else {
    if (is_string($am)) { $am = explode(',', $am); }
    $am = array_values(array_filter(array_map(fn($x) => substr(trim((string)$x), 0, 40), (array)$am), fn($x) => $x !== ''));
    $amJson = json_encode(array_slice($am, 0, 12), JSON_UNESCAPED_UNICODE);
}

if (mb_strlen($name) < 2 || mb_strlen($name) > 120) { err(422, 'INVALID_NAME', 'Room name must be 2 to 120 characters.'); }
if (!in_array($type, ['Boardroom', 'Training', 'Huddle', 'Desk'], true)) { err(422, 'INVALID_TYPE', 'Type must be Boardroom, Training, Huddle or Desk.'); }
if ($seats < 1 || $seats > 500) { err(422, 'INVALID_SEATS', 'Seats must be from 1 to 500.'); }
if ($size < 1 || $size > 5000) { err(422, 'INVALID_SIZE', 'Size must be from 1 to 5000 square meters.'); }
if ($price < 0 || $price > 1000000) { err(422, 'INVALID_PRICE', 'Enter a valid price per hour.'); }
if ($image !== '' && !preg_match('~^[A-Za-z0-9_./-]{1,255}$~', $image)) { err(422, 'INVALID_IMAGE', 'Image must be a file path like images/room1.jpg.'); }

if ($old) {
    $pdo->prepare('UPDATE rooms SET name = :n, type = :t, seats = :s, size_sqm = :z, price_per_hour = :p, image = :i, amenities = :a, is_active = :x WHERE id = :id')
        ->execute([':n' => $name, ':t' => $type, ':s' => $seats, ':z' => $size, ':p' => $price, ':i' => $image !== '' ? $image : null, ':a' => $amJson, ':x' => $active, ':id' => $id]);
    ok(['room_id' => $id], 'Room updated');
}
$pdo->prepare('INSERT INTO rooms (name, type, seats, size_sqm, price_per_hour, image, gradient, amenities, is_active) VALUES (:n, :t, :s, :z, :p, :i, :g, :a, :x)')
    ->execute([':n' => $name, ':t' => $type, ':s' => $seats, ':z' => $size, ':p' => $price, ':i' => $image !== '' ? $image : null, ':g' => $gradient, ':a' => $amJson, ':x' => $active]);
ok(['room_id' => (int)$pdo->lastInsertId()], 'Room created', 201);
