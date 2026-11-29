<?php
// POST /api/admin/upload_image.php    multipart/form-data, field name: image      (admin only)
// Accepts JPG, PNG or WEBP up to 3 MB, checks that it is really an image, saves it as images/uploads/room_<random>.<ext>
// and returns {"path":"images/uploads/room_xxxx.jpg"} - send that path as "image" to admin/room_save.php.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/policy.php';
method('POST');
$pdo = db();
$admin = require_admin($pdo);

if (empty($_FILES['image']) || !is_array($_FILES['image'])) { err(422, 'NO_FILE', 'Choose a picture to upload.'); }
$f = $_FILES['image'];
if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE) { err(413, 'FILE_TOO_BIG', 'The picture is too big. Maximum is 3 MB.'); }
if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) { err(422, 'UPLOAD_FAILED', 'The upload failed. Please try again.'); }
if ($f['size'] > 3 * 1024 * 1024) { err(413, 'FILE_TOO_BIG', 'The picture is too big. Maximum is 3 MB.'); }

$info = @getimagesize($f['tmp_name']);
$ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
if (!$info || !$ext) { err(422, 'INVALID_IMAGE', 'Only JPG, PNG or WEBP pictures are allowed.'); }
if ($info[0] < 200 || $info[1] < 120) { err(422, 'IMAGE_TOO_SMALL', 'The picture is too small. Use at least 200 x 120 pixels.'); }

$dir = __DIR__ . '/../../images/uploads';
if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { err(500, 'SERVER_ERROR', 'The images/uploads folder cannot be created. Create it by hand.'); }
$name = 'room_' . bin2hex(random_bytes(8)) . '.' . $ext;
if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) { err(500, 'SERVER_ERROR', 'The picture could not be saved. Check that images/uploads is writable.'); }
audit($pdo, (int)$admin['id'], 'room.image_uploaded', 'room', null, ['file' => $name, 'bytes' => (int)$f['size']]);
ok(['path' => 'images/uploads/' . $name], 'Picture uploaded', 201);
