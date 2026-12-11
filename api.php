<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require __DIR__ . '/config.php';

const UBICACIONES = ['Sanitarios edificio A', 'Sanitarios edificio B', 'Bebederos', 'Jardín', 'Cisterna', 'Otra'];
const PRIORIDADES = ['Alta', 'Media', 'Baja'];
const ESTADOS = ['Pendiente', 'En atención', 'Resuelta'];
const TEMAS = ['auto', 'light', 'dark'];
const MAX_FOTO = 4 * 1024 * 1024;
const SESION_SEG = 12 * 3600;
const ROLES = ['adm', 'dir', 'tec', 'usr'];     // administrador, director, técnico, alumno (también docentes)
const ORIGENES = ['Pipa', 'Ayuntamiento', 'Otro'];
const CATEGORIAS_USO = ['Sanitarios', 'Bebederos', 'Riego de jardín', 'Limpieza', 'Laboratorios y talleres', 'Otros'];

class ApiError extends Exception {
    public int $code2;
    public function __construct(int $code, string $msg) { parent::__construct($msg); $this->code2 = $code; }
}

function salida(int $code, array $data) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function ahora(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function folio(int $n): string { return sprintf('FUG-%04d', $n); }

function exige(array $u, array $roles): void {
    if (!in_array($u['rol'], $roles, true)) throw new ApiError(403, 'No tienes permiso para esta acción.');
}
// RF-20 · Bitácora: fecha, usuario y acción de las operaciones importantes
function bit(PDO $db, ?array $u, string $accion, string $detalle = ''): void {
    $db->prepare('INSERT INTO bitacora (fecha, usuario_id, usuario_nombre, accion, detalle) VALUES (?,?,?,?,?)')
       ->execute([ahora(), $u['id'] ?? null, $u['nombre'] ?? '', mb_substr($accion, 0, 80), mb_substr($detalle, 0, 255)]);
}
function fecha_ok($v): string {
    $f = (string)$v;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $f, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))
        throw new ApiError(400, 'La fecha no es válida.');
    return $f;
}
function dinero($v, string $nombre): string {
    $t = str_replace(',', '.', trim((string)$v));
    if ($t === '') return '0.00';
    if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $t)) throw new ApiError(400, "$nombre no es válido.");
    return number_format((float)$t, 2, '.', '');
}
function nombre_ok($v): string {
    $nom = trim((string)preg_replace('/\s+/u', ' ', (string)$v));
    if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} _.\-]{1,58}[\p{L}\p{N}]$/u', $nom))
        throw new ApiError(400, 'El nombre debe tener de 3 a 60 caracteres (letras, números, espacios, punto, guion o guion bajo).');
    return $nom;
}
function clave_ok($v): string {
    $pw = (string)$v;
    if (strlen($pw) < 6 || strlen($pw) > 200) throw new ApiError(400, 'La contraseña debe tener al menos 6 caracteres.');
    return $pw;
}
// Pedido del proyecto: no se permite repetir contraseña entre usuarios.
function clave_en_uso(PDO $db, string $pw, int $excepto = 0): bool {
    foreach ($db->query('SELECT id, clave_hash FROM usuarios') as $r)
        if ((int)$r['id'] !== $excepto && password_verify($pw, $r['clave_hash'])) return true;
    return false;
}
function guardar_avatar(array $foto, int $id): string {
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    foreach (glob($dir . '/perfil_' . $id . '.*') ?: [] as $viejo) @unlink($viejo);
    $nombre = sprintf('perfil_%d.%s', $id, $foto[0]);
    file_put_contents($dir . '/' . $nombre, $foto[1]);
    return $nombre;
}
function texto($v, string $nombre, int $max, bool $obligatorio = false): string {
    $t = trim((string)$v);
    if ($obligatorio && $t === '') throw new ApiError(400, "Escribe $nombre.");
    if (mb_strlen($t) > $max) throw new ApiError(400, "$nombre es demasiado largo (máximo $max caracteres).");
    return $t;
}

function entero($v, string $nombre, int $min, int $max): int {
    $t = trim((string)$v);
    if (!preg_match('/^-?\d{1,12}$/', $t)) throw new ApiError(400, "$nombre no es válido.");
    $n = (int)$t;
    if ($n < $min || $n > $max) throw new ApiError(400, "$nombre debe estar entre $min y $max.");
    return $n;
}

function foto_decodificar(string $txt): array {
    if (!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=\s]+)$#', $txt, $m))
        throw new ApiError(400, 'La foto debe ser una imagen JPG, PNG o WEBP.');
    $datos = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
    if ($datos === false) throw new ApiError(400, 'La foto está dañada.');
    if (strlen($datos) > MAX_FOTO) throw new ApiError(413, 'La foto es demasiado grande (máximo 4 MB).');
    $ok = match ($m[1]) {
        'jpeg' => str_starts_with($datos, "\xFF\xD8\xFF"),
        'png'  => str_starts_with($datos, "\x89PNG\r\n\x1a\n"),
        'webp' => substr($datos, 0, 4) === 'RIFF' && substr($datos, 8, 4) === 'WEBP',
    };
    if (!$ok) throw new ApiError(400, 'La foto no es una imagen válida.');
    return [$m[1] === 'jpeg' ? 'jpg' : $m[1], $datos];
}

function estado(PDO $db, int $uid): array {
    $st = $db->prepare('SELECT tema, rol FROM usuarios WHERE id=?'); $st->execute([$uid]);
    $me = $st->fetch();
    $tema = (string)$me['tema']; $rol = (string)$me['rol'];
    $adm = $rol === 'adm'; $staff = $rol !== 'usr';
    $cfg = [];
    foreach ($db->query('SELECT clave, valor FROM config') as $r) $cfg[$r['clave']] = $r['valor'];
    $cis = [];
    foreach ($db->query('SELECT * FROM cisternas ORDER BY id') as $r)
        $cis[] = ['id' => (int)$r['id'], 'nombre' => $r['nombre'], 'cap' => (int)$r['capacidad'], 'nivel' => (int)$r['nivel']];
    $cons = [];
    foreach ($db->query("SELECT k.*, u.nombre AS usr FROM consumos k LEFT JOIN usuarios u ON u.id=k.usuario_id
                         WHERE k.fecha >= DATE_SUB(CURDATE(), INTERVAL 400 DAY) ORDER BY k.fecha, k.id") as $r)
        $cons[] = ['fecha' => $r['fecha'], 'cis' => (int)$r['cisterna_id'], 'ini' => (int)$r['lectura_ini'],
                   'fin' => (int)$r['lectura_fin'], 'l' => (int)$r['litros'], 'obs' => $r['observaciones'],
                   'usr' => $staff ? ($r['usr'] ?? 'Registro de ejemplo') : ''];
    // Un usuario normal (alumno) solo ve sus propios reportes de fuga.
    $donde = $rol === 'usr' ? 'WHERE f.usuario_id=' . $uid : '';
    $fugas = [];
    foreach ($db->query("SELECT f.*, COALESCE(u.nombre,'Alumno') AS usr,
        (SELECT uh.nombre FROM fugas_historial h LEFT JOIN usuarios uh ON uh.id=h.usuario_id
          WHERE h.fuga_id=f.id AND h.estado_anterior IS NOT NULL ORDER BY h.id DESC LIMIT 1) AS ult,
        (SELECT h.fecha FROM fugas_historial h
          WHERE h.fuga_id=f.id AND h.estado_anterior IS NOT NULL ORDER BY h.id DESC LIMIT 1) AS ultf
        FROM fugas f LEFT JOIN usuarios u ON u.id=f.usuario_id $donde ORDER BY f.id") as $r)
        $fugas[] = ['num' => (int)$r['id'], 'id' => folio((int)$r['id']), 'ubi' => $r['ubicacion'], 'tipo' => $r['tipo'],
                    'desc' => $r['descripcion'], 'pri' => $r['prioridad'], 'est' => $r['estado'],
                    'fecha' => $r['fecha_reporte'], 'fechaAt' => $r['fecha_atencion'], 'usr' => $r['usr'],
                    'foto' => !empty($r['foto']), 'ult' => $r['ult'], 'ultf' => $r['ultf']];
    $e = ['meta' => (int)($cfg['meta'] ?? 10), 'alumnos' => (int)($cfg['alumnos'] ?? 1200), 'tema' => $tema,
          'cis' => $cis, 'cons' => $cons, 'fugas' => $fugas,
          'fp'  => (int)$db->query("SELECT COUNT(*) FROM fugas WHERE estado<>'Resuelta'")->fetchColumn(),
          'fpa' => (int)$db->query("SELECT COUNT(*) FROM fugas WHERE estado='Pendiente' AND prioridad='Alta'")->fetchColumn()];
    // Uso de hoy por área (gráfica de pastel). Si la tabla aún no existe, la app sigue funcionando.
    $e['hoy'] = (string)$db->query('SELECT CURDATE()')->fetchColumn();
    $e['uso'] = [];
    try {
        foreach ($db->query('SELECT categoria, litros FROM uso_categorias WHERE fecha = CURDATE()') as $r)
            $e['uso'][$r['categoria']] = (int)$r['litros'];
    } catch (PDOException $x) { $e['usoFalta'] = true; }
    if ($staff) {
        $e['lec'] = [];
        foreach ($db->query("SELECT l.*, COALESCE(u.nombre,'') AS usr FROM lecturas l LEFT JOIN usuarios u ON u.id=l.usuario_id
                             ORDER BY l.id DESC LIMIT 30") as $r)
            $e['lec'][] = ['cis' => (int)$r['cisterna_id'], 'niv' => (int)$r['nivel'], 'fecha' => $r['fecha'], 'usr' => $r['usr']];
        $e['man'] = [];
        foreach ($db->query("SELECT m.*, COALESCE(u.nombre,'') AS usr FROM mantenimientos m LEFT JOIN usuarios u ON u.id=m.usuario_id
                             ORDER BY m.fecha DESC, m.id DESC LIMIT 300") as $r)
            $e['man'][] = ['id' => (int)$r['id'], 'fuga' => $r['fuga_id'] ? folio((int)$r['fuga_id']) : null, 'fecha' => $r['fecha'],
                           'act' => $r['actividad'], 'resp' => $r['responsable'], 'obs' => $r['observaciones'],
                           'costo' => (float)$r['costo'], 'usr' => $r['usr']];
    }
    if ($adm || $rol === 'dir') {
        $e['abs'] = [];
        foreach ($db->query("SELECT a.*, COALESCE(u.nombre,'') AS usr FROM abastecimientos a LEFT JOIN usuarios u ON u.id=a.usuario_id
                             WHERE a.fecha >= DATE_SUB(CURDATE(), INTERVAL 400 DAY) ORDER BY a.fecha, a.id") as $r)
            $e['abs'][] = ['id' => (int)$r['id'], 'fecha' => $r['fecha'], 'cis' => (int)$r['cisterna_id'], 'origen' => $r['origen'],
                           'l' => (int)$r['litros'], 'costo' => (float)$r['costo'], 'prov' => $r['proveedor'], 'usr' => $r['usr']];
    }
    if ($adm) {
        $e['usuarios'] = [];
        foreach ($db->query('SELECT id, usuario, nombre, rol, estado, creado, foto FROM usuarios ORDER BY id') as $r)
            $e['usuarios'][] = ['id' => (int)$r['id'], 'usuario' => $r['usuario'], 'nombre' => $r['nombre'], 'rol' => $r['rol'],
                                'activo' => (int)$r['estado'] === 1, 'pendiente' => (int)$r['estado'] === 2, 'foto' => !empty($r['foto']), 'creado' => $r['creado']];
        $e['bit'] = [];
        foreach ($db->query('SELECT * FROM bitacora ORDER BY id DESC LIMIT 150') as $r)
            $e['bit'][] = ['fecha' => $r['fecha'], 'usr' => $r['usuario_nombre'], 'accion' => $r['accion'], 'detalle' => $r['detalle']];
    }
    return $e;
}
function payload(PDO $db, array $u): array {
    return ['user' => ['id' => (int)$u['id'], 'nom' => $u['nombre'], 'usuario' => $u['usuario'], 'rol' => $u['rol'], 'foto' => !empty($u['foto'])], 'estado' => estado($db, (int)$u['id'])];
}

// ───────── sesión y cabeceras ─────────
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
ini_set('session.gc_maxlifetime', (string)SESION_SEG);
session_name('simcra');
session_set_cookie_params(['lifetime' => SESION_SEG, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
session_start();

try {
    try {
        $db = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        throw new ApiError(500, 'No se pudo conectar a MySQL. Revisa que MySQL esté encendido en XAMPP y que exista la base "simcra".');
    }

    $ruta = $_GET['r'] ?? '';
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $d = [];
    if ($post) {
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) throw new ApiError(415, 'Tipo de contenido no válido.');
        $raw = file_get_contents('php://input');
        if (strlen($raw) > 6 * 1024 * 1024) throw new ApiError(413, 'El envío es demasiado grande.');
        $d = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($d)) throw new ApiError(400, 'JSON no válido.');
    }

    if ($post && $ruta === 'login') {
        $ip = substr($_SERVER['REMOTE_ADDR'] ?? '0', 0, 45);
        $st = $db->prepare('SELECT intentos, bloqueado_hasta FROM intentos_login WHERE ip=?'); $st->execute([$ip]);
        $f = $st->fetch();
        if ($f && (int)$f['bloqueado_hasta'] > time()) throw new ApiError(429, 'Demasiados intentos fallidos. Espera un minuto.');
        $usuario = substr(trim((string)($d['usuario'] ?? '')), 0, 60);
        $clave = substr((string)($d['password'] ?? ''), 0, 200);
        $st = $db->prepare('SELECT * FROM usuarios WHERE usuario=?'); $st->execute([$usuario]);
        $u = $st->fetch();
        $ok = password_verify($clave, $u['clave_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012346');
        if (!$u || !$ok) {
            $n = ($f ? (int)$f['intentos'] : 0) + 1;
            $db->prepare('INSERT INTO intentos_login (ip, intentos, bloqueado_hasta) VALUES (?,?,?)
                          ON DUPLICATE KEY UPDATE intentos=VALUES(intentos), bloqueado_hasta=VALUES(bloqueado_hasta)')
               ->execute([$ip, $n >= 5 ? 0 : $n, $n >= 5 ? time() + 60 : 0]);
            throw new ApiError(401, 'Usuario o contraseña incorrectos.');
        }
        $db->prepare('DELETE FROM intentos_login WHERE ip=?')->execute([$ip]);
        if ((int)$u['estado'] === 2) throw new ApiError(403, 'Tu cuenta está pendiente de aprobación por un administrador.');
        if ((int)$u['estado'] !== 1) throw new ApiError(403, 'Tu cuenta está desactivada. Habla con un administrador.');
        if (password_needs_rehash($u['clave_hash'], PASSWORD_DEFAULT)) {
            $db->prepare('UPDATE usuarios SET clave_hash=? WHERE id=?')->execute([password_hash($clave, PASSWORD_DEFAULT), $u['id']]);
        }
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$u['id'];
        bit($db, $u, 'Inicio de sesión');
        salida(200, payload($db, $u));
    }
    if ($post && $ruta === 'registro') {          // registro público (pantalla de inicio de sesión)
        $ip = 'r' . substr($_SERVER['REMOTE_ADDR'] ?? '0', 0, 44);
        $st = $db->prepare('SELECT intentos, bloqueado_hasta FROM intentos_login WHERE ip=?'); $st->execute([$ip]);
        $f = $st->fetch();
        if ($f && (int)$f['bloqueado_hasta'] > time()) throw new ApiError(429, 'Demasiados registros desde este equipo. Intenta más tarde.');
        $nom = nombre_ok($d['nombre'] ?? '');
        $pw = clave_ok($d['password'] ?? '');
        $rol = $d['rol'] ?? null;
        if (!in_array($rol, ROLES, true)) throw new ApiError(400, 'Elige el tipo de usuario.');
        $st = $db->prepare('SELECT 1 FROM usuarios WHERE usuario=?'); $st->execute([$nom]);
        if ($st->fetchColumn()) throw new ApiError(409, 'Ese nombre ya está en uso. Elige otro.');
        if (clave_en_uso($db, $pw)) throw new ApiError(409, 'Esa contraseña ya está en uso. Elige otra.');
        $foto = !empty($d['foto']) ? foto_decodificar((string)$d['foto']) : null;
        // Los alumnos entran de inmediato; los demás tipos quedan pendientes hasta que un administrador los apruebe.
        $est = $rol === 'usr' ? 1 : 2;
        $db->beginTransaction();
        $db->prepare('INSERT INTO usuarios (usuario,nombre,rol,clave_hash,estado) VALUES (?,?,?,?,?)')
           ->execute([$nom, $nom, $rol, password_hash($pw, PASSWORD_DEFAULT), $est]);
        $nid = (int)$db->lastInsertId();
        if ($foto) $db->prepare('UPDATE usuarios SET foto=? WHERE id=?')->execute([guardar_avatar($foto, $nid), $nid]);
        bit($db, ['id' => $nid, 'nombre' => $nom], 'Registro de usuario', "$nom · rol $rol" . ($est === 2 ? ' · pendiente de aprobación' : ''));
        $n = ($f ? (int)$f['intentos'] : 0) + 1;
        $db->prepare('INSERT INTO intentos_login (ip, intentos, bloqueado_hasta) VALUES (?,?,?)
                      ON DUPLICATE KEY UPDATE intentos=VALUES(intentos), bloqueado_hasta=VALUES(bloqueado_hasta)')
           ->execute([$ip, $n >= 10 ? 0 : $n, $n >= 10 ? time() + 600 : 0]);
        $db->commit();
        salida(200, ['ok' => true, 'pendiente' => $est === 2]);
    }
    if ($post && $ruta === 'logout') {
        $_SESSION = [];
        session_destroy();
        salida(200, ['ok' => true]);
    }

    $uid = (int)($_SESSION['uid'] ?? 0);
    $st = $db->prepare('SELECT * FROM usuarios WHERE id=?'); $st->execute([$uid]);
    $u = $uid ? $st->fetch() : false;
    if (!$u || (int)$u['estado'] !== 1) throw new ApiError(401, 'Necesitas iniciar sesión.');

    if (!$post && $ruta === 'estado') salida(200, payload($db, $u));

    if (!$post && $ruta === 'foto') {
        $st = $db->prepare('SELECT foto FROM fugas WHERE id=?' . ($u['rol'] === 'usr' ? ' AND usuario_id=' . (int)$u['id'] : '')); $st->execute([(int)($_GET['id'] ?? 0)]);
        $foto = $st->fetchColumn();
        if (!$foto || !preg_match('/^fuga_\d+\.(jpg|png|webp)$/', $foto) || !is_file(__DIR__ . '/uploads/' . $foto))
            throw new ApiError(404, 'Sin foto.');
        $tipos = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        header('Content-Type: ' . $tipos[pathinfo($foto, PATHINFO_EXTENSION)]);
        header('Cache-Control: private, max-age=3600');
        readfile(__DIR__ . '/uploads/' . $foto);
        exit;
    }

    // ───────── Consumo y niveles (administrador y técnico) ─────────
    if (!$post && $ruta === 'avatar') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id !== $uid && $u['rol'] !== 'adm') throw new ApiError(403, 'No tienes permiso para ver esta foto.');
        $st = $db->prepare('SELECT foto FROM usuarios WHERE id=?'); $st->execute([$id]);
        $foto = $st->fetchColumn();
        if (!$foto || !preg_match('/^perfil_\d+\.(jpg|png|webp)$/', $foto) || !is_file(__DIR__ . '/uploads/' . $foto))
            throw new ApiError(404, 'Sin foto.');
        $tipos = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        header('Content-Type: ' . $tipos[pathinfo($foto, PATHINFO_EXTENSION)]);
        header('Cache-Control: private, max-age=3600');
        readfile(__DIR__ . '/uploads/' . $foto);
        exit;
    }
    if ($post && $ruta === 'foto_perfil') {
        if (empty($d['foto'])) throw new ApiError(400, 'Elige una foto.');
        $foto = foto_decodificar((string)$d['foto']);
        $db->prepare('UPDATE usuarios SET foto=? WHERE id=?')->execute([guardar_avatar($foto, $uid), $uid]);
        bit($db, $u, 'Cambio de foto de perfil');
        salida(200, payload($db, array_merge($u, ['foto' => 'x'])));
    }

    if ($post && $ruta === 'consumo') {
        exige($u, ['adm', 'tec']);
        $fecha = fecha_ok($d['fecha'] ?? '');
        $cis = entero($d['cis'] ?? null, 'La cisterna', 1, 1000000000);
        $ini = entero($d['ini'] ?? null, 'La lectura inicial', 0, 1000000000);
        $fin = entero($d['fin'] ?? null, 'La lectura final', 0, 1000000000);
        if ($fin < $ini) throw new ApiError(400, 'La lectura final no puede ser menor que la inicial.');
        $niv = $d['niv'] ?? null;
        $niv = ($niv === null || $niv === '') ? null : entero($niv, 'El nivel', 0, 100);
        $obs = texto($d['obs'] ?? '', 'Las observaciones', 200);
        $st = $db->prepare('SELECT 1 FROM cisternas WHERE id=?'); $st->execute([$cis]);
        if (!$st->fetchColumn()) throw new ApiError(400, 'La cisterna no existe.');
        $db->beginTransaction();
        $db->prepare('INSERT INTO consumos (fecha,cisterna_id,lectura_ini,lectura_fin,litros,observaciones,usuario_id) VALUES (?,?,?,?,?,?,?)')
           ->execute([$fecha, $cis, $ini, $fin, $fin - $ini, $obs, $u['id']]);
        if ($niv !== null) {
            $db->prepare('UPDATE cisternas SET nivel=? WHERE id=?')->execute([$niv, $cis]);
            $db->prepare('INSERT INTO lecturas (cisterna_id,nivel,fecha,usuario_id) VALUES (?,?,?,?)')->execute([$cis, $niv, ahora(), $u['id']]);
        }
        bit($db, $u, 'Registro de consumo', ($fin - $ini) . " L · $fecha · cisterna $cis");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    if ($post && $ruta === 'uso_hoy') {          // modificar el uso de agua de hoy (por área)
        exige($u, ['adm', 'tec']);
        $lit = $d['uso'] ?? null;
        if (!is_array($lit)) throw new ApiError(400, 'Faltan los litros por área.');
        $vals = [];
        foreach (CATEGORIAS_USO as $c) $vals[$c] = entero($lit[$c] ?? 0, "Los litros de $c", 0, 10000000);
        $total = array_sum($vals);
        $cis = (int)$db->query('SELECT MIN(id) FROM cisternas')->fetchColumn();
        if (!$cis) throw new ApiError(400, 'Primero registra una cisterna.');
        try { $db->query('SELECT 1 FROM uso_categorias LIMIT 1'); }
        catch (PDOException $x) { throw new ApiError(500, 'Falta la tabla uso_categorias. Importa sql/migracion.sql en phpMyAdmin.'); }
        $db->beginTransaction();
        $hoy = (string)$db->query('SELECT CURDATE()')->fetchColumn();
        $up = $db->prepare('INSERT INTO uso_categorias (fecha,categoria,litros,usuario_id) VALUES (?,?,?,?)
                            ON DUPLICATE KEY UPDATE litros=VALUES(litros), usuario_id=VALUES(usuario_id)');
        foreach ($vals as $c => $l) $up->execute([$hoy, $c, $l, $u['id']]);
        // El consumo de hoy pasa a ser la suma de las áreas (así cambian el inicio y los reportes).
        $db->prepare('DELETE FROM consumos WHERE fecha = ?')->execute([$hoy]);
        $db->prepare('INSERT INTO consumos (fecha,cisterna_id,lectura_ini,lectura_fin,litros,observaciones,usuario_id) VALUES (?,?,?,?,?,?,?)')
           ->execute([$hoy, $cis, 0, $total, $total, 'Uso de hoy (modificado)', $u['id']]);
        bit($db, $u, 'Uso de hoy', "$total L repartidos por área");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    if ($post && $ruta === 'nivel') {            // RF-04 · lectura de nivel de una cisterna
        exige($u, ['adm', 'tec']);
        $cis = entero($d['cis'] ?? null, 'La cisterna', 1, 1000000000);
        $niv = entero($d['niv'] ?? null, 'El nivel', 0, 100);
        $st = $db->prepare('SELECT nombre FROM cisternas WHERE id=?'); $st->execute([$cis]);
        $nombre = $st->fetchColumn();
        if ($nombre === false) throw new ApiError(400, 'La cisterna no existe.');
        $db->beginTransaction();
        $db->prepare('UPDATE cisternas SET nivel=? WHERE id=?')->execute([$niv, $cis]);
        $db->prepare('INSERT INTO lecturas (cisterna_id,nivel,fecha,usuario_id) VALUES (?,?,?,?)')->execute([$cis, $niv, ahora(), $u['id']]);
        bit($db, $u, 'Lectura de nivel', "$nombre: $niv%");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    if ($post && $ruta === 'cisterna') {         // RF-03 · alta de cisternas
        exige($u, ['adm']);
        $nombre = texto($d['nombre'] ?? '', 'El nombre de la cisterna', 60, true);
        $cap = entero($d['cap'] ?? null, 'La capacidad', 1, 100000000);
        $niv = entero($d['niv'] ?? 0, 'El nivel', 0, 100);
        $db->beginTransaction();
        $db->prepare('INSERT INTO cisternas (nombre,capacidad,nivel) VALUES (?,?,?)')->execute([$nombre, $cap, $niv]);
        $cid = (int)$db->lastInsertId();
        $db->prepare('INSERT INTO lecturas (cisterna_id,nivel,fecha,usuario_id) VALUES (?,?,?,?)')->execute([$cid, $niv, ahora(), $u['id']]);
        bit($db, $u, 'Alta de cisterna', "$nombre · $cap L");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    // ───────── Abastecimiento y costos (administrador) ─────────
    if ($post && $ruta === 'abastecimiento') {   // RF-07 y RF-08
        exige($u, ['adm']);
        $fecha = fecha_ok($d['fecha'] ?? '');
        $cis = entero($d['cis'] ?? null, 'La cisterna', 1, 1000000000);
        $origen = $d['origen'] ?? null;
        if (!in_array($origen, ORIGENES, true)) throw new ApiError(400, 'El origen del agua no es válido.');
        $lit = entero($d['litros'] ?? null, 'Los litros', 1, 1000000000);
        $costo = dinero($d['costo'] ?? '', 'El costo');
        $prov = texto($d['prov'] ?? '', 'El proveedor', 80);
        $niv = $d['niv'] ?? null;
        $niv = ($niv === null || $niv === '') ? null : entero($niv, 'El nivel', 0, 100);
        $st = $db->prepare('SELECT 1 FROM cisternas WHERE id=?'); $st->execute([$cis]);
        if (!$st->fetchColumn()) throw new ApiError(400, 'La cisterna no existe.');
        $db->beginTransaction();
        $db->prepare('INSERT INTO abastecimientos (fecha,cisterna_id,origen,litros,costo,proveedor,usuario_id) VALUES (?,?,?,?,?,?,?)')
           ->execute([$fecha, $cis, $origen, $lit, $costo, $prov, $u['id']]);
        if ($niv !== null) {
            $db->prepare('UPDATE cisternas SET nivel=? WHERE id=?')->execute([$niv, $cis]);
            $db->prepare('INSERT INTO lecturas (cisterna_id,nivel,fecha,usuario_id) VALUES (?,?,?,?)')->execute([$cis, $niv, ahora(), $u['id']]);
        }
        bit($db, $u, 'Registro de abastecimiento', "$origen · $lit L · \$$costo · $fecha");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    // ───────── Mantenimiento (administrador y técnico) ─────────
    if ($post && $ruta === 'mantenimiento') {    // RF-19
        exige($u, ['adm', 'tec']);
        $fecha = fecha_ok($d['fecha'] ?? '');
        $act = texto($d['act'] ?? '', 'La actividad realizada', 120, true);
        $resp = texto($d['resp'] ?? '', 'El responsable', 80) ?: $u['nombre'];
        $obs = texto($d['obs'] ?? '', 'Las observaciones', 200);
        $costo = dinero($d['costo'] ?? '', 'El costo');
        $fid = null;
        if (!empty($d['fuga'])) {
            if (!preg_match('/^FUG-(\d+)$/', (string)$d['fuga'], $m)) throw new ApiError(400, 'La fuga no es válida.');
            $st = $db->prepare('SELECT 1 FROM fugas WHERE id=?'); $st->execute([(int)$m[1]]);
            if (!$st->fetchColumn()) throw new ApiError(400, 'La fuga no existe.');
            $fid = (int)$m[1];
        }
        $db->beginTransaction();
        $db->prepare('INSERT INTO mantenimientos (fuga_id,fecha,actividad,responsable,observaciones,costo,usuario_id) VALUES (?,?,?,?,?,?,?)')
           ->execute([$fid, $fecha, $act, $resp, $obs, $costo, $u['id']]);
        bit($db, $u, 'Acción de mantenimiento', $act . ($fid ? ' · ' . folio($fid) : ''));
        $db->commit();
        salida(200, ['estado' => estado($db, $uid)]);
    }

    // ───────── Fugas ─────────
    if ($post && $ruta === 'fuga') {             // cualquier usuario puede reportar
        $tipo = trim((string)($d['nom'] ?? ''));
        if ($tipo === '' || mb_strlen($tipo) > 80) throw new ApiError(400, 'Escribe el nombre de la falla (máximo 80 caracteres).');
        $ubi = $d['ubi'] ?? null; $pri = $d['pri'] ?? null;
        if (!in_array($ubi, UBICACIONES, true)) throw new ApiError(400, 'La ubicación no es válida.');
        if (!in_array($pri, PRIORIDADES, true)) throw new ApiError(400, 'La prioridad no es válida.');
        $desc = trim((string)($d['desc'] ?? ''));
        if (mb_strlen($desc) > 300) throw new ApiError(400, 'La descripción es demasiado larga (máximo 300 caracteres).');
        $foto = !empty($d['foto']) ? foto_decodificar((string)$d['foto']) : null;
        $t = ahora();
        $db->beginTransaction();
        $db->prepare("INSERT INTO fugas (ubicacion,tipo,descripcion,prioridad,estado,usuario_id,fecha_reporte) VALUES (?,?,?,?,'Pendiente',?,?)")
           ->execute([$ubi, $tipo, $desc, $pri, $u['id'], $t]);
        $fid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO fugas_historial (fuga_id,estado_anterior,estado_nuevo,usuario_id,fecha) VALUES (?,NULL,'Pendiente',?,?)")
           ->execute([$fid, $u['id'], $t]);
        if ($foto) {
            $nombre = sprintf('fuga_%04d.%s', $fid, $foto[0]);
            if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0755, true);
            file_put_contents(__DIR__ . '/uploads/' . $nombre, $foto[1]);
            $db->prepare('UPDATE fugas SET foto=? WHERE id=?')->execute([$nombre, $fid]);
        }
        bit($db, $u, 'Reporte de fuga', folio($fid) . " · $tipo · $ubi");
        $db->commit();
        salida(200, ['estado' => estado($db, $uid), 'id' => folio($fid)]);
    }

    if ($post && $ruta === 'fuga_estado') {      // solo administrador y técnico
        exige($u, ['adm', 'tec']);
        $nuevo = $d['est'] ?? null;
        if (!preg_match('/^FUG-(\d+)$/', (string)($d['id'] ?? ''), $m) || !in_array($nuevo, ESTADOS, true))
            throw new ApiError(400, 'Solicitud no válida.');
        $fid = (int)$m[1];
        $st = $db->prepare('SELECT estado FROM fugas WHERE id=?'); $st->execute([$fid]);
        $actual = $st->fetchColumn();
        if ($actual === false) throw new ApiError(404, 'La fuga no existe.');
        if ($actual !== $nuevo) {
            $t = ahora();
            $db->beginTransaction();
            $db->prepare('UPDATE fugas SET estado=?, fecha_atencion=? WHERE id=?')->execute([$nuevo, $nuevo === 'Resuelta' ? $t : null, $fid]);
            $db->prepare('INSERT INTO fugas_historial (fuga_id,estado_anterior,estado_nuevo,usuario_id,fecha) VALUES (?,?,?,?,?)')
               ->execute([$fid, $actual, $nuevo, $u['id'], $t]);
            bit($db, $u, 'Cambio de estado de fuga', folio($fid) . ": $actual → $nuevo");
            $db->commit();
        }
        salida(200, ['estado' => estado($db, $uid)]);
    }

    // ───────── Usuarios y roles (solo administrador) ─────────
    if ($post && $ruta === 'usuario_crear') {    // HU-01 · registrar usuarios
        exige($u, ['adm']);
        $nom = nombre_ok($d['nombre'] ?? '');
        $pw = clave_ok($d['password'] ?? '');
        $rol = $d['rol'] ?? null;
        if (!in_array($rol, ROLES, true)) throw new ApiError(400, 'Elige un rol: administrador, director, técnico o alumno.');
        $st = $db->prepare('SELECT 1 FROM usuarios WHERE usuario=?'); $st->execute([$nom]);
        if ($st->fetchColumn()) throw new ApiError(409, 'Ya existe un usuario con ese nombre.');
        if (clave_en_uso($db, $pw)) throw new ApiError(409, 'Esa contraseña ya está en uso. Elige otra.');
        $db->prepare('INSERT INTO usuarios (usuario,nombre,rol,clave_hash) VALUES (?,?,?,?)')
           ->execute([$nom, $nom, $rol, password_hash($pw, PASSWORD_DEFAULT)]);
        bit($db, $u, 'Alta de usuario', "$nom · rol $rol");
        salida(200, ['estado' => estado($db, $uid)]);
    }

    if ($post && $ruta === 'usuario_estado') {   // activar / desactivar
        exige($u, ['adm']);
        $id = entero($d['id'] ?? null, 'El usuario', 1, 1000000000);
        $activo = !empty($d['activo']) ? 1 : 0;
        if ($id === $uid) throw new ApiError(400, 'No puedes desactivar tu propia cuenta.');
        $st = $db->prepare('SELECT usuario, rol FROM usuarios WHERE id=?'); $st->execute([$id]);
        $t = $st->fetch();
        if (!$t) throw new ApiError(404, 'El usuario no existe.');
        $db->prepare('UPDATE usuarios SET estado=? WHERE id=?')->execute([$activo, $id]);
        bit($db, $u, $activo ? 'Usuario activado o aprobado' : 'Usuario desactivado', $t['usuario']);
        salida(200, ['estado' => estado($db, $uid)]);
    }

    if ($post && $ruta === 'usuario_clave') {    // restablecer contraseña
        exige($u, ['adm']);
        $id = entero($d['id'] ?? null, 'El usuario', 1, 1000000000);
        $pw = clave_ok($d['password'] ?? '');
        $st = $db->prepare('SELECT usuario FROM usuarios WHERE id=?'); $st->execute([$id]);
        $nom = $st->fetchColumn();
        if ($nom === false) throw new ApiError(404, 'El usuario no existe.');
        if (clave_en_uso($db, $pw, $id)) throw new ApiError(409, 'Esa contraseña ya está en uso. Elige otra.');
        $db->prepare('UPDATE usuarios SET clave_hash=? WHERE id=?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]);
        bit($db, $u, 'Cambio de contraseña', $nom);
        salida(200, ['estado' => estado($db, $uid)]);
    }

    // ───────── Ajustes ─────────
    if ($post && $ruta === 'ajustes') {
        $tema = $d['tema'] ?? null; $meta = $d['meta'] ?? null; $alu = $d['alumnos'] ?? null;
        if ($tema !== null && !in_array($tema, TEMAS, true)) throw new ApiError(400, 'El tema no es válido.');
        if ($meta !== null || $alu !== null) exige($u, ['adm']);   // meta y población: solo administrador
        if ($meta !== null) $meta = entero($meta, 'La meta', 0, 90);
        if ($alu !== null) $alu = entero($alu, 'El número de alumnos', 1, 100000);
        if ($tema !== null) $db->prepare('UPDATE usuarios SET tema=? WHERE id=?')->execute([$tema, $uid]);
        if ($meta !== null) {
            $db->prepare("UPDATE config SET valor=? WHERE clave='meta'")->execute([(string)$meta]);
            bit($db, $u, 'Meta de reducción', "$meta%");
        }
        if ($alu !== null) {
            $db->prepare("INSERT INTO config (clave,valor) VALUES ('alumnos',?) ON DUPLICATE KEY UPDATE valor=VALUES(valor)")->execute([(string)$alu]);
            bit($db, $u, 'Población escolar', "$alu alumnos");
        }
        salida(200, ['estado' => estado($db, $uid)]);
    }

    throw new ApiError(404, 'No encontrado.');
} catch (ApiError $e) {
    salida($e->code2, ['error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Agua-cero: ' . $e->getMessage());
    salida(500, ['error' => 'Error interno del servidor.']);
}
