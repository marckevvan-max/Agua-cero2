<?php
// Uso (desde la carpeta del proyecto):  C:\xampp\php\php.exe cambiar_clave.php Evann NuevaClave123
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/config.php';
[$_, $usuario, $clave] = $argv + [null, null, null];
if (!$usuario || !$clave || strlen($clave) < 6) exit("Uso: php cambiar_clave.php USUARIO NUEVA_CLAVE (mínimo 6 caracteres)\n");
$db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS);
$st = $db->prepare('UPDATE usuarios SET clave_hash=? WHERE usuario=?');
$st->execute([password_hash($clave, PASSWORD_DEFAULT), $usuario]);
echo $st->rowCount() ? "Contraseña actualizada.\n" : "No existe el usuario (o la contraseña ya era esa).\n";
