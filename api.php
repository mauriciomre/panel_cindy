<?php
require __DIR__ . '/db.php';
require __DIR__ . '/clerk.php';

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $m, int $code = 400) { out(['error' => $m], $code); }

// Recuperación de la contraseña de un administrador sin perder datos. Quien tiene acceso al
// Administrador de archivos del hosting crea data/reset-password.txt con
//   línea 1: usuario (se puede omitir si hay un solo administrador activo)
//   línea 2: contraseña nueva (mínimo 8 caracteres)
// La próxima petición la aplica y borra el archivo. data/ está bloqueado por data/.htaccess,
// así que el archivo solo se puede crear con acceso al servidor.
function applyPendingReset(PDO $db): void {
    $f = __DIR__ . '/data/reset-password.txt';
    if (!is_file($f)) return;
    $raw = (string)@file_get_contents($f);
    // Primero borrar: si no se puede borrar, no se aplica (evita reaplicarlo en cada petición).
    if (!@unlink($f)) { error_log('panel_cindy: no se pudo borrar reset-password.txt, reseteo cancelado'); return; }
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $raw)), 'strlen'));
    if (!$lines) { error_log('panel_cindy: reset-password.txt vacío'); return; }
    $pass = count($lines) === 1 ? $lines[0] : $lines[1];
    if (strlen($pass) < 8) { error_log('panel_cindy: reseteo cancelado, la contraseña tiene menos de 8 caracteres'); return; }
    if (count($lines) === 1) {
        $admins = $db->query("SELECT id, usuario FROM users WHERE rol='admin' AND activo=1")->fetchAll();
        if (count($admins) !== 1) { error_log('panel_cindy: reseteo cancelado, hay que indicar el usuario (administradores activos: ' . count($admins) . ')'); return; }
        $target = $admins[0];
    } else {
        $s = $db->prepare("SELECT id, usuario FROM users WHERE usuario = ? AND rol='admin' AND activo=1");
        $s->execute([strtolower($lines[0])]);
        $target = $s->fetch();
        if (!$target) { error_log('panel_cindy: reseteo cancelado, no hay un administrador activo con ese usuario'); return; }
    }
    $db->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $target['id']]);
    $db->prepare('DELETE FROM recordados WHERE user_id = ?')->execute([$target['id']]);
    error_log('panel_cindy: contraseña reseteada por archivo para el usuario ' . $target['usuario']);
}

$db = getDB();
applyPendingReset($db);
$action = $_GET['action'] ?? '';
$in = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Defensa CSRF: un formulario de otro sitio no puede mandar este header.
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'panel') fail('Solicitud inválida', 403);
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
}

// Sesión que se mantiene en el celular. La de PHP vence a los ~24 minutos sin uso: al volver de una
// herramienta, el panel pediría el ingreso otra vez. Con esto queda abierta 60 días desde el último uso.
// Solo se activa si el ingreso viene con "recordar" (lo manda la versión para celular); la PC sigue igual.
const RECORDAR = 'panel_recordar';
const RECORDAR_SEGUNDOS = 60 * 86400;
function cookieRecordar(string $token, int $vence): void {
    setcookie(RECORDAR, $token, ['expires' => $vence, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
}
function hashRecordar(): string {
    $t = $_COOKIE[RECORDAR] ?? '';
    return is_string($t) && preg_match('/^[0-9a-f]{64}$/', $t) ? hash('sha256', $t) : '';
}
function recordar(PDO $db, int $uid, string $via): void {
    $token = bin2hex(random_bytes(32)); $vence = time() + RECORDAR_SEGUNDOS;
    $db->prepare('DELETE FROM recordados WHERE vence < ? OR hash = ?')->execute([time(), hashRecordar()]);
    $db->prepare('INSERT INTO recordados (hash, user_id, via, vence) VALUES (?,?,?,?)')->execute([hash('sha256', $token), $uid, $via, $vence]);
    cookieRecordar($token, $vence);
}
function retomarSesion(PDO $db): void {
    $h = hashRecordar(); if ($h === '') return;
    $s = $db->prepare('SELECT r.user_id, r.via FROM recordados r JOIN users u ON u.id = r.user_id AND u.activo = 1 WHERE r.hash = ? AND r.vence > ?');
    $s->execute([$h, time()]);
    $r = $s->fetch();
    if (!$r) { cookieRecordar('', 1); return; }
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$r['user_id'], 'via' => $r['via']];
    $vence = time() + RECORDAR_SEGUNDOS;
    $db->prepare('UPDATE recordados SET vence = ? WHERE hash = ?')->execute([$vence, $h]);
    cookieRecordar($_COOKIE[RECORDAR], $vence);
}
// Cierra los otros celulares de un usuario (cambio de contraseña, cuenta desactivada). El que hace el pedido sigue.
function olvidarOtros(PDO $db, int $uid): void {
    $db->prepare('DELETE FROM recordados WHERE user_id = ? AND hash <> ?')->execute([$uid, hashRecordar()]);
}

function me(PDO $db): ?array {
    if (empty($_SESSION['uid'])) retomarSesion($db);
    if (empty($_SESSION['uid'])) return null;
    $s = $db->prepare("SELECT id, usuario, nombre, rol, clerk_id IS NOT NULL AS cuenta_cindy, pass_hash <> '' AS tiene_clave FROM users WHERE id = ? AND activo = 1");
    $s->execute([$_SESSION['uid']]);
    $u = $s->fetch();
    if (!$u) return null;
    $u = ints([$u], ['id', 'cuenta_cindy', 'tiene_clave'])[0];
    $u['via'] = ($_SESSION['via'] ?? '') === 'clerk' ? 'clerk' : 'propio';
    return $u;
}
function need(PDO $db, bool $admin = false): array {
    $u = me($db);
    if (!$u) fail('Sesión vencida', 401);
    if ($admin && $u['rol'] !== 'admin') fail('Solo administradores', 403);
    return $u;
}
// PHP < 8.1 devuelve los enteros de SQLite como texto ("0" es verdadero en JS): se castean acá.
function ints(array $rows, array $cols): array {
    foreach ($rows as &$r) foreach ($cols as $c) if (array_key_exists($c, $r) && $r[$c] !== null) $r[$c] = (int)$r[$c];
    return $rows;
}
function str($v, int $max): string { return mb_substr(trim((string)$v), 0, $max); }
function cleanUrl(string $u): string {
    // Solo http(s) o rutas relativas: evita javascript: y similares.
    if (!preg_match('#^(https?://[^\s]+|/[^\s]*)$#i', $u)) fail('La dirección debe empezar con https:// o con /');
    return $u;
}
// Roles: admin > user ("Usuario") > salon. Visibilidad de las herramientas del equipo:
//   salon = todos, incluido salón · todos = usuarios y administradores · admin = solo administradores
const ROLES = ['admin', 'user', 'salon'];
function visiblesPara(string $rol): string {
    if ($rol === 'admin') return '1';
    if ($rol === 'user') return "a.visibilidad IN ('todos','salon')";
    return "a.visibilidad = 'salon'";
}
function rolValido($r): string { return in_array($r, ROLES, true) ? $r : 'salon'; }
function countAdmins(PDO $db): int { return (int)$db->query("SELECT COUNT(*) FROM users WHERE rol='admin' AND activo=1")->fetchColumn(); }

function seed(PDO $db): void {
    $cats = ['Ventas y catálogos', 'Operaciones', 'Gestión y tiendas'];
    $ids = [];
    foreach ($cats as $i => $n) { $db->prepare('INSERT INTO categorias (nombre, orden) VALUES (?,?)')->execute([$n, $i]); $ids[$i] = (int)$db->lastInsertId(); }
    $apps = [
        [0, 'Preventa', 'Catálogo de preventa con control de stock', 'https://bagsstore.com.ar/preventa/', 'shopping-bag', 'todos'],
        [0, 'Admin Preventa', 'Productos, ingresos y pedidos de preventa', 'https://bagsstore.com.ar/preventa/admin/', 'clipboard-list', 'admin'],
        [0, 'Catálogo Travel Blue', 'Catálogo mayorista Travel Blue', 'https://bagsstore.com.ar/travelblue/', 'package', 'todos'],
        [0, 'Admin Travel Blue', 'Productos, clientes y pedidos', 'https://bagsstore.com.ar/travelblue/admin/', 'clipboard-list', 'admin'],
        [1, 'Devoluciones', 'Devoluciones de mercadería a proveedores', 'https://bagsstore.com.ar/devoluciones/', 'undo-2', 'todos'],
        [1, 'Tareas (Tazkeo)', 'Asignación y seguimiento de tareas del equipo', 'https://tareas.bagsstore.com.ar', 'list-checks', 'todos'],
        [2, 'Odoo', 'ERP y CRM', 'https://odoo.bagsstore.com.ar', 'layout-grid', 'todos'],
        [2, 'Tiendanube', 'Administración de la tienda online', 'https://cindymayorista2.mitiendanube.com/admin', 'store', 'admin'],
    ];
    foreach ($apps as $i => $a) {
        $db->prepare('INSERT INTO apps (nombre, descripcion, url, icono, categoria_id, orden, visibilidad) VALUES (?,?,?,?,?,?,?)')
           ->execute([$a[1], $a[2], $a[3], $a[4], $ids[$a[0]], $i, $a[5]]);
    }
}

try {
switch ($action) {

case 'state': {
    $u = me($db);
    if (!$u) out(['user' => null, 'setup' => (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0, 'clerk_pk' => clerk_host() ? CLERK_PUBLISHABLE_KEY : '']);
    $cats = $db->query('SELECT id, nombre, orden FROM categorias ORDER BY orden, id')->fetchAll();
    $s = $db->prepare("SELECT a.id, a.nombre, a.descripcion, a.url, a.icono, a.categoria_id, a.orden AS orden_global, a.visibilidad, a.owner_id,
            COALESCE(p.favorita,0) AS favorita, COALESCE(p.oculta,0) AS oculta, p.orden, p.orden_fav
        FROM apps a LEFT JOIN prefs p ON p.app_id = a.id AND p.user_id = :u
        WHERE (a.owner_id IS NULL AND (" . visiblesPara($u['rol']) . ")) OR a.owner_id = :u");
    $s->execute([':u' => $u['id']]);
    out(['user' => $u, 'clerk_pk' => clerk_host() ? CLERK_PUBLISHABLE_KEY : '',
         'categorias' => ints($cats, ['id', 'orden']),
         'apps' => ints($s->fetchAll(), ['id', 'categoria_id', 'orden_global', 'owner_id', 'favorita', 'oculta', 'orden', 'orden_fav'])]);
}

case 'setup': {
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) fail('Ya está configurado', 403);
    $usuario = strtolower(str($in['usuario'] ?? '', 40)); $nombre = str($in['nombre'] ?? '', 60); $pass = (string)($in['password'] ?? '');
    if (!preg_match('/^[a-z0-9._-]{3,40}$/', $usuario)) fail('Usuario: 3 a 40 letras, números, punto o guion');
    if ($nombre === '') fail('Falta el nombre');
    if (strlen($pass) < 8) fail('La contraseña debe tener al menos 8 caracteres');
    $db->prepare("INSERT INTO users (usuario, nombre, pass_hash, rol) VALUES (?,?,?, 'admin')")->execute([$usuario, $nombre, password_hash($pass, PASSWORD_DEFAULT)]);
    $adminId = (int)$db->lastInsertId(); // antes de seed(), que inserta más filas
    seed($db);
    session_regenerate_id(true);
    $_SESSION['uid'] = $adminId;
    if (!empty($in['recordar'])) recordar($db, $adminId, 'propio');
    out(['ok' => true]);
}

case 'login': {
    // Freno simple a fuerza bruta: 8 fallos por sesión -> 60 s de espera.
    if (($_SESSION['fails'] ?? 0) >= 8 && time() - ($_SESSION['fail_t'] ?? 0) < 60) fail('Demasiados intentos. Esperá un minuto.', 429);
    $s = $db->prepare('SELECT * FROM users WHERE usuario = ? AND activo = 1');
    $s->execute([strtolower(str($in['usuario'] ?? '', 40))]);
    $r = $s->fetch();
    if (!$r || !password_verify((string)($in['password'] ?? ''), $r['pass_hash'])) {
        $_SESSION['fails'] = ($_SESSION['fails'] ?? 0) + 1; $_SESSION['fail_t'] = time();
        fail('Usuario o contraseña incorrectos', 401);
    }
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$r['id']];
    if (!empty($in['recordar'])) recordar($db, (int)$r['id'], 'propio');
    out(['ok' => true]);
}

case 'clerk_login': {
    // Entrar con la cuenta Cindy: el navegador manda el token de sesión de Clerk y acá se valida.
    // La primera vez se crea el usuario del panel con rol "salón"; un admin lo cambia en Usuarios.
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) fail('Primero hay que crear el administrador del panel', 403);
    try { $c = clerk_validar_token((string)($in['token'] ?? '')); }
    catch (RuntimeException $e) { error_log('panel_cindy: cuenta Cindy rechazada: ' . $e->getMessage()); fail('No se pudo validar la cuenta Cindy. Volvé a intentar.', 401); }
    $s = $db->prepare('SELECT id, activo FROM users WHERE clerk_id = ?'); $s->execute([$c['sub']]);
    $r = $s->fetch();
    if ($r && !(int)$r['activo']) fail('Tu cuenta está desactivada en el panel. Pedile acceso a un administrador.', 403);
    if (!$r) {
        $nombre = str(trim(($c['nombre'] ?? '') . ' ' . ($c['apellido'] ?? '')), 60);
        $base = strtolower(str($c['usuario'] ?? '', 40) ?: str($c['username'] ?? '', 40));
        if (!preg_match('/^[a-z0-9._-]{3,34}$/', $base)) $base = 'cindy-' . strtolower(substr(preg_replace('/[^a-z0-9]/i', '', $c['sub']), -8));
        if ($nombre === '') $nombre = $base;
        // Si el usuario ya existe en el panel (login propio), la cuenta Cindy se crea aparte con sufijo.
        $usuario = $base; $n = 0;
        $ex = $db->prepare('SELECT 1 FROM users WHERE usuario = ?');
        while (true) { $ex->execute([$usuario]); if (!$ex->fetch()) break; $n++; $usuario = $base . '-cindy' . ($n > 1 ? $n : ''); }
        $db->prepare("INSERT INTO users (usuario, nombre, pass_hash, rol, activo, clerk_id) VALUES (?,?,'','salon',1,?)")->execute([$usuario, $nombre, $c['sub']]);
        $r = ['id' => (int)$db->lastInsertId()];
    }
    session_regenerate_id(true);
    $_SESSION = ['uid' => (int)$r['id'], 'via' => 'clerk'];
    if (!empty($in['recordar'])) recordar($db, (int)$r['id'], 'clerk');
    out(['ok' => true]);
}

case 'logout': {
    $db->prepare('DELETE FROM recordados WHERE hash = ?')->execute([hashRecordar()]);
    if (isset($_COOKIE[RECORDAR])) cookieRecordar('', 1);
    $_SESSION = []; session_destroy(); out(['ok' => true]);
}

case 'password': {
    $u = need($db);
    if (!$u['tiene_clave']) fail('Entrás con la cuenta Cindy: la contraseña se cambia ahí, no en el panel');
    $s = $db->prepare('SELECT pass_hash FROM users WHERE id = ?'); $s->execute([$u['id']]);
    if (!password_verify((string)($in['actual'] ?? ''), $s->fetchColumn())) fail('La contraseña actual no coincide'); // no 401: el panel lo toma como sesión vencida
    if (strlen((string)($in['nueva'] ?? '')) < 8) fail('La nueva contraseña debe tener al menos 8 caracteres');
    $db->prepare('UPDATE users SET pass_hash = ? WHERE id = ?')->execute([password_hash($in['nueva'], PASSWORD_DEFAULT), $u['id']]);
    olvidarOtros($db, $u['id']);
    out(['ok' => true]);
}

case 'pref': {
    $u = need($db);
    $id = (int)($in['app_id'] ?? 0);
    $chk = $db->prepare("SELECT 1 FROM apps WHERE id = ? AND (owner_id IS NULL OR owner_id = ?)"); $chk->execute([$id, $u['id']]);
    if (!$chk->fetch()) fail('Herramienta inexistente', 404);
    $db->prepare('INSERT OR IGNORE INTO prefs (user_id, app_id) VALUES (?,?)')->execute([$u['id'], $id]);
    foreach (['favorita', 'oculta'] as $k) {
        if (isset($in[$k])) $db->prepare("UPDATE prefs SET $k = ? WHERE user_id = ? AND app_id = ?")->execute([$in[$k] ? 1 : 0, $u['id'], $id]);
    }
    out(['ok' => true]);
}

case 'reorder': {
    $u = need($db);
    $col = ($in['scope'] ?? '') === 'fav' ? 'orden_fav' : 'orden';
    $ids = array_map('intval', $in['ids'] ?? []);
    $db->beginTransaction();
    foreach ($ids as $i => $id) {
        $db->prepare('INSERT OR IGNORE INTO prefs (user_id, app_id) VALUES (?,?)')->execute([$u['id'], $id]);
        $db->prepare("UPDATE prefs SET $col = ? WHERE user_id = ? AND app_id = ?")->execute([$i, $u['id'], $id]);
    }
    $db->commit();
    out(['ok' => true]);
}

case 'reset_prefs': {
    $u = need($db);
    $db->prepare('DELETE FROM prefs WHERE user_id = ?')->execute([$u['id']]);
    out(['ok' => true]);
}

case 'app_save': {
    $u = need($db);
    $id = (int)($in['id'] ?? 0);
    $personal = !empty($in['personal']);
    if (!$personal && $u['rol'] !== 'admin') fail('Solo administradores', 403);
    $nombre = str($in['nombre'] ?? '', 60);
    if ($nombre === '') fail('Falta el nombre');
    $url = cleanUrl(str($in['url'] ?? '', 500));
    $desc = str($in['descripcion'] ?? '', 140);
    $icono = preg_match('/^[a-z0-9-]{1,30}$/', $in['icono'] ?? '') ? $in['icono'] : 'link';
    $cat = !empty($in['categoria_id']) ? (int)$in['categoria_id'] : null;
    $vis = in_array($in['visibilidad'] ?? '', ['salon', 'todos', 'admin'], true) ? $in['visibilidad'] : 'todos';
    if ($id) {
        $s = $db->prepare('SELECT owner_id FROM apps WHERE id = ?'); $s->execute([$id]);
        $row = $s->fetch();
        if (!$row) fail('No existe', 404);
        if ($row['owner_id'] !== null && (int)$row['owner_id'] !== $u['id']) fail('No es tuya', 403);
        if ($row['owner_id'] === null && $u['rol'] !== 'admin') fail('Solo administradores', 403);
        $db->prepare('UPDATE apps SET nombre=?, descripcion=?, url=?, icono=?, categoria_id=?, visibilidad=? WHERE id=?')
           ->execute([$nombre, $desc, $url, $icono, $cat, $row['owner_id'] === null ? $vis : 'todos', $id]);
    } else {
        $max = (int)$db->query('SELECT COALESCE(MAX(orden),0)+1 FROM apps')->fetchColumn();
        $db->prepare('INSERT INTO apps (nombre, descripcion, url, icono, categoria_id, orden, visibilidad, owner_id) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$nombre, $desc, $url, $icono, $cat, $max, $personal ? 'todos' : $vis, $personal ? $u['id'] : null]);
        $id = (int)$db->lastInsertId();
    }
    out(['ok' => true, 'id' => $id]);
}

// Interruptor de salón en Personalizar: cambia solo quién la ve, sin abrir el formulario.
case 'app_salon': {
    $u = need($db);
    if ($u['rol'] !== 'admin') fail('Solo administradores', 403);
    $s = $db->prepare('UPDATE apps SET visibilidad = ? WHERE id = ? AND owner_id IS NULL');
    $s->execute([!empty($in['salon']) ? 'salon' : 'todos', (int)($in['id'] ?? 0)]);
    if (!$s->rowCount()) fail('No existe', 404);
    out(['ok' => true]);
}

case 'app_delete': {
    $u = need($db);
    $id = (int)($in['id'] ?? 0);
    $s = $db->prepare('SELECT owner_id FROM apps WHERE id = ?'); $s->execute([$id]);
    $row = $s->fetch();
    if (!$row) fail('No existe', 404);
    if ($row['owner_id'] === null ? $u['rol'] !== 'admin' : (int)$row['owner_id'] !== $u['id']) fail('Sin permiso', 403);
    $db->prepare('DELETE FROM apps WHERE id = ?')->execute([$id]);
    out(['ok' => true]);
}

case 'cat_save': {
    need($db, true);
    $id = (int)($in['id'] ?? 0); $n = str($in['nombre'] ?? '', 50);
    if ($n === '') fail('Falta el nombre');
    if ($id) $db->prepare('UPDATE categorias SET nombre = ? WHERE id = ?')->execute([$n, $id]);
    else $db->prepare('INSERT INTO categorias (nombre, orden) VALUES (?, (SELECT COALESCE(MAX(orden),0)+1 FROM categorias))')->execute([$n]);
    out(['ok' => true]);
}

case 'cat_delete': {
    need($db, true);
    $db->prepare('DELETE FROM categorias WHERE id = ?')->execute([(int)($in['id'] ?? 0)]);
    out(['ok' => true]);
}

case 'cat_reorder': {
    need($db, true);
    foreach (array_map('intval', $in['ids'] ?? []) as $i => $id) $db->prepare('UPDATE categorias SET orden = ? WHERE id = ?')->execute([$i, $id]);
    out(['ok' => true]);
}

case 'users': {
    need($db, true);
    out(['users' => ints($db->query("SELECT id, usuario, nombre, rol, activo, clerk_id IS NOT NULL AS cuenta_cindy, pass_hash <> '' AS tiene_clave FROM users ORDER BY nombre")->fetchAll(), ['id', 'activo', 'cuenta_cindy', 'tiene_clave'])]);
}

case 'user_save': {
    $me = need($db, true);
    $id = (int)($in['id'] ?? 0);
    $nombre = str($in['nombre'] ?? '', 60); $rol = rolValido($in['rol'] ?? '');
    $activo = isset($in['activo']) && !$in['activo'] ? 0 : 1;
    $pass = (string)($in['password'] ?? '');
    if ($nombre === '') fail('Falta el nombre');
    if ($pass !== '' && strlen($pass) < 8) fail('La contraseña debe tener al menos 8 caracteres');
    if ($id) {
        if ($id === $me['id'] && ($rol !== 'admin' || !$activo)) fail('No podés quitarte tu propio acceso de administrador');
        // Chequeo ANTES de escribir: si este usuario es admin activo y lo degradan o desactivan, tiene que quedar otro.
        $prev = $db->prepare("SELECT rol, activo FROM users WHERE id = ?"); $prev->execute([$id]);
        $p = $prev->fetch();
        if (!$p) fail('No existe', 404);
        if ($p['rol'] === 'admin' && $p['activo'] && ($rol !== 'admin' || !$activo) && countAdmins($db) < 2) fail('Tiene que quedar al menos un administrador');
        $db->prepare('UPDATE users SET nombre=?, rol=?, activo=? WHERE id=?')->execute([$nombre, $rol, $activo, $id]);
        if ($pass !== '') $db->prepare('UPDATE users SET pass_hash=? WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
        if ($pass !== '' || !$activo) olvidarOtros($db, $id);
    } else {
        $usuario = strtolower(str($in['usuario'] ?? '', 40));
        if (!preg_match('/^[a-z0-9._-]{3,40}$/', $usuario)) fail('Usuario: 3 a 40 letras, números, punto o guion');
        if ($pass === '') fail('Falta la contraseña');
        try { $db->prepare('INSERT INTO users (usuario, nombre, pass_hash, rol, activo) VALUES (?,?,?,?,?)')->execute([$usuario, $nombre, password_hash($pass, PASSWORD_DEFAULT), $rol, $activo]); }
        catch (PDOException $e) { fail('Ese usuario ya existe'); }
    }
    out(['ok' => true]);
}

case 'user_delete': {
    $me = need($db, true);
    $id = (int)($in['id'] ?? 0);
    if ($id === $me['id']) fail('No podés borrarte a vos mismo');
    $t = $db->prepare("SELECT rol, activo FROM users WHERE id = ?"); $t->execute([$id]);
    $row = $t->fetch();
    if (!$row) fail('No existe', 404);
    if ($row['rol'] === 'admin' && $row['activo'] && countAdmins($db) < 2) fail('Tiene que quedar al menos un administrador');
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
    out(['ok' => true]);
}

default: fail('Acción desconocida', 404);
}
} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('panel_cindy: ' . $e->getMessage());
    fail('Error de base de datos', 500);
}
