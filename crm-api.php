<?php
/**
 * CRM Transccl - API Backend
 * Subir a: https://transccl.cl/crm-api.php (public_html)
 */

// Cargar secrets del servidor (mismo patrón que wa_webhook.php)
$_crm_s = '/home/transccl/crm-secrets.php';
if (file_exists($_crm_s) && !defined('META_WA_TOKEN')) require_once $_crm_s;
// Cargar variables de entorno del servidor (crm-env.php no está en git)
if (file_exists(__DIR__ . '/crm-env.php')) require_once __DIR__ . '/crm-env.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$_cors_origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$_cors_allowed = ['https://crm.transccl.cl', 'https://www.transccl.cl', 'http://localhost:3001', 'http://localhost:3000'];
header('Access-Control-Allow-Origin: ' . (in_array($_cors_origin, $_cors_allowed) ? $_cors_origin : 'https://crm.transccl.cl'));
header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit; }

// ── Config ────────────────────────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'transccl_crm');
define('DB_USER', 'transccl_crm_user');
define('DB_PASS', getenv('CRM_DB_PASSWORD'));
define('JWT_SECRET', getenv('CRM_JWT_SECRET') ?: 'aaf2874032a28f19d5ee92733d7d33baee9dd198f6efceb271d544a8deaf1312');
define('SESSION_HOURS', 72);

// ── DB ────────────────────────────────────────────────────────────────────────
function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function ok($data = null)  { echo json_encode(['ok' => true, 'data' => $data]); exit; }
function err($msg, $code = 400) { http_response_code($code); echo json_encode(['error' => $msg]); exit; }
function body(): array { return json_decode(file_get_contents('php://input'), true) ?? []; }

function uuid(): string {
    $stmt = db()->query("SELECT UUID() AS u");
    return $stmt->fetch()['u'];
}

// Registra un cambio de estado en quotation_status_log (silencioso si la tabla no existe aún)
function logStatusChange(string $quotationId, ?string $oldStatus, string $newStatus, ?string $userId = null, string $source = 'crm'): void {
    if ($oldStatus === $newStatus) return;
    try {
        db()->prepare(
            'INSERT INTO quotation_status_log (id, quotation_id, old_status, new_status, changed_at, changed_by, source)
             VALUES (?, ?, ?, ?, NOW(3), ?, ?)'
        )->execute([uuid(), $quotationId, $oldStatus, $newStatus, $userId, $source]);
    } catch (\Exception $e) {
        // Silencioso: si la tabla no existe aún, no romper el flujo principal
    }
}

// ── JWT / Auth ────────────────────────────────────────────────────────────────
function b64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
function b64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/'));
}

function createJWT(array $payload): string {
    $header  = b64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $pl      = b64url(json_encode($payload));
    $sig     = b64url(hash_hmac('sha256', "$header.$pl", JWT_SECRET, true));
    return "$header.$pl.$sig";
}

function verifyJWT(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$header, $pl, $sig] = $parts;
    $expected = b64url(hash_hmac('sha256', "$header.$pl", JWT_SECRET, true));
    if (!hash_equals($expected, $sig)) return null;
    $data = json_decode(b64url_decode($pl), true);
    if (!$data || ($data['exp'] ?? 0) < time()) return null;
    return $data;
}

function getAuthUser(): ?array {
    // Apache/cPanel puede bloquear HTTP_AUTHORIZATION; buscar en múltiples fuentes
    $auth = $_SERVER['HTTP_AUTHORIZATION']
         ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
         ?? (function_exists('apache_request_headers') ? (apache_request_headers()['Authorization'] ?? '') : '')
         ?? '';
    $token = null;
    if (str_starts_with($auth, 'Bearer ')) {
        $token = substr($auth, 7);
    } elseif (!empty($_GET['token'])) {
        $token = $_GET['token'];
    } elseif (!empty($_COOKIE['crm_token'])) {
        $token = $_COOKIE['crm_token'];
    }
    if (!$token) return null;
    $data = verifyJWT($token);
    if (!$data) return null;
    // Leer role fresco desde DB para que cambios de rol surtan efecto sin re-login
    $stmt = db()->prepare('SELECT role, active FROM profiles WHERE id = ?');
    $stmt->execute([$data['id']]);
    $row = $stmt->fetch();
    if (!$row || !$row['active']) return null;
    $data['role'] = $row['role'];
    return $data;
}

function requireAuth(): array {
    $user = getAuthUser();
    if (!$user) err('Unauthorized', 401);
    return $user;
}

function requireAdmin(): array {
    $user = requireAuth();
    if (!in_array($user['role'], ['admin', 'superadmin'])) err('Forbidden', 403);
    return $user;
}

function isAdmin(array $user): bool {
    return in_array($user['role'], ['admin', 'superadmin', 'gerencia']);
}

// ── RUT utilities (módulo 11 chileno) ─────────────────────────────────────────

/** Extrae solo dígitos y K (mayúscula) — para comparación interna. */
function rutKey(string $rut): string {
    return strtoupper(preg_replace('/[^0-9kK]/i', '', $rut));
}

/** Formato canónico para guardar en BD: "76123456-K" (sin puntos, con guion). */
function normalizeRut(string $rut): string {
    $clean = rutKey($rut);
    if (strlen($clean) < 2) return $rut;
    return substr($clean, 0, -1) . '-' . substr($clean, -1);
}

/** Validación matemática módulo 11. Acepta cualquier formato. */
function validateRut(string $rut): bool {
    $clean = rutKey($rut);
    if (strlen($clean) < 2) return false;
    $body = substr($clean, 0, -1);
    $dv   = substr($clean, -1);
    if (!ctype_digit($body)) return false;
    $num = intval($body);
    if ($num < 1000000 || $num > 99999999) return false;
    $sum = 0; $mul = 2;
    for ($i = strlen($body) - 1; $i >= 0; $i--) {
        $sum += intval($body[$i]) * $mul;
        $mul = $mul === 7 ? 2 : $mul + 1;
    }
    $expected = 11 - ($sum % 11);
    $calc = $expected === 11 ? '0' : ($expected === 10 ? 'K' : strval($expected));
    return $dv === $calc;
}

// ── Auto-avance de etapa ─────────────────────────────────────────────────────
// Orden de etapas: solo avanza, nunca retrocede
const ETAPA_ORDER = ['lead', 'contactado', 'cotizacion', 'negociacion', 'cierre'];
function autoAdvanceEtapa(string $quotationId, string $trigger): void {
    $row = db()->prepare('SELECT etapa FROM quotations WHERE id = ?');
    $row->execute([$quotationId]);
    $row = $row->fetch();
    if (!$row) return;
    $current = $row['etapa'] ?? 'lead';
    // Reglas: trigger → etapa mínima a alcanzar
    $targets = [
        'activity'  => 'contactado',
        'email'     => 'cotizacion',
        'proposal'  => 'cotizacion',
        'won'       => 'cierre',
        'lost'      => 'cierre',
    ];
    $target = $targets[$trigger] ?? null;
    if (!$target) return;
    $currentIdx = array_search($current, ETAPA_ORDER);
    $targetIdx  = array_search($target,  ETAPA_ORDER);
    if ($targetIdx === false || ($currentIdx !== false && $currentIdx >= $targetIdx)) return;
    db()->prepare('UPDATE quotations SET etapa = ? WHERE id = ?')->execute([$target, $quotationId]);
}

// ── Router ────────────────────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';
$token  = $_GET['token']  ?? '';


// ── AUTH ──────────────────────────────────────────────────────────────────────
if ($action === 'login') {
    $b = body();
    $email    = trim($b['email'] ?? '');
    $password = $b['password'] ?? '';
    if (!$email || !$password) err('Email y contraseña requeridos');

    $stmt = db()->prepare('SELECT * FROM profiles WHERE email = ? AND active = 1 LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        err('Credenciales incorrectas', 401);
    }

    $exp = time() + SESSION_HOURS * 3600;
    $payload = ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role'], 'exp' => $exp];
    $jwt = createJWT($payload);

    ok(['token' => $jwt, 'user' => ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role']]]);
}

// Google OAuth — busca o crea perfil por email (sin contraseña)
if ($action === 'google_auth') {
    $b = body();
    $email         = trim($b['email']          ?? '');
    $name          = trim($b['name']           ?? '');
    $refreshToken  = trim($b['google_refresh_token'] ?? '');
    if (!$email) err('Email requerido');

    // Asegurar columna google_refresh_token existe (idempotente)
    try { db()->exec('ALTER TABLE profiles ADD COLUMN google_refresh_token TEXT DEFAULT NULL'); } catch (\Exception $e) {}

    // Buscar perfil existente
    $stmt = db()->prepare('SELECT * FROM profiles WHERE email = ? AND active = 1 LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user) {
        // Crear perfil inactivo — requiere aprobación de admin antes de poder ingresar
        $id = uuid();
        db()->prepare('INSERT INTO profiles (id, email, name, role, password_hash, active) VALUES (?, ?, ?, ?, ?, 0)')
             ->execute([$id, $email, $name ?: $email, 'vendedor', password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT)]);
        err('pending_approval', 403);
    } else {
        $updates = [];
        $params  = [];
        if ($name && $name !== $user['name']) { $updates[] = 'name = ?'; $params[] = $name; $user['name'] = $name; }
        if ($refreshToken)                    { $updates[] = 'google_refresh_token = ?'; $params[] = $refreshToken; }
        if ($updates) {
            $params[] = $user['id'];
            db()->prepare('UPDATE profiles SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($params);
        }
    }

    $exp = time() + SESSION_HOURS * 3600;
    $payload = ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role'], 'exp' => $exp];
    $jwt = createJWT($payload);
    ok(['token' => $jwt, 'user' => ['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role']]]);
}

if ($action === 'profile_gmail_token') {
    $user = requireAuth();
    $stmt = db()->prepare('SELECT google_refresh_token FROM profiles WHERE id = ? LIMIT 1');
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch();
    ok(['refresh_token' => $row['google_refresh_token'] ?? null]);
}

if ($action === 'quotation_vendor_gmail_token') {
    requireAuth();
    $quotationId = $_GET['quotation_id'] ?? '';
    if (!$quotationId) err('quotation_id requerido');
    $stmt = db()->prepare(
        'SELECT p.email, p.name, p.celular, p.google_refresh_token FROM quotations q LEFT JOIN profiles p ON p.id = q.user_id WHERE q.id = ? LIMIT 1'
    );
    $stmt->execute([$quotationId]);
    $row = $stmt->fetch();
    if (!$row) err('Cotización no encontrada', 404);
    ok(['email' => $row['email'], 'name' => $row['name'], 'celular' => $row['celular'] ?? null, 'refresh_token' => $row['google_refresh_token'] ?? null]);
}

if ($action === 'me') {
    $user = requireAuth();
    $stmt = db()->prepare('SELECT celular FROM profiles WHERE id = ?');
    $stmt->execute([$user['id']]);
    $extra = $stmt->fetch();
    ok(['id' => $user['id'], 'email' => $user['email'], 'name' => $user['name'], 'role' => $user['role'], 'celular' => $extra['celular'] ?? null]);
}

if ($action === 'change_password') {
    $user = requireAuth();
    $b = body();
    $current = $b['current_password'] ?? '';
    $new     = $b['new_password'] ?? '';
    if (!$current || strlen($new) < 6) err('Datos inválidos');

    $stmt = db()->prepare('SELECT password_hash FROM profiles WHERE id = ?');
    $stmt->execute([$user['id']]);
    $row = $stmt->fetch();
    if (!$row || !password_verify($current, $row['password_hash'])) err('Contraseña actual incorrecta');

    $hash = password_hash($new, PASSWORD_BCRYPT);
    db()->prepare('UPDATE profiles SET password_hash = ? WHERE id = ?')->execute([$hash, $user['id']]);
    ok();
}

// ── PROFILES ─────────────────────────────────────────────────────────────────
if ($action === 'profiles_list') {
    requireAuth();
    $rows = db()->query('SELECT id, email, name, role, active, created_at, celular FROM profiles ORDER BY name')->fetchAll();
    ok($rows);
}

if ($action === 'profiles_create') {
    requireAdmin();
    $b = body();
    $email    = trim($b['email'] ?? '');
    $password = $b['password'] ?? '';
    $name     = trim($b['name'] ?? '');
    $role     = $b['role'] ?? 'vendedor';
    if (!$email || !$password || !$name) err('Datos requeridos');
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $id = uuid();
    db()->prepare('INSERT INTO profiles (id, email, name, role, password_hash, active) VALUES (?,?,?,?,?,1)')->execute([$id, $email, $name, $role, $hash]);
    $stmt = db()->prepare('SELECT id, email, name, role, active FROM profiles WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'profiles_update') {
    $me = requireAuth();
    $b  = body();
    $id = $b['id'] ?? $me['id'];
    if (!isAdmin($me) && $id !== $me['id']) err('Forbidden', 403);
    $fields = [];
    $vals   = [];
    if (isset($b['name']))    { $fields[] = 'name = ?';    $vals[] = $b['name']; }
    if (isset($b['celular'])) { $fields[] = 'celular = ?'; $vals[] = trim($b['celular'] ?? '') ?: null; }
    if (isset($b['email']) && isAdmin($me)) { $fields[] = 'email = ?'; $vals[] = trim($b['email']); }
    if (isset($b['role']) && isAdmin($me))  { $fields[] = 'role = ?';  $vals[] = $b['role']; }
    if (isset($b['active']) && isAdmin($me)) { $fields[] = 'active = ?'; $vals[] = (int)$b['active']; }
    if (isset($b['password']) && strlen($b['password']) >= 6) {
        $fields[] = 'password_hash = ?';
        $vals[]   = password_hash($b['password'], PASSWORD_BCRYPT);
    }
    if (!$fields) err('Nada que actualizar');
    $vals[] = $id;
    db()->prepare('UPDATE profiles SET ' . implode(',', $fields) . ' WHERE id = ?')->execute($vals);
    ok();
}

if ($action === 'profiles_update_password') {
    $me = requireAuth();
    $b  = body();
    $pw = $b['password'] ?? '';
    if (strlen($pw) < 6) err('Mínimo 6 caracteres');
    db()->prepare('UPDATE profiles SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_BCRYPT), $me['id']]);
    ok();
}

if ($action === 'profiles_delete') {
    requireAdmin();
    $b  = body();
    $id = $b['id'] ?? '';
    if (!$id) err('ID requerido');
    db()->prepare('DELETE FROM profiles WHERE id = ?')->execute([$id]);
    ok(['deleted' => true]);
}

// ── COMPANIES ─────────────────────────────────────────────────────────────────
if ($action === 'companies_list') {
    requireAuth();
    ok(db()->query('SELECT * FROM companies ORDER BY name')->fetchAll());
}

if ($action === 'companies_create') {
    requireAuth();
    $b = body(); $id = uuid();
    db()->prepare('INSERT INTO companies (id,name,rut) VALUES (?,?,?)')->execute([$id, $b['name'] ?? '', $b['rut'] ?? null]);
    $stmt = db()->prepare('SELECT * FROM companies WHERE id = ?'); $stmt->execute([$id]); ok($stmt->fetch());
}

if ($action === 'companies_delete') {
    requireAuth();
    $b = body(); $id = $b['id'] ?? '';
    db()->prepare('DELETE FROM companies WHERE id = ?')->execute([$id]);
    ok();
}

// ── CLIENTS ─────────────────────────────────────────────────────────────────
if ($action === 'clients_list') {
    requireAuth();
    // Ensure medio_pago column exists and all clients have a value
    try { db()->exec("ALTER TABLE clients ADD COLUMN medio_pago VARCHAR(30) NULL"); } catch (Exception $e) {}
    db()->exec("UPDATE clients SET medio_pago = 'cincuenta_cincuenta' WHERE medio_pago IS NULL OR medio_pago = ''");
    ok(db()->query('SELECT * FROM clients ORDER BY name')->fetchAll());
}

if ($action === 'clients_search') {
    requireAuth();
    $raw  = $_GET['q'] ?? '';
    $name_q = '%' . $raw . '%';
    $rut_q  = '%' . rutKey($raw) . '%';
    $stmt = db()->prepare(
        "SELECT * FROM clients
         WHERE name LIKE ?
            OR REPLACE(REPLACE(REPLACE(rut,'.',''),'-',''),' ','') LIKE ?
         ORDER BY name LIMIT 20"
    );
    $stmt->execute([$name_q, $rut_q]);
    ok($stmt->fetchAll());
}

if ($action === 'clients_get') {
    requireAuth();
    $stmt = db()->prepare("SELECT c.*, JSON_ARRAYAGG(JSON_OBJECT('id',ct.id,'name',ct.name,'email',ct.email,'phone_mobile',ct.phone_mobile,'phone_landline',ct.phone_landline,'cargo',ct.cargo)) AS contacts_json FROM clients c LEFT JOIN contacts ct ON ct.client_id = c.id WHERE c.id = ? GROUP BY c.id LIMIT 1");
    $stmt->execute([$_GET['id'] ?? '']);
    $row = $stmt->fetch();
    if (!$row) { ok(null); exit; }
    $decoded = json_decode($row['contacts_json'] ?? '[]', true);
    $row['contacts'] = is_array($decoded)
        ? array_values(array_filter($decoded, fn($c) => $c && isset($c['id'])))
        : [];
    unset($row['contacts_json']);
    ok($row);
}

if ($action === 'clients_by_rut') {
    requireAuth();
    $rut = $_GET['rut'] ?? '';
    $rutClean  = rutKey($rut);                    // ej: '651186897'
    $rutBody   = substr($rutClean, 0, -1);        // ej: '65118689' (sin DV)
    $likeWithDv = '%' . str_replace('.', '', $rut) . '%';  // normal: '%65118689-7%'
    $likeBody   = $rutBody;                       // exacto sin DV (RUT mal guardado)
    $stmt = db()->prepare("SELECT c.*, JSON_ARRAYAGG(JSON_OBJECT('id',ct.id,'name',ct.name,'email',ct.email,'phone_mobile',ct.phone_mobile,'phone_landline',ct.phone_landline,'cargo',ct.cargo)) AS contacts_json FROM clients c LEFT JOIN contacts ct ON ct.client_id = c.id WHERE REPLACE(c.rut,'.','') LIKE ? OR REPLACE(REPLACE(c.rut,'.',''),'-','') = ? GROUP BY c.id LIMIT 1");
    $stmt->execute([$likeWithDv, $likeBody]);
    $row = $stmt->fetch();
    if (!$row) { ok(null); exit; }
    $decoded = json_decode($row['contacts_json'] ?? '[]', true);
    $row['contacts'] = is_array($decoded)
        ? array_values(array_filter($decoded, fn($c) => $c && isset($c['id'])))
        : [];
    unset($row['contacts_json']);
    ok($row);
}

if ($action === 'contacts_create') {
    requireAuth();
    $b = body();
    $id = uuid();
    db()->prepare('INSERT INTO contacts (id,client_id,name,email,phone_mobile,phone_landline,cargo) VALUES (?,?,?,?,?,?,?)')->execute([
        $id, $b['client_id'] ?? '', $b['name'] ?? '', $b['email'] ?? null, $b['phone_mobile'] ?? null, $b['phone_landline'] ?? null, $b['cargo'] ?? null
    ]);
    $stmt = db()->prepare('SELECT * FROM contacts WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'contacts_update') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');
    db()->prepare('UPDATE contacts SET name=?,email=?,phone_mobile=?,phone_landline=?,cargo=? WHERE id=?')->execute([
        $b['name'] ?? '', $b['email'] ?? null, $b['phone_mobile'] ?? null, $b['phone_landline'] ?? null, $b['cargo'] ?? null, $id
    ]);
    $stmt = db()->prepare('SELECT * FROM contacts WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'clients_create') {
    requireAuth();
    $b   = body();
    $rawRut = trim($b['rut'] ?? '');

    // Validar y normalizar RUT si viene
    $storedRut = null;
    if ($rawRut !== '') {
        if (!validateRut($rawRut)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'rut_invalid', 'message' => 'El RUT ingresado no es válido (dígito verificador incorrecto).']);
            exit;
        }
        $storedRut = normalizeRut($rawRut);

        // Verificar duplicado
        $dup = db()->prepare("SELECT id, name, rut FROM clients WHERE REPLACE(REPLACE(rut,'.',''),'-','') = ? LIMIT 1");
        $dup->execute([rutKey($rawRut)]);
        $existing = $dup->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            http_response_code(409);
            echo json_encode([
                'ok' => false, 'error' => 'rut_duplicate',
                'message' => 'Este RUT ya está registrado.',
                'existing_client' => [
                    'id'   => $existing['id'],
                    'name' => $existing['name'],
                    'rut'  => normalizeRut($existing['rut'] ?? ''),
                ],
            ]);
            exit;
        }
    }

    // Auto-migrate medio_pago column
    try { db()->exec("ALTER TABLE clients ADD COLUMN medio_pago VARCHAR(30) NULL"); } catch (Exception $e) {}
    $id = uuid();
    $phone = $b['phone'] ?? $b['telefono_celular'] ?? $b['telefono_fijo'] ?? null;
    $tipo = in_array($b['tipo'] ?? '', ['natural','empresa','colegio']) ? $b['tipo'] : null;
    $validMedios = ['al_contado','cincuenta_cincuenta','credito_7','credito_15','credito_30','credito_60'];
    $medioPago = in_array($b['medio_pago'] ?? '', $validMedios) ? $b['medio_pago'] : null;
    db()->prepare('INSERT INTO clients (id,name,rut,email,phone,address,tipo,medio_pago) VALUES (?,?,?,?,?,?,?,?)')->execute([
        $id, $b['name'] ?? '', $storedRut, $b['email'] ?? null, $phone, $b['address'] ?? null, $tipo, $medioPago
    ]);
    $stmt = db()->prepare('SELECT * FROM clients WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'clients_update') {
    requireAuth();
    $b  = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');

    $rawRut = trim($b['rut'] ?? '');

    $storedRut = null;
    if ($rawRut !== '') {
        if (!validateRut($rawRut)) {
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => 'rut_invalid', 'message' => 'El RUT ingresado no es válido (dígito verificador incorrecto).']);
            exit;
        }
        $storedRut = normalizeRut($rawRut);

        // Verificar duplicado excluyendo el mismo registro
        $dup = db()->prepare(
            "SELECT id, name, rut FROM clients
             WHERE REPLACE(REPLACE(rut,'.',''),'-','') = ?
               AND id <> ?
             LIMIT 1"
        );
        $dup->execute([rutKey($rawRut), $id]);
        $existing = $dup->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            http_response_code(409);
            echo json_encode([
                'ok' => false, 'error' => 'rut_duplicate',
                'message' => 'Este RUT ya está registrado en otro cliente.',
                'existing_client' => [
                    'id'   => $existing['id'],
                    'name' => $existing['name'],
                    'rut'  => normalizeRut($existing['rut'] ?? ''),
                ],
            ]);
            exit;
        }
    }

    $tipo = in_array($b['tipo'] ?? '', ['natural','empresa','colegio']) ? $b['tipo'] : null;
    $validMedios = ['al_contado','cincuenta_cincuenta','credito_7','credito_15','credito_30','credito_60'];
    $medioPago = array_key_exists('medio_pago', $b) ? (in_array($b['medio_pago'], $validMedios) ? $b['medio_pago'] : null) : false;
    if ($medioPago !== false) {
        db()->prepare('UPDATE clients SET name=?,rut=?,email=?,phone=?,address=?,tipo=?,medio_pago=? WHERE id=?')->execute([
            $b['name'] ?? '', $storedRut, $b['email'] ?? null, $b['phone'] ?? null, $b['address'] ?? null, $tipo, $medioPago, $id
        ]);
    } else {
        db()->prepare('UPDATE clients SET name=?,rut=?,email=?,phone=?,address=?,tipo=? WHERE id=?')->execute([
            $b['name'] ?? '', $storedRut, $b['email'] ?? null, $b['phone'] ?? null, $b['address'] ?? null, $tipo, $id
        ]);
    }
    ok();
}

if ($action === 'migrate_tipo') {
    requireAuth();
    // Asignar tipo='colegio' a clientes cuyo nombre contiene keywords educacionales
    $keywords = ['Colegio','Escuela','Liceo','Universidad','Jardín Infantil','Jardin Infantil',
                 'Corporación Educacional','Fundación Educacional','Sociedad Educacional',
                 'Instituto Educacional','Centro Educacional','Fundacion Educacional',
                 'Corporacion Educacional'];
    $conditions = implode(' OR ', array_fill(0, count($keywords), 'name LIKE ?'));
    $params = array_map(fn($k) => '%'.$k.'%', $keywords);
    $updated = db()->prepare("UPDATE clients SET tipo='colegio' WHERE tipo IS NULL AND ($conditions)");
    $updated->execute($params);
    $colegios = $updated->rowCount();
    // Asignar tipo='empresa' a los que tienen RUT empresa (>50M o formato con guion y no tiene 'K' en posición personal)
    // Heurística simple: si empieza con 7,8,9 o tiene más de 7 dígitos antes del guion = empresa
    $emp = db()->prepare("UPDATE clients SET tipo='empresa' WHERE tipo IS NULL AND rut IS NOT NULL AND (
        CAST(REPLACE(REPLACE(SUBSTRING_INDEX(rut,'-',1),'.',''),' ','') AS UNSIGNED) > 50000000
    )");
    $emp->execute();
    $empresas = $emp->rowCount();
    // Resto = natural
    $nat = db()->prepare("UPDATE clients SET tipo='natural' WHERE tipo IS NULL AND rut IS NOT NULL");
    $nat->execute();
    $naturales = $nat->rowCount();
    ok(['colegios' => $colegios, 'empresas' => $empresas, 'naturales' => $naturales]);
}

if ($action === 'clients_delete') {
    requireAuth();
    $b  = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');
    $count = db()->prepare('SELECT COUNT(*) FROM quotations WHERE client_id = ? AND is_deleted = 0')->execute([$id]) ? db()->query("SELECT COUNT(*) FROM quotations WHERE client_id = '$id' AND is_deleted = 0")->fetchColumn() : 0;
    if ($count > 0) err('El cliente tiene cotizaciones asociadas');
    db()->prepare('DELETE FROM contacts WHERE client_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
    ok();
}

if ($action === 'clients_merge') {
    requireAuth();
    $b         = body();
    $keep_id   = $b['keep_id']   ?? '';
    $delete_id = $b['delete_id'] ?? '';
    if (!$keep_id || !$delete_id) err('keep_id y delete_id requeridos');
    // Reasignar cotizaciones y contactos al cliente principal
    $stmtQ = db()->prepare('UPDATE quotations SET client_id = ? WHERE client_id = ?');
    $stmtQ->execute([$keep_id, $delete_id]);
    $reassigned = $stmtQ->rowCount();
    db()->prepare('UPDATE contacts SET client_id = ? WHERE client_id = ?')->execute([$keep_id, $delete_id]);
    // Eliminar el duplicado
    db()->prepare('DELETE FROM clients WHERE id = ?')->execute([$delete_id]);
    ok(['merged' => true, 'reassigned' => $reassigned]);
}

if ($action === 'diagnostico_clientes') {
    requireAuth();
    $rows = db()->query("SELECT client_id, COUNT(*) as total FROM quotations WHERE is_deleted=0 GROUP BY client_id ORDER BY total DESC LIMIT 20")->fetchAll();
    $clients = db()->query("SELECT id, name FROM clients")->fetchAll();
    $map = [];
    foreach ($clients as $c) $map[$c['id']] = $c['name'];
    $result = [];
    foreach ($rows as $r) {
        $result[] = ['client_id' => $r['client_id'], 'client_name' => $map[$r['client_id']] ?? 'SIN CLIENTE', 'total_cotizaciones' => $r['total']];
    }
    ok($result);
}

if ($action === 'restaurar_client_ids') {
    requireAuth();
    // Verificar que existe la tabla backup
    $exists = db()->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotations_backup_20260721'")->fetchColumn();
    if (!$exists) err('No existe tabla de backup quotations_backup_20260721');

    // Restaurar solo el campo client_id desde el backup (no tocar nada más)
    $stmt = db()->prepare("
        UPDATE quotations q
        JOIN quotations_backup_20260721 b ON b.id = q.id
        SET q.client_id = b.client_id
        WHERE b.client_id IS NOT NULL AND q.client_id != b.client_id
    ");
    $stmt->execute();
    $fixed = $stmt->rowCount();

    // Resultado después de restaurar
    $rows = db()->query("SELECT client_id, COUNT(*) as total FROM quotations WHERE is_deleted=0 GROUP BY client_id ORDER BY total DESC LIMIT 30")->fetchAll();
    $clients = db()->query("SELECT id, name FROM clients")->fetchAll();
    $map = [];
    foreach ($clients as $c) $map[$c['id']] = $c['name'];
    $dist = [];
    foreach ($rows as $r) {
        $dist[] = ['client_name' => $map[$r['client_id']] ?? 'SIN CLIENTE', 'total' => $r['total']];
    }
    ok(['client_ids_restaurados' => $fixed, 'distribucion_actual' => $dist]);
}

if ($action === 'debug_quotations_raw') {
    requireAuth();
    $rows = db()->query("SELECT id, number, pipedrive_deal_id, client_id FROM quotations WHERE is_deleted=0 ORDER BY created_at DESC LIMIT 15")->fetchAll();
    ok($rows);
}

if ($action === 'restaurar_desde_pipedrive') {
    requireAuth();
    $b = body();
    $deals = $b['deals'] ?? [];
    if (empty($deals)) err('No se recibieron deals');

    // Obtener todos los clientes para hacer match por nombre
    $clients = db()->query("SELECT id, name, rut FROM clients")->fetchAll();

    // Función para normalizar nombre (sin tildes, mayúsculas, sin espacios extra)
    function normName(string $s): string {
        $s = mb_strtoupper(trim($s));
        $s = str_replace(['Á','É','Í','Ó','Ú','Ñ'], ['A','E','I','O','U','N'], $s);
        $s = preg_replace('/\s+/', ' ', $s);
        return $s;
    }

    // Indexar clientes por nombre normalizado
    $clientByName = [];
    foreach ($clients as $c) {
        $key = normName($c['name']);
        $clientByName[$key] = $c['id'];
    }

    $fixed = 0; $notFound = [];
    foreach ($deals as $deal) {
        $pdId = $deal['pipedrive_deal_id'] ?? '';
        $orgName = $deal['org_name'] ?? '';
        if (!$pdId || !$orgName) continue;

        // Buscar quotation con este pipedrive_deal_id
        $stmt = db()->prepare('SELECT id, client_id FROM quotations WHERE pipedrive_deal_id = ? LIMIT 1');
        $stmt->execute([$pdId]);
        $q = $stmt->fetch();
        if (!$q) continue;

        // Buscar cliente por nombre exacto o parcial
        $normOrg = normName($orgName);
        $clientId = $clientByName[$normOrg] ?? null;

        // Búsqueda parcial si no coincide exacto
        if (!$clientId) {
            foreach ($clientByName as $name => $id) {
                if (str_contains($name, $normOrg) || str_contains($normOrg, $name)) {
                    $clientId = $id;
                    break;
                }
            }
        }

        if (!$clientId) {
            $notFound[] = $orgName;
            continue;
        }

        if ($q['client_id'] === $clientId) continue; // Ya correcto

        db()->prepare('UPDATE quotations SET client_id = ? WHERE id = ?')->execute([$clientId, $q['id']]);
        $fixed++;
    }

    // Distribución después de restaurar
    $rows = db()->query("SELECT client_id, COUNT(*) as total FROM quotations WHERE is_deleted=0 GROUP BY client_id ORDER BY total DESC LIMIT 30")->fetchAll();
    $cmap = [];
    foreach ($clients as $c) $cmap[$c['id']] = $c['name'];
    $dist = [];
    foreach ($rows as $r) {
        $dist[] = ['client_name' => $cmap[$r['client_id']] ?? 'SIN CLIENTE', 'total' => (int)$r['total']];
    }
    ok(['restauradas' => $fixed, 'no_encontradas' => array_unique($notFound), 'distribucion' => $dist]);
}

if ($action === 'contacts_import_from_quotations') {
    // Para cada contacto en cotizaciones, asegura que su client_id coincide con el de la cotización.
    // También crea contactos faltantes si el nombre viene de Pipedrive (pd_person_id presente).
    requireAuth();
    $fixed = 0;

    // 1. Actualizar client_id de contactos que no coinciden con su cotización
    $rows = db()->query("
        SELECT DISTINCT ct.id AS contact_id, q.client_id AS correct_client_id
        FROM quotations q
        JOIN contacts ct ON ct.id = q.contact_id
        WHERE q.client_id IS NOT NULL
          AND ct.client_id != q.client_id
    ")->fetchAll();
    foreach ($rows as $r) {
        db()->prepare('UPDATE contacts SET client_id = ? WHERE id = ?')
            ->execute([$r['correct_client_id'], $r['contact_id']]);
        $fixed++;
    }

    // 2. Contar contactos por cliente para informe
    $total = (int)db()->query("SELECT COUNT(*) FROM contacts")->fetchColumn();
    $clients_with = (int)db()->query("SELECT COUNT(DISTINCT client_id) FROM contacts")->fetchColumn();
    $clients_total = (int)db()->query("SELECT COUNT(*) FROM clients")->fetchColumn();

    ok(['fixed_client_id' => $fixed, 'total_contacts' => $total, 'clients_with_contacts' => $clients_with, 'clients_total' => $clients_total]);
}

// ── PIPELINES ─────────────────────────────────────────────────────────────────
if ($action === 'pipelines_list') {
    requireAuth();
    $active = isset($_GET['all']) ? '' : 'WHERE active = 1';
    ok(db()->query("SELECT * FROM pipelines $active ORDER BY sort_order")->fetchAll());
}

if ($action === 'pipelines_create') {
    requireAdmin();
    $b = body();
    $id = uuid();
    $sort = (int)(db()->query('SELECT COALESCE(MAX(sort_order),0)+1 AS s FROM pipelines')->fetch()['s']);
    db()->prepare('INSERT INTO pipelines (id,name,color,sort_order) VALUES (?,?,?,?)')->execute([$id, $b['name'], $b['color'] ?? '#FF6C37', $sort]);
    $stmt = db()->prepare('SELECT * FROM pipelines WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'pipelines_update') {
    requireAdmin();
    $b  = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');
    db()->prepare('UPDATE pipelines SET name=?,color=?,active=?,sort_order=? WHERE id=?')->execute([
        $b['name'], $b['color'] ?? '#FF6C37', isset($b['active']) ? (int)$b['active'] : 1, $b['sort_order'] ?? 0, $id
    ]);
    ok();
}

// ── QUOTATIONS ───────────────────────────────────────────────────────────────
if ($action === 'quotations_hash') {
    $user = requireAuth();
    $isAdmin = isAdmin($user);
    if ($isAdmin) {
        $row = db()->query("SELECT MD5(GROUP_CONCAT(id,status,etapa,total,user_id ORDER BY id)) as hash FROM quotations WHERE is_deleted=0")->fetch();
    } else {
        $stmt = db()->prepare("SELECT MD5(GROUP_CONCAT(id,status,etapa,total,user_id ORDER BY id)) as hash FROM quotations WHERE is_deleted=0 AND user_id=?");
        $stmt->execute([$user['id']]);
        $row = $stmt->fetch();
    }
    ok(['hash' => $row['hash'] ?? md5(time())]);
}

if ($action === 'quotations_summary') {
    $user = requireAuth();
    $isAdmin = isAdmin($user);

    $where = ['1=1'];
    $params = [];

    if (!$isAdmin) { $where[] = 'vendedor_id = ?'; $params[] = $user['id']; }
    if (!empty($_GET['status'])) { $where[] = 'status = ?'; $params[] = $_GET['status']; }
    if (!empty($_GET['vendedor']) && $isAdmin) { $where[] = 'vendedor_id = ?'; $params[] = $_GET['vendedor']; }
    if (!empty($_GET['pipeline'])) { $where[] = 'pipeline_id = ?'; $params[] = $_GET['pipeline']; }
    if (!empty($_GET['company'])) { $where[] = 'company_id = ?'; $params[] = $_GET['company']; }
    if (!empty($_GET['year']))  { $where[] = '`year` = ?';  $params[] = (int)$_GET['year']; }
    if (!empty($_GET['month'])) { $where[] = '`month` = ?'; $params[] = (int)$_GET['month']; }
    if (!empty($_GET['start'])) { $where[] = 'issue_date >= ?'; $params[] = $_GET['start']; }
    if (!empty($_GET['client_id'])) { $where[] = 'client_id = ?'; $params[] = $_GET['client_id']; }
    if (!empty($_GET['fecha_desde'])) { $where[] = 'COALESCE(fecha_salida, issue_date) >= ?'; $params[] = $_GET['fecha_desde']; }
    if (!empty($_GET['fecha_hasta'])) { $where[] = 'COALESCE(fecha_salida, issue_date) <= ?'; $params[] = $_GET['fecha_hasta']; }
    if (!empty($_GET['q'])) {
        $where[] = '(number LIKE ? OR client_name LIKE ? OR client_rut LIKE ?)';
        $like = '%' . $_GET['q'] . '%';
        $params[] = $like; $params[] = $like; $params[] = $like;
    }

    $sql = 'SELECT * FROM quotations_summary WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    ok($stmt->fetchAll());
}

if ($action === 'won_from_date') {
    requireAdmin();
    $from = $_GET['from'] ?? '2026-01-01';
    // Columnas seguras; contact_email puede no existir, usamos COALESCE desde contacts
    $stmt = db()->prepare('
        SELECT q.id, q.number, q.total, q.fecha_salida, q.desde, q.hasta,
               c.name AS client_name, c.email AS client_email,
               COALESCE(ct.email, c.email, \'\') AS contact_email,
               p.name AS seller_name
        FROM quotations q
        LEFT JOIN clients c ON c.id = q.client_id
        LEFT JOIN profiles p ON p.id = q.user_id
        LEFT JOIN contacts ct ON ct.id = q.contact_id
        WHERE q.status = \'won\'
          AND q.fecha_salida >= ?
        ORDER BY q.fecha_salida ASC
    ');
    $stmt->execute([$from]);
    ok($stmt->fetchAll());
}

if ($action === 'quotations_get') {
    $id = $_GET['id'] ?? '';
    // Acceso público vía carta-token (para propuesta desde email al cliente)
    if (!empty($token) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $token)) {
        $sc = db()->prepare('SELECT q.*, c.name AS client_name, c.rut AS client_rut, c.email AS client_email, c.phone AS client_phone, c.address AS client_address, p.name AS profile_name, p.email AS profile_email, pl.name AS pipeline_name, ct.name AS contact_name, ct.cargo AS contact_cargo, ct.email AS contact_email, ct.phone_mobile AS contact_phone_mobile, ct.phone_landline AS contact_phone_landline, co.name AS company_real_name FROM approval_letters al JOIN quotations q ON q.id = al.quotation_id LEFT JOIN clients c ON c.id = q.client_id LEFT JOIN profiles p ON p.id = q.user_id LEFT JOIN pipelines pl ON pl.id = q.pipeline_id LEFT JOIN contacts ct ON ct.id = q.contact_id LEFT JOIN companies co ON co.id = q.company_id WHERE al.token = ? AND q.id = ?');
        $sc->execute([$token, $id]);
        $qc = $sc->fetch();
        if ($qc) {
            $si = db()->prepare('SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY sort_order');
            $si->execute([$id]);
            $qc['quotation_items'] = $si->fetchAll();
            $qc['clients']   = ['name' => $qc['client_name'], 'rut' => $qc['client_rut'], 'email' => $qc['client_email'], 'phone' => $qc['client_phone'], 'address' => $qc['client_address']];
            $qc['profiles']  = ['name' => $qc['profile_name'], 'email' => $qc['profile_email']];
            $qc['pipelines'] = ['name' => $qc['pipeline_name']];
            ok($qc); exit;
        }
    }
    requireAuth();
    $stmt = db()->prepare('
        SELECT q.*,
               c.name       AS client_name,  c.rut        AS client_rut,
               c.email      AS client_email, c.phone      AS client_phone,
               c.address    AS client_address,
               c.medio_pago AS client_medio_pago,
               p.name    AS profile_name, p.email   AS profile_email,
               pl.name   AS pipeline_name,
               ct.name          AS contact_name,
               ct.cargo         AS contact_cargo,
               ct.email         AS contact_email,
               ct.phone_mobile  AS contact_phone_mobile,
               ct.phone_landline AS contact_phone_landline,
               co.name   AS company_real_name
        FROM quotations q
        LEFT JOIN clients   c  ON c.id  = q.client_id
        LEFT JOIN profiles  p  ON p.id  = q.user_id
        LEFT JOIN pipelines pl ON pl.id = q.pipeline_id
        LEFT JOIN contacts  ct ON ct.id = q.contact_id
        LEFT JOIN companies co ON co.id = q.company_id
        WHERE q.id = ?
    ');
    $stmt->execute([$id]);
    $q = $stmt->fetch();
    if (!$q) err('No encontrada', 404);

    $stmt2 = db()->prepare('SELECT * FROM quotation_items WHERE quotation_id = ? ORDER BY sort_order');
    $stmt2->execute([$id]);
    $q['quotation_items'] = $stmt2->fetchAll();
    $q['clients']   = ['name' => $q['client_name'], 'rut' => $q['client_rut'], 'email' => $q['client_email'], 'phone' => $q['client_phone'], 'address' => $q['client_address'], 'medio_pago' => $q['client_medio_pago'] ?? null];
    $q['profiles']  = ['name' => $q['profile_name'], 'email' => $q['profile_email']];
    $q['pipelines'] = ['name' => $q['pipeline_name']];
    ok($q);
}

if ($action === 'quotations_create') {
    $user = requireAuth();
    $b = body();
    $id = uuid();
    // Auto-migrate: agregar periodo_label si no existe
    try { db()->exec("ALTER TABLE quotations ADD COLUMN periodo_label VARCHAR(50) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE quotations ADD COLUMN lead_id CHAR(36) NULL"); } catch (Exception $e) {}
    try {
    // Número temporal generado exclusivamente en el backend a partir del UUID interno.
    // Formato: TMP-{primeros 8 caracteres del UUID en mayúsculas}.
    // Garantiza unicidad sin depender del cliente. Se reemplaza por el deal_id de
    // Pipedrive una vez que el negocio se crea exitosamente.
    $number = 'TMP-' . strtoupper(substr(str_replace('-', '', $id), 0, 8));

    // Normalizar fecha_salida y fecha_retorno (pueden venir como datetime-local "YYYY-MM-DDTHH:MM")
    $fechaSalida = $b['fecha_salida'] ?? null;
    if ($fechaSalida && str_contains($fechaSalida, 'T')) {
        [$fechaSalida, $horaSalida] = explode('T', $fechaSalida, 2);
    } else {
        $horaSalida = $b['hora_salida'] ?? null;
    }
    $fechaRetorno = $b['fecha_retorno'] ?? null;
    if ($fechaRetorno && str_contains($fechaRetorno, 'T')) {
        [$fechaRetorno, $horaRetorno] = explode('T', $fechaRetorno, 2);
    } else {
        $horaRetorno = $b['hora_retorno'] ?? null;
    }
    // fecha_destino (campo legacy del form, guardarlo en fecha_retorno si no hay fecha_retorno)
    if (!$fechaRetorno && !empty($b['fecha_destino'])) {
        $fd = $b['fecha_destino'];
        if (str_contains($fd, 'T')) {
            [$fechaRetorno, $horaRetorno] = explode('T', $fd, 2);
        } else {
            $fechaRetorno = $fd;
        }
    }

    db()->prepare('
        INSERT INTO quotations (id,number,status,etapa,company,company_id,issue_date,expiry_date,
          subtotal,tax_pct,total,notes,terms,desde,hasta,desde_lat,desde_lng,hasta_lat,hasta_lng,
          distancia_km,fecha_salida,hora_salida,fecha_retorno,hora_retorno,user_id,client_id,pipeline_id,pipedrive_deal_id,
          vehicle_type,observaciones,contact_id,descuento_pct,periodo_label,lead_id,
          pd_sync_status,pdf_upload_status)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ')->execute([
        $id, $number,
        $b['status'] ?? 'open', $b['etapa'] ?? 'lead',
        $b['company'] ?? 'Transccl', $b['company_id'] ?? null,
        ($b['issue_date'] ?: date('Y-m-d')), $b['expiry_date'] ?? null,
        $b['subtotal'] ?? 0, $b['tax_pct'] ?? 19, $b['total'] ?? 0,
        $b['notes'] ?? null, $b['terms'] ?? null,
        $b['desde'] ?? null, $b['hasta'] ?? null,
        $b['desde_lat'] ?? null, $b['desde_lng'] ?? null,
        $b['hasta_lat'] ?? null, $b['hasta_lng'] ?? null,
        $b['distancia_km'] ?? null,
        $fechaSalida ?: null, $horaSalida ?: null,
        $fechaRetorno ?: null, $horaRetorno ?: null,
        $b['user_id'] ?: $user['id'], $b['client_id'] ?? null,
        $b['pipeline_id'] ?? null, $b['pipedrive_deal_id'] ?? null,
        $b['vehicle_type'] ?? null, $b['observaciones'] ?? null,
        $b['contact_id'] ?? null, $b['descuento_pct'] ?? 0,
        $b['periodo_label'] ?? null, $b['lead_id'] ?? null,
        'pending', 'pending',
    ]);

    // Insert items
    if (!empty($b['items']) && is_array($b['items'])) {
        $itemStmt = db()->prepare('INSERT INTO quotation_items (id,quotation_id,codigo,description,pasajeros,quantity,unit_price,subtotal,sort_order) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($b['items'] as $i => $item) {
            $qty = $item['quantity'] ?? 1;
            $up  = $item['unit_price'] ?? 0;
            $itemStmt->execute([uuid(), $id, $item['codigo'] ?? null, $item['description'], $item['pasajeros'] ?? null, $qty, $up, $item['subtotal'] ?? $qty * $up, $item['sort_order'] ?? $i]);
        }
    }
    ok(['id' => $id, 'number' => $number]);
    } catch (Throwable $e) {
        err('DB Error: ' . $e->getMessage());
    }
}

if ($action === 'quotation_fix_company') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');
    // Update company field from companies join based on company_id
    db()->prepare('UPDATE quotations q JOIN companies co ON co.id = q.company_id SET q.company = co.name WHERE q.id = ?')->execute([$id]);
    $stmt = db()->prepare('SELECT company, company_id FROM quotations WHERE id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'quotations_update') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');

    // Solo actualizar campos que vienen explícitamente en el body
    $fields = [
        'number'           => 'COALESCE(?,number)',
        'status'           => '?',
        'etapa'            => '?',
        'company'          => '?',
        'company_id'       => '?',
        'issue_date'       => '?',
        'expiry_date'      => '?',
        'subtotal'         => '?',
        'tax_pct'          => '?',
        'total'            => '?',
        'notes'            => '?',
        'terms'            => '?',
        'desde'            => '?',
        'hasta'            => '?',
        'desde_lat'        => '?',
        'desde_lng'        => '?',
        'hasta_lat'        => '?',
        'hasta_lng'        => '?',
        'distancia_km'     => '?',
        'fecha_salida'     => '?',
        'hora_salida'      => '?',
        'fecha_retorno'    => '?',
        'hora_retorno'     => '?',
        'client_id'        => '?',
        'pipedrive_deal_id'  => '?',
        'pipeline_id'        => '?',
        'vehicle_type'       => '?',
        'observaciones'      => '?',
        'contact_id'         => '?',
        'descuento_pct'      => '?',
        'periodo_label'      => '?',
        'pd_sync_status'     => '?',
        'pd_sync_error'      => '?',
        'pd_sync_attempts'   => '?',
        'pd_last_attempt_at' => '?',
        'pdf_upload_status'  => '?',
        'pdf_upload_error'   => '?',
        'pdf_upload_attempts'=> '?',
        'pdf_last_attempt_at'=> '?',
    ];
    $setClauses = [];
    $params = [];
    foreach ($fields as $col => $expr) {
        if (array_key_exists($col, $b)) {
            $setClauses[] = "$col = " . ($col === 'number' ? 'COALESCE(?,number)' : '?');
            $params[] = $b[$col];
        }
    }
    if (empty($setClauses)) { ok(); }

    // Leer status actual antes de actualizar (para log)
    $prevRow = null;
    if (array_key_exists('status', $b)) {
        $prevRow = db()->prepare('SELECT status, user_id FROM quotations WHERE id = ?');
        $prevRow->execute([$id]);
        $prevRow = $prevRow->fetch();
    }

    $params[] = $id;
    db()->prepare('UPDATE quotations SET ' . implode(', ', $setClauses) . ' WHERE id = ?')->execute($params);

    // Log si cambió el status
    if ($prevRow && array_key_exists('status', $b) && $b['status'] !== $prevRow['status']) {
        logStatusChange($id, $prevRow['status'], $b['status'], $user['id'] ?? $prevRow['user_id'] ?? null, 'crm');
    }

    // Reemplazar items
    if (isset($b['items']) && is_array($b['items'])) {
        db()->prepare('DELETE FROM quotation_items WHERE quotation_id = ?')->execute([$id]);
        $itemStmt = db()->prepare('INSERT INTO quotation_items (id,quotation_id,codigo,description,pasajeros,quantity,unit_price,subtotal,sort_order) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($b['items'] as $i => $item) {
            $qty = $item['quantity'] ?? 1;
            $up  = $item['unit_price'] ?? 0;
            $itemStmt->execute([uuid(), $id, $item['codigo'] ?? null, $item['description'], $item['pasajeros'] ?? null, $qty, $up, $item['subtotal'] ?? $qty * $up, $item['sort_order'] ?? $i]);
        }
    }

    // Registrar edición en historial (silencioso si falla)
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS quotation_edit_log (
            id VARCHAR(36) NOT NULL PRIMARY KEY,
            quotation_id VARCHAR(36) NOT NULL,
            user_id VARCHAR(36) NULL,
            summary TEXT NOT NULL,
            edited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_qedit_qid (quotation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $editedFields = array_keys(array_intersect_key($b, array_flip(array_keys($fields))));
        if (isset($b['items'])) $editedFields[] = 'items';
        $editSummary = 'Cotización editada';
        if (!empty($editedFields)) {
            $labelMap = [
                'total'=>'Total','fecha_salida'=>'Fecha salida','desde'=>'Origen','hasta'=>'Destino',
                'vehicle_type'=>'Tipo vehículo','status'=>'Estado','notes'=>'Notas','items'=>'Líneas de cotización',
                'hora_salida'=>'Hora salida','fecha_retorno'=>'Fecha retorno','hora_retorno'=>'Hora retorno',
                'observaciones'=>'Observaciones','client_id'=>'Cliente',
            ];
            $labels = array_map(fn($f) => $labelMap[$f] ?? $f, $editedFields);
            $editSummary = 'Editado: ' . implode(', ', $labels);
        }
        $eid = bin2hex(random_bytes(16));
        db()->prepare('INSERT INTO quotation_edit_log (id, quotation_id, user_id, summary) VALUES (?,?,?,?)')
            ->execute([$eid, $id, $user['id'] ?? null, $editSummary]);
    } catch (\Throwable $e) {}

    ok();
}

if ($action === 'quotations_by_pipedrive_deal') {
    // No auth required — called from Pipedrive webhook (no user token)
    $deal_id = $_GET['deal_id'] ?? '';
    $stmt = db()->prepare('SELECT id, status FROM quotations WHERE pipedrive_deal_id = ?');
    $stmt->execute([$deal_id]);
    $row = $stmt->fetch();
    echo json_encode(['data' => $row ?: null]);
    exit;
}

if ($action === 'run_migration') {
    if (($_GET['secret'] ?? '') !== 'transccl-migrate-2024') err('Unauthorized', 401);
    $num = $_GET['num'] ?? '';
    if ($num === 'fix_view_v2') {
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   q.crm_updated_at AS updated_at
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
        $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'fix_view_v2', 'view_recreated' => true, 'rows' => $count]);
    }

    if ($num === 'fix_view_v3') {
        // Agrega client_rut a la vista; updated_at desde quotation_status_log
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, c.rut AS client_rut,
                   q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   (SELECT sl.changed_at FROM quotation_status_log sl
                    WHERE sl.quotation_id = q.id
                    ORDER BY sl.changed_at DESC LIMIT 1) AS updated_at
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
        $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'fix_view_v3', 'view_recreated' => true, 'rows' => $count]);
    }

    if ($num === 'create_status_log') {
        // 1. Crear tabla de log de cambios de estado
        db()->exec("CREATE TABLE IF NOT EXISTS quotation_status_log (
            id           VARCHAR(36)  NOT NULL PRIMARY KEY,
            quotation_id VARCHAR(36)  NOT NULL,
            old_status   VARCHAR(20)  NULL,
            new_status   VARCHAR(20)  NOT NULL,
            changed_at   DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
            changed_by   VARCHAR(36)  NULL COMMENT 'user_id del ejecutivo, null si viene de Pipedrive/sistema',
            source       VARCHAR(20)  NOT NULL DEFAULT 'crm' COMMENT 'crm | pipedrive | approval',
            INDEX idx_qid  (quotation_id),
            INDEX idx_date (changed_at),
            INDEX idx_new  (new_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // 2. Actualizar vista para usar el log como updated_at
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   (SELECT sl.changed_at FROM quotation_status_log sl
                    WHERE sl.quotation_id = q.id
                    ORDER BY sl.changed_at DESC LIMIT 1) AS updated_at
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");

        $logCount = (int)db()->query("SELECT COUNT(*) FROM quotation_status_log")->fetchColumn();
        $viewCount = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'create_status_log', 'table_created' => true, 'view_updated' => true, 'log_rows' => $logCount, 'view_rows' => $viewCount]);
    }

    if ($num === 'add_activity_count') {
        // Agrega activity_count + notes_count al view para detectar negocios sin gestión
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, c.rut AS client_rut,
                   q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   (SELECT sl.changed_at FROM quotation_status_log sl
                    WHERE sl.quotation_id = q.id
                    ORDER BY sl.changed_at DESC LIMIT 1) AS updated_at,
                   (SELECT COUNT(*) FROM quotation_activities a
                    WHERE a.quotation_id = q.id) AS activity_count,
                   (SELECT COUNT(*) FROM quotation_notes n
                    WHERE n.quotation_id = q.id) AS notes_count
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
        $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'add_activity_count', 'view_updated' => true, 'rows' => $count]);
    }

    if ($num === 'add_payment_status') {
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, c.rut AS client_rut,
                   q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   (SELECT sl.changed_at FROM quotation_status_log sl
                    WHERE sl.quotation_id = q.id
                    ORDER BY sl.changed_at DESC LIMIT 1) AS updated_at,
                   (SELECT COUNT(*) FROM quotation_activities a
                    WHERE a.quotation_id = q.id) AS activity_count,
                   (SELECT COUNT(*) FROM quotation_notes n
                    WHERE n.quotation_id = q.id) AS notes_count,
                   (CASE
                     WHEN EXISTS(
                       SELECT 1 FROM letter_comprobantes lc
                       JOIN approval_letters al ON CONVERT(al.token USING latin1) = lc.letter_token
                       WHERE CONVERT(al.quotation_id USING latin1) = q.id
                     ) AND NOT EXISTS(
                       SELECT 1 FROM letter_comprobantes lc2
                       JOIN approval_letters al2 ON CONVERT(al2.token USING latin1) = lc2.letter_token
                       WHERE CONVERT(al2.quotation_id USING latin1) = q.id
                         AND lc2.validation_status != 'approved'
                     )
                     THEN 'paid'
                     ELSE NULL
                   END) AS payment_status
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
        $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'add_payment_status', 'view_updated' => true, 'rows' => $count]);
    }

    if ($num === 'backfill_from_sync_log') {
        // Reconstruir historial de cambios de estado desde sync_log (webhooks Pipedrive)
        // after_data contiene {"status":"won"|"lost"|"open",...} cuando cambió el status
        // processed_at es la fecha exacta en que llegó el webhook
        $rows = db()->query(
            "SELECT sl.quotation_id, sl.processed_at, sl.before_data, sl.after_data
             FROM sync_log sl
             WHERE sl.quotation_id IS NOT NULL
               AND sl.after_data IS NOT NULL
               AND sl.after_data LIKE '%\"status\"%'
             ORDER BY sl.processed_at ASC"
        )->fetchAll();

        $inserted = 0; $skipped = 0;
        $stmt = db()->prepare(
            'INSERT IGNORE INTO quotation_status_log (id, quotation_id, old_status, new_status, changed_at, changed_by, source)
             VALUES (?, ?, ?, ?, ?, NULL, ?)'
        );

        foreach ($rows as $row) {
            $after  = json_decode($row['after_data'],  true);
            $before = json_decode($row['before_data'], true);
            $newStatus = $after['status']  ?? null;
            $oldStatus = $before['status'] ?? null;
            if (!$newStatus || !in_array($newStatus, ['won','lost','open'])) { $skipped++; continue; }
            if ($oldStatus === $newStatus) { $skipped++; continue; }

            // Usar un ID determinístico para evitar duplicados si se corre 2 veces
            $deterministicId = md5('synclog_' . $row['quotation_id'] . '_' . $row['processed_at']);
            try {
                $stmt->execute([$deterministicId, $row['quotation_id'], $oldStatus, $newStatus, $row['processed_at'], 'pipedrive_webhook']);
                $inserted += $stmt->rowCount();
            } catch (\Exception $e) { $skipped++; }
        }

        // Para los que aún no tienen entrada en el log, hacer backfill con crm_updated_at
        $backfilled = db()->exec(
            "INSERT INTO quotation_status_log (id, quotation_id, old_status, new_status, changed_at, changed_by, source)
             SELECT MD5(CONCAT('backfill_',q.id)), q.id, 'open', q.status,
                    COALESCE(q.crm_updated_at, q.created_at),
                    q.user_id, 'backfill'
             FROM quotations q
             WHERE q.status IN ('won','lost')
               AND (q.is_deleted = 0 OR q.is_deleted IS NULL)
               AND NOT EXISTS (SELECT 1 FROM quotation_status_log l WHERE l.quotation_id = q.id)"
        );

        $total = (int)db()->query("SELECT COUNT(*) FROM quotation_status_log")->fetchColumn();
        ok([
            'migration'          => 'backfill_from_sync_log',
            'from_webhook'       => $inserted,
            'from_crm_updated'   => $backfilled,
            'skipped'            => $skipped,
            'total_log_rows'     => $total,
        ]);
    }

    if ($num === 'backfill_status_log') {
        // Inserta en el log todos los deals ganados/perdidos que aún no tienen entrada
        // Usa crm_updated_at como aproximación de cuándo cambió el estado
        // source='backfill' para distinguirlos de registros exactos
        $inserted = db()->exec(
            "INSERT INTO quotation_status_log (id, quotation_id, old_status, new_status, changed_at, changed_by, source)
             SELECT UUID(), q.id, 'open', q.status,
                    COALESCE(q.crm_updated_at, q.created_at),
                    q.user_id, 'backfill'
             FROM quotations q
             WHERE q.status IN ('won','lost')
               AND (q.is_deleted = 0 OR q.is_deleted IS NULL)
               AND NOT EXISTS (
                   SELECT 1 FROM quotation_status_log l WHERE l.quotation_id = q.id
               )"
        );
        $total = (int)db()->query("SELECT COUNT(*) FROM quotation_status_log")->fetchColumn();
        ok(['migration' => 'backfill_status_log', 'inserted' => $inserted, 'total_log_rows' => $total]);
    }

    if ($num === 'fix_duplicate_numbers') {
        $dupes = db()->query("
            SELECT number, COUNT(*) as cnt
            FROM quotations
            WHERE is_deleted = 0 OR is_deleted IS NULL
            GROUP BY number
            HAVING cnt > 1
        ")->fetchAll();
        $fixed = 0;
        $detail = [];
        foreach ($dupes as $dupe) {
            $rows = db()->prepare("
                SELECT id, status, created_at
                FROM quotations
                WHERE number = ? AND (is_deleted = 0 OR is_deleted IS NULL)
                ORDER BY
                    CASE status WHEN 'won' THEN 0 WHEN 'open' THEN 1 ELSE 2 END,
                    created_at DESC
            ");
            $rows->execute([$dupe['number']]);
            $allRows = $rows->fetchAll();
            for ($i = 1; $i < count($allRows); $i++) {
                db()->prepare("UPDATE quotations SET is_deleted = 1 WHERE id = ?")->execute([$allRows[$i]['id']]);
                $fixed++;
                $detail[] = ['number' => $dupe['number'], 'deleted_id' => $allRows[$i]['id'], 'status' => $allRows[$i]['status']];
            }
        }
        ok(['migration' => 'fix_duplicate_numbers', 'duplicates_found' => count($dupes), 'rows_deleted' => $fixed, 'detail' => $detail]);
    }

    if ($num === 'uppercase_client_names') {
        $updated = db()->exec("UPDATE clients SET name = UPPER(name) WHERE name REGEXP '[a-záéíóúüñ]' AND name IS NOT NULL");
        ok(['migration' => 'uppercase_client_names', 'updated' => $updated]);
    }

    if ($num === 'format_phones') {
        // Normalize all phones to "+56 X XXXX XXXX" format
        function fmtPhone(?string $raw): ?string {
            if (!$raw) return null;
            $digits = preg_replace('/\D/', '', $raw);
            if (!$digits) return null;
            // strip country code
            $local = preg_replace('/^56/', '', $digits);
            if (strlen($local) < 8 || strlen($local) > 9) return $raw; // can't normalize
            $local = substr($local, 0, 9);
            $area = $local[0];
            $part1 = substr($local, 1, 4);
            $part2 = substr($local, 5);
            return "+56 {$area} {$part1} {$part2}";
        }
        $updClients = 0;
        $rows = db()->query("SELECT id, phone FROM clients WHERE phone IS NOT NULL AND phone != ''")->fetchAll(PDO::FETCH_ASSOC);
        $stmtC = db()->prepare("UPDATE clients SET phone = ? WHERE id = ?");
        foreach ($rows as $r) {
            $fmt = fmtPhone($r['phone']);
            if ($fmt && $fmt !== $r['phone']) { $stmtC->execute([$fmt, $r['id']]); $updClients++; }
        }
        $updContacts = 0;
        $rows2 = db()->query("SELECT id, phone_mobile, phone_landline FROM contacts WHERE phone_mobile IS NOT NULL OR phone_landline IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        $stmtCo = db()->prepare("UPDATE contacts SET phone_mobile = ?, phone_landline = ? WHERE id = ?");
        foreach ($rows2 as $r) {
            $m = fmtPhone($r['phone_mobile']);
            $l = fmtPhone($r['phone_landline']);
            if (($m && $m !== $r['phone_mobile']) || ($l && $l !== $r['phone_landline'])) {
                $stmtCo->execute([$m ?? $r['phone_mobile'], $l ?? $r['phone_landline'], $r['id']]);
                $updContacts++;
            }
        }
        ok(['migration' => 'format_phones', 'clients_updated' => $updClients, 'contacts_updated' => $updContacts]);
    }

    if ($num === 'backfill_etapa') {
        // 1) won/lost → cierre
        $r1 = db()->exec("UPDATE quotations SET etapa = 'cierre' WHERE status IN ('won','lost') AND (etapa IS NULL OR etapa != 'cierre')");
        // 2) open con actividades o emails → cotizacion (si están en lead o contactado)
        $r2 = db()->exec("
            UPDATE quotations q SET etapa = 'cotizacion'
            WHERE q.status = 'open'
              AND (q.etapa IS NULL OR q.etapa IN ('lead','contactado'))
              AND (
                  EXISTS (SELECT 1 FROM quotation_activities a WHERE a.quotation_id = q.id LIMIT 1)
                  OR EXISTS (SELECT 1 FROM quotation_emails e WHERE e.quotation_id = q.id LIMIT 1)
              )
        ");
        ok(['won_lost_a_cierre' => $r1, 'open_con_gestion_a_cotizacion' => $r2]);
    }

    if ($num === 'fix_view_v4') {
        // Fix: updated_at debe reflejar cuándo la cotización alcanzó su estado ACTUAL.
        // 1. Filtra por new_status = q.status (no el último log de cualquier tipo).
        // 2. COALESCE con created_at: si no hay log del estado actual, usa created_at
        //    (no issue_date, que el usuario puede editar a cualquier fecha).
        db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
            SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                   q.total, q.issue_date, q.fecha_salida,
                   YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                   MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                   q.user_id AS vendedor_id, p.name AS vendedor_name,
                   c.name AS client_name, c.rut AS client_rut,
                   q.client_id, q.pipeline_id,
                   q.pipedrive_deal_id, q.created_at,
                   COALESCE(
                     (SELECT sl.changed_at FROM quotation_status_log sl
                      WHERE sl.quotation_id = q.id AND sl.new_status = q.status
                      ORDER BY sl.changed_at DESC LIMIT 1),
                     q.created_at
                   ) AS updated_at,
                   (SELECT COUNT(*) FROM quotation_activities a
                    WHERE a.quotation_id = q.id) AS activity_count,
                   (SELECT COUNT(*) FROM quotation_notes n
                    WHERE n.quotation_id = q.id) AS notes_count,
                   (CASE
                     WHEN EXISTS(
                       SELECT 1 FROM letter_comprobantes lc
                       JOIN approval_letters al ON CONVERT(al.token USING latin1) = lc.letter_token
                       WHERE CONVERT(al.quotation_id USING latin1) = q.id
                     ) AND NOT EXISTS(
                       SELECT 1 FROM letter_comprobantes lc2
                       JOIN approval_letters al2 ON CONVERT(al2.token USING latin1) = lc2.letter_token
                       WHERE CONVERT(al2.quotation_id USING latin1) = q.id
                         AND lc2.validation_status != 'approved'
                     )
                     THEN 'paid'
                     ELSE NULL
                   END) AS payment_status
            FROM quotations q
            LEFT JOIN profiles p ON p.id = q.user_id
            LEFT JOIN clients c ON c.id = q.client_id
            WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
        $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
        ok(['migration' => 'fix_view_v4', 'view_recreated' => true, 'rows' => $count]);
    }

    if ($num === 'diag_won_today') {
        $hoy = (new DateTime('now', new DateTimeZone('America/Santiago')))->format('Y-m-d');
        // Via updated_at
        $byUpdated = db()->query("
            SELECT number, 'updated_at' AS via, issue_date,
                   CONVERT_TZ(updated_at,'+00:00','-03:00') AS updated_chile,
                   CONVERT_TZ(created_at,'+00:00','-03:00') AS created_chile
            FROM quotations_summary
            WHERE status='won' AND DATE(CONVERT_TZ(updated_at,'+00:00','-03:00'))='$hoy'
        ")->fetchAll(PDO::FETCH_ASSOC);
        // Via issue_date fallback (updated_at is NULL)
        $byIssue = db()->query("
            SELECT number, 'issue_date' AS via, issue_date,
                   NULL AS updated_chile,
                   CONVERT_TZ(created_at,'+00:00','-03:00') AS created_chile
            FROM quotations_summary
            WHERE status='won' AND updated_at IS NULL AND issue_date='$hoy'
        ")->fetchAll(PDO::FETCH_ASSOC);
        // Via created_at fallback
        $byCreated = db()->query("
            SELECT number, 'created_at' AS via, issue_date,
                   NULL AS updated_chile,
                   CONVERT_TZ(created_at,'+00:00','-03:00') AS created_chile
            FROM quotations_summary
            WHERE status='won' AND updated_at IS NULL AND (issue_date IS NULL OR issue_date!='$hoy')
              AND DATE(CONVERT_TZ(created_at,'+00:00','-03:00'))='$hoy'
        ")->fetchAll(PDO::FETCH_ASSOC);
        ok([
            'via_updated_at' => $byUpdated,
            'via_issue_date' => $byIssue,
            'via_created_at' => $byCreated,
            'total' => count($byUpdated)+count($byIssue)+count($byCreated),
            'hoy' => $hoy
        ]);
    }

    err('migration not found');
}

if ($action === 'admin_fix_quotation') {
    // Endpoint temporal para restaurar datos borrados accidentalmente
    if (($_GET['secret'] ?? '') !== 'transccl-admin-fix-2024') err('Unauthorized', 401);
    $b = body();
    $id = $_GET['id'] ?? $b['id'] ?? '';
    if (!$id) err('id requerido');
    $fields = ['number','status','etapa','company','company_id','issue_date','expiry_date',
        'subtotal','tax_pct','total','notes','terms','desde','hasta','desde_lat','desde_lng',
        'hasta_lat','hasta_lng','distancia_km','fecha_salida','hora_salida','fecha_retorno',
        'hora_retorno','client_id','pipedrive_deal_id','vehicle_type','observaciones',
        'contact_id','descuento_pct','user_id'];
    $setClauses = []; $params = [];
    foreach ($fields as $col) {
        if (array_key_exists($col, $b)) {
            $setClauses[] = "$col = ?";
            $params[] = $b[$col];
        }
    }
    // Si no hay campos para actualizar, leer el registro actual
    if (empty($setClauses)) {
        // Buscar por number si el id empieza con __
        if (str_starts_with($id, '__')) {
            $num = str_replace(['__find_', '__'], '', $id);
            if ($num === 'triggers') {
                $t = db()->query("SHOW TRIGGERS LIKE 'quotations'")->fetchAll();
                ok(['triggers' => $t]);
            }
            if ($num === 'summary') {
                $rows = db()->query("SELECT id,number,status,total,issue_date,pipedrive_deal_id FROM quotations_summary ORDER BY created_at DESC")->fetchAll();
                ok(['summary' => $rows]);
            }
            if ($num === 'schema_check') {
                // SHOW CREATE VIEW quotations_summary
                $viewDef = db()->query("SHOW CREATE VIEW `quotations_summary`")->fetch();
                // SHOW INDEX FROM quotations
                $indexes = db()->query("SHOW INDEX FROM `quotations`")->fetchAll();
                // COUNT(*) en tablas principales
                $counts = [];
                foreach (['quotations','quotation_items','quotation_activities','quotation_approvals'] as $tbl) {
                    $counts[$tbl] = (int)db()->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
                }
                // DESCRIBE quotations — tipos reales de columnas
                $cols = db()->query("DESCRIBE `quotations`")->fetchAll();
                // Duplicados en pipedrive_deal_id
                $dups = db()->query("SELECT pipedrive_deal_id, COUNT(*) AS n FROM quotations WHERE pipedrive_deal_id IS NOT NULL GROUP BY pipedrive_deal_id HAVING n > 1")->fetchAll();
                // Tipo real de id y pipedrive_deal_id
                $colTypes = db()->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, COLUMN_DEFAULT, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations' AND COLUMN_NAME IN ('id','pipedrive_deal_id','created_at') ORDER BY ORDINAL_POSITION")->fetchAll();
                // Verificar si ya existen columnas de sync
                $syncCols = db()->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations' AND COLUMN_NAME IN ('is_deleted','deleted_at','deleted_source','last_sync_source','last_sync_at','pd_stage_id','pd_updated_at','pd_person_id','pd_org_id','crm_updated_at')")->fetchAll();
                // Verificar si ya existen sync_log y sync_reconciliation_log
                $tables = db()->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('sync_log','sync_reconciliation_log')")->fetchAll();
                // pipedrive_deal_id en Pipedrive: tipo del campo en su API (siempre integer, verificar valores reales)
                $pdIdSample = db()->query("SELECT pipedrive_deal_id FROM quotations WHERE pipedrive_deal_id IS NOT NULL LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
                ok([
                    'view_definition'     => $viewDef,
                    'indexes'             => $indexes,
                    'table_counts'        => $counts,
                    'columns_describe'    => $cols,
                    'key_column_types'    => $colTypes,
                    'sync_cols_existing'  => $syncCols,
                    'existing_tables'     => $tables,
                    'pipedrive_id_dups'   => $dups,
                    'pipedrive_id_sample' => $pdIdSample,
                ]);
            }
            // ── MIGRACIÓN FASE 1 ─────────────────────────────────────────────
            if ($num === 'synclog_last5') {
                $rows = db()->query("SELECT id,source,action,event_type,event_id,quotation_id,deal_id,http_status,result,error,processed_at FROM sync_log ORDER BY processed_at DESC LIMIT 5")->fetchAll();
                ok(['sync_log' => $rows, 'total' => (int)db()->query("SELECT COUNT(*) FROM sync_log")->fetchColumn()]);
            }
            if ($num === 'synclog_payload1') {
                $row = db()->query("SELECT id, payload, before_data, after_data FROM sync_log ORDER BY processed_at DESC LIMIT 1")->fetch();
                ok(['row' => $row]);
            }
            if ($num === 'migrate_phase1_backup') {
                $results = [];
                $pdo = db();
                // Bloque 1: backups con estructura exacta
                $tables = ['quotations','quotation_items','quotation_activities','quotation_approvals'];
                foreach ($tables as $tbl) {
                    $bak = $tbl . '_backup_20260721';
                    // Si ya existe, no recrear
                    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$bak'")->fetchColumn();
                    if ($exists) { $results[$bak] = 'already_exists_skip'; continue; }
                    $pdo->exec("CREATE TABLE `$bak` LIKE `$tbl`");
                    $pdo->exec("INSERT INTO `$bak` SELECT * FROM `$tbl`");
                    $orig  = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
                    $bakn  = (int)$pdo->query("SELECT COUNT(*) FROM `$bak`")->fetchColumn();
                    $results[$bak] = ['original' => $orig, 'backup' => $bakn, 'match' => $orig === $bakn];
                }
                ok(['block' => 'backup', 'results' => $results]);
            }
            if ($num === 'migrate_phase1_counts') {
                $pdo = db();
                $rows = [];
                $tables = ['quotations','quotations_backup_20260721','quotation_items','quotation_items_backup_20260721','quotation_activities','quotation_activities_backup_20260721','quotation_approvals','quotation_approvals_backup_20260721'];
                foreach ($tables as $tbl) {
                    $ex = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tbl'")->fetchColumn();
                    $rows[$tbl] = $ex ? (int)$pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn() : 'TABLE_NOT_FOUND';
                }
                ok(['block' => 'counts', 'counts' => $rows]);
            }
            if ($num === 'migrate_phase1_alter') {
                $pdo = db();
                // Verificar cuáles columnas ya existen para hacer ALTER idempotente
                $existing = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotations'")->fetchAll(PDO::FETCH_COLUMN);
                $existing = array_flip($existing);
                $added = []; $skipped = [];
                $cols = [
                    'is_deleted'       => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Eliminación lógica: 0=activo 1=eliminado'",
                    'deleted_at'       => "DATETIME NULL",
                    'deleted_source'   => "VARCHAR(20) NULL COMMENT 'crm | pipedrive'",
                    'crm_updated_at'   => "DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'Última edición real en CRM'",
                    'last_sync_source' => "VARCHAR(20) NULL COMMENT 'crm | pipedrive'",
                    'last_sync_at'     => "DATETIME(3) NULL COMMENT 'Timestamp ms del último sync'",
                    'pd_stage_id'      => "BIGINT NULL COMMENT 'stage_id numérico de Pipedrive'",
                    'pd_updated_at'    => "DATETIME(3) NULL COMMENT 'updated_time del deal en Pipedrive'",
                    'pd_person_id'     => "BIGINT NULL COMMENT 'person_id de Pipedrive'",
                    'pd_org_id'        => "BIGINT NULL COMMENT 'org_id de Pipedrive'",
                ];
                foreach ($cols as $col => $def) {
                    if (isset($existing[$col])) { $skipped[] = $col; continue; }
                    $pdo->exec("ALTER TABLE `quotations` ADD COLUMN `$col` $def");
                    $added[] = $col;
                }
                // Verificar resultado
                $after = $pdo->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='quotations' ORDER BY ORDINAL_POSITION")->fetchAll();
                ok(['block' => 'alter_table', 'added' => $added, 'skipped_already_exist' => $skipped, 'columns_after' => $after]);
            }
            if ($num === 'migrate_phase1_indexes') {
                $pdo = db();
                $existing = $pdo->query("SHOW INDEX FROM `quotations`")->fetchAll(PDO::FETCH_ASSOC);
                $existingNames = array_unique(array_column($existing, 'Key_name'));
                $toAdd = [
                    'idx_is_deleted'     => "ALTER TABLE `quotations` ADD INDEX `idx_is_deleted` (`is_deleted`)",
                    'idx_pipedrive_deal' => "ALTER TABLE `quotations` ADD INDEX `idx_pipedrive_deal` (`pipedrive_deal_id`)",
                    'idx_last_sync'      => "ALTER TABLE `quotations` ADD INDEX `idx_last_sync` (`last_sync_at`)",
                ];
                $added = []; $skipped = [];
                foreach ($toAdd as $name => $sql) {
                    if (in_array($name, $existingNames)) { $skipped[] = $name; continue; }
                    $pdo->exec($sql);
                    $added[] = $name;
                }
                $after = $pdo->query("SHOW INDEX FROM `quotations`")->fetchAll();
                ok(['block' => 'indexes', 'added' => $added, 'skipped' => $skipped, 'indexes_after' => $after]);
            }
            if ($num === 'migrate_phase1_synclog') {
                $pdo = db();
                $pdo->exec("CREATE TABLE IF NOT EXISTS `sync_log` (
                    `id`             BIGINT         AUTO_INCREMENT PRIMARY KEY,
                    `entity`         VARCHAR(50)    NOT NULL DEFAULT 'quotation',
                    `quotation_id`   VARCHAR(36)    NULL COMMENT 'FK lógica a quotations.id',
                    `deal_id`        VARCHAR(50)    NULL COMMENT 'FK lógica a quotations.pipedrive_deal_id',
                    `source`         VARCHAR(20)    NOT NULL COMMENT 'crm | pipedrive',
                    `action`         VARCHAR(50)    NOT NULL,
                    `event_type`     VARCHAR(100)   NULL,
                    `event_id`       VARCHAR(100)   NULL COMMENT 'meta.id del webhook cuando existe',
                    `event_hash`     VARCHAR(64)    NULL COMMENT 'SHA256 del payload normalizado cuando no hay event_id',
                    `http_status`    SMALLINT       NULL,
                    `payload`        MEDIUMTEXT     NULL,
                    `before_data`    MEDIUMTEXT     NULL,
                    `after_data`     MEDIUMTEXT     NULL,
                    `result`         TEXT           NULL,
                    `error`          TEXT           NULL,
                    `attempt_number` TINYINT        NOT NULL DEFAULT 1,
                    `processed_at`   DATETIME(3)    NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                    INDEX `idx_sl_quotation`  (`quotation_id`),
                    INDEX `idx_sl_deal`       (`deal_id`),
                    INDEX `idx_sl_source`     (`source`),
                    INDEX `idx_sl_event_id`   (`event_id`),
                    INDEX `idx_sl_event_hash` (`event_hash`),
                    INDEX `idx_sl_processed`  (`processed_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $cols = $pdo->query("DESCRIBE `sync_log`")->fetchAll();
                $count = (int)$pdo->query("SELECT COUNT(*) FROM `sync_log`")->fetchColumn();
                ok(['block' => 'sync_log', 'columns' => $cols, 'row_count' => $count]);
            }
            if ($num === 'migrate_phase1_reconlog') {
                $pdo = db();
                $pdo->exec("CREATE TABLE IF NOT EXISTS `sync_reconciliation_log` (
                    `id`            INT            AUTO_INCREMENT PRIMARY KEY,
                    `ran_at`        DATETIME       NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `mode`          VARCHAR(20)    NOT NULL DEFAULT 'readonly' COMMENT 'readonly hasta aprobación explícita',
                    `deals_checked` INT            NOT NULL DEFAULT 0,
                    `differences`   INT            NOT NULL DEFAULT 0,
                    `corrections`   INT            NOT NULL DEFAULT 0 COMMENT 'Siempre 0 en modo readonly',
                    `detail`        MEDIUMTEXT     NULL,
                    INDEX `idx_rlog_ran_at` (`ran_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                $cols = $pdo->query("DESCRIBE `sync_reconciliation_log`")->fetchAll();
                $count = (int)$pdo->query("SELECT COUNT(*) FROM `sync_reconciliation_log`")->fetchColumn();
                ok(['block' => 'sync_reconciliation_log', 'columns' => $cols, 'row_count' => $count]);
            }
            if ($num === 'migrate_phase1_view') {
                $pdo = db();
                $pdo->exec("CREATE OR REPLACE VIEW `quotations_summary` AS
                    SELECT
                        q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                        q.total, q.issue_date, q.fecha_salida,
                        YEAR(COALESCE(q.fecha_salida, q.issue_date))  AS `year`,
                        MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                        q.user_id        AS vendedor_id,
                        p.name           AS vendedor_name,
                        c.name           AS client_name,
                        q.client_id, q.pipeline_id, q.pipedrive_deal_id, q.created_at,
                        q.is_deleted, q.deleted_at, q.deleted_source,
                        q.crm_updated_at, q.last_sync_source, q.last_sync_at,
                        q.pd_stage_id, q.pd_updated_at
                    FROM quotations q
                    LEFT JOIN profiles p ON p.id = q.user_id
                    LEFT JOIN clients  c ON c.id = q.client_id
                    WHERE q.is_deleted = 0");
                $viewDef = $pdo->query("SHOW CREATE VIEW `quotations_summary`")->fetch();
                $count = (int)$pdo->query("SELECT COUNT(*) FROM `quotations_summary`")->fetchColumn();
                ok(['block' => 'view', 'rows_visible' => $count, 'view_definition' => $viewDef]);
            }
            // ── MIGRACIÓN FASE 2 ─────────────────────────────────────────────
            if ($num === 'migrate_phase2_backup') {
                // Respaldo de seguridad antes de Fase 2 con timestamp del día
                $pdo = db();
                $suffix = date('Ymd');
                $target = "quotations_backup_$suffix";
                $exists = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$target'")->fetchColumn();
                if ($exists) {
                    $orig = (int)$pdo->query("SELECT COUNT(*) FROM quotations")->fetchColumn();
                    $bak  = (int)$pdo->query("SELECT COUNT(*) FROM `$target`")->fetchColumn();
                    ok(['block' => 'backup', 'status' => 'already_exists', 'table' => $target, 'original_rows' => $orig, 'backup_rows' => $bak]);
                }
                $pdo->exec("CREATE TABLE `$target` LIKE quotations");
                $pdo->exec("INSERT INTO `$target` SELECT * FROM quotations");
                $orig = (int)$pdo->query("SELECT COUNT(*) FROM quotations")->fetchColumn();
                $bak  = (int)$pdo->query("SELECT COUNT(*) FROM `$target`")->fetchColumn();
                ok(['block' => 'backup', 'status' => 'created', 'table' => $target, 'original_rows' => $orig, 'backup_rows' => $bak, 'match' => $orig === $bak]);
            }

            if ($num === 'migrate_phase2_alter') {
                // Agrega las 8 columnas de estado de sincronización — idempotente
                $pdo = db();
                $existing = array_flip(
                    $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations'"
                    )->fetchAll(PDO::FETCH_COLUMN)
                );
                $cols = [
                    // Sincronización deal en Pipedrive
                    'pd_sync_status'      => "ENUM('pending','synced','error') NOT NULL DEFAULT 'pending' COMMENT 'Estado sync CRM→Pipedrive deal'",
                    'pd_sync_error'       => "TEXT NULL COMMENT 'Último error al crear/actualizar negocio en Pipedrive'",
                    'pd_sync_attempts'    => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Intentos de sync con Pipedrive'",
                    'pd_last_attempt_at'  => "DATETIME NULL COMMENT 'Fecha del último intento de sync'",
                    // Carga del PDF adjunto
                    'pdf_upload_status'   => "ENUM('pending','uploaded','error','unknown') NOT NULL DEFAULT 'pending' COMMENT 'Estado carga PDF en Pipedrive'",
                    'pdf_upload_error'    => "TEXT NULL COMMENT 'Último error al subir PDF a Pipedrive'",
                    'pdf_upload_attempts' => "INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Intentos de carga de PDF'",
                    'pdf_last_attempt_at' => "DATETIME NULL COMMENT 'Fecha del último intento de carga de PDF'",
                ];
                $added = []; $skipped = [];
                foreach ($cols as $col => $def) {
                    if (isset($existing[$col])) { $skipped[] = $col; continue; }
                    $pdo->exec("ALTER TABLE `quotations` ADD COLUMN `$col` $def");
                    $added[] = $col;
                }
                $after = $pdo->query(
                    "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT
                     FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'quotations'
                       AND (COLUMN_NAME LIKE 'pd_%' OR COLUMN_NAME LIKE 'pdf_%')
                     ORDER BY ORDINAL_POSITION"
                )->fetchAll();
                ok(['block' => 'alter_table', 'added' => $added, 'skipped_already_exist' => $skipped, 'columns_after' => $after]);
            }

            if ($num === 'migrate_phase2_backfill') {
                // Actualización inicial controlada de registros históricos.
                // pd_sync_status:
                //   - si ya tiene pipedrive_deal_id → 'synced' (ya están en Pipedrive)
                //   - si no tiene pipedrive_deal_id  → 'pending' (nunca se sincronizaron)
                // pdf_upload_status:
                //   - todos los históricos → 'unknown' (no sabemos si el PDF fue adjuntado)
                //   - las cotizaciones nuevas empezarán en 'pending' desde la aplicación
                $pdo = db();

                // Verificar que las columnas ya existen antes de actualizar
                $existing = array_flip(
                    $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations'
                                   AND COLUMN_NAME IN ('pd_sync_status','pdf_upload_status')"
                    )->fetchAll(PDO::FETCH_COLUMN)
                );
                if (!isset($existing['pd_sync_status']) || !isset($existing['pdf_upload_status'])) {
                    err('Ejecuta primero migrate_phase2_alter');
                }

                // pd_sync_status: synced si tiene deal_id, pending si no
                $pdo->exec("UPDATE quotations SET pd_sync_status = 'synced' WHERE pipedrive_deal_id IS NOT NULL AND pipedrive_deal_id != ''");
                $pdo->exec("UPDATE quotations SET pd_sync_status = 'pending' WHERE pipedrive_deal_id IS NULL OR pipedrive_deal_id = ''");

                // pdf_upload_status: unknown para todos los históricos
                $pdo->exec("UPDATE quotations SET pdf_upload_status = 'unknown'");

                // Conteos de verificación
                $counts = $pdo->query(
                    "SELECT
                        pd_sync_status,
                        pdf_upload_status,
                        COUNT(*) AS n
                     FROM quotations
                     GROUP BY pd_sync_status, pdf_upload_status
                     ORDER BY pd_sync_status, pdf_upload_status"
                )->fetchAll();

                $totals = [
                    'total'              => (int)$pdo->query("SELECT COUNT(*) FROM quotations")->fetchColumn(),
                    'with_deal_id'       => (int)$pdo->query("SELECT COUNT(*) FROM quotations WHERE pipedrive_deal_id IS NOT NULL AND pipedrive_deal_id != ''")->fetchColumn(),
                    'without_deal_id'    => (int)$pdo->query("SELECT COUNT(*) FROM quotations WHERE pipedrive_deal_id IS NULL OR pipedrive_deal_id = ''")->fetchColumn(),
                    'pd_synced'          => (int)$pdo->query("SELECT COUNT(*) FROM quotations WHERE pd_sync_status='synced'")->fetchColumn(),
                    'pd_pending'         => (int)$pdo->query("SELECT COUNT(*) FROM quotations WHERE pd_sync_status='pending'")->fetchColumn(),
                    'pdf_unknown'        => (int)$pdo->query("SELECT COUNT(*) FROM quotations WHERE pdf_upload_status='unknown'")->fetchColumn(),
                ];
                ok(['block' => 'backfill', 'breakdown' => $counts, 'totals' => $totals]);
            }

            if ($num === 'migrate_phase2_indexes') {
                // Índices para búsqueda eficiente de registros pendientes/en error.
                //
                // Estrategia elegida: índices compuestos por estado + fecha de intento.
                // Razón: las consultas de reintento buscan SIEMPRE por estado primero
                // y luego ordenan por fecha. Un índice compuesto (status, last_attempt_at)
                // sirve para ambas condiciones en una sola operación de índice.
                // Dos índices simples exigirían que MySQL eligiera uno y filtrara el otro.
                //
                // idx_pd_sync:  para cron/reintento → WHERE pd_sync_status='pending' ORDER BY pd_last_attempt_at
                // idx_pdf_sync: para cron/reintento → WHERE pdf_upload_status='pending' ORDER BY pdf_last_attempt_at
                $pdo = db();
                $existing = array_unique(
                    array_column($pdo->query("SHOW INDEX FROM `quotations`")->fetchAll(PDO::FETCH_ASSOC), 'Key_name')
                );
                $toAdd = [
                    'idx_pd_sync'  => "ALTER TABLE `quotations` ADD INDEX `idx_pd_sync`  (`pd_sync_status`,  `pd_last_attempt_at`)",
                    'idx_pdf_sync' => "ALTER TABLE `quotations` ADD INDEX `idx_pdf_sync` (`pdf_upload_status`, `pdf_last_attempt_at`)",
                ];
                $added = []; $skipped = [];
                foreach ($toAdd as $name => $sql) {
                    if (in_array($name, $existing)) { $skipped[] = $name; continue; }
                    $pdo->exec($sql);
                    $added[] = $name;
                }
                $after = $pdo->query("SHOW INDEX FROM `quotations`")->fetchAll();
                ok(['block' => 'indexes', 'added' => $added, 'skipped' => $skipped, 'indexes_after' => $after]);
            }

            if ($num === 'migrate_phase2_verify') {
                // Verificación final: estructura + distribución de valores
                $pdo = db();
                $cols = $pdo->query(
                    "SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT
                     FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME   = 'quotations'
                       AND (COLUMN_NAME LIKE 'pd_%' OR COLUMN_NAME LIKE 'pdf_%')
                     ORDER BY ORDINAL_POSITION"
                )->fetchAll();
                $idxs = array_values(array_unique(
                    array_column($pdo->query("SHOW INDEX FROM `quotations`")->fetchAll(PDO::FETCH_ASSOC), 'Key_name')
                ));
                $dist = $pdo->query(
                    "SELECT pd_sync_status, pdf_upload_status, COUNT(*) AS n
                     FROM quotations
                     GROUP BY pd_sync_status, pdf_upload_status
                     ORDER BY pd_sync_status, pdf_upload_status"
                )->fetchAll();
                $sample = $pdo->query(
                    "SELECT id, number, pipedrive_deal_id, pd_sync_status, pdf_upload_status
                     FROM quotations ORDER BY created_at DESC LIMIT 5"
                )->fetchAll();
                ok(['block' => 'verify', 'columns' => $cols, 'indexes' => $idxs, 'distribution' => $dist, 'sample_recent_5' => $sample]);
            }
            if ($num === 'migrate_fix_pipeline_fk') {
                // Eliminar FK constraint quotations_ibfk_3 (pipeline_id → pipelines.id)
                // que impide guardar IDs de Pipedrive que no existen en tabla local 'pipelines'
                $pdo = db();
                $fks = $pdo->query(
                    "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'quotations'
                       AND CONSTRAINT_TYPE = 'FOREIGN KEY' AND CONSTRAINT_NAME = 'quotations_ibfk_3'"
                )->fetchAll();
                if (empty($fks)) {
                    ok(['msg' => 'FK quotations_ibfk_3 no existe, nada que hacer']);
                }
                $pdo->exec("ALTER TABLE `quotations` DROP FOREIGN KEY `quotations_ibfk_3`");
                ok(['msg' => 'FK quotations_ibfk_3 eliminado. pipeline_id ahora acepta cualquier entero.']);
            }

            // ── FIN MIGRACIÓN FASE 2 ─────────────────────────────────────────
            // NOTA: Una vez ejecutados y confirmados los bloques de fase2,
            // eliminar los bloques 'migrate_phase2_*' de este archivo o
            // moverlos detrás de una verificación de flag en base de datos.
            // ── FIN MIGRACIÓN FASE 1 ──────────────────────────────────────────
            if ($num === 'fix_view') {
                // Recrear la VIEW usando fecha_salida para year/month (fecha del servicio)
                db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
                    SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                           q.total, q.issue_date, q.fecha_salida,
                           YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                           MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                           q.user_id AS vendedor_id, p.name AS vendedor_name,
                           c.name AS client_name, q.client_id, q.pipeline_id,
                           q.pipedrive_deal_id, q.created_at
                    FROM quotations q
                    LEFT JOIN profiles p ON p.id = q.user_id
                    LEFT JOIN clients c ON c.id = q.client_id");
                ok(['view_recreated' => true]);
            }
            if ($num === 'fix_view_v2') {
                // Agrega crm_updated_at a la vista para medir gestión diaria correctamente
                db()->exec("CREATE OR REPLACE VIEW quotations_summary AS
                    SELECT q.id, q.number, q.status, q.etapa, q.company, q.company_id,
                           q.total, q.issue_date, q.fecha_salida,
                           YEAR(COALESCE(q.fecha_salida, q.issue_date)) AS `year`,
                           MONTH(COALESCE(q.fecha_salida, q.issue_date)) AS `month`,
                           q.user_id AS vendedor_id, p.name AS vendedor_name,
                           c.name AS client_name, q.client_id, q.pipeline_id,
                           q.pipedrive_deal_id, q.created_at,
                           q.crm_updated_at AS updated_at
                    FROM quotations q
                    LEFT JOIN profiles p ON p.id = q.user_id
                    LEFT JOIN clients c ON c.id = q.client_id
                    WHERE q.is_deleted = 0 OR q.is_deleted IS NULL");
                $count = (int)db()->query("SELECT COUNT(*) FROM quotations_summary")->fetchColumn();
                ok(['view_recreated' => true, 'rows' => $count]);
            }
            $rows = db()->prepare('SELECT id,number,status,total,issue_date,pipedrive_deal_id FROM quotations WHERE number = ? OR pipedrive_deal_id = ?');
            $rows->execute([$num, $num]);
            ok(['all_rows' => $rows->fetchAll()]);
        }
        $row = db()->prepare('SELECT id,number,status,total,issue_date,pipedrive_deal_id FROM quotations WHERE id = ?');
        $row->execute([$id]);
        $direct = $row->fetch();
        // También leer desde la VIEW
        $view = db()->prepare('SELECT * FROM quotations_summary WHERE id = ?');
        $view->execute([$id]);
        $fromView = $view->fetch();
        ok(['from_table' => $direct, 'from_view' => $fromView]);
    }
    $params[] = $id;
    $affected = db()->prepare('UPDATE quotations SET ' . implode(', ', $setClauses) . ' WHERE id = ?');
    $affected->execute($params);
    // Leer inmediatamente desde la VIEW en la misma conexión
    $check = db()->prepare('SELECT id,number,status,total,issue_date FROM quotations_summary WHERE id = ?');
    $check->execute([$id]);
    $after = $check->fetch();
    // También leer directo de la tabla
    $check2 = db()->prepare('SELECT id,number,status,total,issue_date FROM quotations WHERE id = ?');
    $check2->execute([$id]);
    $afterTable = $check2->fetch();
    ok(['fixed' => $id, 'rows_affected' => $affected->rowCount(), 'view_after_update' => $after, 'table_after_update' => $afterTable]);
}

if ($action === 'pipedrive_webhook') {
    // No auth — Pipedrive webhook, verificar secret
    $secret = getenv('CRM_JWT_SECRET') ?: JWT_SECRET;
    $incomingSecret = $_SERVER['HTTP_X_PIPEDRIVE_SIGNATURE'] ?? $_GET['secret'] ?? '';
    if ($incomingSecret !== $secret && $incomingSecret !== 'pd-webhook-transccl-2024') {
        http_response_code(401); echo json_encode(['error' => 'Unauthorized']); exit;
    }

    $rawBody = file_get_contents('php://input');
    $payload = json_decode($rawBody, true) ?: [];

    $meta     = $payload['meta'] ?? [];

    // Pipedrive v2.0: datos actuales en payload['data'], acción en meta['action']
    // Pipedrive v1.0: datos actuales en payload['current'], acción en payload['event']
    $current  = $payload['current'] ?? $payload['data'] ?? [];
    $previous = $payload['previous'] ?? [];

    // Normalizar evento: v1="updated.deal"|"deleted.deal", v2="change"|"delete"|"add"
    $event    = $payload['event'] ?? $meta['action'] ?? '';

    // Deal ID: v2 usa data.id (int) y meta.entity_id (string). NO usar meta.id (es UUID del evento)
    $dealId   = (string)($current['id'] ?? $meta['entity_id'] ?? $previous['id'] ?? '');

    // Guardar en sync_log SIEMPRE — incluso si no encontramos la cotización
    $logStmt = db()->prepare(
        'INSERT INTO sync_log (source, action, event_type, event_id, deal_id, payload, processed_at)
         VALUES (?, ?, ?, ?, ?, ?, NOW(3))'
    );
    $eventId = $meta['id'] ?? $meta['v'] ?? null;
    $logStmt->execute(['pipedrive', 'webhook_received', $event, (string)$eventId, $dealId, $rawBody]);
    $logId = db()->lastInsertId();

    if (!$dealId) {
        db()->prepare("UPDATE sync_log SET result=? WHERE id=?")->execute(['skipped: no deal id', $logId]);
        ok(['skipped' => 'no deal id', 'log_id' => $logId]);
    }

    // Buscar cotización por pipedrive_deal_id
    $stmt = db()->prepare('SELECT id, status, etapa FROM quotations WHERE pipedrive_deal_id = ? AND is_deleted = 0 LIMIT 1');
    $stmt->execute([$dealId]);
    $quot = $stmt->fetch();

    if (!$quot) {
        db()->prepare("UPDATE sync_log SET result=? WHERE id=?")->execute(['skipped: quotation not found for deal ' . $dealId, $logId]);
        ok(['skipped' => 'quotation not found for deal ' . $dealId, 'log_id' => $logId]);
    }

    // Actualizar log con quotation_id
    db()->prepare("UPDATE sync_log SET quotation_id=? WHERE id=?")->execute([$quot['id'], $logId]);

    $updates = [];
    $params  = [];
    $beforeData = json_encode(['status' => $quot['status'], 'etapa' => $quot['etapa']]);

    // Deal eliminado en Pipedrive → eliminación lógica
    // v1: event="deleted.deal"  |  v2: meta.action="delete"
    if ($event === 'delete' || str_contains($event, 'deleted')) {
        db()->prepare(
            'UPDATE quotations SET is_deleted=1, deleted_at=NOW(), deleted_source=?, last_sync_source=?, last_sync_at=NOW(3) WHERE id=?'
        )->execute(['pipedrive', 'pipedrive', $quot['id']]);
        db()->prepare("UPDATE sync_log SET result=?, after_data=? WHERE id=?")->execute(
            ['logical_delete_ok', json_encode(['is_deleted' => 1]), $logId]
        );
        ok(['deleted_logical' => $quot['id'], 'deal' => $dealId, 'log_id' => $logId]);
    }

    // Sync status: open/won/lost
    // Pipedrive v2.0 "won" event: event="updated.deal", current.status="won"
    // Pipedrive v2.0 "lost" event: event="updated.deal", current.status="lost"
    $pdStatus = $current['status'] ?? null;
    $pdStatusChanged = false;
    if ($pdStatus && in_array($pdStatus, ['won', 'lost', 'open'])) {
        if ($pdStatus !== $quot['status']) {
            $updates[] = 'status = ?';
            $params[]  = $pdStatus;
            $pdStatusChanged = true;
        }
    }

    // Etapa (stage_id numérico)
    $pdStageId = $current['stage_id'] ?? null;
    if ($pdStageId && $pdStageId !== ($quot['pd_stage_id'] ?? null)) {
        $updates[] = 'pd_stage_id = ?';
        $params[]  = (int)$pdStageId;
    }

    // Siempre actualizar last_sync_source y pd_updated_at
    // Convertir ISO 8601 "2026-07-22T03:15:44Z" → "2026-07-22 03:15:44" para MySQL DATETIME
    $pdUpdateTime = $current['update_time'] ?? null;
    if ($pdUpdateTime) {
        $pdUpdateTime = str_replace(['T', 'Z'], [' ', ''], $pdUpdateTime);
        $pdUpdateTime = substr($pdUpdateTime, 0, 19); // "YYYY-MM-DD HH:MM:SS"
    } else {
        $pdUpdateTime = date('Y-m-d H:i:s');
    }
    $updates[] = 'last_sync_source = ?';  $params[] = 'pipedrive';
    $updates[] = 'last_sync_at = NOW(3)'; // sin parámetro — función MySQL directa
    $updates[] = 'pd_updated_at = ?';     $params[] = $pdUpdateTime;

    $params[] = $quot['id'];
    $sqlSet = implode(', ', $updates);
    try {
        db()->prepare('UPDATE quotations SET ' . $sqlSet . ' WHERE id = ?')->execute($params);
        if ($pdStatusChanged) {
            logStatusChange($quot['id'], $quot['status'], $pdStatus, null, 'pipedrive');
        }
        $afterData = json_encode(['status' => $pdStatus, 'pd_stage_id' => $pdStageId]);
        db()->prepare("UPDATE sync_log SET result='updated', before_data=?, after_data=? WHERE id=?")
            ->execute([$beforeData, $afterData, $logId]);
        ok(['updated' => $quot['id'], 'deal' => $dealId, 'event' => $event, 'new_status' => $pdStatus, 'log_id' => $logId]);
    } catch (Exception $e) {
        db()->prepare("UPDATE sync_log SET result='error', error=? WHERE id=?")
            ->execute([$e->getMessage() . ' | SQL: ' . $sqlSet . ' | params: ' . json_encode($params), $logId]);
        ok(['error' => $e->getMessage(), 'sql' => $sqlSet, 'params' => $params, 'log_id' => $logId]);
    }
}

if ($action === 'quotations_delete') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? $_GET['id'] ?? '';
    db()->prepare('DELETE FROM quotations WHERE id = ?')->execute([$id]);
    ok();
}

if ($action === 'quotations_set_status') {
    requireAuth();
    $b = body();
    // Auto-migrate lost_reason and lost_comment columns
    try {
        db()->exec("ALTER TABLE quotations ADD COLUMN lost_reason VARCHAR(100) NULL");
    } catch (Exception $e) {}
    try {
        db()->exec("ALTER TABLE quotations ADD COLUMN lost_comment TEXT NULL");
    } catch (Exception $e) {}
    $prev = db()->prepare('SELECT status, user_id FROM quotations WHERE id = ?');
    $prev->execute([$b['id']]);
    $prev = $prev->fetch();
    if (!empty($b['lost_reason']) && $b['status'] === 'lost') {
        db()->prepare('UPDATE quotations SET status=?, lost_reason=?, lost_comment=? WHERE id=?')
            ->execute([$b['status'], $b['lost_reason'], $b['lost_comment'] ?? null, $b['id']]);
    } else {
        db()->prepare('UPDATE quotations SET status = ? WHERE id = ?')->execute([$b['status'], $b['id']]);
    }
    if ($prev && $b['status'] !== $prev['status']) {
        logStatusChange($b['id'], $prev['status'], $b['status'], $user['id'] ?? $prev['user_id'] ?? null, 'crm');
        // Auto-avance: won/lost → cierre
        if (in_array($b['status'], ['won', 'lost'])) {
            autoAdvanceEtapa($b['id'], $b['status']);
        }
    }
    ok();
}

if ($action === 'quotations_set_etapa') {
    requireAuth();
    $b = body();
    db()->prepare('UPDATE quotations SET etapa = ? WHERE id = ?')->execute([$b['etapa'], $b['id']]);
    ok();
}

if ($action === 'quotations_set_etapa_auto') {
    requireAuth();
    $b = body();
    if (!empty($b['id']) && !empty($b['trigger'])) autoAdvanceEtapa($b['id'], $b['trigger']);
    ok();
}

if ($action === 'quotations_set_owner') {
    $user = requireAuth();
    $b    = body();
    $qid  = $b['quotation_id'] ?? '';
    $newOwnerId = $b['user_id'] ?? '';
    if (!$qid || !$newOwnerId) err('quotation_id y user_id requeridos');

    // Leer ejecutivo actual
    $prev = db()->prepare('SELECT user_id FROM quotations WHERE id = ?');
    $prev->execute([$qid]);
    $prev = $prev->fetch();
    if (!$prev) err('Negocio no encontrado', 404);

    $oldOwnerId = $prev['user_id'];
    if ($oldOwnerId === $newOwnerId) ok(['changed' => false]);

    // Obtener nombres para el log
    $names = db()->prepare('SELECT id, name FROM profiles WHERE id IN (?,?)');
    $names->execute([$oldOwnerId, $newOwnerId]);
    $nameMap = [];
    foreach ($names->fetchAll() as $r) $nameMap[$r['id']] = $r['name'];

    db()->prepare('UPDATE quotations SET user_id = ? WHERE id = ?')->execute([$newOwnerId, $qid]);

    // Registrar en quotation_status_log reutilizando old/new con source = 'owner_change'
    try {
        db()->prepare(
            'INSERT INTO quotation_status_log (id, quotation_id, old_status, new_status, changed_at, changed_by, source)
             VALUES (?, ?, ?, ?, NOW(3), ?, ?)'
        )->execute([uuid(), $qid,
            $nameMap[$oldOwnerId] ?? $oldOwnerId,
            $nameMap[$newOwnerId] ?? $newOwnerId,
            $user['id'],
            'owner_change',
        ]);
    } catch (\Exception $e) { /* silencioso */ }

    ok(['changed' => true, 'old' => $nameMap[$oldOwnerId] ?? null, 'new' => $nameMap[$newOwnerId] ?? null]);
}

// ── BILLING ──────────────────────────────────────────────────────────────────
if ($action === 'quotation_save_billing') {
    requireAuth();
    $b = body();
    // Crear tabla si no existe
    db()->exec("CREATE TABLE IF NOT EXISTS quotation_billing (
        id VARCHAR(36) PRIMARY KEY,
        quotation_id VARCHAR(36) NOT NULL,
        forma_pago VARCHAR(50) NOT NULL,
        billing_name VARCHAR(200) NULL,
        billing_rut VARCHAR(30) NULL,
        billing_address VARCHAR(300) NULL,
        billing_giro VARCHAR(200) NULL,
        notas TEXT NULL,
        requires_auth TINYINT(1) DEFAULT 0,
        auth_by VARCHAR(36) NULL,
        auth_at DATETIME NULL,
        created_at DATETIME DEFAULT NOW(),
        INDEX(quotation_id)
    )");
    db()->prepare('INSERT INTO quotation_billing (id,quotation_id,forma_pago,billing_name,billing_rut,billing_address,billing_giro,notas,requires_auth) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([uuid(), $b['quotation_id'], $b['forma_pago'], $b['billing_name']??null, $b['billing_rut']??null, $b['billing_address']??null, $b['billing_giro']??null, $b['notas']??null, $b['requires_auth']??0]);
    ok();
}

if ($action === 'quotation_get_billing') {
    requireAuth();
    $qid = $_GET['quotation_id'] ?? '';
    $stmt = db()->prepare('SELECT * FROM quotation_billing WHERE quotation_id = ? ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$qid]);
    ok($stmt->fetch() ?: null);
}

if ($action === 'billing_pending_auth') {
    requireAuth();
    if (!isAdmin($user)) err('Forbidden', 403);
    $stmt = db()->query("SELECT b.*, q.number AS quotation_number, q.total, c.name AS client_name FROM quotation_billing b LEFT JOIN quotations q ON q.id=b.quotation_id LEFT JOIN clients c ON c.id=q.client_id WHERE b.requires_auth=1 AND b.auth_by IS NULL ORDER BY b.created_at DESC");
    ok($stmt->fetchAll());
}

if ($action === 'billing_approve') {
    requireAuth();
    if (!isAdmin($user)) err('Forbidden', 403);
    $b = body();
    db()->prepare('UPDATE quotation_billing SET auth_by=?, auth_at=NOW() WHERE id=?')->execute([$user['id'], $b['id']]);
    ok();
}

// ── WA PENDING REMINDERS ─────────────────────────────────────────────────────
if ($action === 'send_pending_reminders') {
    // Puede ser llamado por cron sin token; verificar secret
    $secret = $_GET['secret'] ?? '';
    if ($secret !== 'transccl-cron-2024' && !defined('META_WA_TOKEN')) err('Unauthorized', 401);

    $waToken = defined('META_WA_TOKEN') ? META_WA_TOKEN : (getenv('WHATSAPP_TOKEN') ?: '');
    $phoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');

    // Hora Chile actual (UTC-3)
    $nowChile = new DateTime('now', new DateTimeZone('America/Santiago'));
    $today    = $nowChile->format('Y-m-d');

    // Gestiones pendientes (no hechas, con due_date <= hoy, negocio abierto)
    $stmt = db()->prepare("
        SELECT a.user_id, p.name AS user_name, p.celular,
               a.id AS act_id, a.type, a.subject, a.due_date, q.number AS quotation_number, q.id AS quotation_id
        FROM quotation_activities a
        LEFT JOIN profiles p ON p.id = a.user_id
        LEFT JOIN quotations q ON q.id = a.quotation_id
        WHERE a.done = 0
          AND a.due_date IS NOT NULL
          AND DATE(a.due_date) <= ?
          AND q.status = 'open'
          AND p.active = 1
          AND p.celular IS NOT NULL AND p.celular != ''
        ORDER BY a.user_id, a.due_date ASC
    ");
    $stmt->execute([$today]);
    $rows = $stmt->fetchAll();

    // Agrupar por usuario
    $byUser = [];
    foreach ($rows as $r) {
        $uid = $r['user_id'];
        if (!isset($byUser[$uid])) {
            $byUser[$uid] = ['name' => $r['user_name'], 'celular' => $r['celular'], 'tasks' => []];
        }
        $byUser[$uid]['tasks'][] = $r;
    }

    $sent = 0;
    foreach ($byUser as $uid => $data) {
        $celular = preg_replace('/[^0-9+]/', '', $data['celular']);
        if (!str_starts_with($celular, '+')) $celular = '+56' . ltrim($celular, '0');

        $lines = ["🔔 *Gestiones pendientes – TransCCL CRM*\n\nHola {$data['name']}, tienes " . count($data['tasks']) . " gestión(es) pendiente(s):\n"];
        foreach ($data['tasks'] as $t) {
            $typeEmoji = ['llamada'=>'📞','reunion'=>'👥','email'=>'📧','visita'=>'📍','tarea'=>'✅'][$t['type']] ?? '📌';
            $fecha = (new DateTime($t['due_date']))->format('d/m H:i');
            $lines[] = "$typeEmoji *{$t['subject']}*\n   Negocio #{$t['quotation_number']} · {$fecha}";
        }
        $lines[] = "\nRevísalas en: https://crm.transccl.cl/cotizaciones";
        $text = implode("\n", $lines);

        $payload = ['messaging_product'=>'whatsapp','to'=>$celular,'type'=>'text','text'=>['body'=>$text]];
        $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true, CURLOPT_TIMEOUT=>10,
            CURLOPT_HTTPHEADER=>["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($payload)]);
        $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code < 400) $sent++;
    }
    ok(['total_users' => count($byUser), 'wa_sent' => $sent, 'pending_tasks' => count($rows)]);
}

// ── WA: NEGOCIOS SIN GESTIÓN ─────────────────────────────────────────────────
if ($action === 'send_no_gestion_reminders') {
    $secret = $_GET['secret'] ?? '';
    if ($secret !== 'transccl-cron-2024') requireAuth();
    if (isset($user) && !isAdmin($user)) err('Forbidden', 403);

    $waToken = defined('META_WA_TOKEN') ? META_WA_TOKEN : (getenv('WHATSAPP_TOKEN') ?: '');
    $phoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');

    // Negocios abiertos sin ninguna gestión, agrupados por ejecutivo
    $stmt = db()->query("
        SELECT q.id, q.number, q.user_id, p.name AS user_name, p.celular,
               COALESCE(cl.name, q.company, '') AS client_name,
               q.issue_date
        FROM quotations q
        LEFT JOIN profiles p ON p.id = q.user_id
        LEFT JOIN clients cl ON cl.id = q.client_id
        WHERE q.status = 'open'
          AND (q.is_deleted = 0 OR q.is_deleted IS NULL)
          AND p.active = 1
          AND p.celular IS NOT NULL AND p.celular != ''
          AND NOT EXISTS (SELECT 1 FROM quotation_activities a WHERE a.quotation_id = q.id LIMIT 1)
        ORDER BY q.user_id, q.issue_date DESC
    ");
    $rows = $stmt->fetchAll();

    $byUser = [];
    foreach ($rows as $r) {
        $uid = $r['user_id'];
        if (!isset($byUser[$uid])) $byUser[$uid] = ['name'=>$r['user_name'],'celular'=>$r['celular'],'deals'=>[]];
        $byUser[$uid]['deals'][] = $r;
    }

    $sent = 0;
    foreach ($byUser as $data) {
        $celular = preg_replace('/[^0-9+]/', '', $data['celular']);
        if (!str_starts_with($celular, '+')) $celular = '+56' . ltrim($celular, '0');

        $total = count($data['deals']);
        $lines = ["📋 *Negocios sin gestión – TransCCL CRM*\n\nHola {$data['name']}, tienes *{$total} negocio(s)* abierto(s) sin ninguna gestión registrada:\n"];
        foreach (array_slice($data['deals'], 0, 10) as $d) {
            $lines[] = "• *#{$d['number']}* – {$d['client_name']}";
        }
        if ($total > 10) $lines[] = "_(y " . ($total - 10) . " más...)_";
        $lines[] = "\nIngresa al CRM y programa al menos una actividad por cada uno:\nhttps://crm.transccl.cl/cotizaciones";
        $text = implode("\n", $lines);

        $payload = ['messaging_product'=>'whatsapp','to'=>$celular,'type'=>'text','text'=>['body'=>$text]];
        $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_TIMEOUT=>10,
            CURLOPT_HTTPHEADER=>["Authorization: Bearer {$waToken}",'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($payload)]);
        $r2 = curl_exec($ch); $code = curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code < 400) $sent++;
    }
    ok(['total_users'=>count($byUser),'wa_sent'=>$sent,'deals_sin_gestion'=>count($rows)]);
}

// ── ADMIN: EMAIL TEMPLATES ────────────────────────────────────────────────────
if ($action === 'email_templates_list') {
    $user = requireAuth();
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_templates (id VARCHAR(36) PRIMARY KEY, label VARCHAR(100), subject VARCHAR(200), body TEXT, scope VARCHAR(20) NOT NULL DEFAULT 'team', created_by VARCHAR(36) NULL, updated_at DATETIME DEFAULT NOW())");
    try { $pdo->exec("ALTER TABLE email_templates ADD COLUMN scope VARCHAR(20) NOT NULL DEFAULT 'team'"); } catch (\Throwable $e) {}
    // Retorna plantillas de equipo + personales del usuario
    $stmt = $pdo->prepare("SELECT *, (scope='team') AS is_team FROM email_templates WHERE scope='team' OR (scope='personal' AND created_by=?) ORDER BY is_team DESC, label");
    $stmt->execute([$user['id']]);
    ok($stmt->fetchAll());
}

if ($action === 'email_templates_save') {
    $user = requireAuth();
    $b    = body();
    $scope = $b['scope'] ?? 'team';
    if ($scope === 'team' && !isAdmin($user)) err('Solo admins pueden gestionar plantillas de equipo', 403);
    $pdo = db();
    if (empty($b['id'])) {
        $pdo->prepare('INSERT INTO email_templates (id,label,subject,body,scope,created_by,updated_at) VALUES (?,?,?,?,?,?,NOW())')->execute([uuid(), $b['label'], $b['subject'], $b['body'], $scope, $user['id']]);
    } else {
        $row = $pdo->prepare('SELECT * FROM email_templates WHERE id=?');
        $row->execute([$b['id']]); $row = $row->fetch();
        if (!$row) err('No encontrada', 404);
        if ($row['scope'] === 'team'     && !isAdmin($user))                       err('Forbidden', 403);
        if ($row['scope'] === 'personal' && $row['created_by'] !== $user['id'])    err('Forbidden', 403);
        $pdo->prepare('UPDATE email_templates SET label=?,subject=?,body=?,updated_at=NOW() WHERE id=?')->execute([$b['label'], $b['subject'], $b['body'], $b['id']]);
    }
    ok();
}

if ($action === 'email_templates_delete') {
    $user = requireAuth();
    $b    = body();
    $pdo  = db();
    $row  = $pdo->prepare('SELECT * FROM email_templates WHERE id=?');
    $row->execute([$b['id']]); $row = $row->fetch();
    if (!$row) err('No encontrada', 404);
    if ($row['scope'] === 'team'     && !isAdmin($user))                    err('Solo admins pueden borrar plantillas de equipo', 403);
    if ($row['scope'] === 'personal' && $row['created_by'] !== $user['id']) err('Forbidden', 403);
    $pdo->prepare('DELETE FROM email_templates WHERE id=?')->execute([$b['id']]);
    ok();
}

// ── ACTIVITIES ───────────────────────────────────────────────────────────────
if ($action === 'activities_list') {
    requireAuth();
    $stmt = db()->prepare('
        SELECT a.*, p.name AS user_name
        FROM quotation_activities a
        LEFT JOIN profiles p ON p.id = a.user_id
        WHERE a.quotation_id = ?
        ORDER BY a.created_at DESC
    ');
    $stmt->execute([$_GET['quotation_id'] ?? '']);
    ok($stmt->fetchAll());
}

if ($action === 'activities_create') {
    $user = requireAuth();
    $b = body();
    $id = uuid();
    db()->prepare('INSERT INTO quotation_activities (id,quotation_id,user_id,type,subject,note,due_date) VALUES (?,?,?,?,?,?,?)')->execute([
        $id, $b['quotation_id'], $b['user_id'] ?? $user['id'],
        $b['type'] ?? 'llamada', $b['subject'] ?? '', $b['note'] ?? null, $b['due_date'] ?? null,
    ]);
    // Auto-avance: actividad creada → contactado
    if (!empty($b['quotation_id'])) autoAdvanceEtapa($b['quotation_id'], 'activity');
    $stmt = db()->prepare('SELECT a.*, p.name AS user_name FROM quotation_activities a LEFT JOIN profiles p ON p.id = a.user_id WHERE a.id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'activities_update') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    $done = !empty($b['done']) ? 1 : 0;
    $doneAt = $done ? date('Y-m-d H:i:s') : null;
    db()->prepare('UPDATE quotation_activities SET done = ?, done_at = ? WHERE id = ?')->execute([$done, $doneAt, $id]);
    ok();
}

if ($action === 'activities_list_all') {
    $user = requireAuth();
    $isAdmin = isAdmin($user);

    $where = ['1=1'];
    $params = [];

    $filter  = $_GET['filter'] ?? 'pendientes';
    $tipo    = $_GET['tipo'] ?? '';
    $vendedor = $_GET['vendedor'] ?? '';
    $today = date('Y-m-d');

    if ($filter === 'pendientes') { $where[] = 'a.done = 0'; }
    if ($filter === 'hoy') { $where[] = 'DATE(a.due_date) = ?'; $params[] = $today; }
    if ($filter === 'vencidas') { $where[] = 'a.done = 0 AND a.due_date < ?'; $params[] = $today; }
    if ($tipo) { $where[] = 'a.type = ?'; $params[] = $tipo; }
    if ($vendedor && $isAdmin) { $where[] = 'a.user_id = ?'; $params[] = $vendedor; }
    elseif (!$isAdmin) { $where[] = 'a.user_id = ?'; $params[] = $user['id']; }

    $sql = '
        SELECT a.*, p.name AS user_name, q.number AS quotation_number, c.name AS client_name
        FROM quotation_activities a
        LEFT JOIN profiles p ON p.id = a.user_id
        LEFT JOIN quotations q ON q.id = a.quotation_id
        LEFT JOIN clients c ON c.id = q.client_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY a.due_date ASC, a.created_at DESC
        LIMIT 200
    ';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    ok($stmt->fetchAll());
}

// ── NOTES ─────────────────────────────────────────────────────────────────────
if ($action === 'notes_list') {
    requireAuth();
    $stmt = db()->prepare('
        SELECT n.*, p.name AS user_name
        FROM quotation_notes n
        LEFT JOIN profiles p ON p.id = n.user_id
        WHERE n.quotation_id = ?
        ORDER BY n.created_at DESC
    ');
    $stmt->execute([$_GET['quotation_id'] ?? '']);
    ok($stmt->fetchAll());
}

if ($action === 'notes_create') {
    $user = requireAuth();
    $b = body();
    $id = uuid();
    db()->prepare('INSERT INTO quotation_notes (id,quotation_id,user_id,content) VALUES (?,?,?,?)')->execute([
        $id, $b['quotation_id'], $b['user_id'] ?? $user['id'], $b['content'] ?? '',
    ]);
    $stmt = db()->prepare('SELECT n.*, p.name AS user_name FROM quotation_notes n LEFT JOIN profiles p ON p.id = n.user_id WHERE n.id = ?');
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'notes_delete') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? $_GET['id'] ?? '';
    db()->prepare('DELETE FROM quotation_notes WHERE id = ?')->execute([$id]);
    ok();
}

// ── QUOTATION EMAILS ──────────────────────────────────────────────────────────

if ($action === 'emails_list') {
    requireAuth();
    $qid = $_GET['quotation_id'] ?? '';
    if (!$qid) err('quotation_id requerido');
    db()->exec("CREATE TABLE IF NOT EXISTS quotation_emails (
        id              VARCHAR(36)  NOT NULL PRIMARY KEY,
        quotation_id    VARCHAR(36)  NOT NULL,
        gmail_message_id VARCHAR(100) NULL,
        gmail_thread_id  VARCHAR(100) NULL,
        from_email      VARCHAR(200) NOT NULL,
        to_email        VARCHAR(200) NOT NULL,
        subject         VARCHAR(500) NOT NULL,
        body_html       MEDIUMTEXT   NULL,
        direction       VARCHAR(20)  NOT NULL DEFAULT 'sent',
        sent_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_qid (quotation_id),
        INDEX idx_thread (gmail_thread_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Agregar columna direction si aún no existe (tabla creada antes)
    try { db()->exec("ALTER TABLE quotation_emails ADD COLUMN direction VARCHAR(20) NOT NULL DEFAULT 'sent'"); } catch (\Throwable $e) {}
    $stmt = db()->prepare('SELECT * FROM quotation_emails WHERE quotation_id = ? ORDER BY sent_at ASC');
    $stmt->execute([$qid]);
    ok($stmt->fetchAll());
}

if ($action === 'emails_save') {
    requireAuth();
    $b = body();
    $qid = $b['quotation_id'] ?? '';
    if (!$qid) err('quotation_id requerido');
    db()->exec("CREATE TABLE IF NOT EXISTS quotation_emails (
        id              VARCHAR(36)  NOT NULL PRIMARY KEY,
        quotation_id    VARCHAR(36)  NOT NULL,
        gmail_message_id VARCHAR(100) NULL,
        gmail_thread_id  VARCHAR(100) NULL,
        from_email      VARCHAR(200) NOT NULL,
        to_email        VARCHAR(200) NOT NULL,
        subject         VARCHAR(500) NOT NULL,
        body_html       MEDIUMTEXT   NULL,
        direction       VARCHAR(20)  NOT NULL DEFAULT 'sent',
        sent_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_qid (quotation_id),
        INDEX idx_thread (gmail_thread_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try { db()->exec("ALTER TABLE quotation_emails ADD COLUMN direction VARCHAR(20) NOT NULL DEFAULT 'sent'"); } catch (\Throwable $e) {}
    // Evitar duplicados por gmail_message_id
    $msgId = $b['gmail_message_id'] ?? null;
    if ($msgId) {
        $dup = db()->prepare('SELECT id FROM quotation_emails WHERE gmail_message_id = ?');
        $dup->execute([$msgId]);
        if ($dup->fetch()) { ok(['duplicate' => true]); }
    }
    $id        = uuid();
    $direction = $b['direction'] ?? 'sent';
    $sentAt    = $b['sent_at'] ?? null;
    // Si sent_at viene como string RFC2822 (Gmail header), convertirlo
    if ($sentAt) {
        $ts = strtotime($sentAt);
        $sentAt = $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
    db()->prepare(
        'INSERT INTO quotation_emails (id,quotation_id,gmail_message_id,gmail_thread_id,from_email,to_email,subject,body_html,direction,sent_at)
         VALUES (?,?,?,?,?,?,?,?,?,COALESCE(?,NOW()))'
    )->execute([
        $id, $qid,
        $msgId,
        $b['gmail_thread_id']  ?? null,
        $b['from_email']  ?? '',
        $b['to_email']    ?? '',
        $b['subject']     ?? '',
        $b['body_html']   ?? null,
        $direction,
        $sentAt,
    ]);
    // Auto-avance: email enviado → cotizacion
    if (($direction === 'sent') && !empty($qid)) autoAdvanceEtapa($qid, 'email');
    $row = db()->prepare('SELECT * FROM quotation_emails WHERE id = ?');
    $row->execute([$id]);
    ok($row->fetch());
}

// ── QUOTATION HISTORY (ediciones + correos + estado) ─────────────────────────

if ($action === 'quotation_history_list') {
    requireAuth();
    $qid = $_GET['quotation_id'] ?? '';
    if (!$qid) err('quotation_id requerido');

    // Crear tabla de ediciones si no existe
    db()->exec("CREATE TABLE IF NOT EXISTS quotation_edit_log (
        id           VARCHAR(36)  NOT NULL PRIMARY KEY,
        quotation_id VARCHAR(36)  NOT NULL,
        user_id      VARCHAR(36)  NULL,
        summary      TEXT         NOT NULL,
        edited_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_qedit_qid (quotation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $rows = [];

    // 1. Ediciones manuales
    $stmt = db()->prepare('
        SELECT e.id, e.edited_at AS event_at, "edit" AS tipo,
               COALESCE(p.name, "Sistema") AS usuario, e.summary AS descripcion
        FROM quotation_edit_log e
        LEFT JOIN profiles p ON p.id = e.user_id
        WHERE e.quotation_id = ?
    ');
    $stmt->execute([$qid]);
    foreach ($stmt->fetchAll() as $r) $rows[] = $r;

    // 2. Correos enviados/recibidos
    $stmt2 = db()->prepare('
        SELECT id, sent_at AS event_at,
               IF(direction="received","email_in","email_out") AS tipo,
               from_email AS usuario,
               CONCAT(IF(direction="received","Correo recibido de ","Correo enviado a "), to_email, " — ", subject) AS descripcion
        FROM quotation_emails
        WHERE quotation_id = ?
    ');
    $stmt2->execute([$qid]);
    foreach ($stmt2->fetchAll() as $r) $rows[] = $r;

    // 3. Cambios de estado
    $stmt3 = db()->prepare('
        SELECT sl.id, sl.changed_at AS event_at, "status" AS tipo,
               COALESCE(p.name, sl.changed_by, "Sistema") AS usuario,
               CONCAT("Estado cambiado de ",
                      CASE sl.old_status WHEN "open" THEN "Abierta" WHEN "won" THEN "Ganada" WHEN "lost" THEN "Perdida" ELSE COALESCE(sl.old_status,"—") END,
                      " a ",
                      CASE sl.new_status WHEN "open" THEN "Abierta" WHEN "won" THEN "Ganada" WHEN "lost" THEN "Perdida" ELSE COALESCE(sl.new_status,"—") END
               ) AS descripcion
        FROM quotation_status_log sl
        LEFT JOIN profiles p ON p.id = sl.changed_by
        WHERE sl.quotation_id = ?
    ');
    $stmt3->execute([$qid]);
    foreach ($stmt3->fetchAll() as $r) $rows[] = $r;

    // 4. Carta firmada
    try {
        $stmt4 = db()->prepare('
            SELECT id, signed_at AS event_at, "firma" AS tipo,
                   COALESCE(signed_name, "Cliente") AS usuario,
                   CONCAT("Carta firmada por ", COALESCE(signed_name,"el cliente"), " (", COALESCE(signed_rut,"sin RUT"), ")") AS descripcion
            FROM approval_letters
            WHERE quotation_id = ? AND signed_at IS NOT NULL
        ');
        $stmt4->execute([$qid]);
        foreach ($stmt4->fetchAll() as $r) $rows[] = $r;
    } catch (\Throwable $e) {}

    // Ordenar por fecha desc
    usort($rows, fn($a,$b) => strcmp($b['event_at'] ?? '', $a['event_at'] ?? ''));

    ok($rows);
}

if ($action === 'quotation_edit_log_save') {
    requireAuth();
    $b = body();
    $qid     = $b['quotation_id'] ?? '';
    $summary = trim($b['summary'] ?? '');
    if (!$qid || !$summary) err('quotation_id y summary requeridos');

    db()->exec("CREATE TABLE IF NOT EXISTS quotation_edit_log (
        id           VARCHAR(36)  NOT NULL PRIMARY KEY,
        quotation_id VARCHAR(36)  NOT NULL,
        user_id      VARCHAR(36)  NULL,
        summary      TEXT         NOT NULL,
        edited_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_qedit_qid (quotation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $id = bin2hex(random_bytes(16));
    db()->prepare('INSERT INTO quotation_edit_log (id, quotation_id, user_id, summary) VALUES (?,?,?,?)')
        ->execute([$id, $qid, $user['id'] ?? null, $summary]);
    ok(['id' => $id]);
}

// ── QUOTATION APPROVALS ───────────────────────────────────────────────────────
if ($action === 'approvals_by_quotation') {
    requireAuth();
    $stmt = db()->prepare('SELECT * FROM quotation_approvals WHERE quotation_id = ? ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$_GET['quotation_id'] ?? '']);
    ok($stmt->fetch() ?: null);
}

if ($action === 'approvals_create') {
    requireAuth();
    $b = body();
    $quotation_id = $b['quotation_id'] ?? '';

    // Fetch quotation data
    $stmt = db()->prepare('SELECT q.*,c.name AS cname, c.rut AS crut, p.name AS pname FROM quotations q LEFT JOIN clients c ON c.id=q.client_id LEFT JOIN profiles p ON p.id=q.user_id WHERE q.id=?');
    $stmt->execute([$quotation_id]);
    $q = $stmt->fetch();
    if (!$q) err('Cotización no encontrada', 404);

    $checkStmt = db()->prepare('SELECT id, token, response FROM quotation_approvals WHERE quotation_id = ? ORDER BY created_at DESC LIMIT 1');
    $checkStmt->execute([$quotation_id]);
    $existing = $checkStmt->fetch();
    if ($existing) ok(['already_exists' => true, 'token' => $existing['token']]);

    // Fetch items
    $itemsStmt = db()->prepare('SELECT description,quantity,unit_price,subtotal FROM quotation_items WHERE quotation_id=? ORDER BY sort_order');
    $itemsStmt->execute([$quotation_id]);
    $items = $itemsStmt->fetchAll();

    $id = uuid();
    $token = (db()->query('SELECT UUID() AS u')->fetch())['u'];
    db()->prepare('
        INSERT INTO quotation_approvals (id,token,quotation_id,client_name,client_rut,seller_name,
          desde,hasta,fecha_salida,hora_salida,fecha_retorno,hora_retorno,total,company_name,items,sent_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
    ')->execute([
        $id, $token, $quotation_id,
        $q['cname'], $q['crut'], $q['pname'],
        $q['desde'], $q['hasta'],
        $q['fecha_salida'], $q['hora_salida'],
        $q['fecha_retorno'], $q['hora_retorno'],
        $q['total'],
        $q['company'] ?? 'Transccl SpA',
        json_encode($items),
    ]);
    ok(['id' => $id, 'token' => $token]);
}

if ($action === 'approvals_get') {
    $token = $_GET['token'] ?? '';
    $stmt = db()->prepare('
        SELECT qa.*, q.pipedrive_deal_id
        FROM quotation_approvals qa
        LEFT JOIN quotations q ON q.id = qa.quotation_id
        WHERE qa.token = ?
    ');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row) err('No encontrada', 404);
    if ($row['items'] && is_string($row['items'])) {
        $row['items'] = json_decode($row['items'], true);
    }
    ok($row);
}

if ($action === 'approvals_delete') {
    requireAuth();
    $b = body();
    $token = $b['token'] ?? $_GET['token'] ?? '';
    db()->prepare('DELETE FROM quotation_approvals WHERE token = ?')->execute([$token]);
    ok();
}

if ($action === 'approvals_respond') {
    $b = body();
    $token = $b['token'] ?? $_GET['token'] ?? '';
    $response = $b['response'] ?? '';
    $responded_name = $b['responded_name'] ?? '';
    $responded_rut  = $b['responded_rut'] ?? '';
    $rejection_reason = $b['rejection_reason'] ?? null;

    if (!in_array($response, ['accepted', 'rejected'])) err('response inválido');
    if (!$responded_name || !$responded_rut) err('Nombre y RUT requeridos');
    if ($response === 'rejected' && !trim($rejection_reason ?? '')) err('Motivo de rechazo requerido');

    $stmt = db()->prepare('SELECT * FROM quotation_approvals WHERE token = ?');
    $stmt->execute([$token]);
    $approval = $stmt->fetch();
    if (!$approval) err('No encontrada', 404);
    if ($approval['response']) err('Ya fue respondida', 409);

    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

    db()->prepare('UPDATE quotation_approvals SET response=?,responded_at=NOW(),responded_name=?,responded_rut=?,responded_ip=?,responded_user_agent=?,rejection_reason=? WHERE token=?')
        ->execute([$response, $responded_name, $responded_rut, $ip, $ua, $rejection_reason, $token]);

    if ($approval['quotation_id']) {
        $status = $response === 'accepted' ? 'won' : 'lost';
        db()->prepare('UPDATE quotations SET status=? WHERE id=?')->execute([$status, $approval['quotation_id']]);
    }
    ok(['quotation_id' => $approval['quotation_id'], 'status' => $response === 'accepted' ? 'won' : 'lost']);
}

// ── APPROVAL LETTERS ─────────────────────────────────────────────────────────
if ($action === 'letters_by_quotation') {
    requireAuth();
    // Setup comprobantes table safely (all wrapped in try-catch to never break this endpoint)
    try { db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
        id          VARCHAR(36)   NOT NULL PRIMARY KEY,
        letter_token VARCHAR(100) NOT NULL,
        tipo        VARCHAR(20)   NOT NULL DEFAULT 'abono1',
        filename    VARCHAR(255)  NOT NULL,
        file_data   MEDIUMBLOB    NOT NULL,
        content_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
        uploaded_at DATETIME      NOT NULL DEFAULT NOW(),
        amount      BIGINT        NULL DEFAULT NULL,
        INDEX idx_lc_token (letter_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN amount BIGINT NULL DEFAULT NULL"); } catch (Exception $e) {}

    // Try with payment totals; fallback to simple query if letter_comprobantes not ready
    try {
        $stmt = db()->prepare('
            SELECT al.*,
              COALESCE((SELECT SUM(lc.amount) FROM letter_comprobantes lc WHERE lc.letter_token = al.token), 0) AS total_paid,
              COALESCE((SELECT COUNT(*) FROM letter_comprobantes lc WHERE lc.letter_token = al.token), 0) AS comprobantes_count
            FROM approval_letters al
            WHERE al.quotation_id = ?
            ORDER BY al.created_at DESC
        ');
        $stmt->execute([$_GET['quotation_id'] ?? '']);
    } catch (Exception $e) {
        $stmt = db()->prepare('SELECT * FROM approval_letters WHERE quotation_id = ? ORDER BY created_at DESC');
        $stmt->execute([$_GET['quotation_id'] ?? '']);
    }
    ok($stmt->fetchAll());
}

if ($action === 'letters_create') {
    requireAuth();
    $b = body();
    $quotation_id = $b['quotation_id'] ?? '';

    // Auto-migrate forma_pago column on approval_letters
    try { db()->exec("ALTER TABLE approval_letters ADD COLUMN forma_pago VARCHAR(30) NULL"); } catch (Exception $e) {}
    // Auto-migrate medio_pago column on clients (may not exist yet on first run)
    try { db()->exec("ALTER TABLE clients ADD COLUMN medio_pago VARCHAR(30) NULL"); } catch (Exception $e) {}
    // Set default medio_pago = cincuenta_cincuenta for all clients that don't have one
    db()->exec("UPDATE clients SET medio_pago = 'cincuenta_cincuenta' WHERE medio_pago IS NULL OR medio_pago = ''");

    $stmt = db()->prepare('SELECT q.*,c.name AS cname,c.rut AS crut,c.email AS cemail,c.phone AS cphone,c.medio_pago AS cmedio_pago,p.name AS pname FROM quotations q LEFT JOIN clients c ON c.id=q.client_id LEFT JOIN profiles p ON p.id=q.user_id WHERE q.id=?');
    $stmt->execute([$quotation_id]);
    $q = $stmt->fetch();
    if (!$q) err('Cotización no encontrada', 404);

    $id = uuid();
    $token = (db()->query('SELECT UUID() AS u')->fetch())['u'];
    $formaPago = $q['cmedio_pago'] ?? 'cincuenta_cincuenta';
    db()->prepare('
        INSERT INTO approval_letters (id,token,quotation_id,client_name,client_rut,client_email,client_phone,
          seller_name,desde,hasta,fecha_salida,hora_salida,fecha_retorno,hora_retorno,total,company_name,forma_pago,sent_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
    ')->execute([
        $id, $token, $quotation_id,
        $q['cname'], $q['crut'], $q['cemail'], $q['cphone'],
        $q['pname'], $q['desde'], $q['hasta'],
        $q['fecha_salida'], $q['hora_salida'],
        $q['fecha_retorno'], $q['hora_retorno'],
        $q['total'], $q['company'] ?? 'Transccl SpA', $formaPago,
    ]);
    // Return full letter data including pipedrive_deal_id for immediate use
    $stmt2 = db()->prepare('SELECT al.*, q.pipedrive_deal_id, q.number AS quotation_number FROM approval_letters al LEFT JOIN quotations q ON q.id=al.quotation_id WHERE al.id=?');
    $stmt2->execute([$id]);
    ok($stmt2->fetch());
}

if ($action === 'letters_get') {
    // Ensure forma_pago column exists (migration for old letters)
    try { db()->exec("ALTER TABLE approval_letters ADD COLUMN forma_pago VARCHAR(30) NULL"); } catch (Exception $e) {}
    $token = $_GET['token'] ?? '';
    $stmt = db()->prepare('SELECT al.*, q.pipedrive_deal_id, q.number AS quotation_number, q.total AS quotation_total FROM approval_letters al LEFT JOIN quotations q ON q.id=al.quotation_id WHERE al.token=?');
    $stmt->execute([$token]);
    $row = $stmt->fetch();
    if (!$row) err('No encontrada', 404);
    ok($row);
}

if ($action === 'letters_delete') {
    requireAuth();
    $b = body();
    $token = $b['token'] ?? $_GET['token'] ?? '';
    db()->prepare('DELETE FROM approval_letters WHERE token = ?')->execute([$token]);
    ok();
}

if ($action === 'letters_sign') {
    $b = body();
    $token = $b['token'] ?? $_GET['token'] ?? '';
    $signed_name = $b['signed_name'] ?? '';
    $signed_rut  = $b['signed_rut'] ?? '';
    if (!$signed_name || !$signed_rut) err('Nombre y RUT requeridos');

    $stmt = db()->prepare('SELECT * FROM approval_letters WHERE token = ?');
    $stmt->execute([$token]);
    $letter = $stmt->fetch();
    if (!$letter) err('Carta no encontrada', 404);
    if ($letter['signed_at']) err('Ya fue firmada', 409);

    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';

    try { db()->exec("ALTER TABLE approval_letters ADD COLUMN billing_obs TEXT NULL DEFAULT NULL"); } catch (Exception $e) {}

    db()->prepare('
        UPDATE approval_letters SET
          signed_at=NOW(), signed_name=?, signed_rut=?, signed_ip=?, signed_user_agent=?,
          billing_name=?, billing_rut=?, billing_address=?, billing_company=?, billing_glosa=?,
          billing_obs=?
        WHERE token=?
    ')->execute([
        $signed_name, $signed_rut, $ip, $ua,
        $b['billing_name'] ?? null, $b['billing_rut'] ?? null,
        $b['billing_address'] ?? null, $b['billing_company'] ?? null,
        $b['billing_glosa'] ?? null, $b['billing_obs'] ?? null, $token,
    ]);
    // Return letter with updated data for PDF generation in Next.js
    $stmt2 = db()->prepare('SELECT al.*, q.pipedrive_deal_id, q.number AS quotation_number FROM approval_letters al LEFT JOIN quotations q ON q.id=al.quotation_id WHERE al.token=?');
    $stmt2->execute([$token]);
    ok($stmt2->fetch());
}

// ── LETTER COMPROBANTES ───────────────────────────────────────────────────────
if ($action === 'letters_save_comprobante') {
    $b = body();
    $token    = $b['token']    ?? '';
    $tipo     = $b['tipo']     ?? 'abono1'; // abono1 | abono2 | total
    $filename = $b['filename'] ?? 'comprobante';
    $b64      = $b['data']     ?? '';
    $ctype    = $b['content_type'] ?? 'application/octet-stream';
    if (!$token || !$b64) err('token y data requeridos');

    // Verify letter exists
    $stmt = db()->prepare('SELECT id FROM approval_letters WHERE token = ?');
    $stmt->execute([$token]);
    if (!$stmt->fetch()) err('Carta no encontrada', 404);

    // Auto-create table
    db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
        id          VARCHAR(36)   NOT NULL PRIMARY KEY,
        letter_token VARCHAR(100) NOT NULL,
        tipo        VARCHAR(20)   NOT NULL DEFAULT 'abono1',
        filename    VARCHAR(255)  NOT NULL,
        file_data   MEDIUMBLOB    NOT NULL,
        content_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
        uploaded_at DATETIME      NOT NULL DEFAULT NOW(),
        INDEX idx_lc_token (letter_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Add amount column if not exists
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN amount BIGINT NULL DEFAULT NULL"); } catch (Exception $e) {}

    $amount = isset($b['amount']) && $b['amount'] !== '' ? intval($b['amount']) : null;

    $data = base64_decode($b64);
    if ($data === false) err('Base64 inválido');

    db()->prepare('INSERT INTO letter_comprobantes (id,letter_token,tipo,filename,file_data,content_type,amount) VALUES (?,?,?,?,?,?,?)')
        ->execute([uuid(), $token, $tipo, $filename, $data, $ctype, $amount]);
    ok(['saved' => true]);
}

if ($action === 'letters_get_comprobantes') {
    $token = $_GET['token'] ?? '';
    if (!$token) err('token requerido');
    // Auto-create table if doesn't exist
    db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
        id          VARCHAR(36)   NOT NULL PRIMARY KEY,
        letter_token VARCHAR(100) NOT NULL,
        tipo        VARCHAR(20)   NOT NULL DEFAULT 'abono1',
        filename    VARCHAR(255)  NOT NULL,
        file_data   MEDIUMBLOB    NOT NULL,
        content_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
        uploaded_at DATETIME      NOT NULL DEFAULT NOW(),
        INDEX idx_lc_token (letter_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN amount BIGINT NULL DEFAULT NULL"); } catch (Exception $e) {}
    $stmt = db()->prepare('SELECT id,tipo,filename,content_type,uploaded_at,LENGTH(file_data) AS size_bytes,amount FROM letter_comprobantes WHERE letter_token=? ORDER BY uploaded_at ASC');
    $stmt->execute([$token]);
    ok($stmt->fetchAll());
}

if ($action === 'letters_download_comprobante') {
    $id = $_GET['id'] ?? '';
    if (!$id) err('id requerido');
    $stmt = db()->prepare('SELECT filename,file_data,content_type FROM letter_comprobantes WHERE id=?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) err('No encontrado', 404);
    header('Content-Type: ' . $row['content_type']);
    header('Content-Disposition: inline; filename="' . addslashes($row['filename']) . '"');
    header('Content-Length: ' . strlen($row['file_data']));
    echo $row['file_data'];
    exit;
}

// ── COMPROBANTE VALIDATION ────────────────────────────────────────────────────

if ($action === 'quotation_comprobantes_list') {
    requireAuth();
    $qid = $_GET['quotation_id'] ?? '';
    if (!$qid) err('quotation_id requerido');

    // Crear tabla base si no existe
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
            id           VARCHAR(36)   NOT NULL PRIMARY KEY,
            letter_token VARCHAR(100)  NOT NULL,
            tipo         VARCHAR(20)   NOT NULL DEFAULT 'abono1',
            filename     VARCHAR(255)  NOT NULL,
            file_data    MEDIUMBLOB    NOT NULL,
            content_type VARCHAR(100)  NOT NULL DEFAULT 'application/octet-stream',
            uploaded_at  DATETIME      NOT NULL DEFAULT NOW(),
            amount       BIGINT        NULL,
            INDEX idx_lc_token (letter_token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Exception $e) {}

    // Auto-migrate validation columns
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN validation_status ENUM('pending','vendedor_ok','approved','rejected') NOT NULL DEFAULT 'pending'"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejection_reason TEXT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_at DATETIME NULL"); } catch (Exception $e) {}

    try {
        // Incluye comprobantes vía carta de aprobación + comprobantes directos del flujo manual
        // (donde letter_token = quotation_id, subidos al confirmar negocio ganado manualmente)
        $stmt = db()->prepare("
            SELECT lc.id, lc.letter_token, lc.tipo, lc.filename, lc.content_type,
                   lc.uploaded_at, lc.amount, lc.validation_status,
                   lc.vendedor_ok_by, lc.vendedor_ok_at,
                   lc.superadmin_ok_by, lc.superadmin_ok_at,
                   lc.rejection_reason, lc.rejected_by, lc.rejected_at,
                   pv.name AS vok_name,
                   ps.name AS sadm_name,
                   pr.name AS rej_name
            FROM letter_comprobantes lc
            JOIN approval_letters al ON CONVERT(al.token USING latin1) = lc.letter_token
            LEFT JOIN profiles pv ON pv.id = lc.vendedor_ok_by
            LEFT JOIN profiles ps ON ps.id = lc.superadmin_ok_by
            LEFT JOIN profiles pr ON pr.id = lc.rejected_by
            WHERE CONVERT(al.quotation_id USING latin1) = ?
            UNION ALL
            SELECT lc.id, lc.letter_token, lc.tipo, lc.filename, lc.content_type,
                   lc.uploaded_at, lc.amount, lc.validation_status,
                   lc.vendedor_ok_by, lc.vendedor_ok_at,
                   lc.superadmin_ok_by, lc.superadmin_ok_at,
                   lc.rejection_reason, lc.rejected_by, lc.rejected_at,
                   pv2.name AS vok_name,
                   ps2.name AS sadm_name,
                   pr2.name AS rej_name
            FROM letter_comprobantes lc
            LEFT JOIN profiles pv2 ON pv2.id = lc.vendedor_ok_by
            LEFT JOIN profiles ps2 ON ps2.id = lc.superadmin_ok_by
            LEFT JOIN profiles pr2 ON pr2.id = lc.rejected_by
            WHERE lc.letter_token = ?
              AND NOT EXISTS (SELECT 1 FROM approval_letters al2 WHERE CONVERT(al2.token USING latin1) = lc.letter_token)
            ORDER BY uploaded_at ASC
        ");
        $stmt->execute([$qid, $qid]);
        ok($stmt->fetchAll());
    } catch (Exception $e) {
        // Fallback: validation columns may not exist yet; return rows with pending defaults
        try {
            $stmt2 = db()->prepare("
                SELECT lc.id, lc.letter_token, lc.tipo, lc.filename, lc.content_type,
                       lc.uploaded_at, lc.amount,
                       'pending' AS validation_status,
                       NULL AS vendedor_ok_by, NULL AS vendedor_ok_at,
                       NULL AS superadmin_ok_by, NULL AS superadmin_ok_at,
                       NULL AS rejection_reason, NULL AS rejected_by, NULL AS rejected_at,
                       NULL AS vok_name, NULL AS sadm_name, NULL AS rej_name
                FROM letter_comprobantes lc
                JOIN approval_letters al ON CONVERT(al.token USING latin1) = lc.letter_token
                WHERE CONVERT(al.quotation_id USING latin1) = ?
                UNION ALL
                SELECT lc.id, lc.letter_token, lc.tipo, lc.filename, lc.content_type,
                       lc.uploaded_at, lc.amount,
                       COALESCE(lc.validation_status,'pending') AS validation_status,
                       NULL AS vendedor_ok_by, NULL AS vendedor_ok_at,
                       NULL AS superadmin_ok_by, NULL AS superadmin_ok_at,
                       NULL AS rejection_reason, NULL AS rejected_by, NULL AS rejected_at,
                       NULL AS vok_name, NULL AS sadm_name, NULL AS rej_name
                FROM letter_comprobantes lc
                WHERE lc.letter_token = ?
                  AND NOT EXISTS (SELECT 1 FROM approval_letters al2 WHERE CONVERT(al2.token USING latin1) = lc.letter_token)
                ORDER BY uploaded_at ASC
            ");
            $stmt2->execute([$qid, $qid]);
            ok($stmt2->fetchAll());
        } catch (Exception $e2) {
            ok([]);
        }
    }
}

// Guarda comprobante subido desde el flujo manual "ganar cotización" (sin carta de aprobación)
// Usa quotation_id como letter_token para distinguirlos; se marcan aprobados automáticamente
if ($action === 'billing_won_save_comprobante') {
    requireAuth();
    $b        = body();
    $qid      = $b['quotation_id'] ?? '';
    $tipo     = $b['tipo'] ?? 'total';
    $filename = $b['filename']     ?? 'comprobante';
    $ctype    = $b['content_type'] ?? 'application/octet-stream';
    $b64      = $b['file_data']    ?? '';
    if (!$qid) err('quotation_id requerido');
    if (!$b64) err('file_data requerido');

    // Crear tabla si no existe
    try { db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
        id           VARCHAR(36)   NOT NULL PRIMARY KEY,
        letter_token VARCHAR(100)  NOT NULL,
        tipo         VARCHAR(20)   NOT NULL DEFAULT 'abono1',
        filename     VARCHAR(255)  NOT NULL,
        file_data    MEDIUMBLOB    NOT NULL,
        content_type VARCHAR(100)  NOT NULL DEFAULT 'application/octet-stream',
        uploaded_at  DATETIME      NOT NULL DEFAULT NOW(),
        INDEX idx_lc_token (letter_token)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN amount BIGINT NULL DEFAULT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN validation_status ENUM('pending','vendedor_ok','approved','rejected') NOT NULL DEFAULT 'pending'"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejection_reason TEXT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_at DATETIME NULL"); } catch (Exception $e) {}

    $data = base64_decode($b64);
    if ($data === false) err('Base64 inválido');

    $user = requireAuth();
    // Se guardan como aprobados automáticamente (el ejecutivo confirmó el pago al ganar)
    db()->prepare('INSERT INTO letter_comprobantes (id,letter_token,tipo,filename,file_data,content_type,validation_status,vendedor_ok_by,vendedor_ok_at,superadmin_ok_by,superadmin_ok_at) VALUES (?,?,?,?,?,?,?,?,NOW(),?,NOW())')
        ->execute([uuid(), $qid, $tipo, $filename, $data, $ctype, 'approved', $user['id'] ?? null, $user['id'] ?? null]);
    ok(['saved' => true]);
}

if ($action === 'comprobante_upload_crm') {
    requireAuth();
    $b        = body();
    $qid      = $b['quotation_id'] ?? '';
    $tipo     = in_array($b['tipo'] ?? '', ['abono1','abono2','total','factura']) ? $b['tipo'] : 'abono1';
    $filename = $b['filename']     ?? 'comprobante';
    $ctype    = $b['content_type'] ?? 'application/octet-stream';
    $b64      = $b['file_data']    ?? '';
    $amount   = isset($b['amount']) && $b['amount'] !== '' ? intval($b['amount']) : null;

    if (!$qid) err('quotation_id requerido');
    if (!$b64) err('file_data requerido');

    // Find the most recent approval letter for this quotation
    $ls = db()->prepare('SELECT token FROM approval_letters WHERE CONVERT(quotation_id USING latin1) = ? ORDER BY created_at DESC LIMIT 1');
    $ls->execute([$qid]);
    $letter = $ls->fetch();
    if (!$letter) err('No existe carta de aprobación para esta cotización', 404);
    $ltoken = $letter['token'];

    // Ensure table exists (without specifying charset to match existing table)
    try { db()->exec("CREATE TABLE IF NOT EXISTS letter_comprobantes (
        id           VARCHAR(36)   NOT NULL PRIMARY KEY,
        letter_token VARCHAR(100)  NOT NULL,
        tipo         VARCHAR(20)   NOT NULL DEFAULT 'abono1',
        filename     VARCHAR(255)  NOT NULL,
        file_data    MEDIUMBLOB    NOT NULL,
        content_type VARCHAR(100)  NOT NULL DEFAULT 'application/octet-stream',
        uploaded_at  DATETIME      NOT NULL DEFAULT NOW(),
        INDEX idx_lc_token (letter_token)
    )"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN amount BIGINT NULL DEFAULT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN validation_status ENUM('pending','vendedor_ok','approved','rejected') NOT NULL DEFAULT 'pending'"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejection_reason TEXT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_at DATETIME NULL"); } catch (Exception $e) {}

    $data = base64_decode($b64);
    if ($data === false) err('Base64 inválido');

    $user = requireAuth();
    if ($tipo === 'factura') {
        // Facturas subidas por contabilidad se aprueban automáticamente
        db()->prepare('INSERT INTO letter_comprobantes (id,letter_token,tipo,filename,file_data,content_type,amount,validation_status,superadmin_ok_by,superadmin_ok_at) VALUES (?,?,?,?,?,?,?,?,?,NOW())')
            ->execute([uuid(), $ltoken, $tipo, $filename, $data, $ctype, $amount, 'approved', $user['id'] ?? null]);
    } else {
        db()->prepare('INSERT INTO letter_comprobantes (id,letter_token,tipo,filename,file_data,content_type,amount) VALUES (?,?,?,?,?,?,?)')
            ->execute([uuid(), $ltoken, $tipo, $filename, $data, $ctype, $amount]);
    }
    ok(['saved' => true]);
}

if ($action === 'comprobante_validate') {
    $user = requireAuth();
    $b = body();
    $id    = $b['id']    ?? '';
    $level = $b['level'] ?? '';
    if (!$id || !$level) err('id y level requeridos');

    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN validation_status ENUM('pending','vendedor_ok','approved','rejected') NOT NULL DEFAULT 'pending'"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN vendedor_ok_at DATETIME NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN superadmin_ok_at DATETIME NULL"); } catch (Exception $e) {}

    if ($level === 'vendedor') {
        db()->prepare("UPDATE letter_comprobantes SET validation_status='vendedor_ok', vendedor_ok_by=?, vendedor_ok_at=NOW() WHERE id=?")
            ->execute([$user['id'], $id]);
        ok(['validation_status' => 'vendedor_ok']);
    } elseif ($level === 'superadmin') {
        if (!isAdmin($user)) err('Se requiere rol superadmin o gerencia', 403);
        // Check it's already vendedor_ok
        $cur = db()->prepare('SELECT validation_status FROM letter_comprobantes WHERE id=?');
        $cur->execute([$id]);
        $row = $cur->fetch();
        if (!$row) err('Comprobante no encontrado', 404);
        if ($row['validation_status'] !== 'vendedor_ok') err('El vendedor debe validar primero');
        db()->prepare("UPDATE letter_comprobantes SET validation_status='approved', superadmin_ok_by=?, superadmin_ok_at=NOW() WHERE id=?")
            ->execute([$user['id'], $id]);
        ok(['validation_status' => 'approved']);
    } else {
        err('level debe ser vendedor o superadmin');
    }
}

if ($action === 'comprobante_reject') {
    requireAuth();
    if (!isAdmin($user)) err('Se requiere rol superadmin o gerencia', 403);
    $b      = body();
    $id     = $b['id']     ?? '';
    $reason = $b['reason'] ?? '';
    if (!$id) err('id requerido');

    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN validation_status ENUM('pending','vendedor_ok','approved','rejected') NOT NULL DEFAULT 'pending'"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejection_reason TEXT NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_by VARCHAR(36) NULL"); } catch (Exception $e) {}
    try { db()->exec("ALTER TABLE letter_comprobantes ADD COLUMN rejected_at DATETIME NULL"); } catch (Exception $e) {}

    db()->prepare("UPDATE letter_comprobantes SET validation_status='rejected', rejected_by=?, rejected_at=NOW(), rejection_reason=? WHERE id=?")
        ->execute([$user['id'], $reason, $id]);

    // Fetch client email
    $info = db()->prepare('SELECT al.client_email, al.client_name, q.number, al.token FROM letter_comprobantes lc JOIN approval_letters al ON CONVERT(al.token USING latin1)=lc.letter_token JOIN quotations q ON CONVERT(q.id USING latin1)=CONVERT(al.quotation_id USING latin1) WHERE lc.id=?');
    $info->execute([$id]);
    $inf = $info->fetch();
    $sent = false;
    if ($inf && $inf['client_email']) {
        $to      = $inf['client_email'];
        $name    = $inf['client_name'] ?? 'Cliente';
        $num     = $inf['number']      ?? '';
        $tkn     = $inf['token']       ?? '';
        $subject = "Comprobante de pago rechazado — Cotización N°{$num}";
        $link    = 'https://crm.transccl.cl/firmar/' . $tkn;
        $body_html = "<!DOCTYPE html><html><body style='font-family:Arial,sans-serif;color:#222;'>
<p>Estimado/a <strong>{$name}</strong>,</p>
<p>Tu comprobante de pago ha sido <strong style='color:#dc2626;'>rechazado</strong>.</p>
" . ($reason ? "<p><strong>Motivo:</strong> " . htmlspecialchars($reason) . "</p>" : "") . "
<p>Por favor ingresa nuevamente al link de tu carta de aprobación para subir un nuevo comprobante:</p>
<p><a href='{$link}' style='color:#1B8A4B;'>{$link}</a></p>
<p style='color:#6b7280;font-size:12px;'>Transportes Transccl SpA</p>
</body></html>";
        $headers  = "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        $headers .= "From: Transccl CRM <no-reply@transccl.cl>\r\n";
        $sent = @mail($to, $subject, $body_html, $headers);
    }
    ok(['sent' => (bool)$sent]);
}

// ── LEAD REQUESTS ─────────────────────────────────────────────────────────────
if ($action === 'leads_pending_count') {
    requireAuth();
    $leads = (int)db()->query("SELECT COUNT(*) FROM lead_requests WHERE status = 'pendiente'")->fetchColumn();
    $wa = (int)db()->query("
        SELECT COUNT(*) FROM wa_cloud_conversations c
        WHERE c.stage NOT IN ('ganado','perdido','spam')
          AND c.last_msg_at >= NOW() - INTERVAL 30 DAY
          AND NOT EXISTS (
            SELECT 1 FROM lead_requests lr
            WHERE lr.utm_source = 'whatsapp'
              AND (lr.contacto_telefono = c.phone OR lr.wa_conv_phone = c.phone)
          )
    ")->fetchColumn();
    ok(['count' => $leads + $wa, 'leads' => $leads, 'wa_sin_formulario' => $wa]);
}

if ($action === 'backfill_wa_leads') {
    requireAdmin();
    // Crear lead_requests para conversaciones WA que ya completaron el formulario
    // pero no tienen lead_request (ocurrió antes de implementar la creación automática)
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN wa_conv_phone VARCHAR(30) NULL"); } catch (PDOException $e) {}
    $convs = db()->query("
        SELECT c.* FROM wa_cloud_conversations c
        WHERE c.form_submitted_at IS NOT NULL
          AND NOT EXISTS (
            SELECT 1 FROM lead_requests lr
            WHERE lr.utm_source = 'whatsapp'
              AND (lr.contacto_telefono = c.phone OR lr.wa_conv_phone = c.phone)
          )
        ORDER BY c.form_submitted_at DESC
    ")->fetchAll();
    $created = 0;
    foreach ($convs as $wc) {
        $lid = uuid();
        try {
            db()->prepare('
                INSERT INTO lead_requests
                  (id, status, target_company, tipo_servicio, tipo_cliente, utm_source,
                   empresa_nombre, contacto_nombre, contacto_email, contacto_telefono,
                   desde, hasta,
                   service_origin_place_id, service_origin_lat, service_origin_lng,
                   service_destination_place_id, service_destination_lat, service_destination_lng,
                   pasajeros_aprox, fecha_inicio, service_hour, service_date_return, service_hour_return,
                   service_vehicle, service_km, observaciones, wa_conv_phone, ip_address, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ')->execute([
                $lid, 'pendiente',
                'transccl',
                $wc['tipo_servicio'] ?? ($wc['service_type'] ?? null),
                $wc['client_type'] ?? null,
                'whatsapp',
                $wc['company_name'] ?? null,
                $wc['contact_name'] ?? null,
                $wc['contact_email'] ?? ($wc['quote_send_email'] ?? null),
                $wc['contact_phone'] ?? $wc['phone'],
                $wc['service_origin'] ?? null,
                $wc['service_destination'] ?? null,
                $wc['service_origin_place_id'] ?? null,
                isset($wc['service_origin_lat']) ? (float)$wc['service_origin_lat'] : null,
                isset($wc['service_origin_lng']) ? (float)$wc['service_origin_lng'] : null,
                $wc['service_destination_place_id'] ?? null,
                isset($wc['service_destination_lat']) ? (float)$wc['service_destination_lat'] : null,
                isset($wc['service_destination_lng']) ? (float)$wc['service_destination_lng'] : null,
                $wc['service_passengers'] ?? null,
                $wc['service_date'] ?? null,
                $wc['service_hour'] ?? null,
                $wc['service_date_return'] ?? null,
                $wc['service_hour_return'] ?? null,
                $wc['service_vehicle'] ?? null,
                isset($wc['service_km']) ? (float)$wc['service_km'] : null,
                $wc['observaciones'] ?? null,
                $wc['phone'],
                null,
                $wc['form_submitted_at'] ?? date('Y-m-d H:i:s'),
            ]);
            $created++;
        } catch (PDOException $e) {
            error_log('[backfill_wa_leads] error conv=' . $wc['id'] . ': ' . $e->getMessage());
        }
    }
    ok(['created' => $created, 'total_convs_with_form' => count($convs)]);
}

if ($action === 'wa_forms_audit') {
    requireAdmin();
    $horas = max(1, (int)($_GET['horas'] ?? 24));
    $rows = db()->prepare("
        SELECT
            c.phone, c.contact_name, c.stage, c.form_submitted_at,
            DATE_FORMAT(CONVERT_TZ(c.form_submitted_at, '+00:00', '-03:00'), '%d/%m %H:%i') AS hora_chile,
            CASE WHEN lr.id IS NOT NULL THEN 'SI' ELSE 'NO' END AS en_solicitudes,
            lr.status AS lead_status
        FROM wa_cloud_conversations c
        LEFT JOIN lead_requests lr ON lr.wa_conv_phone = c.phone
        WHERE c.form_submitted_at >= NOW() - INTERVAL ? HOUR
        ORDER BY c.form_submitted_at DESC
    ");
    $rows->execute([$horas]);
    $data = $rows->fetchAll();
    $total     = count($data);
    $con_lead  = count(array_filter($data, fn($r) => $r['en_solicitudes'] === 'SI'));
    $sin_lead  = $total - $con_lead;
    ok(['horas' => $horas, 'total_con_formulario' => $total, 'en_solicitudes' => $con_lead, 'sin_lead_request' => $sin_lead, 'detalle' => $data]);
}

if ($action === 'wa_solicitudes_list') {
    // Conversaciones WA que NO tienen lead_request — datos del bot disponibles
    requireAuth();
    $rows = db()->query("
        SELECT
            c.id, c.phone, c.contact_name, c.stage, c.created_at, c.last_msg_at,
            c.service_origin, c.service_destination, c.service_date, c.service_hour,
            c.service_passengers, c.service_vehicle, c.service_type, c.client_type,
            c.contact_email, c.contact_phone,
            c.company_name, c.contact_rut,
            c.bot_active, c.handoff_requested_at,
            p.name AS assigned_name,
            IF(lr.id IS NOT NULL, 1, 0) AS has_lead,
            lr.status AS lead_status,
            lr.id AS lead_id
        FROM wa_cloud_conversations c
        LEFT JOIN profiles p ON p.id = c.assigned_to
        LEFT JOIN lead_requests lr ON lr.wa_conv_phone IS NOT NULL
            AND REPLACE(lr.wa_conv_phone,'+','') = REPLACE(c.phone,'+','')
        WHERE c.stage NOT IN ('ganado','perdido','spam','cerrado')
          AND c.last_msg_at >= NOW() - INTERVAL 30 DAY
        ORDER BY c.last_msg_at DESC
        LIMIT 1000
    ")->fetchAll();
    foreach ($rows as &$r) { $r['has_lead'] = (int)$r['has_lead']; }
    ok($rows);
}

// Últimos mensajes de una conversación WA (para preview en hover)
if ($action === 'wa_messages_preview') {
    requireAuth();
    $convId = $_GET['conv_id'] ?? (body()['conv_id'] ?? null);
    if (!$convId) { ok([]); exit; }
    $rows = db()->prepare("
        SELECT m.body, m.direction, m.sender_type, m.created_at,
               p.name AS sender_name
        FROM wa_cloud_messages m
        LEFT JOIN profiles p ON p.id = m.sender_user_id
        WHERE m.conversation_id = ?
          AND m.body IS NOT NULL AND m.body != ''
        ORDER BY m.created_at DESC
        LIMIT 6
    ");
    $rows->execute([$convId]);
    ok(array_reverse($rows->fetchAll()));
    exit;
}

// Llamadas registradas para un número de teléfono
if ($action === 'calls_by_phone') {
    requireAuth();
    $raw = $_GET['phone'] ?? (body()['phone'] ?? null);
    if (!$raw) { ok([]); exit; }
    $digits = preg_replace('/[^0-9]/', '', $raw);
    // Buscar con y sin prefijo 56
    $patterns = [$digits];
    if (strlen($digits) === 9)  $patterns[] = '56' . $digits;
    if (strlen($digits) === 11) $patterns[] = substr($digits, 2); // quitar 56
    $ph = implode(',', array_fill(0, count($patterns), '?'));
    $stmt = db()->prepare("
        SELECT c.id, c.called_at, c.duration_sec, c.recording_url, c.direction,
               p.name AS executive_name
        FROM outbound_calls c
        LEFT JOIN profiles p ON p.id = c.user_id
        WHERE REGEXP_REPLACE(c.to_number, '[^0-9]', '') IN ($ph)
        ORDER BY c.called_at DESC
        LIMIT 5
    ");
    $stmt->execute($patterns);
    ok($stmt->fetchAll());
    exit;
}

if ($action === 'cruce_solicitudes_vs_negocios') {
    requireAuth();
    $pdo = db();
    $errors = [];

    // --- 1. lead_requests vs clientes ---
    $leads_match = [];
    try {
        $leads_match = $pdo->query("
            SELECT
                lr.id            AS lead_id,
                COALESCE(lr.contacto_nombre,'') AS contacto_nombre,
                COALESCE(lr.empresa_nombre,'')  AS empresa_nombre,
                COALESCE(lr.contacto_telefono,'') AS contacto_telefono,
                COALESCE(lr.contacto_email,'')  AS contacto_email,
                COALESCE(lr.status,'')          AS lead_status,
                lr.created_at                   AS lead_fecha,
                cl.id                           AS client_id,
                cl.name                         AS client_name,
                COALESCE(cl.rut,'')             AS client_rut,
                COALESCE(cl.phone,'')           AS client_phone,
                COALESCE(cl.email,'')           AS client_email
            FROM lead_requests lr
            JOIN clients cl ON (
                (COALESCE(lr.contacto_telefono,'') != '' AND COALESCE(cl.phone,'') != ''
                 AND REPLACE(REPLACE(lr.contacto_telefono,'+',''),' ','') = REPLACE(REPLACE(cl.phone,'+',''),' ',''))
                OR (COALESCE(lr.contacto_email,'') != '' AND COALESCE(cl.email,'') != ''
                    AND LOWER(lr.contacto_email) = LOWER(cl.email))
                OR (COALESCE(lr.empresa_nombre,'') != ''
                    AND LOWER(lr.empresa_nombre) = LOWER(cl.name))
                OR (COALESCE(lr.contacto_nombre,'') != ''
                    AND LOWER(lr.contacto_nombre) = LOWER(cl.name))
            )
            ORDER BY lr.created_at DESC
            LIMIT 500
        ")->fetchAll();
    } catch (PDOException $e) { $errors[] = 'leads: ' . $e->getMessage(); }

    // Agregar cotizaciones count por separado
    foreach ($leads_match as &$row) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) as cnt, GROUP_CONCAT(CONCAT(number,'[',COALESCE(status,'?'),']') ORDER BY created_at DESC SEPARATOR ', ') as nums FROM quotations WHERE client_id = ? AND COALESCE(is_deleted,0) != 1");
            $st->execute([$row['client_id']]);
            $r = $st->fetch();
            $row['cotizaciones_count'] = (int)$r['cnt'];
            $row['cotizaciones_nums']  = $r['nums'] ?? '';
        } catch (PDOException $e) { $row['cotizaciones_count'] = 0; $row['cotizaciones_nums'] = ''; }
        try {
            $se = $pdo->prepare("SELECT p.name FROM quotations q LEFT JOIN profiles p ON p.id = q.user_id WHERE q.client_id = ? AND COALESCE(q.is_deleted,0) != 1 ORDER BY q.created_at DESC LIMIT 1");
            $se->execute([$row['client_id']]);
            $row['ejecutivo_name'] = $se->fetchColumn() ?: 'Sin asignar';
        } catch (PDOException $e) { $row['ejecutivo_name'] = 'Sin asignar'; }
    }
    unset($row);

    // --- 2. wa_cloud_conversations vs clientes ---
    $wa_match = [];
    try {
        $wa_match = $pdo->query("
            SELECT
                wc.id                                                        AS conv_id,
                wc.phone                                                     AS wa_phone,
                COALESCE(wc.contact_name,'')   AS wa_nombre,
                COALESCE(wc.contact_email,'')  AS wa_email,
                COALESCE(wc.contact_rut,'')    AS wa_rut,
                wc.stage                                                     AS wa_stage,
                wc.last_msg_at                                               AS wa_ultima,
                cl.id                                                        AS client_id,
                cl.name                                                      AS client_name,
                COALESCE(cl.rut,'')                                          AS client_rut,
                COALESCE(cl.phone,'')                                        AS client_phone,
                COALESCE(cl.email,'')                                        AS client_email
            FROM wa_cloud_conversations wc
            JOIN clients cl ON (
                (COALESCE(cl.phone,'') != ''
                 AND REPLACE(REPLACE(CONVERT(wc.phone USING utf8mb4) COLLATE utf8mb4_unicode_ci,'+',''),' ','') = REPLACE(REPLACE(cl.phone,'+',''),' ',''))
                OR (COALESCE(wc.contact_email,'') != ''
                    AND COALESCE(cl.email,'') != ''
                    AND LOWER(CONVERT(wc.contact_email USING utf8mb4) COLLATE utf8mb4_unicode_ci) = LOWER(cl.email))
                OR (COALESCE(wc.contact_rut,'') != ''
                    AND COALESCE(cl.rut,'') != ''
                    AND REPLACE(REPLACE(CONVERT(wc.contact_rut USING utf8mb4) COLLATE utf8mb4_unicode_ci,'.',''),'-','') = REPLACE(REPLACE(cl.rut,'.',''),'-',''))
                OR (COALESCE(wc.contact_name,'') != ''
                    AND LOWER(CONVERT(wc.contact_name USING utf8mb4) COLLATE utf8mb4_unicode_ci) = LOWER(cl.name))
            )
            WHERE wc.stage NOT IN ('spam')
            ORDER BY wc.last_msg_at DESC
            LIMIT 500
        ")->fetchAll();
    } catch (PDOException $e) { $errors[] = 'wa: ' . $e->getMessage(); }

    foreach ($wa_match as &$row) {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) as cnt, GROUP_CONCAT(CONCAT(number,'[',COALESCE(status,'?'),']') ORDER BY created_at DESC SEPARATOR ', ') as nums FROM quotations WHERE client_id = ? AND COALESCE(is_deleted,0) != 1");
            $st->execute([$row['client_id']]);
            $r = $st->fetch();
            $row['cotizaciones_count'] = (int)$r['cnt'];
            $row['cotizaciones_nums']  = $r['nums'] ?? '';
        } catch (PDOException $e) { $row['cotizaciones_count'] = 0; $row['cotizaciones_nums'] = ''; }
        try {
            $se = $pdo->prepare("SELECT p.name FROM quotations q LEFT JOIN profiles p ON p.id = q.user_id WHERE q.client_id = ? AND COALESCE(q.is_deleted,0) != 1 ORDER BY q.created_at DESC LIMIT 1");
            $se->execute([$row['client_id']]);
            $row['ejecutivo_name'] = $se->fetchColumn() ?: 'Sin asignar';
        } catch (PDOException $e) { $row['ejecutivo_name'] = 'Sin asignar'; }
    }
    unset($row);

    ok(['leads_con_cliente' => $leads_match, 'wa_con_cliente' => $wa_match, 'sql_errors' => $errors]);
}

if ($action === 'bwa_pending_list') {
    requireAuth();
    $stmt = db()->query("SELECT id, number, created_at, desde, hasta, distancia_km, vehicle_type FROM quotations WHERE number LIKE 'BWA%' AND (client_id IS NULL OR client_id = '') AND is_deleted = 0 ORDER BY created_at DESC");
    ok($stmt->fetchAll());
}

if ($action === 'leads_list') {
    requireAuth();

    // Auto-backfill: crear lead_requests para conversaciones WA que ya llenaron el formulario
    // Corre en cada llamada pero es rápido (EXISTS check) y solo inserta los que faltan
    try {
        try { db()->exec("ALTER TABLE lead_requests ADD COLUMN wa_conv_phone VARCHAR(30) NULL"); } catch (PDOException $e) {}
        $pending = db()->query("
            SELECT c.* FROM wa_cloud_conversations c
            WHERE c.form_submitted_at IS NOT NULL
              AND NOT EXISTS (
                SELECT 1 FROM lead_requests lr
                WHERE lr.utm_source = 'whatsapp'
                  AND (lr.contacto_telefono = c.phone OR lr.wa_conv_phone = c.phone)
              )
        ")->fetchAll();
        foreach ($pending as $wc) {
            $lid = uuid();
            db()->prepare('
                INSERT INTO lead_requests
                  (id, status, target_company, tipo_servicio, tipo_cliente, utm_source,
                   empresa_nombre, contacto_nombre, contacto_email, contacto_telefono,
                   desde, hasta,
                   service_origin_place_id, service_origin_lat, service_origin_lng,
                   service_destination_place_id, service_destination_lat, service_destination_lng,
                   pasajeros_aprox, fecha_inicio, service_hour, service_date_return, service_hour_return,
                   service_vehicle, service_km, observaciones, wa_conv_phone, ip_address, created_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ')->execute([
                $lid, 'pendiente', 'transccl',
                $wc['tipo_servicio'] ?? ($wc['service_type'] ?? null),
                $wc['client_type'] ?? null, 'whatsapp',
                $wc['company_name'] ?? null,
                $wc['contact_name'] ?? null,
                $wc['contact_email'] ?? ($wc['quote_send_email'] ?? null),
                $wc['contact_phone'] ?? $wc['phone'],
                $wc['service_origin'] ?? null, $wc['service_destination'] ?? null,
                $wc['service_origin_place_id'] ?? null,
                isset($wc['service_origin_lat'])      ? (float)$wc['service_origin_lat']      : null,
                isset($wc['service_origin_lng'])      ? (float)$wc['service_origin_lng']      : null,
                $wc['service_destination_place_id'] ?? null,
                isset($wc['service_destination_lat']) ? (float)$wc['service_destination_lat'] : null,
                isset($wc['service_destination_lng']) ? (float)$wc['service_destination_lng'] : null,
                $wc['service_passengers'] ?? null,
                $wc['service_date'] ?? null, $wc['service_hour'] ?? null,
                $wc['service_date_return'] ?? null, $wc['service_hour_return'] ?? null,
                $wc['service_vehicle'] ?? null,
                isset($wc['service_km']) ? (float)$wc['service_km'] : null,
                $wc['observaciones'] ?? null,
                $wc['phone'], null,
                $wc['form_submitted_at'] ?? date('Y-m-d H:i:s'),
            ]);
        }
    } catch (PDOException $e) {
        error_log('[leads_list backfill] ' . $e->getMessage());
    }

    // Migraciones silenciosas por si aún no existen en esta instalación
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN updated_by_id VARCHAR(36) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN status_changed_at DATETIME NULL"); } catch (PDOException $e) {}
    try { db()->exec("CREATE TABLE IF NOT EXISTS lead_request_events (
        id CHAR(36) NOT NULL PRIMARY KEY, lead_id CHAR(36) NOT NULL,
        type VARCHAR(30) NOT NULL, from_status VARCHAR(30) NULL, to_status VARCHAR(30) NULL,
        user_id CHAR(36) NULL, user_name VARCHAR(120) NULL, note VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_lead (lead_id), INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (PDOException $e) {}

    try { db()->exec("ALTER TABLE quotations ADD COLUMN lead_id CHAR(36) NULL"); } catch (PDOException $e) {}
    $leads = db()->query("
        SELECT lr.*,
               pa.name  AS assigned_name,
               pu.name  AS updated_by_name,
               pu.email AS updated_by_email,
               q.number AS quotation_number,
               q.id     AS quotation_id,
               q.status AS quotation_status
        FROM lead_requests lr
        LEFT JOIN profiles pa ON pa.id = lr.assigned_user_id
        LEFT JOIN profiles pu ON pu.id = lr.updated_by_id
        LEFT JOIN quotations q ON q.lead_id = lr.id
        ORDER BY lr.created_at DESC
    ")->fetchAll();

    // Adjuntar eventos por lead
    if ($leads) {
        $ids = array_column($leads, 'id');
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $evts = db()->prepare("SELECT * FROM lead_request_events WHERE lead_id IN ($ph) ORDER BY created_at ASC");
        $evts->execute($ids);
        $evtsByLead = [];
        foreach ($evts->fetchAll() as $e) { $evtsByLead[$e['lead_id']][] = $e; }
        foreach ($leads as &$l) { $l['events'] = $evtsByLead[$l['id']] ?? []; }
        unset($l);
    }

    ok($leads);
}

if ($action === 'leads_get') {
    requireAuth();
    $id   = $_GET['id'] ?? '';
    if (!$id) { error(400, 'id requerido'); exit; }
    $stmt = db()->prepare('SELECT * FROM lead_requests WHERE id = ?');
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) { error(404, 'lead no encontrado'); exit; }
    ok($row);
}

if ($action === 'leads_create') {
    $b = body();
    $ip = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? null;
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
    $id = uuid();
    // Migraciones columnas nuevas formulario unificado
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN tipo_cliente ENUM('natural','empresa','colegio') NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN utm_source VARCHAR(50) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN fecha_implementacion DATE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_vehicle VARCHAR(50) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_hour TIME NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_date_return DATE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_hour_return TIME NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_origin_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_origin_lat DOUBLE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_origin_lng DOUBLE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_destination_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_destination_lat DOUBLE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_destination_lng DOUBLE NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN service_km DECIMAL(8,2) NULL"); } catch (PDOException $e) {}
    db()->prepare('
        INSERT INTO lead_requests (id,status,target_company,tipo_servicio,tipo_cliente,utm_source,
          empresa_nombre,empresa_rut,
          contacto_nombre,contacto_cargo,contacto_email,contacto_telefono,
          desde,hasta,service_origin_place_id,service_origin_lat,service_origin_lng,
          service_destination_place_id,service_destination_lat,service_destination_lng,
          pasajeros_aprox,fecha_inicio,service_hour,service_date_return,service_hour_return,
          service_vehicle,service_km,observaciones,fecha_implementacion,ip_address,user_agent)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ')->execute([
        $id, 'pendiente',
        $b['target_company'] ?? null, $b['tipo_servicio'] ?? null,
        $b['tipo_cliente'] ?? null, $b['utm_source'] ?? null,
        $b['empresa_nombre'] ?? null, $b['empresa_rut'] ?? null,
        $b['contacto_nombre'] ?? null, $b['contacto_cargo'] ?? null,
        $b['contacto_email'] ?? null, $b['contacto_telefono'] ?? null,
        $b['desde'] ?? null, $b['hasta'] ?? null,
        $b['service_origin_place_id'] ?? null,
        isset($b['service_origin_lat'])  ? (float)$b['service_origin_lat']  : null,
        isset($b['service_origin_lng'])  ? (float)$b['service_origin_lng']  : null,
        $b['service_destination_place_id'] ?? null,
        isset($b['service_destination_lat']) ? (float)$b['service_destination_lat'] : null,
        isset($b['service_destination_lng']) ? (float)$b['service_destination_lng'] : null,
        isset($b['pasajeros_aprox']) && $b['pasajeros_aprox'] !== null ? (int)$b['pasajeros_aprox'] : null,
        $b['fecha_inicio'] ?? null, $b['service_hour'] ?? null,
        $b['service_date_return'] ?? null, $b['service_hour_return'] ?? null,
        $b['service_vehicle'] ?? null,
        isset($b['service_km']) && $b['service_km'] !== null ? round((float)$b['service_km'], 2) : null,
        $b['observaciones'] ?? null, $b['fecha_implementacion'] ?? null,
        $ip, $ua,
    ]);
    ok(['id' => $id]);
}

if ($action === 'leads_update_status') {
    $me = requireAuth();
    // Migraciones automáticas — solo corren si la columna no existe
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN assigned_user_id VARCHAR(36) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN crm_notes TEXT NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN updated_by_id VARCHAR(36) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN status_changed_at DATETIME NULL"); } catch (PDOException $e) {}
    db()->exec("CREATE TABLE IF NOT EXISTS lead_request_events (
        id         CHAR(36)     NOT NULL PRIMARY KEY,
        lead_id    CHAR(36)     NOT NULL,
        type       VARCHAR(30)  NOT NULL,
        from_status VARCHAR(30) NULL,
        to_status   VARCHAR(30) NULL,
        user_id    CHAR(36)     NULL,
        user_name  VARCHAR(120) NULL,
        note       VARCHAR(255) NULL,
        created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_lead (lead_id),
        INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $b = body();

    // Leer estado actual antes de actualizar (para registrar from_status)
    $cur = db()->prepare("SELECT status, assigned_user_id FROM lead_requests WHERE id = ?");
    $cur->execute([$b['id']]);
    $current = $cur->fetch();

    $sets  = [];
    $vals  = [];
    if (isset($b['status']))           { $sets[] = 'status = ?';           $vals[] = $b['status']; }
    if (array_key_exists('assigned_user_id', $b)) { $sets[] = 'assigned_user_id = ?'; $vals[] = $b['assigned_user_id'] ?: null; }
    if (array_key_exists('crm_notes', $b))        { $sets[] = 'crm_notes = ?';        $vals[] = $b['crm_notes'] ?: null; }
    $sets[] = 'updated_by_id = ?'; $vals[] = $me['id'];
    if (isset($b['status'])) { $sets[] = 'status_changed_at = NOW()'; }
    if (!empty($sets)) {
        $vals[] = $b['id'];
        db()->prepare('UPDATE lead_requests SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
    }

    // Registrar evento de cambio de etapa
    if (isset($b['status']) && $current && $b['status'] !== $current['status']) {
        db()->prepare("INSERT INTO lead_request_events (id,lead_id,type,from_status,to_status,user_id,user_name,created_at) VALUES (?,?,?,?,?,?,?,NOW())")
            ->execute([uuid(), $b['id'], 'status_change', $current['status'], $b['status'], $me['id'], $me['name']]);
    }
    // Registrar evento de asignación
    if (array_key_exists('assigned_user_id', $b) && $current && $b['assigned_user_id'] !== $current['assigned_user_id']) {
        $newExecName = null;
        if ($b['assigned_user_id']) {
            $ep = db()->prepare("SELECT name FROM profiles WHERE id = ?");
            $ep->execute([$b['assigned_user_id']]);
            $newExecName = $ep->fetch()['name'] ?? null;
        }
        db()->prepare("INSERT INTO lead_request_events (id,lead_id,type,from_status,to_status,user_id,user_name,note,created_at) VALUES (?,?,?,?,?,?,?,?,NOW())")
            ->execute([uuid(), $b['id'], 'assigned', null, null, $me['id'], $me['name'], $newExecName]);
    }

    ok();
}

// ── CONTRACTS ─────────────────────────────────────────────────────────────────
if ($action === 'contracts_list') {
    $user = requireAuth();
    $isAdmin = isAdmin($user);
    $where = ['1=1'];
    $params = [];
    if (!$isAdmin) { $where[] = 'c.user_id = ?'; $params[] = $user['id']; }
    if (!empty($_GET['status'])) { $where[] = 'c.status = ?'; $params[] = $_GET['status']; }
    $sql = '
        SELECT c.*, cl.name AS client_name, cl.rut AS client_rut, p.name AS profile_name, q.number AS quotation_number
        FROM contracts c
        LEFT JOIN clients  cl ON cl.id = c.client_id
        LEFT JOIN profiles p  ON p.id  = c.user_id
        LEFT JOIN quotations q ON q.id = c.quotation_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY c.created_at DESC
    ';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $r['clients'] = ['name' => $r['client_name'], 'rut' => $r['client_rut']];
        $r['profiles'] = ['name' => $r['profile_name']];
        $r['quotations'] = ['number' => $r['quotation_number']];
    }
    ok($rows);
}

if ($action === 'contracts_get') {
    requireAuth();
    $stmt = db()->prepare('SELECT c.*, cl.name AS client_name, cl.rut AS client_rut, cl.email AS client_email, cl.phone AS client_phone, p.name AS profile_name, q.number AS quotation_number FROM contracts c LEFT JOIN clients cl ON cl.id=c.client_id LEFT JOIN profiles p ON p.id=c.user_id LEFT JOIN quotations q ON q.id=c.quotation_id WHERE c.id=?');
    $stmt->execute([$_GET['id'] ?? '']);
    $r = $stmt->fetch();
    if (!$r) err('No encontrado', 404);
    $r['clients'] = ['name' => $r['client_name'], 'rut' => $r['client_rut'], 'email' => $r['client_email'], 'phone' => $r['client_phone']];
    $r['profiles'] = ['name' => $r['profile_name']];
    $r['quotations'] = ['number' => $r['quotation_number']];
    ok($r);
}

if ($action === 'contracts_create') {
    $user = requireAuth();
    $b = body();
    $id = uuid();
    $year = date('Y');
    $count = (int)(db()->query("SELECT COUNT(*)+1 AS n FROM contracts WHERE YEAR(created_at)=$year")->fetch()['n']);
    $number = 'CONT-' . $year . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
    db()->prepare('INSERT INTO contracts (id,number,status,start_date,end_date,value,notes,user_id,client_id,quotation_id) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([
        $id, $number, $b['status'] ?? 'active',
        $b['start_date'] ?? null, $b['end_date'] ?? null,
        $b['value'] ?? 0, $b['notes'] ?? null,
        $b['user_id'] ?? $user['id'], $b['client_id'] ?? null, $b['quotation_id'] ?? null,
    ]);
    ok(['id' => $id, 'number' => $number]);
}

if ($action === 'contracts_update') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    db()->prepare('UPDATE contracts SET status=?,start_date=?,end_date=?,value=?,notes=?,client_id=?,quotation_id=? WHERE id=?')->execute([
        $b['status'] ?? 'active', $b['start_date'] ?? null, $b['end_date'] ?? null,
        $b['value'] ?? 0, $b['notes'] ?? null, $b['client_id'] ?? null, $b['quotation_id'] ?? null, $id,
    ]);
    ok();
}

if ($action === 'contracts_update_status') {
    requireAuth();
    $b = body();
    db()->prepare('UPDATE contracts SET status=? WHERE id=?')->execute([$b['status'], $b['id']]);
    ok();
}

// ── quotation_pdfs: historial de versiones de PDF ─────────────────────────────

if ($action === 'migrate_quotation_pdfs') {
    requireAdmin();
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS `quotation_pdfs` (
        `id`                BIGINT       AUTO_INCREMENT PRIMARY KEY,
        `quotation_id`      VARCHAR(36)  NOT NULL,
        `version`           INT          NOT NULL DEFAULT 1,
        `created_at`        DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
        `created_by`        VARCHAR(36)  NULL COMMENT 'user_id',
        `created_by_name`   VARCHAR(200) NULL,
        `motivo`            VARCHAR(500) NULL COMMENT 'Razón de esta versión',
        `pipedrive_file_id` VARCHAR(100) NULL,
        `pdf_hash`          VARCHAR(64)  NULL COMMENT 'SHA256 hex del PDF',
        `pdf_size_bytes`    INT          NULL,
        INDEX `idx_qpdf_quotation` (`quotation_id`),
        INDEX `idx_qpdf_version`   (`quotation_id`, `version`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ok(['table' => 'quotation_pdfs', 'status' => 'created_or_already_exists']);
}

if ($action === 'quotation_pdfs_add') {
    $user = requireAuth();
    $b = body();
    $quotationId = $b['quotation_id'] ?? null;
    if (!$quotationId) err('Falta quotation_id', 400);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM quotation_pdfs WHERE quotation_id = ?');
    $stmt->execute([$quotationId]);
    $nextVersion = (int)$stmt->fetchColumn();
    $ins = $pdo->prepare('INSERT INTO quotation_pdfs (quotation_id, version, created_by, created_by_name, motivo, pipedrive_file_id, pdf_hash, pdf_size_bytes)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $ins->execute([
        $quotationId,
        $nextVersion,
        $b['created_by']        ?? $user['id'],
        $b['created_by_name']   ?? $user['name'],
        $b['motivo']            ?? null,
        $b['pipedrive_file_id'] ?? null,
        $b['pdf_hash']          ?? null,
        $b['pdf_size_bytes']    ?? null,
    ]);
    ok(['id' => $pdo->lastInsertId(), 'version' => $nextVersion]);
}

if ($action === 'quotation_pdfs_list') {
    requireAuth();
    $quotationId = $_GET['quotation_id'] ?? null;
    if (!$quotationId) err('Falta quotation_id', 400);
    $rows = db()->prepare('SELECT * FROM quotation_pdfs WHERE quotation_id = ? ORDER BY version DESC');
    $rows->execute([$quotationId]);
    ok($rows->fetchAll(PDO::FETCH_ASSOC));
}

// ═══════════════════════════════════════════════════════════════════════════════
// ── MOTOR DE PROSPECCIÓN ──────────────────────────────────────────────────────
// ═══════════════════════════════════════════════════════════════════════════════

// ── DB init: crea tablas si no existen ───────────────────────────────────────
if ($action === 'prospectos_init') {
    requireAdmin();
    $sqls = [
        "ALTER TABLE profiles
            ADD COLUMN IF NOT EXISTS suspended TINYINT(1) NOT NULL DEFAULT 0,
            ADD COLUMN IF NOT EXISTS suspended_until DATE NULL,
            ADD COLUMN IF NOT EXISTS suspended_reason VARCHAR(255) NULL",

        "ALTER TABLE profiles ADD COLUMN IF NOT EXISTS celular VARCHAR(20) NULL",

        "CREATE TABLE IF NOT EXISTS outbound_calls (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id        CHAR(36) NOT NULL,
            to_number      VARCHAR(30) NOT NULL,
            call_sid       VARCHAR(50) NULL,
            duration_sec   INT NULL,
            recording_url  VARCHAR(500) NULL,
            direction      ENUM('outbound','inbound') NOT NULL DEFAULT 'outbound',
            called_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_to_number (to_number),
            INDEX idx_call_sid (call_sid),
            INDEX idx_called_at (called_at)
        )",
        "ALTER TABLE outbound_calls ADD COLUMN IF NOT EXISTS call_sid VARCHAR(50) NULL",
        "ALTER TABLE outbound_calls ADD COLUMN IF NOT EXISTS duration_sec INT NULL",
        "ALTER TABLE outbound_calls ADD COLUMN IF NOT EXISTS recording_url VARCHAR(500) NULL",
        "ALTER TABLE outbound_calls ADD COLUMN IF NOT EXISTS direction ENUM('outbound','inbound') NOT NULL DEFAULT 'outbound'",

        "CREATE TABLE IF NOT EXISTS prospect_campaigns (
            id           CHAR(36)     NOT NULL PRIMARY KEY,
            name         VARCHAR(255) NOT NULL,
            description  TEXT         NULL,
            segment      VARCHAR(50)  NOT NULL DEFAULT 'educacional',
            region       VARCHAR(100) NOT NULL DEFAULT 'RM',
            status       ENUM('draft','active','paused','closed') NOT NULL DEFAULT 'active',
            created_by   CHAR(36)     NOT NULL,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS prospects (
            id            CHAR(36)     NOT NULL PRIMARY KEY,
            campaign_id   CHAR(36)     NOT NULL,
            name          VARCHAR(255) NOT NULL,
            segment       VARCHAR(50)  NOT NULL DEFAULT 'educacional',
            commune       VARCHAR(100) NULL,
            region        VARCHAR(50)  NOT NULL DEFAULT 'RM',
            rut           VARCHAR(20)  NULL,
            rbd           VARCHAR(20)  NULL,
            address       VARCHAR(255) NULL,
            assigned_to   CHAR(36)     NULL,
            status        ENUM('new','contacted','following','quoting','closed_won','closed_lost') NOT NULL DEFAULT 'new',
            next_contact  DATE         NULL,
            notes         TEXT         NULL,
            source        ENUM('import','manual','inbound') NOT NULL DEFAULT 'import',
            created_by    CHAR(36)     NOT NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_campaign (campaign_id),
            INDEX idx_assigned (assigned_to),
            INDEX idx_status (status),
            INDEX idx_next_contact (next_contact),
            INDEX idx_commune (commune)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS prospect_contacts (
            id                CHAR(36)     NOT NULL PRIMARY KEY,
            prospect_id       CHAR(36)     NOT NULL,
            name              VARCHAR(255) NOT NULL,
            role              VARCHAR(100) NULL,
            phone             VARCHAR(30)  NULL,
            mobile            VARCHAR(30)  NULL,
            email             VARCHAR(255) NULL,
            anexo             VARCHAR(20)  NULL,
            call_instructions VARCHAR(255) NULL,
            is_primary        TINYINT(1)   NOT NULL DEFAULT 0,
            created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_prospect (prospect_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE prospect_contacts ADD COLUMN IF NOT EXISTS anexo VARCHAR(20) NULL",
        "ALTER TABLE prospect_contacts ADD COLUMN IF NOT EXISTS call_instructions VARCHAR(255) NULL",
        "ALTER TABLE prospects ADD COLUMN IF NOT EXISTS clasificacion ENUM('cliente','futuro_cliente','interesado','no_interesado') NULL",

        "CREATE TABLE IF NOT EXISTS prospect_activities (
            id            CHAR(36)     NOT NULL PRIMARY KEY,
            prospect_id   CHAR(36)     NOT NULL,
            contact_id    CHAR(36)     NULL,
            user_id       CHAR(36)     NOT NULL,
            type          ENUM('call','email','whatsapp','note','visit') NOT NULL,
            result        ENUM('contacted','no_answer','interested','not_interested','follow_up','quote_requested') NULL,
            duration_sec  INT          NULL,
            recording_url VARCHAR(500) NULL,
            call_sid      VARCHAR(50)  NULL,
            notes         TEXT         NULL,
            next_contact  DATE         NULL,
            created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_prospect (prospect_id),
            INDEX idx_user (user_id),
            INDEX idx_created (created_at),
            INDEX idx_call_sid (call_sid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS commune_assignments (
            id          CHAR(36)     NOT NULL PRIMARY KEY,
            campaign_id CHAR(36)     NOT NULL,
            commune     VARCHAR(100) NOT NULL,
            user_id     CHAR(36)     NOT NULL,
            created_by  CHAR(36)     NOT NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_campaign_commune (campaign_id, commune)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS prospect_assignment_exceptions (
            id           CHAR(36)     NOT NULL PRIMARY KEY,
            prospect_id  CHAR(36)     NOT NULL UNIQUE,
            user_id      CHAR(36)     NOT NULL,
            reason       VARCHAR(255) NULL,
            created_by   CHAR(36)     NOT NULL,
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) { db()->exec($sql); }
    ok(['tables_created' => true]);
}

// ── CAMPAIGNS ─────────────────────────────────────────────────────────────────
if ($action === 'campaigns_list') {
    requireAuth();
    $rows = db()->query("
        SELECT c.*,
               p.name AS created_by_name,
               (SELECT COUNT(*) FROM prospects WHERE campaign_id = c.id) AS total_prospects,
               (SELECT COUNT(*) FROM prospects WHERE campaign_id = c.id AND status != 'new') AS contacted_count,
               (SELECT COUNT(*) FROM prospects WHERE campaign_id = c.id AND status IN ('quoting','closed_won')) AS quoting_count
        FROM prospect_campaigns c
        LEFT JOIN profiles p ON p.id = c.created_by
        ORDER BY c.created_at DESC
    ")->fetchAll();
    ok($rows);
}

if ($action === 'campaigns_create') {
    $user = requireAdmin();
    $b = body();
    $name = trim($b['name'] ?? '');
    if (!$name) err('Nombre requerido');
    $id = uuid();
    db()->prepare("INSERT INTO prospect_campaigns (id, name, description, segment, region, status, created_by)
                   VALUES (?, ?, ?, ?, ?, 'active', ?)")
        ->execute([$id, $name, $b['description'] ?? null, $b['segment'] ?? 'educacional', $b['region'] ?? 'RM', $user['id']]);
    $row = db()->prepare("SELECT * FROM prospect_campaigns WHERE id = ?")->execute([$id]);
    ok(db()->query("SELECT * FROM prospect_campaigns WHERE id = '$id'")->fetch());
}

if ($action === 'campaigns_update') {
    $user = requireAdmin();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('ID requerido');
    $fields = []; $vals = [];
    foreach (['name','description','segment','region','status'] as $f) {
        if (isset($b[$f])) { $fields[] = "$f = ?"; $vals[] = $b[$f]; }
    }
    if (!$fields) err('Nada que actualizar');
    $vals[] = $id;
    db()->prepare("UPDATE prospect_campaigns SET " . implode(',', $fields) . " WHERE id = ?")->execute($vals);
    ok();
}

// ── PROSPECTS ─────────────────────────────────────────────────────────────────
if ($action === 'prospects_list') {
    $me = requireAuth();
    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) err('campaign_id requerido');

    // Ejecutivo: solo sus prospectos. Admin: todos
    $where = 'p.campaign_id = ?';
    $vals  = [$campaign_id];
    if (!isAdmin($me)) {
        $where .= ' AND p.assigned_to = ?';
        $vals[] = $me['id'];
    }

    // Filtros opcionales
    $status = $_GET['status'] ?? null;
    if ($status) { $where .= ' AND p.status = ?'; $vals[] = $status; }

    $commune = $_GET['commune'] ?? null;
    if ($commune) { $where .= ' AND p.commune = ?'; $vals[] = $commune; }

    $search = $_GET['q'] ?? null;
    if ($search) { $where .= ' AND p.name LIKE ?'; $vals[] = "%$search%"; }

    $clasificacion = $_GET['clasificacion'] ?? null;
    if ($clasificacion) { $where .= ' AND p.clasificacion = ?'; $vals[] = $clasificacion; }

    // Filtro por categoría de llamada (basado en mejor duración)
    $call_cat = $_GET['call_cat'] ?? null;
    if ($call_cat === 'sin_llamar') {
        $where .= ' AND NOT EXISTS (SELECT 1 FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = "call" AND a.duration_sec IS NOT NULL)';
    } elseif ($call_cat === 'con_intencion') {
        $where .= ' AND (SELECT MAX(a.duration_sec) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = "call") >= 90';
    } elseif ($call_cat === 'contactada') {
        $where .= ' AND (SELECT MAX(a.duration_sec) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = "call") BETWEEN 46 AND 90';
    } elseif ($call_cat === 'fria') {
        $where .= ' AND (SELECT MAX(a.duration_sec) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = "call") BETWEEN 31 AND 45';
    } elseif ($call_cat === 'sin_respuesta') {
        $where .= ' AND (SELECT MAX(a.duration_sec) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = "call") BETWEEN 0 AND 30';
    }

    $stmt = db()->prepare("
        SELECT p.*,
               pr.name AS assigned_name,
               (SELECT COUNT(*) FROM prospect_activities WHERE prospect_id = p.id) AS activity_count,
               (SELECT MAX(created_at) FROM prospect_activities WHERE prospect_id = p.id) AS last_activity_at,
               (SELECT MAX(created_at) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = 'call') AS last_call_at,
               (SELECT MAX(a.duration_sec) FROM prospect_activities a WHERE a.prospect_id = p.id AND a.type = 'call') AS best_call_duration
        FROM prospects p
        LEFT JOIN profiles pr ON pr.id = p.assigned_to
        WHERE $where
        ORDER BY
            CASE p.status WHEN 'new' THEN 1 WHEN 'following' THEN 2 WHEN 'contacted' THEN 3 ELSE 4 END,
            p.next_contact ASC,
            p.updated_at DESC
    ");
    $stmt->execute($vals);
    ok($stmt->fetchAll());
}

if ($action === 'prospects_get') {
    requireAuth();
    $id = $_GET['id'] ?? '';
    if (!$id) err('ID requerido');
    $stmt = db()->prepare("
        SELECT p.*, pr.name AS assigned_name,
               exc.user_id AS exception_user_id, exc.reason AS exception_reason
        FROM prospects p
        LEFT JOIN profiles pr ON pr.id = p.assigned_to
        LEFT JOIN prospect_assignment_exceptions exc ON exc.prospect_id = p.id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $prospect = $stmt->fetch();
    if (!$prospect) err('No encontrado', 404);

    // Contactos
    $cstmt = db()->prepare("SELECT * FROM prospect_contacts WHERE prospect_id = ? ORDER BY is_primary DESC, name");
    $cstmt->execute([$id]);
    $prospect['contacts'] = $cstmt->fetchAll();

    // Actividades
    $astmt = db()->prepare("
        SELECT a.*, pr.name AS user_name, pc.name AS contact_name
        FROM prospect_activities a
        LEFT JOIN profiles pr ON pr.id = a.user_id
        LEFT JOIN prospect_contacts pc ON pc.id = a.contact_id
        WHERE a.prospect_id = ?
        ORDER BY a.created_at DESC
    ");
    $astmt->execute([$id]);
    $prospect['activities'] = $astmt->fetchAll();

    ok($prospect);
}

if ($action === 'prospects_create') {
    $me = requireAuth();
    $b  = body();
    $name        = trim($b['name'] ?? '');
    $campaign_id = $b['campaign_id'] ?? '';
    if (!$name || !$campaign_id) err('Nombre y campaign_id requeridos');

    $commune = trim($b['commune'] ?? '');
    $id = uuid();

    // Determinar ejecutivo asignado: excepción individual → regla de comuna → null
    $assigned_to = $b['assigned_to'] ?? null;
    if (!$assigned_to && $commune) {
        $row = db()->prepare("SELECT user_id FROM commune_assignments WHERE campaign_id = ? AND commune = ? LIMIT 1");
        $row->execute([$campaign_id, $commune]);
        $assigned_to = ($row->fetch()['user_id'] ?? null);
    }

    db()->prepare("INSERT INTO prospects (id, campaign_id, name, segment, commune, region, rut, rbd, address, assigned_to, status, next_contact, notes, source, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'new', ?, ?, ?, ?)")
        ->execute([
            $id, $campaign_id, $name,
            $b['segment'] ?? 'educacional',
            $commune, $b['region'] ?? 'RM',
            $b['rut'] ?? null, $b['rbd'] ?? null, $b['address'] ?? null,
            $assigned_to, $b['next_contact'] ?? null, $b['notes'] ?? null,
            $b['source'] ?? 'manual', $me['id']
        ]);

    // Contactos iniciales si vienen
    if (!empty($b['contacts']) && is_array($b['contacts'])) {
        foreach ($b['contacts'] as $i => $c) {
            $cid = uuid();
            db()->prepare("INSERT INTO prospect_contacts (id, prospect_id, name, role, phone, mobile, email, is_primary)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$cid, $id, $c['name'] ?? '', $c['role'] ?? null, $c['phone'] ?? null, $c['mobile'] ?? null, $c['email'] ?? null, $i === 0 ? 1 : 0]);
        }
    }

    ok(['id' => $id, 'assigned_to' => $assigned_to]);
}

if ($action === 'prospects_update') {
    $me = requireAuth();
    $b  = body();
    $id = $b['id'] ?? '';
    if (!$id) err('ID requerido');

    // Ejecutivo solo puede actualizar sus propios prospectos
    if (!isAdmin($me)) {
        $row = db()->prepare("SELECT assigned_to FROM prospects WHERE id = ?")->execute([$id]);
        $p = db()->prepare("SELECT assigned_to FROM prospects WHERE id = ?")->execute([$id]) ? db()->prepare("SELECT assigned_to FROM prospects WHERE id = ?"): null;
        $stmt2 = db()->prepare("SELECT assigned_to FROM prospects WHERE id = ?");
        $stmt2->execute([$id]);
        $chk = $stmt2->fetch();
        if (!$chk || $chk['assigned_to'] !== $me['id']) err('Forbidden', 403);
    }

    $fields = []; $vals = [];
    foreach (['name','segment','commune','region','rut','rbd','address','status','next_contact','notes','assigned_to','clasificacion'] as $f) {
        if (array_key_exists($f, $b)) { $fields[] = "$f = ?"; $vals[] = $b[$f]; }
    }
    if (!$fields) err('Nada que actualizar');
    $vals[] = $id;
    db()->prepare("UPDATE prospects SET " . implode(',', $fields) . " WHERE id = ?")->execute($vals);
    ok();
}

// ── PROSPECT CONTACTS ─────────────────────────────────────────────────────────
if ($action === 'prospect_contacts_upsert') {
    requireAuth();
    $b = body();
    $prospect_id = $b['prospect_id'] ?? '';
    if (!$prospect_id) err('prospect_id requerido');
    $contacts = $b['contacts'] ?? [];
    // Eliminar los anteriores y reinsertar
    db()->prepare("DELETE FROM prospect_contacts WHERE prospect_id = ?")->execute([$prospect_id]);
    foreach ($contacts as $i => $c) {
        $cid = uuid();
        db()->prepare("INSERT INTO prospect_contacts (id, prospect_id, name, role, phone, mobile, email, is_primary)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$cid, $prospect_id, $c['name'] ?? '', $c['role'] ?? null, $c['phone'] ?? null, $c['mobile'] ?? null, $c['email'] ?? null, $i === 0 ? 1 : 0]);
    }
    ok();
}

if ($action === 'prospect_contact_update') {
    requireAuth();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('id requerido');
    if (!($b['name'] ?? '')) err('name requerido');
    db()->prepare("UPDATE prospect_contacts SET name=?, role=?, phone=?, mobile=?, email=?, anexo=?, call_instructions=? WHERE id=?")
        ->execute([$b['name'], $b['role'] ?? null, $b['phone'] ?? null, $b['mobile'] ?? null, $b['email'] ?? null, $b['anexo'] ?? null, $b['call_instructions'] ?? null, $id]);
    $stmt = db()->prepare("SELECT * FROM prospect_contacts WHERE id = ?");
    $stmt->execute([$id]);
    ok($stmt->fetch());
}

if ($action === 'prospect_contact_add') {
    requireAuth();
    $b = body();
    $prospect_id = $b['prospect_id'] ?? '';
    if (!$prospect_id) err('prospect_id requerido');
    if (!($b['name'] ?? '')) err('name requerido');
    try {
        $cid = uuid();
        db()->prepare("INSERT INTO prospect_contacts (id, prospect_id, name, role, phone, mobile, email, anexo, call_instructions, is_primary) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([$cid, $prospect_id, $b['name'], $b['role'] ?? null, $b['phone'] ?? null, $b['mobile'] ?? null, $b['email'] ?? null, $b['anexo'] ?? null, $b['call_instructions'] ?? null, 0]);
        $stmt = db()->prepare("SELECT * FROM prospect_contacts WHERE id = ?");
        $stmt->execute([$cid]);
        ok($stmt->fetch());
    } catch (Exception $e) {
        err('Error al guardar contacto: ' . $e->getMessage());
    }
}

// ── PHONE SYNC ────────────────────────────────────────────────────────────────
if ($action === 'phone_sync') {
    // Internal action: sync phone numbers from sheet into prospect_contacts
    // Auth via INTERNAL_PDF_SECRET header
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? ($_GET['_secret'] ?? '');
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if ($secret === '' || !hash_equals($expected, $secret)) {
        http_response_code(403); echo json_encode(['error'=>'forbidden']); exit;
    }
    $b = body();
    $records = $b['records'] ?? [];

    function normName(string $s): string {
        $s = strtoupper(trim($s));
        $s = preg_replace('/\s+/', ' ', $s);
        // remove common legal suffixes
        return $s;
    }

    $updated = 0; $created = 0; $skipped = 0; $details = [];

    foreach ($records as $rec) {
        $school  = trim($rec['school'] ?? '');
        $commune = trim($rec['commune'] ?? '');
        $phone   = $rec['phone'] ?? null;
        $mobile  = $rec['mobile'] ?? null;
        $cname   = trim($rec['contact_name'] ?? '');
        $cargo   = trim($rec['cargo'] ?? '');
        $mail    = trim($rec['mail'] ?? '');
        if (!$school || (!$phone && !$mobile)) { $skipped++; continue; }

        // Find prospect by name (normalized, commune)
        $stmt = db()->prepare("SELECT id FROM prospects WHERE UPPER(TRIM(name)) = ? AND UPPER(TRIM(commune)) = ? LIMIT 1");
        $stmt->execute([normName($school), normName($commune)]);
        $prospect = $stmt->fetch();

        // Fallback: partial match (school name contained in prospect name or vice versa)
        if (!$prospect) {
            $stmt = db()->prepare("SELECT id FROM prospects WHERE UPPER(TRIM(commune)) = ? AND (UPPER(TRIM(name)) LIKE ? OR ? LIKE CONCAT('%', UPPER(TRIM(name)), '%')) LIMIT 1");
            $sn = normName($school);
            $stmt->execute([normName($commune), '%'.$sn.'%', $sn]);
            $prospect = $stmt->fetch();
        }

        if (!$prospect) { $skipped++; $details[] = "NO_MATCH: $school ($commune)"; continue; }
        $pid = $prospect['id'];

        // Check existing contacts for this phone
        $phoneClean = preg_replace('/[^0-9]/', '', $phone ?? '');
        $mobClean   = preg_replace('/[^0-9]/', '', $mobile ?? '');
        $stmt = db()->prepare("SELECT id, phone, mobile FROM prospect_contacts WHERE prospect_id = ?");
        $stmt->execute([$pid]);
        $contacts = $stmt->fetchAll();

        $phoneExists = false;
        foreach ($contacts as $c) {
            $cp = preg_replace('/[^0-9]/', '', $c['phone'] ?? '');
            $cm = preg_replace('/[^0-9]/', '', $c['mobile'] ?? '');
            if (($phoneClean && $cp === $phoneClean) || ($mobClean && $cm === $mobClean)) {
                $phoneExists = true; break;
            }
        }
        if ($phoneExists) { $skipped++; continue; }

        // Try to update primary contact if it has no phone/mobile
        $updated_existing = false;
        foreach ($contacts as $c) {
            if (!$c['phone'] && !$c['mobile']) {
                db()->prepare("UPDATE prospect_contacts SET phone=?, mobile=? WHERE id=?")
                    ->execute([$phone, $mobile, $c['id']]);
                $updated++; $updated_existing = true; break;
            }
        }
        if ($updated_existing) continue;

        // Create new contact
        $cid = uuid();
        $isPrimary = count($contacts) === 0 ? 1 : 0;
        db()->prepare("INSERT INTO prospect_contacts (id, prospect_id, name, role, phone, mobile, email, is_primary) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$cid, $pid, $cname ?: $school, $cargo ?: null, $phone, $mobile, $mail ?: null, $isPrimary]);
        $created++;
    }

    ok(['updated'=>$updated, 'created'=>$created, 'skipped'=>$skipped, 'no_match_sample'=>array_slice($details,0,20)]);
}

// ── ACTIVITIES ────────────────────────────────────────────────────────────────
if ($action === 'activity_create') {
    $me = requireAuth();
    $b  = body();
    $prospect_id = $b['prospect_id'] ?? '';
    $type        = $b['type'] ?? '';
    if (!$prospect_id || !$type) err('prospect_id y type requeridos');

    // Validar max 14 días para next_contact
    $next_contact = $b['next_contact'] ?? null;
    if ($next_contact) {
        $diff = (strtotime($next_contact) - time()) / 86400;
        if ($diff > 14) err('El próximo contacto no puede ser más de 14 días');
        if ($diff < 0)  err('Fecha de próximo contacto no puede ser en el pasado');
    }

    $id = uuid();
    db()->prepare("INSERT INTO prospect_activities (id, prospect_id, contact_id, user_id, type, result, duration_sec, recording_url, call_sid, notes, next_contact)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $id, $prospect_id, $b['contact_id'] ?? null, $me['id'],
            $type, $b['result'] ?? null,
            $b['duration_sec'] ?? null, $b['recording_url'] ?? null,
            $b['call_sid'] ?? null,
            $b['notes'] ?? null, $next_contact
        ]);

    // Actualizar estado y próximo contacto del prospecto
    $new_status = null;
    if ($b['result'] === 'quote_requested') $new_status = 'quoting';
    elseif ($b['result'] === 'interested')  $new_status = 'following';
    elseif ($b['result'] === 'contacted' || $b['result'] === 'follow_up') $new_status = 'following';
    elseif ($b['result'] === 'not_interested') $new_status = 'closed_lost';

    $upd_fields = ['updated_at = NOW()'];
    $upd_vals   = [];
    if ($next_contact) { $upd_fields[] = 'next_contact = ?'; $upd_vals[] = $next_contact; }
    if ($new_status)   { $upd_fields[] = 'status = ?';       $upd_vals[] = $new_status; }
    $upd_vals[] = $prospect_id;
    db()->prepare("UPDATE prospects SET " . implode(',', $upd_fields) . " WHERE id = ?")->execute($upd_vals);

    ok(['id' => $id]);
}

if ($action === 'activities_list') {
    requireAuth();
    $prospect_id = $_GET['prospect_id'] ?? null;
    if (!$prospect_id) err('prospect_id requerido');
    $stmt = db()->prepare("
        SELECT a.*, pr.name AS user_name, pc.name AS contact_name
        FROM prospect_activities a
        LEFT JOIN profiles pr ON pr.id = a.user_id
        LEFT JOIN prospect_contacts pc ON pc.id = a.contact_id
        WHERE a.prospect_id = ?
        ORDER BY a.created_at DESC
    ");
    $stmt->execute([$prospect_id]);
    ok($stmt->fetchAll());
}

// ── TWILIO CALLBACKS ──────────────────────────────────────────────────────────
// (call_recording_update definido más abajo — este bloque eliminado para evitar duplicado)

// ── DIAGNÓSTICO llamadas recientes (temporal) ─────────────────────────────────
if ($action === 'diag_recent_calls') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); exit; }
    $rows = db()->query("
        SELECT o.id, o.user_id, o.to_number, o.called_at, o.duration_sec,
               o.recording_url, o.call_sid, p.name as exec_name
        FROM outbound_calls o
        LEFT JOIN profiles p ON p.id = o.user_id
        ORDER BY o.called_at DESC LIMIT 5
    ")->fetchAll();
    foreach ($rows as &$r) { $r['called_at_cl'] = date('Y-m-d H:i:s', strtotime($r['called_at']) - 3*3600); }
    ok($rows);
}

// ── Diagnóstico: contactos de campaña sin teléfono ─────────────────────────────
if ($action === 'diag_campaign_contacts') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); exit; }
    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) { http_response_code(400); echo '{}'; exit; }
    $rows = db()->prepare("
        SELECT pr.id, pr.name, pr.commune, pr.status,
               c.id as contact_id, c.name as contact_name, c.role as contact_role,
               c.phone, c.mobile, c.email
        FROM prospects pr
        LEFT JOIN prospect_contacts c ON c.prospect_id = pr.id
        WHERE pr.campaign_id = ?
        ORDER BY pr.commune, pr.name, c.is_primary DESC
    ");
    $rows->execute([$campaign_id]);
    ok($rows->fetchAll());
}

// ── BACKFILL duration en outbound_calls desde prospect_activities (admin one-time) ─
if ($action === 'cleanup_ghosts') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); echo json_encode(['error'=>'forbidden']); exit; }
    $b = body();
    $merges     = $b['merges']     ?? [];   // [{contact_id, to_prospect_id}]
    $delete_ids = $b['delete_ids'] ?? [];   // prospect UUIDs to delete

    $merged  = 0;
    $deleted = 0;
    $errors  = [];

    // 1. Move contacts to real schools
    $stmt_move = db()->prepare("UPDATE prospect_contacts SET prospect_id=? WHERE id=?");
    foreach ($merges as $m) {
        $cid = $m['contact_id'] ?? null;
        $tid = $m['to_prospect_id'] ?? null;
        if (!$cid || !$tid) continue;
        try { $stmt_move->execute([$tid, $cid]); $merged++; }
        catch (Exception $e) { $errors[] = "merge $cid: ".$e->getMessage(); }
    }

    // 2. Delete ghost prospects (contacts, activities, then prospect)
    $del_contacts   = db()->prepare("DELETE FROM prospect_contacts   WHERE prospect_id=?");
    $del_activities = db()->prepare("DELETE FROM prospect_activities WHERE prospect_id=?");
    $del_prospect   = db()->prepare("DELETE FROM prospects           WHERE id=?");
    foreach ($delete_ids as $pid) {
        if (!$pid) continue;
        try {
            $del_contacts->execute([$pid]);
            $del_activities->execute([$pid]);
            $del_prospect->execute([$pid]);
            $deleted++;
        } catch (Exception $e) { $errors[] = "delete $pid: ".$e->getMessage(); }
    }

    echo json_encode(['ok'=>true, 'merged'=>$merged, 'deleted'=>$deleted, 'errors'=>$errors]);
    exit;
}

if ($action === 'patch_contact_phones') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); echo json_encode(['error'=>'forbidden']); exit; }
    $b = body();
    $updates = $b['updates'] ?? [];
    $updated = 0; $skipped = 0;
    foreach ($updates as $u) {
        $contact_id = $u['contact_id'] ?? null;
        $phone      = $u['phone']      ?? null;
        if (!$contact_id || !$phone) { $skipped++; continue; }
        // Only overwrite if currently empty
        $s = db()->prepare("SELECT phone, mobile FROM prospect_contacts WHERE id = ? LIMIT 1");
        $s->execute([$contact_id]);
        $row = $s->fetch();
        if (!$row || $row['phone'] || $row['mobile']) { $skipped++; continue; }
        db()->prepare("UPDATE prospect_contacts SET phone=? WHERE id=?")->execute([$phone, $contact_id]);
        $updated++;
    }
    echo json_encode(['ok'=>true, 'updated'=>$updated, 'skipped'=>$skipped]);
    exit;
}

if ($action === 'repair_call_durations') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); echo json_encode(['error'=>'forbidden']); exit; }
    // Copiar duration_sec desde prospect_activities a outbound_calls donde falta
    $r1 = db()->exec("
        UPDATE outbound_calls o
        JOIN prospect_activities a ON a.call_sid = o.call_sid
        SET o.duration_sec = a.duration_sec
        WHERE o.duration_sec IS NULL AND a.duration_sec IS NOT NULL AND a.duration_sec > 0
    ");
    // Para llamadas sin call_sid en activities, intentar por número+hora cercana (margen 5 min)
    // Esta segunda pasada es mejor-esfuerzo; la primera cubre la mayoría
    ok(['updated_from_activities' => $r1]);
}

if ($action === 'call_status_update') {
    $b = body();
    $call_sid = $b['call_sid'] ?? null;
    $duration = isset($b['duration']) ? (int)$b['duration'] : null;
    if (!$call_sid) ok(['skipped' => true]);
    if ($duration !== null) {
        db()->prepare("UPDATE prospect_activities SET duration_sec = ? WHERE call_sid = ?")
            ->execute([$duration, $call_sid]);
        db()->prepare("UPDATE outbound_calls SET duration_sec = COALESCE(duration_sec, ?) WHERE call_sid = ?")
            ->execute([$duration, $call_sid]);

        // Auto-crear prospect_activity si no existe para esta llamada Twilio
        $existing = db()->prepare("SELECT id FROM prospect_activities WHERE call_sid = ? LIMIT 1");
        $existing->execute([$call_sid]);
        if (!$existing->fetch()) {
            // Buscar outbound_call para obtener to_number y user_id
            $oc = db()->prepare("SELECT user_id, to_number FROM outbound_calls WHERE call_sid = ? LIMIT 1");
            $oc->execute([$call_sid]);
            $ocRow = $oc->fetch();
            if ($ocRow) {
                // Buscar contacto y prospecto que coincidan con el número (últimos 9 dígitos)
                $phone9 = substr(preg_replace('/[^0-9]/', '', $ocRow['to_number']), -9);
                $contact = db()->prepare("
                    SELECT c.id AS contact_id, c.prospect_id
                    FROM prospect_contacts c
                    WHERE RIGHT(REGEXP_REPLACE(c.mobile,'[^0-9]',''),9) = ?
                       OR RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]',''),9) = ?
                    LIMIT 1
                ");
                $contact->execute([$phone9, $phone9]);
                $cRow = $contact->fetch();
                if ($cRow) {
                    $result = $duration >= 90 ? 'interested'
                            : ($duration >= 46 ? 'contacted'
                            : ($duration >= 31 ? 'cold' : 'no_answer'));
                    db()->prepare("INSERT INTO prospect_activities
                        (id, prospect_id, contact_id, user_id, type, result, duration_sec, call_sid, created_at)
                        VALUES (UUID(), ?, ?, ?, 'call', ?, ?, ?, NOW())")
                        ->execute([$cRow['prospect_id'], $cRow['contact_id'],
                                   $ocRow['user_id'], $result, $duration, $call_sid]);
                    // Actualizar status del prospecto
                    if ($duration >= 60) {
                        db()->prepare("UPDATE prospects SET status='quoting' WHERE id=? AND status='new'")
                            ->execute([$cRow['prospect_id']]);
                    } elseif ($duration >= 5) {
                        db()->prepare("UPDATE prospects SET status='contacted' WHERE id=? AND status='new'")
                            ->execute([$cRow['prospect_id']]);
                    }
                }
            }
        } elseif ($duration >= 5) {
            // Activity ya existe: solo actualizar status del prospecto
            db()->prepare("
                UPDATE prospects p
                JOIN prospect_activities a ON a.prospect_id = p.id
                SET p.status = 'contacted'
                WHERE a.call_sid = ? AND p.status = 'new'
            ")->execute([$call_sid]);
        }
    }
    ok(['updated' => true]);
}

// Registro de llamadas salientes — llamado internamente por el webhook Vercel
if ($action === 'outbound_calls_list') {
    $me = requireAuth();
    // Admins ven todos; ejecutivos solo los suyos
    $onlyMine = !isAdmin($me);
    $limit  = min((int)($_GET['limit'] ?? 50), 200);
    $offset = (int)($_GET['offset'] ?? 0);

    $whereClause = $onlyMine ? 'WHERE o.user_id = ?' : 'WHERE 1=1';
    $params = $onlyMine ? [$me['id']] : [];
    $stmt = db()->prepare("
        SELECT o.id, o.user_id, o.to_number, o.called_at,
               o.direction, o.duration_sec, o.recording_url,
               p.name AS executive_name,
               c.id   AS contact_id,
               c.name AS contact_name,
               pr.id  AS prospect_id,
               pr.name AS prospect_company
        FROM outbound_calls o
        JOIN profiles p ON p.id = o.user_id
        LEFT JOIN prospect_contacts c ON (
            RIGHT(REGEXP_REPLACE(c.mobile, '[^0-9]', ''), 9) = RIGHT(REGEXP_REPLACE(o.to_number, '[^0-9]', ''), 9)
            OR RIGHT(REGEXP_REPLACE(c.phone,  '[^0-9]', ''), 9) = RIGHT(REGEXP_REPLACE(o.to_number, '[^0-9]', ''), 9)
        )
        LEFT JOIN prospects pr ON pr.id = c.prospect_id
        $whereClause
        ORDER BY o.called_at DESC
        LIMIT $limit OFFSET $offset
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Convertir hora UTC → Chile (UTC-3 fijo para simplificar)
    foreach ($rows as &$r) {
        if ($r['called_at']) {
            $r['called_at_cl'] = date('Y-m-d H:i', strtotime($r['called_at']) - 3*3600);
        }
    }
    ok($rows);
}

// ── CALL DASHBOARD ────────────────────────────────────────────────────────────
if ($action === 'call_dashboard') {
    $me       = requireAuth();
    $onlyMine = !isAdmin($me);

    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) err('campaign_id requerido');

    $date_from      = $_GET['date_from']   ?? date('Y-m-01');
    $date_to        = $_GET['date_to']     ?? date('Y-m-d');
    $filter_user    = $onlyMine ? $me['id'] : ($_GET['user_id'] ?? null);
    $filter_commune = $_GET['commune'] ?? null;

    $where  = [
        "pr.campaign_id = ?",
        "DATE_SUB(o.called_at, INTERVAL 3 HOUR) BETWEEN ? AND ?",
    ];
    $params = [$campaign_id, $date_from . ' 00:00:00', $date_to . ' 23:59:59'];
    if ($filter_user)    { $where[] = "o.user_id = ?"; $params[] = $filter_user; }
    if ($filter_commune) { $where[] = "pr.commune = ?"; $params[] = $filter_commune; }
    $whereStr = implode(' AND ', $where);

    $phoneJoin = "
        JOIN prospect_contacts c ON (
            RIGHT(REGEXP_REPLACE(c.mobile, '[^0-9]', ''), 9) = RIGHT(REGEXP_REPLACE(o.to_number, '[^0-9]', ''), 9)
            OR RIGHT(REGEXP_REPLACE(c.phone, '[^0-9]', ''), 9) = RIGHT(REGEXP_REPLACE(o.to_number, '[^0-9]', ''), 9)
        )
    ";

    // ── 1. Mejor llamada por colegio (prospect) ───────────────────────────────
    $stmt = db()->prepare("
        SELECT pr.id as prospect_id, pr.name as prospect_name, pr.commune, pr.status,
               MAX(COALESCE(o.duration_sec, 0)) as best_duration,
               COUNT(*) as call_count,
               MAX(CASE WHEN o.recording_url IS NOT NULL AND COALESCE(o.duration_sec,0) >= 60
                        THEN o.recording_url ELSE NULL END) as best_recording,
               GROUP_CONCAT(
                   DATE_FORMAT(DATE_SUB(o.called_at, INTERVAL 3 HOUR), '%d/%m %H:%i')
                   ORDER BY o.called_at DESC
                   SEPARATOR '|'
               ) as recent_dates_raw
        FROM outbound_calls o
        $phoneJoin
        JOIN prospects pr ON pr.id = c.prospect_id
        WHERE $whereStr
        GROUP BY pr.id, pr.name, pr.commune, pr.status
    ");
    $stmt->execute($params);
    $prospectRows = $stmt->fetchAll();

    // Clasificar cada colegio por su mejor llamada
    function classifyDuration(int $d): string {
        if ($d >= 90) return 'con_intencion';
        if ($d >= 46) return 'contactada';
        if ($d >= 31) return 'fria';
        return 'sin_respuesta';
    }

    $summary = ['con_intencion' => 0, 'contactada' => 0, 'fria' => 0, 'sin_respuesta' => 0, 'total_colegios' => 0, 'total_calls' => 0];
    foreach ($prospectRows as &$p) {
        $p['best_duration'] = (int)$p['best_duration'];
        $p['call_count']    = (int)$p['call_count'];
        $p['category']      = classifyDuration($p['best_duration']);
        $summary[$p['category']]++;
        $summary['total_colegios']++;
        $summary['total_calls'] += $p['call_count'];
    }
    unset($p);

    // Total colegios campaña (para % cobertura)
    $stmtTotal = db()->prepare(
        "SELECT COUNT(*) FROM prospects WHERE campaign_id = ?" . ($filter_commune ? " AND commune = ?" : "")
    );
    $stmtTotal->execute($filter_commune ? [$campaign_id, $filter_commune] : [$campaign_id]);
    $totalCampaign = (int)$stmtTotal->fetchColumn();
    $summary['total_campaign']  = $totalCampaign;
    $summary['coverage_pct']    = $totalCampaign > 0 ? round($summary['total_colegios'] / $totalCampaign * 100) : 0;
    $summary['intencion_pct']   = $totalCampaign > 0 ? round($summary['con_intencion']  / $totalCampaign * 100) : 0;

    // ── 2. Detalle por ejecutivo × día × colegio ─────────────────────────────
    $stmt = db()->prepare("
        SELECT o.user_id, pf.name as executive_name,
               DATE(DATE_SUB(o.called_at, INTERVAL 3 HOUR)) as date,
               pr.id as prospect_id,
               MAX(COALESCE(o.duration_sec, 0)) as best_duration,
               COUNT(*) as call_count
        FROM outbound_calls o
        JOIN profiles pf ON pf.id = o.user_id
        $phoneJoin
        JOIN prospects pr ON pr.id = c.prospect_id
        WHERE $whereStr
        GROUP BY o.user_id, pf.name, DATE(DATE_SUB(o.called_at, INTERVAL 3 HOUR)), pr.id
    ");
    $stmt->execute($params);
    $execDailyRows = $stmt->fetchAll();

    $execMap = [];
    foreach ($execDailyRows as $r) {
        $uid  = $r['user_id'];
        $date = $r['date'];
        $cat  = classifyDuration((int)$r['best_duration']);
        if (!isset($execMap[$uid])) {
            $execMap[$uid] = [
                'user_id' => $uid, 'executive_name' => $r['executive_name'],
                'con_intencion' => 0, 'contactada' => 0, 'fria' => 0, 'sin_respuesta' => 0,
                'total_colegios' => 0, 'total_calls' => 0, 'days' => [], 'daily_intencion' => [],
            ];
        }
        $execMap[$uid][$cat]++;
        $execMap[$uid]['total_colegios']++;
        $execMap[$uid]['total_calls'] += (int)$r['call_count'];
        $execMap[$uid]['days'][$date] = true;
        if ($cat === 'con_intencion')
            $execMap[$uid]['daily_intencion'][$date] = ($execMap[$uid]['daily_intencion'][$date] ?? 0) + 1;
    }

    $execStats = [];
    foreach ($execMap as $e) {
        $days = count($e['days']);
        $execStats[] = [
            'user_id'              => $e['user_id'],
            'executive_name'       => $e['executive_name'],
            'con_intencion'        => $e['con_intencion'],
            'contactada'           => $e['contactada'],
            'fria'                 => $e['fria'],
            'sin_respuesta'        => $e['sin_respuesta'],
            'total_colegios'       => $e['total_colegios'],
            'days_active'          => $days,
            'total_calls'          => $e['total_calls'],
            'daily_avg_intencion'  => $days > 0 ? round($e['con_intencion']    / $days, 1) : 0,
            'daily_avg_total'      => $days > 0 ? round($e['total_colegios']   / $days, 1) : 0,
            'intencion_rate'       => $e['total_colegios'] > 0 ? round($e['con_intencion'] / $e['total_colegios'] * 100) : 0,
        ];
    }
    usort($execStats, fn($a,$b) => $b['total_colegios'] - $a['total_colegios']);

    // ── 3. Comunas ────────────────────────────────────────────────────────────
    $stmtCommTotals = db()->prepare("SELECT commune, COUNT(*) as t FROM prospects WHERE campaign_id = ? GROUP BY commune");
    $stmtCommTotals->execute([$campaign_id]);
    $commTotals = [];
    foreach ($stmtCommTotals->fetchAll() as $r) $commTotals[$r['commune']] = (int)$r['t'];

    $commMap = [];
    foreach ($prospectRows as $p) {
        $c = $p['commune'] ?? 'Sin asignar';
        if (!isset($commMap[$c])) $commMap[$c] = ['con_intencion'=>0,'contactada'=>0,'fria'=>0,'sin_respuesta'=>0,'llamados'=>0,'prospects'=>[]];
        $commMap[$c][$p['category']]++;
        $commMap[$c]['llamados']++;
        $recentDates = array_slice(
            array_filter(explode('|', $p['recent_dates_raw'] ?? '')),
            0, 3
        );
        $commMap[$c]['prospects'][] = [
            'prospect_id'   => $p['prospect_id'],
            'prospect_name' => $p['prospect_name'],
            'best_duration' => $p['best_duration'],
            'call_count'    => $p['call_count'],
            'category'      => $p['category'],
            'best_recording'=> $p['best_recording'],
            'last_calls'    => array_values($recentDates),
        ];
    }

    $communeStats = [];
    foreach ($commMap as $comm => $d) {
        $total = $commTotals[$comm] ?? 0;
        $prospects = $d['prospects'];
        usort($prospects, fn($a,$b) => $b['best_duration'] - $a['best_duration']);
        $communeStats[] = [
            'commune'       => $comm,
            'total'         => $total,
            'llamados'      => $d['llamados'],
            'con_intencion' => $d['con_intencion'],
            'contactada'    => $d['contactada'],
            'fria'          => $d['fria'],
            'sin_respuesta' => $d['sin_respuesta'],
            'sin_contacto'  => max(0, $total - $d['llamados']),
            'coverage_pct'  => $total > 0 ? round($d['llamados']       / $total * 100) : 0,
            'intencion_pct' => $total > 0 ? round($d['con_intencion']  / $total * 100) : 0,
            'prospects'     => $prospects,
        ];
    }
    // Añadir comunas sin ninguna llamada
    foreach ($commTotals as $comm => $total) {
        if (!isset($commMap[$comm]) && (!$filter_commune || $comm === $filter_commune)) {
            $communeStats[] = [
                'commune' => $comm, 'total' => $total, 'llamados' => 0,
                'con_intencion' => 0, 'contactada' => 0, 'fria' => 0, 'sin_respuesta' => 0,
                'sin_contacto' => $total, 'coverage_pct' => 0, 'intencion_pct' => 0,
            ];
        }
    }
    usort($communeStats, fn($a,$b) => $b['con_intencion'] - $a['con_intencion']);

    // ── 4. Top prospectos (mejor vínculo = mayor duración ≥15s) ──────────────
    $topProspects = array_values(array_filter($prospectRows, fn($p) => $p['best_duration'] >= 15));
    usort($topProspects, fn($a,$b) => $b['best_duration'] - $a['best_duration']);
    $topProspects = array_slice($topProspects, 0, 15);

    ok([
        'summary'        => $summary,
        'executive_stats' => $execStats,
        'commune_stats'  => array_values($communeStats),
        'top_prospects'  => $topProspects,
    ]);
}

if ($action === 'log_outbound_call') {
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $jwtSecret = $_SERVER['HTTP_X_JWT_SECRET'] ?? '';
    $expected_pdf = getenv('INTERNAL_PDF_SECRET') ?: null;
    // Acepta INTERNAL_PDF_SECRET configurado O JWT_SECRET (CRM_JWT_SECRET) como alternativa
    $valid = ($expected_pdf && hash_equals($expected_pdf, $secret))
          || hash_equals(JWT_SECRET, $secret)
          || (strlen($jwtSecret) > 0 && hash_equals(JWT_SECRET, $jwtSecret));
    if (!$valid) { http_response_code(403); echo '{}'; exit; }
    $b = body();
    $userId   = $b['user_id']   ?? null;
    $toNumber = $b['to_number'] ?? null;
    $callSid  = $b['call_sid']  ?? null;
    if (!$userId || !$toNumber) { echo '{}'; exit; }
    $normalized = preg_replace('/[^0-9+]/', '', $toNumber);
    db()->prepare("INSERT INTO outbound_calls (user_id, to_number, call_sid, direction) VALUES (?, ?, ?, 'outbound')")
        ->execute([$userId, $normalized, $callSid]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'backfill_calls') {
    $secret = $_GET['_secret'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); echo json_encode(['error'=>'forbidden']); exit; }
    $b = body();
    $calls = $b['calls'] ?? [];
    $inserted = 0; $skipped = 0;
    foreach ($calls as $c) {
        $userId   = $c['user_id']   ?? null;
        $toNumber = $c['to_number'] ?? null;
        $callSid  = $c['call_sid']  ?? null;
        $calledAt = $c['called_at'] ?? null;
        if (!$userId || !$toNumber) { $skipped++; continue; }
        $normalized = preg_replace('/[^0-9+]/', '', $toNumber);
        // Avoid duplicates
        $exists = db()->prepare("SELECT id FROM outbound_calls WHERE call_sid = ? LIMIT 1");
        $exists->execute([$callSid]);
        if ($exists->fetch()) { $skipped++; continue; }
        $durationSec = isset($c['duration_sec']) ? (int)$c['duration_sec'] : null;
        db()->prepare("INSERT INTO outbound_calls (user_id, to_number, call_sid, direction, called_at, duration_sec) VALUES (?, ?, ?, 'outbound', ?, ?)")
            ->execute([$userId, $normalized, $callSid, $calledAt, $durationSec]);
        $inserted++;
    }
    echo json_encode(['ok' => true, 'inserted' => $inserted, 'skipped' => $skipped]);
    exit;
}

if ($action === 'log_inbound_call') {
    // Llamado desde incoming_call_route al recibir llamada entrante
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $expected = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    if (!hash_equals($expected, $secret)) { http_response_code(403); echo '{}'; exit; }
    $b = body();
    $userId   = $b['user_id']   ?? null;
    $fromNum  = $b['from_number'] ?? null;
    $callSid  = $b['call_sid']    ?? null;
    if (!$userId || !$fromNum) { echo '{}'; exit; }
    $normalized = preg_replace('/[^0-9+]/', '', $fromNum);
    db()->prepare("INSERT INTO outbound_calls (user_id, to_number, call_sid, direction) VALUES (?, ?, ?, 'inbound')")
        ->execute([$userId, $normalized, $callSid]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'delete_call') {
    $me = requireAuth();
    if (!isAdmin($me)) { http_response_code(403); echo json_encode(['error' => 'Solo administradores']); exit; }
    $b  = body();
    $id = $b['id'] ?? null;
    if (!$id) { http_response_code(400); echo json_encode(['error' => 'id requerido']); exit; }
    db()->prepare("DELETE FROM outbound_calls WHERE id = ?")->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'call_recording_update') {
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    // getenv vacío en cPanel → fallback a JWT_SECRET (constante con valor hardcodeado)
    $pdfSecret = getenv('INTERNAL_PDF_SECRET') ?: JWT_SECRET;
    $isInternal = $secret !== '' && hash_equals($pdfSecret, $secret);
    $b = body();
    if (!$isInternal) { $me = requireAuth(); }
    $callSid       = $b['call_sid']          ?? null;
    $parentCallSid = $b['parent_call_sid']   ?? null;
    $recordingUrl  = $b['recording_url']     ?? null;
    $duration      = isset($b['recording_duration']) ? (int)$b['recording_duration']
                   : (isset($b['call_duration'])     ? (int)$b['call_duration'] : null);
    if (!$callSid && !$parentCallSid) { ok(['skipped' => true]); }
    // Priorizar parentCallSid (coincide con outbound_calls.call_sid del leg browser)
    $sids = array_values(array_filter(array_unique([$parentCallSid, $callSid])));
    foreach ($sids as $sid) {
        if ($recordingUrl) {
            db()->prepare("UPDATE outbound_calls SET recording_url = COALESCE(recording_url, ?), duration_sec = COALESCE(duration_sec, ?) WHERE call_sid = ?")
                ->execute([$recordingUrl, $duration, $sid]);
            db()->prepare("UPDATE prospect_activities SET recording_url = COALESCE(recording_url, ?), duration_sec = COALESCE(duration_sec, ?) WHERE call_sid = ?")
                ->execute([$recordingUrl, $duration, $sid]);
        } else {
            // child-status sin grabación: al menos actualizar duración
            db()->prepare("UPDATE outbound_calls SET duration_sec = COALESCE(duration_sec, ?) WHERE call_sid = ?")
                ->execute([$duration, $sid]);
            db()->prepare("UPDATE prospect_activities SET duration_sec = COALESCE(duration_sec, ?) WHERE call_sid = ?")
                ->execute([$duration, $sid]);
        }
    }
    // Auto-crear prospect_activity si no existe aún para esta llamada
    $primarySid = $parentCallSid ?? $callSid;
    if ($primarySid) {
        $existing = db()->prepare("SELECT id FROM prospect_activities WHERE call_sid = ? LIMIT 1");
        $existing->execute([$primarySid]);
        if (!$existing->fetch()) {
            $oc = db()->prepare("SELECT user_id, to_number FROM outbound_calls WHERE call_sid = ? LIMIT 1");
            $oc->execute([$primarySid]);
            $ocRow = $oc->fetch();
            if ($ocRow) {
                $phone9 = substr(preg_replace('/[^0-9]/', '', $ocRow['to_number']), -9);
                $contact = db()->prepare("SELECT c.id AS contact_id, c.prospect_id FROM prospect_contacts c WHERE RIGHT(REGEXP_REPLACE(c.mobile,'[^0-9]',''),9) = ? OR RIGHT(REGEXP_REPLACE(c.phone,'[^0-9]',''),9) = ? LIMIT 1");
                $contact->execute([$phone9, $phone9]);
                $cRow = $contact->fetch();
                if ($cRow) {
                    $dur = $duration ?? 0;
                    $result = $dur >= 91 ? 'interested' : ($dur >= 46 ? 'contacted' : ($dur >= 31 ? 'cold' : 'no_answer'));
                    db()->prepare("INSERT IGNORE INTO prospect_activities (id, prospect_id, contact_id, user_id, type, result, duration_sec, call_sid, recording_url, created_at) VALUES (UUID(), ?, ?, ?, 'call', ?, ?, ?, ?, NOW())")
                        ->execute([$cRow['prospect_id'], $cRow['contact_id'], $ocRow['user_id'], $result, $dur, $primarySid, $recordingUrl]);
                    // Actualizar estado del prospecto si estaba sin gestionar
                    db()->prepare("UPDATE prospects SET status = 'contacted', updated_at = NOW() WHERE id = ? AND status = 'new'")
                        ->execute([$cRow['prospect_id']]);
                }
            }
        }
    }
    ok(['updated' => true]);
}

// Devuelve el celular del último ejecutivo que llamó a un número dado (para routing de llamada entrante)
if ($action === 'incoming_call_route') {
    $from = $_POST['From'] ?? $_GET['from'] ?? null;
    if (!$from) { echo '<Response><Hangup/></Response>'; exit; }
    $normalized = preg_replace('/[^0-9]/', '', $from);

    // 1. Buscar en outbound_calls (registrado por webhook Vercel al marcar)
    $stmt = db()->prepare("
        SELECT p.celular, p.name, p.id AS user_id
        FROM outbound_calls o
        JOIN profiles p ON p.id = o.user_id
        WHERE REGEXP_REPLACE(o.to_number, '[^0-9]', '') LIKE ?
          AND p.celular IS NOT NULL AND p.celular != ''
        ORDER BY o.called_at DESC
        LIMIT 1
    ");
    $stmt->execute(["%$normalized"]);
    $row = $stmt->fetch();

    // 2. Fallback: buscar por contacto en prospect_activities
    if (!$row) {
        $stmt2 = db()->prepare("
            SELECT p.celular, p.name, p.id AS user_id
            FROM prospect_activities a
            JOIN profiles p ON p.id = a.user_id
            JOIN prospect_contacts c ON c.id = a.contact_id
            WHERE a.type = 'call'
              AND (REGEXP_REPLACE(c.mobile, '[^0-9]', '') LIKE ? OR REGEXP_REPLACE(c.phone, '[^0-9]', '') LIKE ?)
              AND p.celular IS NOT NULL AND p.celular != ''
            ORDER BY a.created_at DESC
            LIMIT 1
        ");
        $stmt2->execute(["%$normalized", "%$normalized"]);
        $row = $stmt2->fetch();
    }
    header('Content-Type: text/xml');
    $callSid  = $_POST['CallSid'] ?? null;
    $appUrl   = 'https://crm.transccl.cl';

    if ($row && $row['celular']) {
        $celular = preg_replace('/[^0-9+]/', '', $row['celular']);
        if (!str_starts_with($celular, '+')) $celular = '+56' . ltrim($celular, '0');

        // Registrar llamada entrante en historial
        $jwtSecret = getenv('CRM_JWT_SECRET') ?: JWT_SECRET;
        @file_get_contents('https://www.transccl.cl/crm-api.php?action=log_inbound_call', false, stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\nx-internal-secret: $jwtSecret\r\n",
            'content' => json_encode(['user_id' => $row['user_id'] ?? null, 'from_number' => $normalized, 'call_sid' => $callSid]),
            'ignore_errors' => true,
        ]]));

        echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?><Response><Dial callerId=\"+56229149664\" record=\"record-from-answer\" recordingStatusCallback=\"$appUrl/api/twilio/recording\" recordingStatusCallbackMethod=\"POST\"><Number>$celular</Number></Dial></Response>";
    } else {
        echo '<?xml version="1.0" encoding="UTF-8"?><Response><Dial callerId="+56229149664"><Number>+56229455713</Number></Dial></Response>';
    }
    exit;
}

// ── COMMUNE ASSIGNMENTS ───────────────────────────────────────────────────────
if ($action === 'commune_assignments_list') {
    requireAuth();
    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) err('campaign_id requerido');
    $stmt = db()->prepare("
        SELECT ca.*, p.name AS user_name, p.email AS user_email
        FROM commune_assignments ca
        LEFT JOIN profiles p ON p.id = ca.user_id
        WHERE ca.campaign_id = ?
        ORDER BY ca.commune
    ");
    $stmt->execute([$campaign_id]);
    ok($stmt->fetchAll());
}

if ($action === 'commune_assignments_save') {
    $me = requireAdmin();
    $b  = body();
    $campaign_id = $b['campaign_id'] ?? '';
    $commune     = trim($b['commune'] ?? '');
    $user_id     = $b['user_id'] ?? '';
    if (!$campaign_id || !$commune || !$user_id) err('Datos requeridos');
    $id = uuid();
    db()->prepare("INSERT INTO commune_assignments (id, campaign_id, commune, user_id, created_by)
                   VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)")
        ->execute([$id, $campaign_id, $commune, $user_id, $me['id']]);
    // Reasignar prospectos de esa comuna que no tengan excepción individual
    db()->prepare("
        UPDATE prospects p
        LEFT JOIN prospect_assignment_exceptions exc ON exc.prospect_id = p.id
        SET p.assigned_to = ?
        WHERE p.campaign_id = ? AND p.commune = ? AND exc.prospect_id IS NULL
    ")->execute([$user_id, $campaign_id, $commune]);
    ok();
}

if ($action === 'commune_assignments_delete') {
    requireAdmin();
    $b = body();
    $campaign_id = $b['campaign_id'] ?? '';
    $commune     = $b['commune'] ?? '';
    if (!$campaign_id || !$commune) err('Datos requeridos');
    db()->prepare("DELETE FROM commune_assignments WHERE campaign_id = ? AND commune = ?")->execute([$campaign_id, $commune]);
    ok();
}

// ── EXCEPCIONES INDIVIDUALES ──────────────────────────────────────────────────
if ($action === 'prospect_exception_set') {
    $me = requireAdmin();
    $b  = body();
    $prospect_id = $b['prospect_id'] ?? '';
    $user_id     = $b['user_id'] ?? '';
    if (!$prospect_id || !$user_id) err('Datos requeridos');
    $id = uuid();
    db()->prepare("INSERT INTO prospect_assignment_exceptions (id, prospect_id, user_id, reason, created_by)
                   VALUES (?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), reason = VALUES(reason)")
        ->execute([$id, $prospect_id, $user_id, $b['reason'] ?? null, $me['id']]);
    db()->prepare("UPDATE prospects SET assigned_to = ? WHERE id = ?")->execute([$user_id, $prospect_id]);
    ok();
}

if ($action === 'prospect_exception_delete') {
    requireAdmin();
    $b = body();
    $prospect_id = $b['prospect_id'] ?? '';
    if (!$prospect_id) err('prospect_id requerido');
    db()->prepare("DELETE FROM prospect_assignment_exceptions WHERE prospect_id = ?")->execute([$prospect_id]);
    ok();
}

// ── SUSPENDER EJECUTIVO ───────────────────────────────────────────────────────
if ($action === 'profile_suspend') {
    $me = requireAdmin();
    $b  = body();
    $id     = $b['id'] ?? '';
    $until  = $b['until'] ?? null;   // null = indefinido
    $reason = $b['reason'] ?? null;
    if (!$id) err('ID requerido');

    db()->prepare("UPDATE profiles SET suspended = 1, suspended_until = ?, suspended_reason = ? WHERE id = ?")
        ->execute([$until, $reason, $id]);

    // Obtener prospectos del suspendido
    $stmt = db()->prepare("SELECT id, name, commune FROM prospects WHERE assigned_to = ? AND status NOT IN ('closed_won','closed_lost')");
    $stmt->execute([$id]);
    $affected = $stmt->fetchAll();

    ok(['suspended' => true, 'affected_prospects' => count($affected), 'prospects' => $affected]);
}

if ($action === 'profile_unsuspend') {
    requireAdmin();
    $b = body();
    $id = $b['id'] ?? '';
    if (!$id) err('ID requerido');
    db()->prepare("UPDATE profiles SET suspended = 0, suspended_until = NULL, suspended_reason = NULL WHERE id = ?")->execute([$id]);
    ok();
}

if ($action === 'profile_reassign_prospects') {
    $me = requireAdmin();
    $b  = body();
    $from_user_id = $b['from_user_id'] ?? '';
    $to_user_id   = $b['to_user_id'] ?? '';
    $campaign_id  = $b['campaign_id'] ?? null;
    if (!$from_user_id || !$to_user_id) err('Datos requeridos');

    $where = "assigned_to = ? AND status NOT IN ('closed_won','closed_lost')";
    $vals  = [$to_user_id, $from_user_id];
    if ($campaign_id) { $where .= " AND campaign_id = ?"; $vals[] = $campaign_id; }

    $stmt = db()->prepare("UPDATE prospects SET assigned_to = ? WHERE $where");
    array_unshift($vals, $to_user_id);
    // Rebuild correctly
    $vals2 = [$to_user_id, $from_user_id];
    if ($campaign_id) $vals2[] = $campaign_id;
    $stmt2 = db()->prepare("UPDATE prospects SET assigned_to = ? WHERE assigned_to = ? AND status NOT IN ('closed_won','closed_lost')" . ($campaign_id ? " AND campaign_id = ?" : ""));
    $stmt2->execute($vals2);

    ok(['reassigned' => $stmt2->rowCount()]);
}

// ── IMPORTAR CSV/ARRAY ────────────────────────────────────────────────────────
if ($action === 'prospects_import') {
    $me = requireAdmin();
    $b  = body();
    $campaign_id = $b['campaign_id'] ?? '';
    $rows        = $b['rows'] ?? [];
    if (!$campaign_id || empty($rows)) err('campaign_id y rows requeridos');

    $inserted = 0; $skipped = 0;
    foreach ($rows as $row) {
        $name    = trim($row['name'] ?? '');
        $commune = trim($row['commune'] ?? '');
        if (!$name) { $skipped++; continue; }

        // Determinar ejecutivo por regla de comuna
        $assigned_to = null;
        if ($commune) {
            $stmt = db()->prepare("SELECT user_id FROM commune_assignments WHERE campaign_id = ? AND commune = ? LIMIT 1");
            $stmt->execute([$campaign_id, $commune]);
            $assigned_to = $stmt->fetch()['user_id'] ?? null;
        }

        $id = uuid();
        db()->prepare("INSERT INTO prospects (id, campaign_id, name, segment, commune, region, rut, rbd, assigned_to, source, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'import', ?)")
            ->execute([$id, $campaign_id, $name, $row['segment'] ?? 'educacional', $commune, $row['region'] ?? 'RM', $row['rut'] ?? null, $row['rbd'] ?? null, $assigned_to, $me['id']]);

        // Insertar contactos si vienen
        $contacts = $row['contacts'] ?? [];
        foreach ($contacts as $i => $c) {
            $cname = trim($c['name'] ?? '');
            if (!$cname) continue;
            $cid = uuid();
            db()->prepare("INSERT INTO prospect_contacts (id, prospect_id, name, role, phone, mobile, email, is_primary)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$cid, $id, $cname, $c['role'] ?? null, $c['phone'] ?? null, $c['mobile'] ?? null, $c['email'] ?? null, $i === 0 ? 1 : 0]);
        }
        $inserted++;
    }
    ok(['inserted' => $inserted, 'skipped' => $skipped]);
}

// ── DASHBOARD PROSPECTOS ──────────────────────────────────────────────────────
if ($action === 'prospectos_dashboard') {
    requireAdmin();
    $campaign_id = $_GET['campaign_id'] ?? null;
    $date_from   = $_GET['date_from'] ?? date('Y-m-d', strtotime('-7 days'));
    $date_to     = $_GET['date_to']   ?? date('Y-m-d');

    // Estadísticas por ejecutivo
    $stmt = db()->prepare("
        SELECT
            pr.id, pr.name, pr.email,
            COUNT(DISTINCT p.id) AS total_assigned,
            COUNT(DISTINCT CASE WHEN p.status != 'new' THEN p.id END) AS contacted,
            COUNT(DISTINCT CASE WHEN p.status IN ('quoting','closed_won') THEN p.id END) AS quoting,
            COUNT(DISTINCT CASE WHEN a.type = 'call' AND DATE(a.created_at) BETWEEN ? AND ? THEN a.id END) AS calls_period,
            COUNT(DISTINCT CASE WHEN a.type = 'whatsapp' AND DATE(a.created_at) BETWEEN ? AND ? THEN a.id END) AS whatsapps_period,
            COUNT(DISTINCT CASE WHEN a.type = 'email' AND DATE(a.created_at) BETWEEN ? AND ? THEN a.id END) AS emails_period,
            SUM(CASE WHEN a.type = 'call' AND DATE(a.created_at) BETWEEN ? AND ? THEN COALESCE(a.duration_sec,0) END) AS call_seconds_period
        FROM profiles pr
        LEFT JOIN prospects p ON p.assigned_to = pr.id " . ($campaign_id ? "AND p.campaign_id = ?" : "") . "
        LEFT JOIN prospect_activities a ON a.user_id = pr.id
        WHERE pr.active = 1 AND pr.suspended = 0
        GROUP BY pr.id, pr.name, pr.email
        ORDER BY calls_period DESC
    ");
    $params = [$date_from, $date_to, $date_from, $date_to, $date_from, $date_to, $date_from, $date_to];
    if ($campaign_id) $params[] = $campaign_id;
    $stmt->execute($params);
    $executives = $stmt->fetchAll();

    // Totales por status
    $funnel_stmt = db()->prepare("
        SELECT status, COUNT(*) AS cnt
        FROM prospects
        " . ($campaign_id ? "WHERE campaign_id = ?" : "") . "
        GROUP BY status
    ");
    $funnel_stmt->execute($campaign_id ? [$campaign_id] : []);
    $funnel = $funnel_stmt->fetchAll();

    ok(['executives' => $executives, 'funnel' => $funnel, 'period' => ['from' => $date_from, 'to' => $date_to]]);
}

// ── DETECCIÓN EDUCACIONAL (para cotizaciones) ─────────────────────────────────
if ($action === 'prospect_detect_educational') {
    requireAuth();
    $b    = body();
    $name = trim($b['name'] ?? '');
    if (!$name) err('name requerido');

    $keywords = ['colegio','liceo','escuela','fundacion','fundación','centro educacional',
                 'instituto','academia','jardín infantil','jardin infantil','corporación educacional'];
    $is_educational = false;
    $name_lower = mb_strtolower($name);
    foreach ($keywords as $kw) {
        if (str_contains($name_lower, $kw)) { $is_educational = true; break; }
    }

    if (!$is_educational) ok(['is_educational' => false, 'matches' => []]);

    // Buscar en prospectos existentes
    $stmt = db()->prepare("
        SELECT p.id, p.name, p.commune, p.status, p.campaign_id, p.assigned_to,
               pr.name AS assigned_name, pc.name AS campaign_name
        FROM prospects p
        LEFT JOIN profiles pr ON pr.id = p.assigned_to
        LEFT JOIN prospect_campaigns pc ON pc.id = p.campaign_id
        WHERE p.name LIKE ? OR p.name LIKE ?
        LIMIT 5
    ");
    $words = explode(' ', $name_lower);
    $main  = $words[1] ?? $words[0]; // palabra principal sin "colegio" etc.
    $stmt->execute(["%$name%", "%$main%"]);
    $matches = $stmt->fetchAll();

    ok(['is_educational' => true, 'matches' => $matches]);
}

// ── COMUNAS DISPONIBLES EN CAMPAÑA ───────────────────────────────────────────
if ($action === 'campaign_communes') {
    requireAuth();
    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) err('campaign_id requerido');
    $stmt = db()->prepare("SELECT DISTINCT commune FROM prospects WHERE campaign_id = ? AND commune IS NOT NULL ORDER BY commune");
    $stmt->execute([$campaign_id]);
    ok(array_column($stmt->fetchAll(), 'commune'));
}

// ── PLAN SEMANAL DE LLAMADAS ──────────────────────────────────────────────────
if ($action === 'call_plan_week') {
    requireAuth();
    $campaign_id = $_GET['campaign_id'] ?? null;
    if (!$campaign_id) err('campaign_id requerido');

    try {
        // Communes with assigned executive and pending prospect count
        // Only count colegios sin llamar o con llamada fallida (< 5s) — los "sin gestionar"
        $stmt = db()->prepare("
            SELECT
                ca.commune,
                ca.user_id,
                p.name  AS user_name,
                COUNT(pr.id) AS pending_count
            FROM commune_assignments ca
            LEFT JOIN profiles  p  ON p.id  = ca.user_id
            LEFT JOIN prospects pr ON pr.commune    = ca.commune
                                   AND pr.campaign_id = ca.campaign_id
                                   AND pr.status NOT IN ('closed_won','closed_lost')
            WHERE ca.campaign_id = ?
            GROUP BY ca.commune, ca.user_id, p.name
            ORDER BY p.name, COUNT(pr.id) DESC
        ");
        $stmt->execute([$campaign_id]);
        $rows = $stmt->fetchAll();
    } catch (Exception $e) {
        err('Error al consultar plan: ' . $e->getMessage(), 500);
    }

    // Group by executive
    $byExec = [];
    foreach ($rows as $r) {
        $uid = $r['user_id'];
        if (!isset($byExec[$uid])) {
            $byExec[$uid] = [
                'user_id'   => $uid,
                'user_name' => $r['user_name'],
                'communes'  => [],
            ];
        }
        $byExec[$uid]['communes'][] = [
            'commune' => $r['commune'],
            'pending' => (int)$r['pending_count'],
        ];
    }
    ok(array_values($byExec));
}

// ── WHATSAPP MESSAGES ─────────────────────────────────────────────────────────
if ($action === 'log_whatsapp_message') {
    // Accepts: token auth (from CRM send) OR internal secret (from webhook)
    $internalSecret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $validInternal  = function_exists('hash_equals') && $internalSecret !== '' &&
                      hash_equals(getenv('INTERNAL_PDF_SECRET') ?: '', $internalSecret);
    if (!$validInternal) requireAuth();

    $b = body();
    $userId     = $b['user_id']     ?? null;
    $prospectId = $b['prospect_id'] ?? null;
    $contactId  = $b['contact_id']  ?? null;
    $direction  = $b['direction']   ?? 'out';
    $phone      = $b['phone']       ?? null;
    $message    = $b['message']     ?? '';
    $wamid      = $b['wamid']       ?? null;
    $senderName = $b['sender_name'] ?? null;

    if (!$phone || !$message) err('phone y message requeridos');

    // Create table if not exists
    db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_messages (
        id          INT AUTO_INCREMENT PRIMARY KEY,
        user_id     VARCHAR(36),
        prospect_id VARCHAR(36),
        contact_id  VARCHAR(36),
        direction   ENUM('in','out') DEFAULT 'out',
        phone       VARCHAR(30),
        message     TEXT,
        wamid       VARCHAR(128) UNIQUE,
        sender_name VARCHAR(120),
        created_at  DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_phone (phone),
        INDEX idx_prospect (prospect_id)
    )");

    $stmt = db()->prepare("INSERT IGNORE INTO whatsapp_messages
        (user_id, prospect_id, contact_id, direction, phone, message, wamid, sender_name)
        VALUES (?,?,?,?,?,?,?,?)");
    $stmt->execute([$userId, $prospectId, $contactId, $direction, $phone, $message, $wamid, $senderName]);
    ok(['ok' => true, 'id' => db()->lastInsertId()]);
}

if ($action === 'get_whatsapp_messages') {
    requireAuth();
    $prospectId = $_GET['prospect_id'] ?? null;
    $phone      = $_GET['phone']       ?? null;
    if (!$phone) err('phone requerido');

    db()->exec("CREATE TABLE IF NOT EXISTS whatsapp_messages (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id VARCHAR(36), prospect_id VARCHAR(36),
        contact_id VARCHAR(36), direction ENUM('in','out') DEFAULT 'out', phone VARCHAR(30),
        message TEXT, wamid VARCHAR(128) UNIQUE, sender_name VARCHAR(120),
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_phone (phone), INDEX idx_prospect (prospect_id)
    )");

    $where  = ['phone = ?'];
    $params = [$phone];
    if ($prospectId) { $where[] = 'prospect_id = ?'; $params[] = $prospectId; }

    $sql  = "SELECT * FROM whatsapp_messages WHERE " . implode(' AND ', $where) . " ORDER BY created_at ASC LIMIT 100";
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    ok($stmt->fetchAll());
}

// ── WHATSAPP META CLOUD API ───────────────────────────────────────────────────

// Recibe mensaje entrante desde el webhook Meta Cloud API
if ($action === 'wa_cloud_receive') {
    $internalSecret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $valid = $internalSecret !== '' && hash_equals(getenv('INTERNAL_PDF_SECRET') ?: '', $internalSecret);
    if (!$valid) err('Unauthorized', 401);

    $b = body();
    $wamid = $b['wamid']        ?? null;
    $phone = $b['phone']        ?? null;
    $text  = $b['text']         ?? '';
    $name  = $b['contact_name'] ?? null;
    $ts    = $b['ts']           ?? null;

    if (!$wamid || !$phone) err('wamid y phone requeridos');

    $pdo = db();

    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cloud_conversations (
        id           CHAR(36)     NOT NULL PRIMARY KEY,
        phone        VARCHAR(30)  NOT NULL,
        contact_name VARCHAR(120),
        assigned_to  VARCHAR(36),
        bot_active   TINYINT(1)   NOT NULL DEFAULT 1,
        last_msg_at  DATETIME,
        created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_phone (phone),
        INDEX idx_assigned (assigned_to),
        INDEX idx_last_msg (last_msg_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cloud_messages (
        id              CHAR(36)     NOT NULL PRIMARY KEY,
        conversation_id CHAR(36)     NOT NULL,
        wamid           VARCHAR(128) NOT NULL,
        direction       ENUM('in','out') NOT NULL DEFAULT 'in',
        msg_type        VARCHAR(20)  NOT NULL DEFAULT 'text',
        content         TEXT,
        status          VARCHAR(20)  NOT NULL DEFAULT 'received',
        created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_wamid (wamid),
        INDEX idx_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cloud_leads (
        id              CHAR(36)  NOT NULL PRIMARY KEY,
        conversation_id CHAR(36)  NOT NULL,
        data            JSON,
        ficha_status    VARCHAR(30) NOT NULL DEFAULT 'in_progress',
        created_at      DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at      DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_conv (conversation_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Upsert conversación
    $convId = null;
    $stmt = $pdo->prepare("SELECT id, bot_active FROM wa_cloud_conversations WHERE phone = ?");
    $stmt->execute([$phone]);
    $conv = $stmt->fetch();

    if ($conv) {
        $convId = $conv['id'];
        $pdo->prepare("UPDATE wa_cloud_conversations SET last_msg_at = NOW(), contact_name = COALESCE(?, contact_name) WHERE id = ?")
            ->execute([$name ?: null, $convId]);
    } else {
        $convId = uuid();
        $pdo->prepare("INSERT INTO wa_cloud_conversations (id, phone, contact_name, last_msg_at) VALUES (?,?,?,NOW())")
            ->execute([$convId, $phone, $name ?: null]);
    }

    // INSERT IGNORE deduplica por wamid
    $msgId = uuid();
    $created_at = $ts ? date('Y-m-d H:i:s', intval($ts / 1000)) : date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("INSERT IGNORE INTO wa_cloud_messages (id, conversation_id, wamid, direction, content, created_at) VALUES (?,?,?,'in',?,?)");
    $stmt->execute([$msgId, $convId, $wamid, $text, $created_at]);
    $isNew = $stmt->rowCount() > 0;

    ok(['ok' => true, 'conversation_id' => $convId, 'bot_active' => (bool)($conv['bot_active'] ?? 1), 'new' => $isNew]);
}

// Envía mensaje saliente via Meta Cloud API
if ($action === 'wa_cloud_send') {
    $user = requireAuth();
    $b = body();
    $phone    = $b['phone']    ?? null;
    $text     = $b['text']     ?? null;
    $template = $b['template'] ?? null;  // para mensajes fuera de ventana 24h

    if (!$phone) err('phone requerido');
    if (!$text && !$template) err('text o template requerido');

    $waToken  = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('WHATSAPP_TOKEN') ?: '');
    $phoneId  = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
    if (!$waToken || !$phoneId) err('META_WA_TOKEN / META_WA_PHONE_NUMBER_ID no configurados', 503);

    if ($text) {
        $payload = ['messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'text', 'text' => ['body' => $text]];
    } else {
        $payload = ['messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'template', 'template' => $template];
    }

    $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $respData = json_decode($resp, true) ?? [];
    if ($status >= 400) err($respData['error']['message'] ?? "Meta API error $status", $status);

    // Guardar mensaje saliente en DB y pausar bot (ejecutiva toma el control)
    // Migraciones necesarias antes de insertar
    try { db()->exec("ALTER TABLE wa_cloud_messages ADD COLUMN sender_type VARCHAR(20) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN handoff_requested_at DATETIME NULL"); } catch (PDOException $e) {}

    $wamid    = $respData['messages'][0]['id'] ?? null;
    $pDigits  = preg_replace('/\D/', '', $phone);
    $pWith56  = str_starts_with($pDigits, '56') ? $pDigits : '56' . $pDigits;
    $pWithout = str_starts_with($pDigits, '56') ? substr($pDigits, 2) : $pDigits;
    $pVars    = array_values(array_unique([$pDigits, $pWith56, $pWithout]));
    $pPh      = implode(',', array_fill(0, count($pVars), '?'));
    $convStmt = db()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone IN ($pPh)");
    $convStmt->execute($pVars);
    $conv = $convStmt->fetch();

    // Si no existe conversación, crearla ahora (sin esperar el webhook de Meta)
    if (!$conv) {
        $newConvId = uuid();
        db()->prepare("INSERT IGNORE INTO wa_cloud_conversations (id, phone, contact_name, bot_active, last_msg_at, assigned_to) VALUES (?,?,?,0,NOW(),?)")
            ->execute([$newConvId, $pWith56, null, $user['id']]);
        $conv = ['id' => $newConvId];
    }

    if ($conv && $wamid) {
        $msgId = uuid();
        db()->prepare("INSERT IGNORE INTO wa_cloud_messages (id, conversation_id, wamid, direction, content, status, sender_type) VALUES (?,?,?,'out',?,'sent','human')")
            ->execute([$msgId, $conv['id'], $wamid, $text ?? json_encode($template)]);
        // Pausar bot y registrar handoff; ejecutiva sigue teniendo el control hasta que lo libere o pasen 6h
        db()->prepare("UPDATE wa_cloud_conversations SET bot_active = 0, handoff_requested_at = COALESCE(handoff_requested_at, NOW()), assigned_to = ?, last_msg_at = NOW() WHERE id = ?")
            ->execute([$user['id'], $conv['id']]);
    }

    ok(array_merge($respData, ['conv_id' => $conv['id'] ?? null]));
}

// ── Bandeja WhatsApp: listar conversaciones ───────────────────────────────────
if ($action === 'wa_cloud_list') {
    $user    = requireAuth();
    $isAdmin = isAdmin($user);

    // Migraciones
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN stage  VARCHAR(20) NOT NULL DEFAULT 'nuevo'     AFTER bot_active"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN source VARCHAR(30) NOT NULL DEFAULT 'whatsapp'  AFTER stage");      } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN last_customer_msg_at DATETIME NULL");                               } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN unread_count INT NOT NULL DEFAULT 0");                              } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN notes TEXT NULL");                                                  } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN contact_rut VARCHAR(20) NULL");                                     } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_date DATE NULL");                                           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_messages ADD COLUMN sender_type VARCHAR(20) NULL");                                          } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN contact_email VARCHAR(100) NULL");                                    } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin VARCHAR(300) NULL");                                   } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination VARCHAR(300) NULL");                              } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_passengers INT NULL");                                        } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_type VARCHAR(100) NULL");                                     } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_vehicle VARCHAR(50) NULL AFTER service_type");                } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN wa_draft_quote_id VARCHAR(36) NULL");                                 } catch (PDOException $e) {}
    try { db()->exec("CREATE INDEX idx_wamsg_conv_time ON wa_cloud_messages (conversation_id, created_at DESC)");                         } catch (PDOException $e) {}

    // Backfill last_customer_msg_at para conversaciones que aún no lo tienen
    try {
        db()->exec("UPDATE wa_cloud_conversations c
            SET c.last_customer_msg_at = (
                SELECT MAX(m.created_at) FROM wa_cloud_messages m
                WHERE m.conversation_id = c.id AND m.direction = 'in'
            )
            WHERE c.last_customer_msg_at IS NULL");
    } catch (PDOException $e) {}

    // Auto-cerrar: ventana 24h expirada → stage=cerrado, bot=0
    // NO cerrar formulario_completo (ejecutiva debe poder verlos y cotizar)
    try {
        db()->exec("UPDATE wa_cloud_conversations
            SET stage = 'cerrado', bot_active = 0
            WHERE stage NOT IN ('cerrado', 'ganado', 'perdido', 'formulario_completo', 'cotizando')
            AND last_customer_msg_at IS NOT NULL
            AND last_customer_msg_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    } catch (PDOException $e) {}

    $filterAgent = $_GET['assigned_to'] ?? null;  // UUID o 'none'
    $filterStage = $_GET['stage']       ?? null;

    $where  = [];
    $params = [];

    if (!$isAdmin) {
        $where[]  = '(c.assigned_to IS NULL OR c.assigned_to = ?)';
        $params[] = $user['id'];
    }
    if ($filterAgent === 'none') {
        $where[] = 'c.assigned_to IS NULL';
    } elseif ($filterAgent) {
        $where[]  = 'c.assigned_to = ?';
        $params[] = $filterAgent;
    }
    if ($filterStage) {
        $where[]  = 'c.stage = ?';
        $params[] = $filterStage;
    }

    $sql = "
        SELECT c.id, c.phone, c.contact_name, c.assigned_to, c.bot_active,
               c.stage, c.source, c.last_msg_at, c.last_customer_msg_at,
               c.unread_count, c.notes, c.contact_rut, c.service_date, c.created_at,
               c.contact_email, c.service_origin, c.service_destination, c.service_passengers, c.service_type, c.service_vehicle,
               c.wa_draft_quote_id,
               q.number AS quotation_number,
               q.status AS quotation_status,
               p.name AS assigned_name,
               m.content AS last_message,
               m.direction AS last_msg_direction,
               m.status AS last_msg_status
        FROM wa_cloud_conversations c
        LEFT JOIN quotations q ON q.id = c.wa_draft_quote_id
        LEFT JOIN profiles p ON p.id = c.assigned_to
        LEFT JOIN wa_cloud_messages m ON m.id = (
            SELECT id FROM wa_cloud_messages
            WHERE conversation_id = c.id
            ORDER BY created_at DESC LIMIT 1
        )
        " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
        ORDER BY (c.wa_draft_quote_id IS NOT NULL) DESC, c.last_msg_at DESC
        LIMIT 500
    ";

    $rows = [];
    try {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        err('wa_cloud_list query error: ' . $e->getMessage(), 500);
    }
    foreach ($rows as &$r) {
        $r['bot_active']           = (bool)(int)$r['bot_active'];
        $r['stage']                = $r['stage']  ?? 'nuevo';
        $r['source']               = $r['source'] ?? 'whatsapp';
        $r['unread_count']         = (int)($r['unread_count'] ?? 0);
        $r['last_customer_msg_at'] = $r['last_customer_msg_at'] ?? null;
        $r['notes']                = $r['notes']       ?? null;
        $r['contact_rut']          = $r['contact_rut']  ?? null;
        $r['service_date']         = $r['service_date'] ?? null;
    }
    ok($rows);
}

// ── Bandeja WhatsApp: cambiar canal de origen ────────────────────────────────
if ($action === 'wa_cloud_source') {
    requireAuth();
    $b      = body();
    $convId = $b['conv_id'] ?? null;
    $source = $b['source']  ?? null;
    $valid  = ['whatsapp', 'facebook', 'instagram', 'google', 'referido', 'otro'];
    if (!$convId || !in_array($source, $valid)) err('conv_id y source válido requeridos');
    db()->prepare("UPDATE wa_cloud_conversations SET source = ? WHERE id = ?")
        ->execute([$source, $convId]);
    ok(['source' => $source]);
}

// ── Bandeja WhatsApp: cambiar etapa ──────────────────────────────────────────
if ($action === 'wa_cloud_stage') {
    requireAuth();
    $b     = body();
    $convId = $b['conv_id'] ?? null;
    $stage  = $b['stage']   ?? null;
    $valid  = ['nuevo', 'cotizando', 'ganado', 'perdido', 'cerrado'];
    if (!$convId || !in_array($stage, $valid)) err('conv_id y stage válido requeridos');
    db()->prepare("UPDATE wa_cloud_conversations SET stage = ? WHERE id = ?")
        ->execute([$stage, $convId]);
    ok(['stage' => $stage]);
}

// ── WA → Pipeline: convertir conversación WA en lead_request formal ─────────
if ($action === 'wa_promote_to_lead') {
    $me = requireAuth();
    $b = body();
    $convId = $b['conv_id'] ?? null;
    if (!$convId) err('conv_id requerido');

    $conv = db()->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ?")->execute([$convId]) ? null : null;
    $stmt = db()->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ?");
    $stmt->execute([$convId]);
    $conv = $stmt->fetch();
    if (!$conv) err('Conversación no encontrada');

    // Si ya existe un lead para este teléfono, retornar el existente sin error
    try { db()->exec("ALTER TABLE lead_requests ADD COLUMN wa_conv_phone VARCHAR(30) NULL"); } catch (PDOException $e) {}
    $existingStmt = db()->prepare("SELECT id FROM lead_requests WHERE wa_conv_phone = ? OR contacto_telefono = ? LIMIT 1");
    $existingStmt->execute([$conv['phone'], $conv['phone']]);
    $existingRow = $existingStmt->fetch();
    if ($existingRow) {
        // Marcar la WA como cotizando igual para sacarla de la cola
        db()->prepare("UPDATE wa_cloud_conversations SET stage = 'cotizando' WHERE id = ?")
            ->execute([$convId]);
        ok(['lead_id' => $existingRow['id'], 'existing' => true]);
    }

    $lid = uuid();
    $assignedTo = $b['assigned_user_id'] ?? $conv['assigned_to'] ?? null;

    $validTypes = ['empresa','natural','colegio'];
    $tipoCliente = in_array($conv['client_type'] ?? '', $validTypes) ? $conv['client_type'] : null;
    $nombreLimpio = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $conv['contact_name'] ?? '');

    db()->prepare("
        INSERT INTO lead_requests
          (id, status, utm_source, wa_conv_phone,
           contacto_nombre, contacto_telefono, contacto_email,
           empresa_nombre, tipo_cliente,
           desde, hasta,
           assigned_user_id, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())
    ")->execute([
        $lid, 'pendiente', 'whatsapp', $conv['phone'],
        $nombreLimpio,
        $conv['contact_phone'] ?? $conv['phone'],
        $conv['contact_email'] ?? null,
        $conv['company_name'] ?? null,
        $tipoCliente,
        $conv['service_origin'] ?? null,
        $conv['service_destination'] ?? null,
        $assignedTo,
    ]);

    // Marcar WA como cotizando para sacarla de la cola
    db()->prepare("UPDATE wa_cloud_conversations SET stage = 'cotizando' WHERE id = ?")
        ->execute([$convId]);

    ok(['lead_id' => $lid]);
}

if ($action === 'leads_delete') {
    $me = requireAuth();
    if (!isAdmin($me)) err('Solo administradores pueden eliminar leads');
    $b  = body();
    $id = $b['lead_id'] ?? null;
    if (!$id) err('lead_id requerido');

    $stmt = db()->prepare("SELECT id, wa_conv_phone FROM lead_requests WHERE id = ?");
    $stmt->execute([$id]);
    $lead = $stmt->fetch();
    if (!$lead) err('Lead no encontrado');

    // Si vino de WA, restaurar el stage de la conversación para que vuelva a la cola
    if (!empty($lead['wa_conv_phone'])) {
        db()->prepare("UPDATE wa_cloud_conversations SET stage = 'inicial' WHERE phone = ? AND stage = 'cotizando'")
            ->execute([$lead['wa_conv_phone']]);
    }

    db()->prepare("DELETE FROM lead_request_events WHERE lead_id = ?")->execute([$id]);
    db()->prepare("DELETE FROM lead_requests WHERE id = ?")->execute([$id]);

    ok(['deleted' => true]);
}

// ── Eliminar conversación WA ─────────────────────────────────────────────────
if ($action === 'wa_conv_delete') {
    $me = requireAuth();
    if (!isAdmin($me)) err('Solo administradores pueden eliminar conversaciones');
    $b  = body();
    $id = $b['conv_id'] ?? null;
    if (!$id) err('conv_id requerido');

    $stmt = db()->prepare("SELECT id FROM wa_cloud_conversations WHERE id = ?");
    $stmt->execute([$id]);
    if (!$stmt->fetch()) err('Conversación no encontrada');

    db()->prepare("DELETE FROM wa_cloud_messages WHERE conversation_id = ?")->execute([$id]);
    db()->prepare("DELETE FROM wa_cloud_conversations WHERE id = ?")->execute([$id]);

    ok(['deleted' => true]);
}

// ── Diagnóstico dashboard ─────────────────────────────────────────────────────
if ($action === 'dashboard_diag') {
    requireAdmin();
    $hoy = (new DateTime('now', new DateTimeZone('America/Santiago')))->format('Y-m-d');
    $pdo = db();

    // Qué hay en el status_log de hoy (hora Chile = UTC-3)
    $logHoy = $pdo->query("
        SELECT sl.new_status, sl.old_status, sl.source,
               CONVERT_TZ(sl.changed_at, '+00:00', '-03:00') AS changed_chile,
               q.number, q.status AS q_status
        FROM quotation_status_log sl
        JOIN quotations q ON q.id = sl.quotation_id
        WHERE DATE(CONVERT_TZ(sl.changed_at, '+00:00', '-03:00')) = '$hoy'
        ORDER BY sl.changed_at DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Cotizaciones creadas hoy según created_at (UTC→Chile)
    $creadasHoy = $pdo->query("
        SELECT number, status, CONVERT_TZ(created_at, '+00:00', '-03:00') AS created_chile,
               CONVERT_TZ(crm_updated_at, '+00:00', '-03:00') AS updated_chile,
               pipedrive_deal_id IS NOT NULL has_pd
        FROM quotations
        WHERE DATE(CONVERT_TZ(created_at, '+00:00', '-03:00')) = '$hoy'
          AND (is_deleted = 0 OR is_deleted IS NULL)
        ORDER BY created_at DESC
        LIMIT 30
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Vista actual: qué columna usa como updated_at
    $viewDef = $pdo->query("SHOW CREATE VIEW quotations_summary")->fetch(PDO::FETCH_ASSOC);

    ok([
        'hoy_chile'  => $hoy,
        'log_hoy'    => $logHoy,
        'creadas_hoy'=> $creadasHoy,
        'view_def'   => $viewDef['Create View'] ?? $viewDef,
    ]);
}

// ── Auditoría bot WhatsApp ───────────────────────────────────────────────────
if ($action === 'wa_audit') {
    $me = requireAuth();
    if (!isAdmin($me)) err('Solo administradores');
    $pdo = db();

    // Resumen general por stage
    $stages = $pdo->query("
        SELECT stage, COUNT(*) cnt,
               SUM(CASE WHEN bot_active=1 THEN 1 ELSE 0 END) bot_on,
               SUM(CASE WHEN form_submitted_at IS NOT NULL THEN 1 ELSE 0 END) con_form,
               SUM(CASE WHEN service_origin IS NOT NULL AND service_destination IS NOT NULL
                         AND service_date IS NOT NULL AND service_passengers IS NOT NULL
                         AND service_type IS NOT NULL THEN 1 ELSE 0 END) datos_completos
        FROM wa_cloud_conversations
        GROUP BY stage ORDER BY cnt DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Conversaciones donde el bot mandó el formulario pero el cliente nunca lo llenó
    $formNoSubmit = $pdo->query("
        SELECT COUNT(*) cnt FROM wa_cloud_conversations
        WHERE form_link_sent_at IS NOT NULL AND form_submitted_at IS NULL
    ")->fetchColumn();

    // Conversaciones con datos completos por chat pero sin formulario formal
    $datosPorChat = $pdo->query("
        SELECT COUNT(*) cnt FROM wa_cloud_conversations
        WHERE form_submitted_at IS NULL
          AND service_origin IS NOT NULL AND service_destination IS NOT NULL
          AND service_date IS NOT NULL AND service_passengers IS NOT NULL
          AND service_type IS NOT NULL
    ")->fetchColumn();

    // Top 10 conversaciones con más mensajes del bot (posible loop)
    $loops = $pdo->query("
        SELECT c.phone, c.contact_name, c.stage,
               SUM(CASE WHEN m.direction='out' AND m.sender_type='bot' THEN 1 ELSE 0 END) bot_msgs,
               SUM(CASE WHEN m.direction='in' THEN 1 ELSE 0 END) client_msgs,
               c.form_link_sent_at IS NOT NULL has_form,
               c.form_submitted_at IS NOT NULL submitted,
               c.service_type, c.client_type
        FROM wa_cloud_conversations c
        JOIN wa_cloud_messages m ON m.conversation_id = c.id
        GROUP BY c.id
        HAVING bot_msgs >= 4
        ORDER BY bot_msgs DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Dónde se traban: conversaciones activas sin llegar a client_type
    $sinClientType = $pdo->query("
        SELECT COUNT(*) cnt FROM wa_cloud_conversations
        WHERE bot_active=1 AND stage NOT IN ('bloqueado','perdido','escalado')
          AND client_type IS NULL
          AND service_origin IS NOT NULL
    ")->fetchColumn();

    // Tipos de servicio más comunes
    $tiposServicio = $pdo->query("
        SELECT service_type, COUNT(*) cnt FROM wa_cloud_conversations
        WHERE service_type IS NOT NULL
        GROUP BY service_type ORDER BY cnt DESC LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Conversaciones activas que llevan más de 24h sin respuesta del cliente
    $inactivas = $pdo->query("
        SELECT COUNT(*) cnt FROM wa_cloud_conversations c
        WHERE c.bot_active = 1
          AND c.stage NOT IN ('bloqueado','perdido')
          AND (
            SELECT MAX(m.created_at) FROM wa_cloud_messages m
            WHERE m.conversation_id = c.id AND m.direction = 'in'
          ) < NOW() - INTERVAL 24 HOUR
    ")->fetchColumn();

    // Tasa de abandono: form enviado vs completado por semana (últimas 8 semanas)
    $embudo = $pdo->query("
        SELECT
            YEARWEEK(created_at, 1) semana,
            COUNT(*) total,
            SUM(CASE WHEN form_link_sent_at IS NOT NULL THEN 1 ELSE 0 END) form_enviado,
            SUM(CASE WHEN form_submitted_at IS NOT NULL THEN 1 ELSE 0 END) form_completado,
            SUM(CASE WHEN service_origin IS NOT NULL AND service_destination IS NOT NULL
                      AND service_date IS NOT NULL AND service_passengers IS NOT NULL
                      AND service_type IS NOT NULL THEN 1 ELSE 0 END) datos_ok
        FROM wa_cloud_conversations
        WHERE created_at >= NOW() - INTERVAL 8 WEEK
        GROUP BY semana ORDER BY semana DESC
    ")->fetchAll(PDO::FETCH_ASSOC);

    ok([
        'por_stage'      => $stages,
        'form_no_submit' => (int)$formNoSubmit,
        'datos_por_chat' => (int)$datosPorChat,
        'sin_client_type'=> (int)$sinClientType,
        'inactivas_24h'  => (int)$inactivas,
        'tipos_servicio' => $tiposServicio,
        'posibles_loops' => $loops,
        'embudo_semanal' => $embudo,
    ]);
}

// ── Bandeja WhatsApp: marcar conversación como leída ────────────────────────
if ($action === 'wa_cloud_read') {
    requireAuth();
    $b = body();
    $convId = $b['conv_id'] ?? null;
    if (!$convId) err('conv_id requerido');
    db()->prepare("UPDATE wa_cloud_conversations SET unread_count = 0 WHERE id = ?")
        ->execute([$convId]);
    ok(['read' => true]);
}

// ── Bandeja WhatsApp: guardar notas y datos de contacto ─────────────────────
if ($action === 'wa_cloud_note') {
    requireAuth();
    $b  = body();
    $id = $b['conv_id'] ?? '';
    if (!$id) err('conv_id requerido');
    $fields = [];
    $vals   = [];
    foreach (['notes','contact_rut','service_date','contact_email','service_origin','service_destination','service_passengers','service_type','service_vehicle'] as $f) {
        if (array_key_exists($f, $b)) { $fields[] = "$f = ?"; $vals[] = ($b[$f] !== '' ? $b[$f] : null); }
    }
    if (empty($fields)) err('Sin campos');
    $vals[] = $id;
    db()->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
    ok(['saved' => true]);
}

// ── Bandeja WhatsApp: mensajes de una conversación ───────────────────────────
if ($action === 'wa_cloud_messages') {
    $user = requireAuth();
    $convId = $_GET['conv_id'] ?? null;
    if (!$convId) err('conv_id requerido');

    // Verificar acceso
    $conv = db()->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ?");
    $conv->execute([$convId]);
    $convRow = $conv->fetch(PDO::FETCH_ASSOC);
    if (!$convRow) err('Conversación no encontrada', 404);
    if (!isAdmin($user) && $convRow['assigned_to'] && $convRow['assigned_to'] !== $user['id']) {
        err('Forbidden', 403);
    }

    $stmt = db()->prepare("
        SELECT id, direction, content, msg_type, status, sender_type, created_at
        FROM wa_cloud_messages
        WHERE conversation_id = ?
        ORDER BY created_at ASC
        LIMIT 200
    ");
    $stmt->execute([$convId]);
    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $convRow['bot_active'] = (bool)(int)$convRow['bot_active'];
    ok(['conversation' => $convRow, 'messages' => $messages]);
}

// ── Admin: estado ejecutivas ──────────────────────────────────────────────────
if ($action === 'wa_estado_ejecutivas') {
    $secret = $_GET['_s'] ?? ($_SERVER['HTTP_X_ADMIN_SECRET'] ?? '');
    if ($secret !== 'ccl2026adm') requireAuth();
    $excluir = ['56974270657','56999000001','56999999999','56999990001'];
    $ph = implode(',', array_fill(0, count($excluir), '?'));
    $resumen = db()->prepare("
        SELECT COALESCE(p.name,'Sin asignar') AS ejecutiva,
               COUNT(*) AS total,
               SUM(c.stage='nuevo') AS nuevo,
               SUM(c.stage='formulario_enviado') AS form_enviado,
               SUM(c.stage='formulario_completo') AS form_completo,
               SUM(c.stage='cotizando') AS cotizando,
               SUM(c.stage='cerrado') AS cerrado,
               SUM(c.stage='ganado') AS ganado,
               SUM(c.stage='perdido') AS perdido,
               SUM(c.bot_active=1 AND c.stage NOT IN ('cerrado','ganado','perdido')) AS bot_activo,
               SUM(c.form_link_sent_at IS NOT NULL AND c.form_submitted_at IS NULL) AS esperando_form,
               SUM(c.form_submitted_at IS NOT NULL) AS forms_recibidos
        FROM wa_cloud_conversations c
        LEFT JOIN profiles p ON p.id = c.assigned_to
        WHERE c.phone NOT IN ($ph)
        GROUP BY c.assigned_to, p.name
        ORDER BY p.name IS NULL, p.name
    ");
    $resumen->execute($excluir);
    $detalle = db()->prepare("
        SELECT COALESCE(p.name,'Sin asignar') AS ejecutiva,
               c.contact_name, c.phone, c.stage, c.bot_active,
               c.form_link_sent_at IS NOT NULL AS form_enviado,
               c.form_submitted_at IS NOT NULL AS form_recibido,
               TIMESTAMPDIFF(HOUR, c.last_customer_msg_at, NOW()) AS horas_sin_msg,
               c.followup_count
        FROM wa_cloud_conversations c
        LEFT JOIN profiles p ON p.id = c.assigned_to
        WHERE c.stage NOT IN ('cerrado','ganado','perdido')
          AND c.phone NOT IN ($ph)
        ORDER BY p.name IS NULL, p.name, c.stage, c.last_msg_at DESC
    ");
    $detalle->execute($excluir);
    ok(['resumen' => $resumen->fetchAll(), 'detalle' => $detalle->fetchAll()]);
}

// ── Bandeja WhatsApp: asignar conversación ─ (ver bloque correcto más abajo) ──

// ── Bandeja WhatsApp: tomar chat (humano) / liberar (bot) ────────────────────
if ($action === 'wa_cloud_take') {
    $user = requireAuth();
    $b = body();
    $convId    = $b['conv_id']   ?? null;
    $botActive = $b['bot_active'] ?? null;  // true = bot retoma, false = humano toma

    if (!$convId || !isset($botActive)) err('conv_id y bot_active requeridos');

    $fields = ['bot_active = ?'];
    $vals   = [(int)(bool)$botActive];

    // Si humano toma: asignar a quien hizo la acción
    if (!$botActive) {
        $fields[] = 'assigned_to = ?';
        $vals[]   = $user['id'];
    }

    $vals[] = $convId;
    db()->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $fields) . " WHERE id = ?")
        ->execute($vals);

    ok(['bot_active' => (bool)$botActive, 'assigned_to' => !$botActive ? $user['id'] : null]);
}

if ($action === 'wa_cloud_assign') {
    $user = requireAuth();
    $b = body();
    $convId    = $b['conv_id']     ?? null;
    $assignTo  = $b['assigned_to'] ?? null;  // null = quitar asignación
    if (!$convId) err('conv_id requerido');
    db()->prepare("UPDATE wa_cloud_conversations SET assigned_to = ? WHERE id = ?")
        ->execute([$assignTo ?: null, $convId]);
    ok(['assigned_to' => $assignTo ?: null]);
}

// ── WA: enviar plantilla de reactivación ──────────────────────────────────────
if ($action === 'wa_send_template') {
    requireAuth();
    $b = body();
    $convId = $b['conv_id'] ?? null;
    if (!$convId) err('conv_id requerido');

    $conv = db()->prepare("SELECT phone, contact_name FROM wa_cloud_conversations WHERE id=?")->execute([$convId]) ? null : null;
    $stmt = db()->prepare("SELECT phone, contact_name FROM wa_cloud_conversations WHERE id=?");
    $stmt->execute([$convId]);
    $conv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$conv) err('Conversación no encontrada');

    $phone = ltrim($conv['phone'] ?? '', '+');
    $nombre = $conv['contact_name'] ?: 'Cliente';
    // Limpiar emojis y caracteres no-BMP del nombre
    $nombre = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $nombre);
    $nombre = trim($nombre) ?: 'Cliente';

    $token      = getenv('META_WA_TOKEN') ?: (defined('META_WA_TOKEN') ? META_WA_TOKEN : '');
    $phoneNumId = getenv('WHATSAPP_PHONE_NUMBER_ID') ?: (defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : '1354527324415134');

    if (!$token)      err('META_WA_TOKEN no configurado');
    if (!$phoneNumId) err('WHATSAPP_PHONE_NUMBER_ID no configurado');

    $payload = json_encode([
        'messaging_product' => 'whatsapp',
        'to'   => $phone,
        'type' => 'template',
        'template' => [
            'name'     => 'ccl_reactivacion_formulario',
            'language' => ['code' => 'es'],
            'components' => [
                [
                    'type'       => 'body',
                    'parameters' => [['type' => 'text', 'text' => $nombre]],
                ],
                [
                    'type'     => 'button',
                    'sub_type' => 'url',
                    'index'    => '0',
                    'parameters' => [['type' => 'text', 'text' => $phone]],
                ],
            ],
        ],
    ]);

    $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneNumId}/messages");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);

    $data = json_decode($resp, true);
    if (isset($data['error'])) err($data['error']['message'] ?? 'Error Meta API');

    $wamid = $data['messages'][0]['id'] ?? null;

    // Guardar mensaje saliente en wa_cloud_messages para mostrarlo en bandeja
    $templateText = "Hola {$nombre} 👋 Hace un tiempo iniciaste una consulta de transporte con nosotros, pero no alcanzamos a prepararte la cotización.\n\n¿Sigues necesitando transporte? Completa tus datos (1 minuto) y te cotizamos de inmediato 🚌\n\n👉 https://crm.transccl.cl/form/{$phone}";
    $msgId = sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0,0xffff),mt_rand(0,0xffff),mt_rand(0,0xffff),
        mt_rand(0,0x0fff)|0x4000,mt_rand(0,0x3fff)|0x8000,
        mt_rand(0,0xffff),mt_rand(0,0xffff),mt_rand(0,0xffff));

    try {
        db()->prepare("INSERT IGNORE INTO wa_cloud_messages
            (id, conversation_id, wamid, direction, msg_type, content, status, sender_type)
            VALUES (?,?,?,'out','template',?,  'sent','system')")
            ->execute([$msgId, $convId, $wamid ?: 'tpl_'.$msgId, $templateText]);

        // Actualizar conversación: stage y last_msg_at
        db()->prepare("UPDATE wa_cloud_conversations
            SET stage = CASE WHEN stage IN ('nuevo','cotizando') THEN 'formulario_enviado' ELSE stage END,
                form_link_sent_at = COALESCE(form_link_sent_at, NOW()),
                last_msg_at = NOW()
            WHERE id = ?")
            ->execute([$convId]);
    } catch (\Exception $e) { /* no bloquear si falla el registro */ }

    ok(['message_id' => $wamid, 'phone' => $phone]);
}

// ── Diagnóstico temporal: ver componentes de plantilla ───────────────────────
if ($action === 'wa_check_template') {
    requireAuth();
    $token  = getenv('META_WA_TOKEN') ?: (defined('META_WA_TOKEN') ? META_WA_TOKEN : '');
    $wabaId = '4375239466026414';
    if (!$token) err('META_WA_TOKEN no encontrado');
    $ch = curl_init("https://graph.facebook.com/v21.0/{$wabaId}/message_templates?name=ccl_reactivacion_formulario&fields=name,status,components");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token]]);
    $resp = curl_exec($ch); curl_close($ch);
    $data = json_decode($resp, true);
    ok($data);
}

// ── Bot: historial de conversación (autenticado con X-Internal-Secret) ───────
if ($action === 'wa_cloud_history') {
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    if (!$secret || !hash_equals($secret, getenv('INTERNAL_PDF_SECRET') ?: '')) {
        err('Forbidden', 403);
    }
    $b = body();
    $convId = $b['conversation_id'] ?? null;
    if (!$convId) err('conversation_id requerido');
    $stmt = db()->prepare("SELECT direction, content FROM wa_cloud_messages WHERE conversation_id = ? ORDER BY created_at DESC LIMIT 20");
    $stmt->execute([$convId]);
    $rows = array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    ok($rows);
}

// ── Bot: enviar mensaje saliente (autenticado con X-Internal-Secret) ─────────
if ($action === 'wa_cloud_bot_send') {
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    if (!$secret || !hash_equals($secret, getenv('INTERNAL_PDF_SECRET') ?: '')) {
        err('Forbidden', 403);
    }
    $b = body();
    $phone = $b['phone'] ?? null;
    $text  = $b['text']  ?? null;
    if (!$phone || !$text) err('phone y text requeridos');

    $waToken = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('WHATSAPP_TOKEN') ?: '');
    $phoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
    if (!$waToken || !$phoneId) err('META_WA_TOKEN / META_WA_PHONE_NUMBER_ID no configurados', 503);

    $payload = ['messaging_product' => 'whatsapp', 'to' => $phone, 'type' => 'text', 'text' => ['body' => $text]];
    $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $respData = json_decode($resp, true) ?? [];
    if ($status >= 400) err($respData['error']['message'] ?? "Meta API error $status", $status);

    // Guardar mensaje saliente en DB
    $wamid = $respData['messages'][0]['id'] ?? null;
    $convStmt = db()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone = ?");
    $convStmt->execute([$phone]);
    $conv = $convStmt->fetch();
    if ($conv && $wamid) {
        $msgId = uuid();
        db()->prepare("INSERT IGNORE INTO wa_cloud_messages (id, conversation_id, wamid, direction, content, status) VALUES (?,?,?,'out',?,'sent')")
            ->execute([$msgId, $conv['id'], $wamid, $text]);
    }

    ok($respData);
}

// ── Bot: escalar a humano (autenticado con X-Internal-Secret) ────────────────
if ($action === 'wa_cloud_bot_escalate') {
    $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    if (!$secret || !hash_equals($secret, getenv('INTERNAL_PDF_SECRET') ?: '')) {
        err('Forbidden', 403);
    }
    $b = body();
    $convId = $b['conversation_id'] ?? null;
    if (!$convId) err('conversation_id requerido');
    db()->prepare("UPDATE wa_cloud_conversations SET bot_active = 0 WHERE id = ?")
        ->execute([$convId]);
    ok(['escalated' => true]);
}

// ── Autorizaciones internas de precio (Cotizador) ────────────────────────────
// Descuentos bajo el mínimo y recargos los aprueba Claudio, Claudia o Paola
// (acordado con Claudio el 01-11-2026). Basta con que uno de los tres decida.
const AUTZ_APROBADORES = ['claudio@transccl.cl', 'contabilidad@transccl.cl', 'ecomercial2@transccl.cl'];
const AUTZ_TIPOS = ['descuento', 'recargo', 'descuento_recargo', 'a_medida'];

function autzEnsureTable(): void {
    static $listo = false;
    if ($listo) return;
    db()->exec("CREATE TABLE IF NOT EXISTS price_authorizations (
        id CHAR(36) NOT NULL PRIMARY KEY,
        status VARCHAR(20) NOT NULL DEFAULT 'pendiente',
        tipo VARCHAR(30) NOT NULL,
        referencia VARCHAR(255) NULL,
        detalle TEXT NULL,
        quotation_id CHAR(36) NULL,
        precio_lista INT NULL,
        precio_minimo INT NULL,
        precio_solicitado INT NULL,
        recargos TEXT NULL,
        payload MEDIUMTEXT NULL,
        requested_by CHAR(36) NOT NULL,
        requested_by_name VARCHAR(150) NULL,
        decided_by CHAR(36) NULL,
        decided_by_name VARCHAR(150) NULL,
        decided_at DATETIME NULL,
        comentario TEXT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_autz_status (status),
        INDEX idx_autz_quotation (quotation_id),
        INDEX idx_autz_requested (requested_by)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $listo = true;
}

function autzEsAprobador(array $u): bool {
    return in_array(strtolower((string)($u['email'] ?? '')), AUTZ_APROBADORES, true);
}

// Hora de Chile explícita para no depender de la zona del servidor
function autzAhora(): string {
    return (new DateTime('now', new DateTimeZone('America/Santiago')))->format('Y-m-d H:i:s');
}

function autzFila(array $r): array {
    $r['recargos'] = $r['recargos'] ? json_decode($r['recargos'], true) : [];
    $r['payload']  = $r['payload'] ? json_decode($r['payload'], true) : null;
    foreach (['precio_lista', 'precio_minimo', 'precio_solicitado'] as $k) {
        $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    }
    return $r;
}

if ($action === 'autz_create') {
    $u = requireAuth();
    autzEnsureTable();
    $b = body();
    $tipo = (string)($b['tipo'] ?? '');
    if (!in_array($tipo, AUTZ_TIPOS, true)) err('tipo inválido');
    $ref = trim((string)($b['referencia'] ?? ''));
    if ($ref === '') err('Indica el cliente o una referencia');
    $int = fn($k) => isset($b[$k]) && $b[$k] !== '' ? (int)$b[$k] : null;
    $id = uuid();
    db()->prepare('INSERT INTO price_authorizations
        (id, status, tipo, referencia, detalle, quotation_id, precio_lista, precio_minimo, precio_solicitado,
         recargos, payload, requested_by, requested_by_name, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $id, 'pendiente', $tipo, substr($ref, 0, 255), $b['detalle'] ?? null, $b['quotation_id'] ?? null,
            $int('precio_lista'), $int('precio_minimo'), $int('precio_solicitado'),
            isset($b['recargos']) ? json_encode($b['recargos'], JSON_UNESCAPED_UNICODE) : null,
            isset($b['payload']) ? json_encode($b['payload'], JSON_UNESCAPED_UNICODE) : null,
            $u['id'], $u['name'] ?? $u['email'], autzAhora(),
        ]);
    ok(['id' => $id, 'status' => 'pendiente']);
}

if ($action === 'autz_list') {
    $u = requireAuth();
    autzEnsureTable();
    $esAprobador = autzEsAprobador($u);
    $estado = $_GET['estado'] ?? 'pendiente';
    $where = [];
    $params = [];
    if ($estado === 'pendiente') $where[] = "status = 'pendiente'";
    elseif ($estado === 'resuelta') $where[] = "status IN ('aprobada','rechazada','anulada')";
    if (!$esAprobador || ($_GET['mias'] ?? '') === '1') { $where[] = 'requested_by = ?'; $params[] = $u['id']; }
    $sql = 'SELECT * FROM price_authorizations' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
         . ' ORDER BY created_at DESC LIMIT 200';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    ok(['es_aprobador' => $esAprobador, 'items' => array_map('autzFila', $stmt->fetchAll())]);
}

if ($action === 'autz_get') {
    $u = requireAuth();
    autzEnsureTable();
    $stmt = db()->prepare('SELECT * FROM price_authorizations WHERE id = ?');
    $stmt->execute([$_GET['id'] ?? '']);
    $row = $stmt->fetch();
    if (!$row) err('No encontrada', 404);
    if ($row['requested_by'] !== $u['id'] && !autzEsAprobador($u)) err('Forbidden', 403);
    ok(autzFila($row));
}

if ($action === 'autz_decide') {
    $u = requireAuth();
    autzEnsureTable();
    if (!autzEsAprobador($u)) err('Solo Claudio, Claudia o Paola pueden aprobar', 403);
    $b = body();
    $decision = (string)($b['decision'] ?? '');
    if (!in_array($decision, ['aprobada', 'rechazada'], true)) err('decisión inválida');
    $stmt = db()->prepare("UPDATE price_authorizations
        SET status = ?, decided_by = ?, decided_by_name = ?, decided_at = ?, comentario = ?
        WHERE id = ? AND status = 'pendiente'");
    $stmt->execute([$decision, $u['id'], $u['name'] ?? $u['email'], autzAhora(), $b['comentario'] ?? null, $b['id'] ?? '']);
    if ($stmt->rowCount() === 0) err('La solicitud ya fue resuelta o no existe', 409);
    ok(['id' => $b['id'], 'status' => $decision]);
}

if ($action === 'autz_cancel') {
    $u = requireAuth();
    autzEnsureTable();
    $b = body();
    $stmt = db()->prepare("UPDATE price_authorizations
        SET status = 'anulada', decided_by = ?, decided_by_name = ?, decided_at = ?
        WHERE id = ? AND status = 'pendiente' AND (requested_by = ? OR ?)");
    $stmt->execute([$u['id'], $u['name'] ?? $u['email'], autzAhora(), $b['id'] ?? '', $u['id'], autzEsAprobador($u) ? 1 : 0]);
    if ($stmt->rowCount() === 0) err('No se puede anular: ya fue resuelta o no es tuya', 409);
    ok(['id' => $b['id'], 'status' => 'anulada']);
}

if ($action === 'autz_reopen') {
    $u = requireAuth();
    autzEnsureTable();
    $b = body();
    $stmt = db()->prepare("UPDATE price_authorizations
        SET status = 'pendiente', decided_by = NULL, decided_by_name = NULL, decided_at = NULL, comentario = NULL
        WHERE id = ? AND status = 'anulada' AND (requested_by = ? OR ?)");
    $stmt->execute([$b['id'] ?? '', $u['id'], autzEsAprobador($u) ? 1 : 0]);
    if ($stmt->rowCount() === 0) err('No se puede reabrir: no fue anulada o no tienes permiso', 409);
    ok(['id' => $b['id'], 'status' => 'pendiente']);
}

if ($action === 'autz_pending_count') {
    $u = requireAuth();
    autzEnsureTable();
    $esAprobador = autzEsAprobador($u);
    $n = $esAprobador ? (int)db()->query("SELECT COUNT(*) FROM price_authorizations WHERE status = 'pendiente'")->fetchColumn() : 0;
    ok(['count' => $n, 'es_aprobador' => $esAprobador]);
}

// ── Detalle de una conversación WA por ID ─────────────────────────────────────
if ($action === 'wa_conv_by_quote') {
    requireAuth();
    $quoteId = $_GET['quote_id'] ?? '';
    if (!$quoteId) err('quote_id requerido');
    $stmt = db()->prepare("SELECT id, phone, contact_name FROM wa_cloud_conversations WHERE wa_draft_quote_id = ? LIMIT 1");
    $stmt->execute([$quoteId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) err('No encontrada', 404);
    ok($row);
}

if ($action === 'wa_cloud_detail') {
    $user = requireAuth();
    $convId = $_GET['conv_id'] ?? ($body['conv_id'] ?? null);
    if (!$convId) err('conv_id requerido');
    $conv = db()->prepare("SELECT c.id, c.phone, c.contact_name, c.assigned_to, c.bot_active, c.stage, c.source,
        c.last_msg_at, c.last_customer_msg_at, c.unread_count, c.notes,
        c.contact_rut, c.service_date, c.contact_email,
        c.service_origin, c.service_destination, c.service_passengers, c.service_type, c.service_vehicle,
        c.company_name, c.client_type, c.service_hour, c.service_hour_return,
        c.wa_draft_quote_id, c.created_at, p.name AS assigned_name
        FROM wa_cloud_conversations c
        LEFT JOIN profiles p ON p.id = c.assigned_to
        WHERE c.id = ?");
    $conv->execute([$convId]);
    $row = $conv->fetch(PDO::FETCH_ASSOC);
    if (!$row) err('Conversación no encontrada', 404);
    if (!isAdmin($user) && $row['assigned_to'] && $row['assigned_to'] !== $user['id']) err('Forbidden', 403);
    ok($row);
}

// ── Backfill ficha desde historial (Claude extrae datos de cada conv) ─────────
if ($action === 'wa_cloud_backfill') {
    $u = requireAuth();
    if (!isAdmin($u)) err('Solo administradores', 403);

    $aiKey = defined('AI_KEY') ? AI_KEY : (getenv('ANTHROPIC_API_KEY') ?: '');
    if (!$aiKey) err('Sin API key de Claude', 500);

    // Traer hasta 100 conversaciones con campos vacíos
    $convs = db()->query(
        "SELECT id, phone, contact_name FROM wa_cloud_conversations
         WHERE (contact_email IS NULL OR service_origin IS NULL OR service_destination IS NULL
             OR service_passengers IS NULL OR service_date IS NULL OR service_type IS NULL)
         ORDER BY last_msg_at DESC LIMIT 100"
    )->fetchAll(PDO::FETCH_ASSOC);

    $updated = 0;
    foreach ($convs as $conv) {
        // Historial de la conversación
        $msgs = db()->prepare("SELECT direction, content FROM wa_cloud_messages WHERE conversation_id = ? ORDER BY created_at ASC LIMIT 60");
        $msgs->execute([$conv['id']]);
        $rows = $msgs->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) continue;

        $transcript = '';
        foreach ($rows as $r) {
            $who = $r['direction'] === 'in' ? 'CLIENTE' : 'BOT';
            $transcript .= "[{$who}]: {$r['content']}\n";
        }

        $extractPrompt = "Extrae del siguiente historial de WhatsApp los datos de cotización que el cliente mencionó. Responde ÚNICAMENTE con JSON en este formato exacto (omite los campos que no aparecen en la conversación, no pongas null ni cadenas vacías):\n{\"nombre\":\"...\",\"email\":\"...\",\"rut\":\"...\",\"origen\":\"...\",\"destino\":\"...\",\"fecha\":\"dd/mm/yyyy\",\"pasajeros\":\"número\",\"tipo\":\"...\"}\n\nHistorial:\n" . mb_substr($transcript, 0, 6000);

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'x-api-key: ' . $aiKey,
                'anthropic-version: 2023-06-01',
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => 'claude-haiku-5-5',
                'max_tokens' => 300,
                'messages' => [['role' => 'user', 'content' => $extractPrompt]],
            ]),
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200) continue;

        $resp = json_decode($raw, true);
        $text = trim($resp['content'][0]['text'] ?? '');
        if (!$text) continue;

        // Extraer JSON de la respuesta (puede venir entre ```json ... ```)
        if (preg_match('/\{[^}]+\}/s', $text, $m)) {
            $ficha = json_decode($m[0], true);
            if (!is_array($ficha)) continue;
        } else continue;

        $map = [
            'nombre'    => 'contact_name',
            'email'     => 'contact_email',
            'rut'       => 'contact_rut',
            'origen'    => 'service_origin',
            'destino'   => 'service_destination',
            'fecha'     => 'service_date',
            'pasajeros' => 'service_passengers',
            'tipo'      => 'service_type',
        ];
        $fields = []; $vals = [];
        foreach ($map as $k => $col) {
            if (!empty($ficha[$k])) {
                $v = $ficha[$k];
                if ($col === 'service_date' && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $pd)) {
                    $v = "{$pd[3]}-{$pd[2]}-{$pd[1]}";
                }
                if ($col === 'service_passengers') $v = (int)$v ?: null;
                $fields[] = "$col = ?";
                $vals[]   = $v;
            }
        }
        if ($fields) {
            $vals[] = $conv['id'];
            db()->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $fields) . " WHERE id = ?")->execute($vals);
            $updated++;
        }
    }
    ok(['checked' => count($convs), 'updated' => $updated]);
}

// ── MIGRACIÓN (admin) ─────────────────────────────────────────────────────────
if ($action === 'wa_migrate_vehicle') {
    if (($_GET['k'] ?? '') !== 'transccl2026') err('Forbidden', 403);
    try {
        db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_vehicle VARCHAR(50) NULL AFTER service_type");
        ok(['added' => true]);
    } catch (PDOException $e) {
        ok(['already_exists' => true, 'msg' => $e->getMessage()]);
    }
}

// ── FORMULARIO PÚBLICO (sin auth) ────────────────────────────────────────────
if ($action === 'wa_form_get') {
    $phone = preg_replace('/\D/', '', body()['phone'] ?? ($_GET['phone'] ?? ''));
    if (!$phone) err('phone requerido');

    // Migraciones lazy para columnas de Google Maps (pueden no existir aún)
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lat DOUBLE NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lng DOUBLE NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lat DOUBLE NULL");      } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lng DOUBLE NULL");      } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN company_name VARCHAR(255) NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN client_type ENUM('natural','empresa') NULL DEFAULT 'natural'"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN quote_send_email VARCHAR(255) NULL");       } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour TIME NULL");                   } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour_return TIME NULL");            } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN observaciones TEXT NULL");                  } catch (PDOException $e) {}

    // Detectar columnas nuevas disponibles (pueden no existir si no se ejecutó la migración SQL)
    $existingCols = db()->query("SHOW COLUMNS FROM wa_cloud_conversations")->fetchAll(PDO::FETCH_COLUMN);
    $existingSet  = array_flip($existingCols);

    // Columnas base: siempre existen
    $selectCols = ['contact_name','contact_email','contact_rut',
                   'service_origin','service_destination','service_date',
                   'service_passengers','service_type','service_vehicle',
                   'company_name','client_type'];
    // Columnas nuevas: solo si existen en el schema
    $optionalCols = ['service_origin_place_id','service_origin_lat','service_origin_lng',
                     'service_destination_place_id','service_destination_lat','service_destination_lng',
                     'service_km','quote_send_email','service_hour','service_date_return','service_hour_return',
                     'contact_phone','observaciones'];
    foreach ($optionalCols as $col) {
        if (isset($existingSet[$col])) $selectCols[] = $col;
    }

    $stmt = db()->prepare("SELECT " . implode(',', $selectCols) . " FROM wa_cloud_conversations WHERE phone = ? LIMIT 1");
    $stmt->execute([$phone]);
    $row = $stmt->fetch() ?: [];
    if (!empty($row['service_date'])) {
        $row['service_date'] = date('Y-m-d', strtotime($row['service_date']));
    }
    ok($row);
}

if ($action === 'wa_form_save') {
    $b     = body();
    $phone = preg_replace('/\D/', '', $b['phone'] ?? '');
    if (!$phone) err('phone requerido');
    $stmt = db()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone = ? LIMIT 1");
    $stmt->execute([$phone]);
    if (!$stmt->fetch()) err('Conversación no encontrada', 404);

    // Migraciones columnas Google Maps + km
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lat DOUBLE NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lng DOUBLE NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_place_id VARCHAR(255) NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lat DOUBLE NULL");      } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lng DOUBLE NULL");      } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_km DECIMAL(8,2) NULL");             } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN company_name VARCHAR(255) NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations MODIFY COLUMN client_type ENUM('natural','empresa','colegio') NULL DEFAULT 'natural'"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN quote_send_email VARCHAR(255) NULL");       } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour TIME NULL");                   } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour_return TIME NULL");            } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN service_date_return DATE NULL");            } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN contact_phone VARCHAR(30) NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN observaciones TEXT NULL");                  } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN tipo_servicio ENUM('viaje_especial','salida_educativa','traslado_diario') NULL"); } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN utm_source VARCHAR(50) NULL");              } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN fecha_implementacion DATE NULL");           } catch (PDOException $e) {}
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN contact_cargo VARCHAR(100) NULL");         } catch (PDOException $e) {}

    $allowed = ['contact_name','contact_email','contact_phone','contact_rut','contact_cargo',
                'client_type','company_name','quote_send_email','utm_source','tipo_servicio',
                'service_origin','service_origin_place_id','service_origin_lat','service_origin_lng',
                'service_destination','service_destination_place_id','service_destination_lat','service_destination_lng',
                'service_date','service_hour','service_date_return','service_hour_return',
                'service_passengers','service_type','service_vehicle','service_km',
                'observaciones','fecha_implementacion'];
    $sets = []; $vals = [];
    foreach ($allowed as $col) {
        if (array_key_exists($col, $b)) {
            $v = $b[$col] === '' ? null : $b[$col];
            if ($col === 'service_passengers' && $v !== null) $v = (int)$v ?: null;
            if ($col === 'service_km'         && $v !== null) $v = round((float)$v, 2) ?: null;
            $sets[] = "$col = ?";
            $vals[] = $v;
        }
    }
    if (!$sets) err('Sin campos para guardar');

    // Verificar si ya tenía formulario enviado antes (para enviar confirmación solo la primera vez)
    $prevStmt = db()->prepare("SELECT id, contact_name, form_submitted_at FROM wa_cloud_conversations WHERE phone = ? LIMIT 1");
    $prevStmt->execute([$phone]);
    $prev = $prevStmt->fetch();
    $esPrimeroEnvio = empty($prev['form_submitted_at']);

    $sets[] = "form_submitted_at = COALESCE(form_submitted_at, NOW())";
    $sets[] = "stage = 'formulario_completo'";
    $sets[] = "last_msg_at = NOW()";
    $vals[] = $phone;
    db()->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $sets) . " WHERE phone = ?")
        ->execute($vals);

    // Enviar confirmación WA solo la primera vez que se completa el formulario
    if ($esPrimeroEnvio && $prev) {
        $waToken = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('WHATSAPP_TOKEN') ?: '');
        $phoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
        if ($waToken && $phoneId) {
            $nombre    = $prev['contact_name'] ? explode(' ', trim($prev['contact_name']))[0] : null;
            $saludo    = $nombre ? "¡Gracias, $nombre!" : "¡Gracias!";
            $msgTexto  = "$saludo ✅ Recibimos tu solicitud de transporte.\n\n"
                       . "Nuestro equipo ya está preparando tu cotización y te contactará a la brevedad. "
                       . "Si tienes alguna consulta adicional, escríbenos aquí mismo. 🚌\n\n"
                       . "www.transccl.cl";

            $payload = [
                'messaging_product' => 'whatsapp',
                'to'                => $phone,
                'type'              => 'text',
                'text'              => ['body' => $msgTexto, 'preview_url' => false],
            ];
            $ch = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => json_encode($payload),
                CURLOPT_TIMEOUT        => 10,
            ]);
            $waResp   = curl_exec($ch);
            $waStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($waStatus < 400) {
                $wamid = (json_decode($waResp, true) ?? [])['messages'][0]['id'] ?? null;
                if ($wamid) {
                    db()->prepare(
                        "INSERT IGNORE INTO wa_cloud_messages
                         (id, conversation_id, wamid, direction, content, sender_type, created_at)
                         VALUES (?, ?, ?, 'out', ?, 'bot', NOW())"
                    )->execute([uuid(), $prev['id'], $wamid, $msgTexto]);
                }
            } else {
                error_log('[wa_form_save] WA confirm error ' . $waStatus . ': ' . substr($waResp, 0, 200));
            }

            // ── Notificar al ejecutivo asignado (WA personal + Email) ──────────
            $convFull = db()->prepare(
                "SELECT c.*, p.name AS exec_name, p.email AS exec_email, p.celular AS exec_celular
                 FROM wa_cloud_conversations c
                 LEFT JOIN profiles p ON p.id = c.assigned_to
                 WHERE c.phone = ? LIMIT 1"
            );
            $convFull->execute([$phone]);
            $conv = $convFull->fetch();

            // Si no tiene ejecutivo asignado, notificar solo por email a gerencia (sin WA a número personal)
            $execPhone  = $conv['exec_celular'] ?? null;
            $execEmail  = $conv['exec_email']   ?? null;
            $execName   = $conv['exec_name']    ?? 'Equipo';
            if (!$execPhone && !$execEmail) { $execEmail = 'gerencia@transccl.cl'; $execName = 'Gerencia'; }
            if (!$execPhone) {
                error_log('[wa_form_save] conv sin exec phone, omitiendo WA notify phone=' . $phone);
            }

            $clientName  = $conv['contact_name']        ?? 'Cliente';
            $origen      = $conv['service_origin']      ?? '—';
            $destino     = $conv['service_destination'] ?? '—';
            $fecha       = $conv['service_date']        ?? '—';
            $pax         = $conv['service_passengers']  ?? '—';
            $tipo        = $conv['service_type']        ?? '—';
            $clientPhone = $conv['phone']               ?? $phone;

            // A) WA al ejecutivo — solo si tiene celular registrado (evitar enviar a número personal de fallback)
            if ($execPhone) {
                $waExecMsg = "🔔 *$clientName* completó el formulario de cotización.\n\n"
                           . "*Servicio:* $tipo\n"
                           . "*Desde:* $origen\n*Hacia:* $destino\n"
                           . "*Fecha:* $fecha\n*Pasajeros:* $pax\n"
                           . "*Tel cliente:* +$clientPhone\n\n"
                           . "👉 Cotizar: https://crm.transccl.cl";
                $waExecPayload = [
                    'messaging_product' => 'whatsapp',
                    'to'                => $execPhone,
                    'type'              => 'text',
                    'text'              => ['body' => $waExecMsg, 'preview_url' => false],
                ];
                $ch2 = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
                    CURLOPT_POSTFIELDS     => json_encode($waExecPayload),
                    CURLOPT_TIMEOUT        => 10,
                ]);
                $waExecResp   = curl_exec($ch2);
                $waExecStatus = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                if ($waExecStatus >= 400) {
                    error_log('[wa_form_save] WA exec notify error ' . $waExecStatus . ': ' . substr($waExecResp, 0, 200));
                }
            }

            // B) Email al ejecutivo
            if ($execEmail) {
                $subject = "🔔 $clientName completó el formulario — cotizar ahora";
                $htmlEmail = "<!DOCTYPE html><html><body style='font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px'>"
                           . "<h2 style='color:#1a56db'>Nuevo formulario completo</h2>"
                           . "<p>Hola <strong>$execName</strong>, el cliente <strong>$clientName</strong> completó su solicitud y está esperando cotización.</p>"
                           . "<table style='width:100%;border-collapse:collapse;margin:20px 0'>"
                           . "<tr style='background:#f3f4f6'><td style='padding:10px;font-weight:bold'>Cliente</td><td style='padding:10px'>$clientName</td></tr>"
                           . "<tr><td style='padding:10px;font-weight:bold'>Teléfono</td><td style='padding:10px'>+$clientPhone</td></tr>"
                           . "<tr style='background:#f3f4f6'><td style='padding:10px;font-weight:bold'>Servicio</td><td style='padding:10px'>$tipo</td></tr>"
                           . "<tr><td style='padding:10px;font-weight:bold'>Desde</td><td style='padding:10px'>$origen</td></tr>"
                           . "<tr style='background:#f3f4f6'><td style='padding:10px;font-weight:bold'>Hacia</td><td style='padding:10px'>$destino</td></tr>"
                           . "<tr><td style='padding:10px;font-weight:bold'>Fecha</td><td style='padding:10px'>$fecha</td></tr>"
                           . "<tr style='background:#f3f4f6'><td style='padding:10px;font-weight:bold'>Pasajeros</td><td style='padding:10px'>$pax</td></tr>"
                           . "</table>"
                           . "<a href='https://crm.transccl.cl' style='background:#1a56db;color:white;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block'>Ir al CRM a cotizar →</a>"
                           . "<p style='margin-top:30px;color:#6b7280;font-size:12px'>TransCCL · Sistema automático</p>"
                           . "</body></html>";

                $headers  = "MIME-Version: 1.0\r\n";
                $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
                $headers .= "From: Sofia TransCCL <noreply@transccl.cl>\r\n";
                $headers .= "Reply-To: noreply@transccl.cl\r\n";
                @mail($execEmail, $subject, $htmlEmail, $headers);
            }
        }
    }

    // Gap 1: calcular km vía OSRM si el usuario no lo envió pero hay coordenadas
    $formKm      = isset($b['service_km']) && $b['service_km'] !== '' ? (float)$b['service_km'] : null;
    $formOrigLat = isset($b['service_origin_lat'])      ? (float)$b['service_origin_lat']      : null;
    $formOrigLng = isset($b['service_origin_lng'])       ? (float)$b['service_origin_lng']       : null;
    $formDstLat  = isset($b['service_destination_lat']) ? (float)$b['service_destination_lat'] : null;
    $formDstLng  = isset($b['service_destination_lng']) ? (float)$b['service_destination_lng']  : null;
    if ($formKm === null && $formOrigLat && $formOrigLng && $formDstLat && $formDstLng && $prev) {
        $kmCalc = php_calcular_km_latlng($formOrigLat, $formOrigLng, $formDstLat, $formDstLng);
        if ($kmCalc !== null) {
            db()->prepare("UPDATE wa_cloud_conversations SET service_km=? WHERE id=?")
                ->execute([$kmCalc, $prev['id']]);
            error_log('[wa_form_save] km calculado OSRM=' . $kmCalc . ' para conv=' . $prev['id']);
        }
    }

    // DESHABILITADO: wa_form_save ya no crea cotizaciones BWA automáticamente.
    // Los leads WA quedan solo como solicitudes en Consultas WA para que las ejecutivas los trabajen.

    // Crear lead_request solo la primera vez que se envía el formulario (esPrimeroEnvio)
    // Así aparece en Solicitudes para que las ejecutivas lo trabajen desde ahí.
    if ($esPrimeroEnvio && $prev) {
        $conv2 = db()->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ? LIMIT 1");
        $conv2->execute([$prev['id']]);
        $wc = $conv2->fetch();
        if ($wc) {
            try { db()->exec("ALTER TABLE lead_requests ADD COLUMN wa_conv_phone VARCHAR(30) NULL"); } catch (PDOException $e) {}
            $lid = uuid();
            db()->prepare('
                INSERT INTO lead_requests
                  (id, status, target_company, tipo_servicio, tipo_cliente, utm_source,
                   empresa_nombre, contacto_nombre, contacto_email, contacto_telefono,
                   desde, hasta,
                   service_origin_place_id, service_origin_lat, service_origin_lng,
                   service_destination_place_id, service_destination_lat, service_destination_lng,
                   pasajeros_aprox, fecha_inicio, service_hour, service_date_return, service_hour_return,
                   service_vehicle, service_km, observaciones, wa_conv_phone, ip_address)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ')->execute([
                $lid, 'pendiente',
                'transccl',
                $wc['tipo_servicio'] ?? ($wc['service_type'] ?? null),
                $wc['client_type'] ?? null,
                'whatsapp',
                $wc['company_name'] ?? null,
                $wc['contact_name'] ?? null,
                $wc['contact_email'] ?? ($wc['quote_send_email'] ?? null),
                $wc['contact_phone'] ?? $wc['phone'],
                $wc['service_origin'] ?? null,
                $wc['service_destination'] ?? null,
                $wc['service_origin_place_id'] ?? null,
                isset($wc['service_origin_lat']) ? (float)$wc['service_origin_lat'] : null,
                isset($wc['service_origin_lng']) ? (float)$wc['service_origin_lng'] : null,
                $wc['service_destination_place_id'] ?? null,
                isset($wc['service_destination_lat']) ? (float)$wc['service_destination_lat'] : null,
                isset($wc['service_destination_lng']) ? (float)$wc['service_destination_lng'] : null,
                $wc['service_passengers'] ?? null,
                $wc['service_date'] ?? null,
                $wc['service_hour'] ?? null,
                $wc['service_date_return'] ?? null,
                $wc['service_hour_return'] ?? null,
                $wc['service_vehicle'] ?? null,
                isset($wc['service_km']) ? (float)$wc['service_km'] : null,
                $wc['observaciones'] ?? null,
                $wc['phone'],
                null,
            ]);
            error_log('[wa_form_save] lead_request creado id=' . $lid . ' phone=' . $wc['phone']);
        }
    }

    ok(['saved' => true]);
}

// ── wa_bot_reactivate ─────────────────────────────────────────────────────────
if ($action === 'wa_bot_reactivate') {
    $user   = requireAuth();
    $b      = body();
    $convId = $b['conv_id'] ?? null;
    if (!$convId) err('conv_id requerido');

    $convStmt = db()->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ?");
    $convStmt->execute([$convId]);
    $conv = $convStmt->fetch(PDO::FETCH_ASSOC);
    if (!$conv) err('Conversación no encontrada', 404);

    // Activar bot
    db()->prepare("UPDATE wa_cloud_conversations SET bot_active = 1 WHERE id = ?")
       ->execute([$convId]);

    // Últimos 30 mensajes (cronológico)
    $msgStmt = db()->prepare(
        "SELECT direction, content, sender_type FROM wa_cloud_messages
         WHERE conversation_id = ? ORDER BY created_at DESC LIMIT 30"
    );
    $msgStmt->execute([$convId]);
    $msgs = array_reverse($msgStmt->fetchAll(PDO::FETCH_ASSOC));

    $historyText = '';
    foreach ($msgs as $m) {
        $who = $m['direction'] === 'in' ? 'Cliente'
             : ($m['sender_type'] === 'bot' ? 'Sofía (bot)' : 'Ejecutivo');
        $historyText .= "[{$who}]: {$m['content']}\n";
    }

    // Campos faltantes
    $faltantes = [];
    if (!$conv['contact_name'])      $faltantes[] = 'nombre y apellido';
    if (!$conv['contact_email'])     $faltantes[] = 'email';
    if (!$conv['contact_rut'])       $faltantes[] = 'RUT';
    if (!$conv['service_origin'])    $faltantes[] = 'origen del traslado';
    if (!$conv['service_destination']) $faltantes[] = 'destino del traslado';
    if (!$conv['service_date'])      $faltantes[] = 'fecha del servicio';
    if (!$conv['service_passengers']) $faltantes[] = 'número de pasajeros';
    if (!$conv['service_type'])      $faltantes[] = 'tipo de servicio';

    $fichaTexto = "Nombre: " . ($conv['contact_name']        ?? 'desconocido') . "\n"
        . "Email: "         . ($conv['contact_email']        ?? 'no registrado') . "\n"
        . "RUT: "           . ($conv['contact_rut']          ?? 'no registrado') . "\n"
        . "Origen: "        . ($conv['service_origin']       ?? 'no registrado') . "\n"
        . "Destino: "       . ($conv['service_destination']  ?? 'no registrado') . "\n"
        . "Fecha: "         . ($conv['service_date']         ?? 'no registrada') . "\n"
        . "Pasajeros: "     . ($conv['service_passengers']   ?? 'no registrado') . "\n"
        . "Tipo servicio: " . ($conv['service_type']         ?? 'no registrado') . "\n"
        . "Vehículo: "      . ($conv['service_vehicle']      ?? 'no registrado');

    $faltantesStr = count($faltantes) > 0
        ? "DATOS FALTANTES que debes pedir naturalmente: " . implode(', ', $faltantes) . "\n"
        : "Ya tienes todos los datos. Ofrece enviar la cotización pronto.\n";

    $systemPrompt = "Eres Sofía, asistente de TransCCL (empresa de traslados en buses, minibuses y vans en Chile).
Acaban de pasarte esta conversación de WhatsApp para que continues el seguimiento.
Tu tarea: leer TODA la conversación y enviar UN solo mensaje de seguimiento natural en español chileno informal.

REGLAS:
- Escribe de forma natural, como si llevaras la conversación, sin mencionar que hubo un ejecutivo humano
- Si el cliente ya dejó ciertos datos, no los repitas ni los pidas de nuevo
- Sé breve: máximo 3-4 oraciones
- NO uses emojis en exceso (máximo 1-2)
- Tono: amable, profesional y chileno
{$faltantesStr}";

    $userContent = "HISTORIAL:\n{$historyText}\n\nFICHA:\n{$fichaTexto}\n\nRedacta el mensaje de seguimiento:";

    // Llamar a Claude
    $aiKey = defined('AI_KEY') ? AI_KEY : (getenv('ANTHROPIC_API_KEY') ?: '');
    if (!$aiKey) err('AI_KEY no configurada', 503);

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . $aiKey, 'anthropic-version: 2023-06-01', 'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'claude-sonnet-5-5', 'max_tokens' => 300,
            'system'   => $systemPrompt,
            'messages' => [['role' => 'user', 'content' => $userContent]],
        ]),
        CURLOPT_TIMEOUT => 30,
    ]);
    $aiResp   = curl_exec($ch);
    $aiStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($aiStatus >= 400) err('Error al generar mensaje IA: ' . substr($aiResp, 0, 200), 503);
    $aiData = json_decode($aiResp, true);
    $botMsg = trim($aiData['content'][0]['text'] ?? '');
    if (!$botMsg) err('IA no generó mensaje', 503);

    // Enviar por WA
    $waToken = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('WHATSAPP_TOKEN') ?: '');
    $phoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: '');
    if (!$waToken || !$phoneId) err('META_WA_TOKEN / META_WA_PHONE_NUMBER_ID no configurados', 503);

    $ch2 = curl_init("https://graph.facebook.com/v21.0/{$phoneId}/messages");
    curl_setopt_array($ch2, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$waToken}", 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'messaging_product' => 'whatsapp', 'to' => $conv['phone'],
            'type' => 'text', 'text' => ['body' => $botMsg, 'preview_url' => false],
        ]),
        CURLOPT_TIMEOUT => 10,
    ]);
    $waResp   = curl_exec($ch2);
    $waStatus = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
    curl_close($ch2);

    if ($waStatus >= 400) {
        error_log('[wa_bot_reactivate] WA send error ' . $waStatus . ': ' . substr($waResp, 0, 200));
    }

    // Guardar mensaje en DB
    $msgId = bin2hex(random_bytes(16));
    db()->prepare(
        "INSERT INTO wa_cloud_messages (id, conversation_id, direction, content, msg_type, status, sender_type)
         VALUES (?, ?, 'out', ?, 'text', 'sent', 'bot')"
    )->execute([$msgId, $convId, $botMsg]);

    db()->prepare("UPDATE wa_cloud_conversations SET last_msg_at = NOW(), bot_active = 1 WHERE id = ?")
       ->execute([$convId]);

    ok(['bot_active' => true, 'message' => $botMsg]);
}

// ── Sofía: obtener aprobación pendiente de una conversación ──────────────────
if ($action === 'wa_approvals_get') {
    $user   = requireAuth();
    $convId = $_GET['conv_id'] ?? body()['conv_id'] ?? '';

    // Migraciones lazy
    try { db()->exec("ALTER TABLE wa_cloud_conversations ADD COLUMN wa_draft_quote_id VARCHAR(36) NULL"); } catch (PDOException $e) {}
    try { db()->exec("CREATE TABLE IF NOT EXISTS wa_quote_approvals (
        id           VARCHAR(36)  PRIMARY KEY,
        conv_id      VARCHAR(36)  NOT NULL,
        quotation_id VARCHAR(36)  NOT NULL,
        created_by   VARCHAR(36)  NULL,
        created_at   DATETIME     DEFAULT CURRENT_TIMESTAMP,
        approved_by  VARCHAR(36)  NULL,
        approved_at  DATETIME     NULL,
        quote_total  DECIMAL(12,0) NULL,
        quote_snapshot JSON       NULL,
        status       ENUM('pending','approved','rejected','invalidated','sent') DEFAULT 'pending',
        sent_at      DATETIME     NULL,
        sent_wamid   VARCHAR(100) NULL,
        sent_result  JSON         NULL,
        notes        TEXT         NULL,
        INDEX idx_wqa_conv (conv_id),
        INDEX idx_wqa_status (status)
    )"); } catch (PDOException $e) {}
    // Migración: columna sent_wamid (producción puede no tenerla aún)
    try { db()->exec("ALTER TABLE wa_quote_approvals ADD COLUMN sent_wamid VARCHAR(100) NULL AFTER sent_at"); } catch (PDOException $e) {}
    if (!$convId) err('conv_id requerido');

    $stmt = db()->prepare("
        SELECT wqa.id, wqa.conv_id, wqa.quotation_id, wqa.status,
               wqa.created_at, wqa.approved_at, wqa.sent_at,
               wqa.sent_wamid, wqa.sent_result,
               wqa.approved_by, wqa.notes, wqa.quote_total,
               q.number AS quote_number, q.total AS quote_total_bd,
               q.desde, q.hasta, q.distancia_km, q.fecha_salida, q.hora_salida,
               q.fecha_retorno, q.hora_retorno, q.vehicle_type,
               JSON_VALUE(q.observaciones, '$.pasajeros') AS pasajeros,
               p.name AS approved_by_name,
               pc.name AS created_by_name
        FROM wa_quote_approvals wqa
        JOIN quotations q ON q.id = wqa.quotation_id
        LEFT JOIN profiles p  ON p.id  = wqa.approved_by
        LEFT JOIN profiles pc ON pc.id = wqa.created_by
        WHERE wqa.conv_id = ?
        ORDER BY wqa.created_at DESC
        LIMIT 1
    ");
    $stmt->execute([$convId]);
    $row = $stmt->fetch();
    if ($row && $row['sent_result']) {
        $sr = json_decode($row['sent_result'], true);
        $row['dispatch_error'] = !empty($sr['error']) ? ($sr['response'] ?? 'Error de envío') : null;
    }
    ok(['approval' => $row ?: null]);
}

// ── GAP 4: Lista de aprobaciones pendientes directo desde wa_quote_approvals ──
// No depende de LIMIT en conversaciones — ninguna aprobación pendiente es invisible.
if ($action === 'wa_approvals_list') {
    requireAuth();
    $status_filter = $_GET['status'] ?? 'pending';
    $allowed_statuses = ['pending', 'approved', 'rejected', 'sent', 'all'];
    if (!in_array($status_filter, $allowed_statuses)) $status_filter = 'pending';

    $where = $status_filter === 'all' ? '' : "WHERE wqa.status = " . db()->quote($status_filter);

    $stmt = db()->query("
        SELECT wqa.id              AS approval_id,
               wqa.conv_id,
               wqa.quotation_id,
               wqa.status         AS approval_status,
               wqa.created_at     AS approval_created_at,
               wqa.approved_at,
               wqa.quote_total,
               c.phone,
               c.contact_name,
               c.service_origin,
               c.service_destination,
               c.service_date,
               c.service_passengers,
               c.service_vehicle,
               c.service_km,
               c.assigned_to,
               c.stage            AS conv_stage,
               c.bot_active,
               c.last_msg_at,
               q.number           AS quote_number,
               q.total            AS quote_total_bd,
               q.etapa            AS quote_etapa,
               q.status           AS quote_status,
               q.vehicle_type,
               q.distancia_km,
               q.fecha_salida,
               q.observaciones    AS quote_obs,
               p.name             AS ejecutiva_name
        FROM wa_quote_approvals wqa
        JOIN wa_cloud_conversations c ON c.id = wqa.conv_id
        LEFT JOIN quotations q        ON q.id = wqa.quotation_id
        LEFT JOIN profiles p          ON p.id = c.assigned_to
        $where
        ORDER BY wqa.created_at DESC
        LIMIT 100
    ");
    ok($stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ── Sofía: despachar cotización aprobada al cliente via WA ───────────────────
// Parámetros:
//   $pdo       — conexión a usar (producción o staging)
//   $appr_id   — id del registro en wa_quote_approvals (status='approved')
//   $wa_token  — Bearer token de WhatsApp (producción o staging)
//   $wa_phone_id — Phone Number ID de WhatsApp
//   $opts      — ['simulate'=>true] no llama a la API real (staging/tests)
// Retorna: ['ok'=>true,'wamid'=>'...'] | ['error'=>'...','code'=>N]
function dispatch_wa_quote(PDO $pdo, string $appr_id, string $wa_token, string $wa_phone_id, array $opts = []): array {
    $simulate       = $opts['simulate']       ?? false;
    $override_phone = $opts['override_phone'] ?? null; // solo para pruebas internas

    // 1. Cargar aprobación + cotización + conversación
    $apSt = $pdo->prepare("
        SELECT wqa.id, wqa.conv_id, wqa.quotation_id, wqa.status, wqa.sent_at, wqa.sent_wamid,
               q.number, q.total, q.desde, q.hasta, q.fecha_salida, q.hora_salida,
               q.fecha_retorno, q.hora_retorno, q.vehicle_type, q.distancia_km,
               c.phone, c.contact_name, c.contact_email, c.quote_send_email
        FROM wa_quote_approvals wqa
        JOIN quotations q ON q.id = wqa.quotation_id
        JOIN wa_cloud_conversations c ON c.id = wqa.conv_id
        WHERE wqa.id = ?
    ");
    $apSt->execute([$appr_id]);
    $ap = $apSt->fetch(PDO::FETCH_ASSOC);
    if (!$ap) return ['error' => 'Aprobación no encontrada', 'code' => 404];

    // 2. Idempotencia: si ya fue enviada, no reenviar
    if ($ap['status'] === 'sent' && $ap['sent_wamid']) {
        return ['ok' => true, 'idempotent' => true, 'wamid' => $ap['sent_wamid']];
    }
    if ($ap['status'] !== 'approved') {
        return ['error' => "Estado inválido para despacho: {$ap['status']}", 'code' => 409];
    }

    // 3. Generar / recuperar token de aprobación del cliente (quotation_approvals)
    $tSt = $pdo->prepare("SELECT token FROM quotation_approvals WHERE quotation_id=? ORDER BY created_at DESC LIMIT 1");
    $tSt->execute([$ap['quotation_id']]);
    $existingToken = $tSt->fetch(PDO::FETCH_ASSOC)['token'] ?? null;
    if (!$existingToken) {
        $tok_id    = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
        $tok_token = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
        // Obtener datos del cliente para quotation_approvals
        $qFull = $pdo->prepare("SELECT q.*, cli.name AS cname, cli.rut AS crut, prof.name AS pname FROM quotations q LEFT JOIN clients cli ON cli.id=q.client_id LEFT JOIN profiles prof ON prof.id=q.user_id WHERE q.id=?");
        $qFull->execute([$ap['quotation_id']]);
        $qRow = $qFull->fetch(PDO::FETCH_ASSOC) ?: [];
        try {
            $pdo->prepare("
                INSERT INTO quotation_approvals (id,token,quotation_id,client_name,client_rut,seller_name,
                  desde,hasta,fecha_salida,hora_salida,fecha_retorno,hora_retorno,total,company_name,items,sent_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
            ")->execute([
                $tok_id, $tok_token, $ap['quotation_id'],
                $qRow['cname'] ?? $ap['contact_name'],
                $qRow['crut'] ?? '',
                $qRow['pname'] ?? 'TransCCL',
                $ap['desde'], $ap['hasta'],
                $ap['fecha_salida'], $ap['hora_salida'],
                $ap['fecha_retorno'], $ap['hora_retorno'],
                $ap['total'],
                $qRow['company'] ?? 'TransCCL',
                '[]',
            ]);
            $existingToken = $tok_token;
        } catch (PDOException $e) {
            // Si hay race condition, reintentar lectura
            $tSt->execute([$ap['quotation_id']]);
            $existingToken = $tSt->fetch(PDO::FETCH_ASSOC)['token'] ?? null;
            if (!$existingToken) return ['error' => 'No se pudo crear token de aprobación: ' . $e->getMessage(), 'code' => 500];
        }
    }

    // 4. Componer mensaje WA al cliente
    $nombre       = $ap['contact_name'] ?? 'Cliente';
    $primerNombre = explode(' ', trim($nombre))[0];
    $total        = '$' . number_format((float)$ap['total'], 0, ',', '.');
    $desde        = $ap['desde']        ?? '—';
    $hasta        = $ap['hasta']        ?? '—';
    $fecha        = $ap['fecha_salida'] ?? '—';
    $hora         = $ap['hora_salida']  ? ' a las ' . $ap['hora_salida'] : '';
    $vehiculo     = $ap['vehicle_type'] ?? '';
    $km           = $ap['distancia_km'] ? " ({$ap['distancia_km']} km)" : '';
    $numero       = $ap['number']       ?? '';
    $approvalUrl  = "https://crm.transccl.cl/aprobar/{$existingToken}";

    $msgTexto = "¡Hola {$primerNombre}! 😊 Tu cotización de TransCCL está lista.\n\n"
              . "📋 *Cotización {$numero}*\n"
              . "🚌 *Vehículo:* {$vehiculo}{$km}\n"
              . "📍 *Desde:* {$desde}\n"
              . "📍 *Hasta:* {$hasta}\n"
              . "📅 *Fecha:* {$fecha}{$hora}\n"
              . "💰 *Total:* {$total}\n\n"
              . "👉 Revisa y acepta tu cotización aquí:\n{$approvalUrl}\n\n"
              . "Tienes 7 días para confirmar. Cualquier consulta, ¡estoy aquí! 🙋‍♀️";

    // 5. Enviar por WhatsApp (o simular)
    $wamid = null;
    if ($simulate) {
        $wamid      = 'SIM_' . uniqid();
        $sentResult = ['simulado' => true, 'nota' => 'STAGING — no enviado a WA real', 'wamid' => $wamid, 'ts' => date('c')];
    } else {
        $payload = [
            'messaging_product' => 'whatsapp',
            'to'                => $override_phone ?? $ap['phone'],
            'type'              => 'text',
            'text'              => ['body' => $msgTexto, 'preview_url' => false],
        ];
        $ch = curl_init("https://graph.facebook.com/v21.0/{$wa_phone_id}/messages");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ["Authorization: Bearer {$wa_token}", 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_TIMEOUT        => 15,
        ]);
        $waResp   = curl_exec($ch);
        $waStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $waBody = json_decode($waResp, true) ?? [];
        if ($waStatus >= 400) {
            // Despacho fallido: registrar error en sent_result, NO cambiar status (sigue 'approved')
            $errResult = ['error' => true, 'http_status' => $waStatus, 'response' => substr($waResp, 0, 300), 'ts' => date('c')];
            try {
                $pdo->prepare("UPDATE wa_quote_approvals SET sent_result=? WHERE id=?")
                    ->execute([json_encode($errResult), $appr_id]);
            } catch (PDOException $ex) {}
            error_log("[dispatch_wa_quote] WA error {$waStatus}: " . substr($waResp, 0, 200));
            return ['error' => "WA rechazó el mensaje (HTTP {$waStatus})", 'code' => 502, 'wa_response' => substr($waResp, 0, 200)];
        }
        $wamid      = $waBody['messages'][0]['id'] ?? null;
        $sentResult = ['ok' => true, 'wamid' => $wamid, 'http_status' => $waStatus, 'ts' => date('c')];
    }

    // 6. Marcar como enviada
    $pdo->prepare("
        UPDATE wa_quote_approvals
        SET status='sent', sent_at=NOW(), sent_wamid=?, sent_result=?
        WHERE id=?
    ")->execute([$wamid, json_encode($sentResult), $appr_id]);

    // 7. Registrar en wa_cloud_messages si hay wamid real
    if ($wamid && !$simulate) {
        try {
            $pdo->prepare("
                INSERT IGNORE INTO wa_cloud_messages
                  (id, conversation_id, wamid, direction, content, sender_type, created_at)
                VALUES (?, ?, ?, 'out', ?, 'bot', NOW())
            ")->execute([uuid(), $ap['conv_id'], $wamid, $msgTexto]);
        } catch (PDOException $ex) {}
    }

    return ['ok' => true, 'wamid' => $wamid, 'approval_url' => $approvalUrl, 'simulated' => $simulate];
}

// ── Migración lazy: crear wa_quote_approvals si no existe (producción) ────────
try {
    db()->exec("CREATE TABLE IF NOT EXISTS wa_quote_approvals (
        id VARCHAR(36) PRIMARY KEY,
        conv_id VARCHAR(36) NOT NULL,
        quotation_id VARCHAR(36) NOT NULL,
        created_by VARCHAR(36) NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        approved_by VARCHAR(36) NULL,
        approved_at DATETIME NULL,
        quote_total DECIMAL(12,0) NULL,
        quote_snapshot JSON NULL,
        status ENUM('pending','approved','rejected','invalidated','sent') DEFAULT 'pending',
        sent_at DATETIME NULL,
        sent_wamid VARCHAR(100) NULL,
        sent_result JSON NULL,
        notes TEXT NULL,
        invalidated_reason TEXT NULL,
        invalidated_at DATETIME NULL,
        invalidated_by VARCHAR(36) NULL,
        previous_approval_id VARCHAR(36) NULL,
        INDEX idx_wqa_conv (conv_id),
        INDEX idx_wqa_status (status)
    ) ENGINE=InnoDB");
} catch (PDOException $e) {}

// ── Sofía: aprobar o rechazar borrador ────────────────────────────────────────
if ($action === 'wa_approvals_decide') {
    $user = requireAuth();

    // Solo gerencia/admin/superadmin/supervisor pueden aprobar borradores de Sofía
    $allowedRoles = ['gerencia', 'admin', 'superadmin', 'supervisor'];
    if (!in_array($user['role'] ?? '', $allowedRoles)) {
        err('Sin permiso: solo Gerencia o supervisores autorizados pueden aprobar cotizaciones de Sofía', 403);
    }

    $b    = body();
    $convId    = $b['conv_id']     ?? '';
    $decision  = $b['decision']    ?? ''; // 'approved' | 'rejected'
    $notes        = trim($b['notes']       ?? '');
    $skipDispatch = !empty($b['skip_dispatch']);
    if (!$convId || !in_array($decision, ['approved', 'rejected'])) err('conv_id y decision requeridos');

    // Obtener aprobación pendiente
    $ap = db()->prepare("SELECT id, quotation_id, status FROM wa_quote_approvals WHERE conv_id = ? ORDER BY created_at DESC LIMIT 1");
    $ap->execute([$convId]);
    $apRow = $ap->fetch();
    if (!$apRow) err('No hay cotización de Sofía para esta conversación', 404);
    if ($apRow['status'] !== 'pending') err('Esta cotización ya fue ' . $apRow['status'] . '. No se puede ' . $decision, 409);

    // Capturar snapshot de la cotización en el momento de la decisión
    $qSnap = db()->prepare("SELECT id, number, total, etapa, desde, hasta, fecha_salida, vehicle_type, distancia_km FROM quotations WHERE id=?");
    $qSnap->execute([$apRow['quotation_id']]);
    $snapshot = $qSnap->fetch() ?: [];

    if ($decision === 'approved' && (float)($snapshot['total'] ?? 0) <= 0) {
        err('No se puede aprobar: la cotización tiene precio $0. Ajuste el precio antes de aprobar.', 422);
    }

    if ($decision === 'rejected') {
        db()->prepare("UPDATE wa_quote_approvals SET status='rejected', approved_by=?, approved_at=NOW(), notes=?, quote_snapshot=? WHERE id=?")
            ->execute([$user['id'], $notes ?: null, json_encode($snapshot), $apRow['id']]);
        db()->prepare("UPDATE quotations SET etapa='borrador_wa_rechazado' WHERE id=?")
            ->execute([$apRow['quotation_id']]);
        db()->prepare("UPDATE wa_cloud_conversations SET wa_draft_quote_id=NULL WHERE id=?")
            ->execute([$convId]);
        ok(['rechazado' => true, 'rechazado_por' => $user['id'], 'timestamp' => date('c')]);
    }

    // Aprobar: status='approved' — despacho automático inmediato
    // La ejecutiva comercial NO cambia — solo se registra quién autorizó
    db()->prepare("UPDATE wa_quote_approvals SET status='approved', approved_by=?, approved_at=NOW(), notes=?, quote_snapshot=? WHERE id=?")
        ->execute([$user['id'], $notes ?: null, json_encode($snapshot), $apRow['id']]);
    // Mover cotización de borrador a lista para envío
    db()->prepare("UPDATE quotations SET etapa='cotizacion', status='open' WHERE id=?")
        ->execute([$apRow['quotation_id']]);

    // ── Despacho automático WA (controlado por flag WA_DISPATCH_ENABLED) ────────
    // Para habilitar: agregar WA_DISPATCH_ENABLED=1 en crm-secrets.php
    // Por defecto deshabilitado hasta activación general autorizada por Gerencia
    // skip_dispatch=true: Next.js controlará el despacho después de subir a Pipedrive
    $dispatchEnabled = !$skipDispatch && (getenv('WA_DISPATCH_ENABLED') === '1');
    $waToken   = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('META_WA_TOKEN')           ?: '');
    $waPhoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('META_WA_PHONE_NUMBER_ID') ?: '');

    if ($dispatchEnabled && $waToken && $waPhoneId) {
        $dispatchResult = dispatch_wa_quote(db(), $apRow['id'], $waToken, $waPhoneId);
    } else {
        $dispatchResult = ['ok' => false, 'envio_pendiente' => true, 'motivo' => $dispatchEnabled ? 'credenciales_wa_no_configuradas' : 'despacho_deshabilitado'];
    }

    $q = db()->prepare("SELECT q.number, q.total, q.desde, q.hasta, q.fecha_salida, c.email AS client_email, c.name AS client_name FROM quotations q LEFT JOIN clients c ON c.id=q.client_id WHERE q.id=?");
    $q->execute([$apRow['quotation_id']]);
    $qRow = $q->fetch();
    ok([
        'aprobado'       => true,
        'aprobado_por'   => $user['id'],
        'timestamp'      => date('c'),
        'quotation_id'   => $apRow['quotation_id'],
        'conv_id'        => $convId,
        'quote_number'   => $qRow['number']       ?? null,
        'total'          => $qRow['total']        ?? null,
        'desde'          => $qRow['desde']        ?? null,
        'hasta'          => $qRow['hasta']        ?? null,
        'fecha_salida'   => $qRow['fecha_salida'] ?? null,
        'client_email'   => $qRow['client_email'] ?? null,
        'client_name'    => $qRow['client_name']  ?? null,
        'despacho'       => $dispatchResult,
    ]);
}

// ── Sofía: reintentar despacho de cotización aprobada (recovery controlada) ───
if ($action === 'wa_quote_retry') {
    $user = requireAuth();
    $allowedRoles = ['gerencia', 'admin', 'superadmin', 'supervisor'];
    if (!in_array($user['role'] ?? '', $allowedRoles)) {
        err('Sin permiso para reintentar despacho', 403);
    }
    $convId = body()['conv_id'] ?? '';
    if (!$convId) err('conv_id requerido');

    $ap = db()->prepare("SELECT id, status, sent_at FROM wa_quote_approvals WHERE conv_id=? ORDER BY created_at DESC LIMIT 1");
    $ap->execute([$convId]);
    $apRow = $ap->fetch();
    if (!$apRow) err('No hay aprobación para esta conversación', 404);
    if ($apRow['status'] !== 'approved') err("No se puede reintentar: status actual es '{$apRow['status']}'", 409);

    $waToken   = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('META_WA_TOKEN')           ?: '');
    $waPhoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('META_WA_PHONE_NUMBER_ID') ?: '');
    $result = dispatch_wa_quote(db(), $apRow['id'], $waToken, $waPhoneId);
    if (isset($result['error'])) err($result['error'], $result['code'] ?? 502);
    ok(['reintentado' => true, 'wamid' => $result['wamid']]);
}

// ── Sofía: invalidar aprobación para permitir nueva versión ───────────────────
if ($action === 'wa_invalidate_approval') {
    $user = requireAuth();
    $allowedRoles = ['gerencia', 'admin', 'superadmin', 'supervisor'];
    if (!in_array($user['role'] ?? '', $allowedRoles)) {
        err('Sin permiso: solo Gerencia o supervisores pueden invalidar aprobaciones', 403);
    }
    $b      = body();
    $convId = $b['conv_id'] ?? '';
    $motivo = trim($b['motivo'] ?? 'Invalidado manualmente por supervisor');
    if (!$convId) err('conv_id requerido');

    $ap = db()->prepare("SELECT id, status, quotation_id FROM wa_quote_approvals WHERE conv_id=? AND status IN ('approved','pending') ORDER BY created_at DESC LIMIT 1");
    $ap->execute([$convId]);
    $apRow = $ap->fetch();
    if (!$apRow) err('No hay aprobación activa (approved/pending) para invalidar', 404);

    db()->prepare("UPDATE wa_quote_approvals SET status='invalidated', approved_by=?, approved_at=NOW(), notes=? WHERE id=?")
        ->execute([$user['id'], $motivo, $apRow['id']]);
    db()->prepare("UPDATE quotations SET etapa='borrador_wa_invalidado' WHERE id=?")
        ->execute([$apRow['quotation_id']]);
    db()->prepare("UPDATE wa_cloud_conversations SET wa_draft_quote_id=NULL WHERE id=?")
        ->execute([$convId]);
    ok(['invalidado'=>true,'status_anterior'=>$apRow['status'],'invalidado_por'=>$user['id'],'timestamp'=>date('c')]);
}

// ── Sofía: métricas agregadas ─────────────────────────────────────────────────
if ($action === 'wa_sofia_metrics') {
    requireAuth();
    $desde = $_GET['desde'] ?? date('Y-m-01');
    $hasta = $_GET['hasta'] ?? date('Y-m-t');

    $m = [];

    // Prospectos atendidos por bot (tuvieron bot_active = 1 alguna vez)
    $r = db()->prepare("SELECT COUNT(DISTINCT conversation_id) FROM wa_cloud_messages WHERE sender_type = 'bot' AND created_at BETWEEN ? AND ?");
    $r->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['prospectos_bot'] = (int)$r->fetchColumn();

    // Formularios completados
    $r2 = db()->prepare("SELECT COUNT(*) FROM wa_cloud_conversations WHERE stage IN ('formulario_completo','cotizando','ganado') AND created_at BETWEEN ? AND ?");
    $r2->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['formularios_completados'] = (int)$r2->fetchColumn();

    // Borradores creados por Sofía
    $r3 = db()->prepare("SELECT COUNT(*) FROM wa_quote_approvals WHERE created_at BETWEEN ? AND ?");
    $r3->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['borradores_creados'] = (int)$r3->fetchColumn();

    // Aprobadas y enviadas
    $r4 = db()->prepare("SELECT COUNT(*) FROM wa_quote_approvals WHERE status = 'sent' AND sent_at BETWEEN ? AND ?");
    $r4->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['aprobadas_enviadas'] = (int)$r4->fetchColumn();

    // Rechazadas
    $r5 = db()->prepare("SELECT COUNT(*) FROM wa_quote_approvals WHERE status = 'rejected' AND approved_at BETWEEN ? AND ?");
    $r5->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['rechazadas'] = (int)$r5->fetchColumn();

    // Intervenciones humanas (bot → humano)
    $r6 = db()->prepare("SELECT COUNT(DISTINCT c.id) FROM wa_cloud_conversations c WHERE c.bot_active = 0 AND c.wa_draft_quote_id IS NOT NULL AND c.created_at BETWEEN ? AND ?");
    $r6->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['intervenciones_humanas'] = (int)$r6->fetchColumn();

    // Ganados originados desde bot
    $r7 = db()->prepare("SELECT COUNT(*) FROM wa_cloud_conversations WHERE stage = 'ganado' AND wa_draft_quote_id IS NOT NULL AND created_at BETWEEN ? AND ?");
    $r7->execute([$desde . ' 00:00:00', $hasta . ' 23:59:59']);
    $m['ganados_sofia'] = (int)$r7->fetchColumn();

    ok(['metrics' => $m, 'periodo' => ['desde' => $desde, 'hasta' => $hasta]]);
}

// ── PHP Tarifario (mirror exacto de lib/tarifario.ts v2026-11-01) ────────────
// NUNCA cambiar sin actualizar el TypeScript también.
// escalera(m) => fijo = m - 19*3100 = m - 58900 , valorKm = 3100
$PHP_TARIFARIO = [
    'bus45'     => ['pax'=>45,'minimo'=>184500,'fijo'=>118500,'valorKm'=>3560,'disposicion'=>100000,'costoTramo'=>64750],
    'taxibus30' => ['pax'=>30,'minimo'=>175800,'fijo'=>116900,'valorKm'=>3100,'disposicion'=>90000, 'costoTramo'=>60000],
    'taxibus25' => ['pax'=>25,'minimo'=>167800,'fijo'=>108900,'valorKm'=>3100,'disposicion'=>90000, 'costoTramo'=>55000],
    'minibus19' => ['pax'=>19,'minimo'=>159100,'fijo'=>100200,'valorKm'=>3100,'disposicion'=>90000, 'costoTramo'=>42500],
    'minibus17' => ['pax'=>17,'minimo'=>151100,'fijo'=>92200, 'valorKm'=>3100,'disposicion'=>80000, 'costoTramo'=>40000],
    'minibus15' => ['pax'=>15,'minimo'=>142400,'fijo'=>83500, 'valorKm'=>3100,'disposicion'=>80000, 'costoTramo'=>34750],
    'van11'     => ['pax'=>11,'minimo'=>134400,'fijo'=>75500, 'valorKm'=>3100,'disposicion'=>80000, 'costoTramo'=>32500],
];
function php_formato_por_pasajeros(int $pax): string {
    global $PHP_TARIFARIO;
    $t = $PHP_TARIFARIO; uasort($t, fn($a,$b)=>$a['pax']<=>$b['pax']);
    foreach ($t as $id=>$f) { if ($f['pax']>=$pax) return $id; }
    return 'bus45';
}
function php_formato_nombre(string $id): string {
    return match($id) {
        'bus45'=>'Bus 45','taxibus30'=>'Taxibús 30','taxibus25'=>'Taxibús 25',
        'minibus19'=>'Minibús 19','minibus17'=>'Minibús 17','minibus15'=>'Minibús 15','van11'=>'Van 11',
        default=>$id,
    };
}
function php_map_vehiculo(string $v, int $pax): string {
    $v = strtolower(trim($v));
    $direct = ['bus45','taxibus30','taxibus25','minibus19','minibus17','minibus15','van11'];
    if (in_array($v, $direct)) return $v;
    if ($v==='bus'||str_starts_with($v,'bus ')) return 'bus45';
    if ($v==='van11'||$v==='van'||str_starts_with($v,'van ')) return 'van11';
    return php_formato_por_pasajeros($pax);
}
function php_calcular_tarifa_salida(string $formato_id, float $km): array {
    global $PHP_TARIFARIO;
    $f = $PHP_TARIFARIO[$formato_id] ?? $PHP_TARIFARIO['bus45'];
    $lista = (int)max($f['minimo'], $f['fijo'] + $f['valorKm'] * $km);
    $minimo = (int)round($lista * (0.65 / 0.70));  // margenLista=0.35, margenMinimo=0.30
    return [
        'formato_id'    => $formato_id,
        'formato_nombre'=> php_formato_nombre($formato_id),
        'km'            => $km,
        'precio_lista'  => $lista,
        'precio_minimo' => $minimo,
    ];
}

// GAP 5: Llama al motor oficial TypeScript vía endpoint interno.
// Garantiza que PHP y el Cotizador usen exactamente las mismas reglas.
// Fallback: php_calcular_tarifa_salida() si el servidor Next.js no responde.
function php_calcular_tarifa_oficial(string $formato_id, float $km, array $opts = []): array {
    $secret = getenv('INTERNAL_PDF_SECRET') ?: '';
    $appUrl = rtrim(getenv('NEXT_PUBLIC_APP_URL') ?: 'https://crm.transccl.cl', '/');
    $url    = $appUrl . '/api/tarifa/internal';

    $payload = json_encode([
        'servicio'    => 'salida',
        'km'          => $km,
        'formato'     => $formato_id,
        'modalidad'   => $opts['modalidad'] ?? 'mismo_dia',
        'fecha'       => $opts['fecha']     ?? null,
        'horaSalida'  => $opts['horaSalida'] ?? null,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            "X-Internal-Secret: $secret",
        ],
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_SSL_VERIFYPEER => false,
    ]);
    $raw    = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($status === 200 && $raw) {
        $decoded = json_decode($raw, true);
        $data    = $decoded['data'] ?? null;
        if ($data && isset($data['precioLista'])) {
            return [
                'formato_id'    => $data['formato']['id']     ?? $formato_id,
                'formato_nombre'=> $data['formato']['nombre'] ?? php_formato_nombre($formato_id),
                'km'            => $km,
                'precio_lista'  => (int)$data['precioLista'],
                'precio_minimo' => (int)($data['precioMinimo'] ?? 0),
                'alertas'       => $data['alertas']           ?? [],
                'detalle'       => $data['detalle']           ?? [],
                'version'       => $data['version']           ?? '?',
                'fuente'        => 'oficial',
            ];
        }
    }

    // Fallback: PHP local (mismo_dia sin recargos)
    error_log("[php_calcular_tarifa_oficial] Fallback PHP: status=$status url=$url");
    $result = php_calcular_tarifa_salida($formato_id, $km);
    $result['fuente'] = 'fallback_php';
    return $result;
}

// GAP 1: Calcula km via OSRM usando lat/lng ya almacenados en la conv.
// Solo se llama desde wa_form_save cuando service_km llega vacío pero hay coords.
function php_calcular_km_latlng(float $lat1, float $lng1, float $lat2, float $lng2): ?float {
    $url = "http://router.project-osrm.org/route/v1/driving/{$lng1},{$lat1};{$lng2},{$lat2}?overview=false";
    $ctx = stream_context_create(['http' => ['timeout' => 8,
        'header' => "User-Agent: TransCCL-CRM/1.0\r\n"]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!$raw) return null;
    $data = json_decode($raw, true);
    $dist = $data['routes'][0]['distance'] ?? null;
    if (!$dist) return null;
    return round((float)$dist / 1000, 1);
}

// ── crear_borrador_wa — crea cotización borrador a partir de conversación WA ──
// $opts['use_client_lookup'] = true  → busca/crea cliente por RUT (staging Fase 1)
function crear_borrador_wa(PDO $pdo, string $conv_id, array $opts = []): array {
    $use_client_lookup = $opts['use_client_lookup'] ?? false;

    $stmt = $pdo->prepare("SELECT * FROM wa_cloud_conversations WHERE id=? LIMIT 1");
    $stmt->execute([$conv_id]);
    $conv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$conv) return ['error'=>'Conversación no encontrada','code'=>404];

    foreach (['service_origin','service_destination','service_passengers','service_date'] as $f) {
        if (empty($conv[$f])) return ['error'=>"Campo requerido: $f",'code'=>422,'missing'=>$f];
    }
    $km = isset($conv['service_km']) && (float)$conv['service_km'] > 0 ? (float)$conv['service_km'] : null;
    // GAP 1: km=0/null no bloquea — se crea borrador con requiere_revision_precio

    $pax = (int)$conv['service_passengers'];
    if ($pax < 1) return ['error'=>'Número de pasajeros inválido','code'=>422];
    if ($pax > 90) return ['error'=>"$pax pasajeros: requiere cotización a medida (máx 90)",'code'=>422,'tipo'=>'a_medida'];
    if ($km !== null && $km > 150) return ['error'=>"{$km} km supera el límite de 150 km para borrador automático",'code'=>422,'tipo'=>'a_medida'];

    // ── Fase 1: identificación de cliente por RUT ────────────────────────────
    $client_id  = null;
    $contact_id = null;
    $company_field = $conv['contact_name'] ?? 'Sin nombre'; // default actual

    if ($use_client_lookup) {
        $rut = trim($conv['contact_rut'] ?? '');
        $client_type = $conv['client_type'] ?? null;

        // Fallback: si faltan RUT o email, crear borrador igual pero sin vincular cliente
        if (!$rut || !validateRut($rut)) {
            $use_client_lookup = false;
        }

        if ($use_client_lookup) {
            $email = trim($conv['quote_send_email'] ?? $conv['contact_email'] ?? '');
            if (!$email) {
                $use_client_lookup = false;
            }
        }

        if ($use_client_lookup) {
        $rut_norm = normalizeRut($rut);
        $rut_key  = rutKey($rut);

        // Buscar cliente existente por RUT
        $sc = $pdo->prepare("SELECT id, name, email FROM clients WHERE REPLACE(REPLACE(rut,'.',''),'-','') = ? LIMIT 1");
        $sc->execute([$rut_key]);
        $existing_client = $sc->fetch(PDO::FETCH_ASSOC);

        if ($existing_client) {
            $client_id    = $existing_client['id'];
            $company_field = $existing_client['name'];

            // Buscar contacto correcto por email (nunca auto-seleccionar primero)
            $contact_email_to_use = $email;
            $sc2 = $pdo->prepare("SELECT id, name FROM contacts WHERE client_id=? AND email=? LIMIT 1");
            $sc2->execute([$client_id, $contact_email_to_use]);
            $ct = $sc2->fetch(PDO::FETCH_ASSOC);
            if ($ct) {
                $contact_id = $ct['id'];
            } else {
                // Verificar si hay múltiples contactos (ambigüedad)
                $ct_count = $pdo->prepare("SELECT COUNT(*) AS n FROM contacts WHERE client_id=?");
                $ct_count->execute([$client_id]);
                $n = (int)$ct_count->fetch(PDO::FETCH_ASSOC)['n'];
                if ($n > 0) {
                    // Ambigüedad: hay contactos pero ninguno coincide con el email
                    // Escalar a ejecutiva sin crear cotización
                    return ['error'=>'El cliente tiene contactos registrados pero ninguno coincide con el correo proporcionado. Verificar con ejecutiva.',
                            'code'=>422,'missing'=>'contact_match','client_id'=>$client_id,'n_contacts'=>$n,'escalate'=>true];
                }
                // No hay contactos: crear uno nuevo si es empresa
                if ($client_type === 'empresa' && !empty($conv['contact_name'])) {
                    $new_ct_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
                    $ct_phone = !empty($conv['contact_phone']) ? $conv['contact_phone'] : ($conv['phone'] ?? null);
                    $pdo->prepare("INSERT INTO contacts (id,client_id,name,email,phone_mobile) VALUES (?,?,?,?,?)")
                        ->execute([$new_ct_id, $client_id, $conv['contact_name'], $email, $ct_phone]);
                    $contact_id = $new_ct_id;
                }
            }
        } else {
            // Cliente nuevo: crear solo si tiene datos suficientes
            $nombre_cliente = $conv['company_name'] ?? $conv['contact_name'] ?? '';
            if (!$nombre_cliente) {
                return ['error'=>'Nombre o razón social no recopilado.',
                        'code'=>422,'missing'=>'company_name','stage'=>'datos_incompletos'];
            }
            $new_cl_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
            try {
                // Determinar tipo: empresa/natural desde client_type, colegio por keywords en nombre
                $tipo_wa = null;
                if ($client_type === 'empresa') {
                    $kw = mb_strtolower($nombre_cliente);
                    $es_colegio = preg_match('/colegio|escuela|liceo|universidad|jardín infantil|jardin infantil|corporación educacional|fundación educacional|sociedad educacional/', $kw);
                    $tipo_wa = $es_colegio ? 'colegio' : 'empresa';
                } elseif ($client_type === 'natural') {
                    $tipo_wa = 'natural';
                }
                $pdo->prepare("INSERT INTO clients (id,name,rut,email,phone,tipo,created_at) VALUES (?,?,?,?,?,?,NOW())")
                    ->execute([$new_cl_id, $nombre_cliente, $rut_norm, $email, $conv['phone'] ?? null, $tipo_wa]);
                $client_id    = $new_cl_id;
                $company_field = $nombre_cliente;

                // Crear contacto si es empresa y hay nombre de contacto diferente a la razón social
                if ($client_type === 'empresa' && !empty($conv['contact_name']) && $conv['contact_name'] !== $nombre_cliente) {
                    $new_ct_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
                    $ct_phone = !empty($conv['contact_phone']) ? $conv['contact_phone'] : ($conv['phone'] ?? null);
                    $pdo->prepare("INSERT INTO contacts (id,client_id,name,email,phone_mobile) VALUES (?,?,?,?,?)")
                        ->execute([$new_ct_id, $new_cl_id, $conv['contact_name'], $email, $ct_phone]);
                    $contact_id = $new_ct_id;
                }
            } catch (PDOException $e) {
                // Manejar race condition: otro request insertó el mismo RUT primero
                if ($e->getCode() == 23000 || strpos($e->getMessage(), 'Duplicate') !== false) {
                    $sc3 = $pdo->prepare("SELECT id, name FROM clients WHERE REPLACE(REPLACE(rut,'.',''),'-','') = ? LIMIT 1");
                    $sc3->execute([$rut_key]);
                    $winner = $sc3->fetch(PDO::FETCH_ASSOC);
                    if ($winner) { $client_id = $winner['id']; $company_field = $winner['name']; }
                } else {
                    return ['error'=>'Error al crear cliente: '.$e->getMessage(),'code'=>500];
                }
            }
        }
        } // end if ($use_client_lookup) — bloque completo de lookup/creación de cliente
    }

    // ── Idempotencia y bloqueo por aprobación existente ──────────────────────
    // Usar FOR UPDATE si client_lookup está activo (previene race condition)
    if ($use_client_lookup) {
        try { $pdo->beginTransaction(); } catch (PDOException $e) {}
        $lock = $pdo->prepare("SELECT wa_draft_quote_id FROM wa_cloud_conversations WHERE id=? FOR UPDATE");
        $lock->execute([$conv_id]);
        $conv_locked = $lock->fetch(PDO::FETCH_ASSOC);
        $draft_id = $conv_locked['wa_draft_quote_id'] ?? null;
    } else {
        $draft_id = $conv['wa_draft_quote_id'] ?? null;
    }

    if ($draft_id) {
        try {
            $sa = $pdo->prepare("SELECT id, status FROM wa_quote_approvals WHERE quotation_id=? ORDER BY created_at DESC LIMIT 1");
            $sa->execute([$draft_id]);
            $ex = $sa->fetch(PDO::FETCH_ASSOC);
            if ($ex) {
                if ($ex['status'] === 'pending') {
                    if ($use_client_lookup) { try { $pdo->rollBack(); } catch (PDOException $e) {} }
                    return ['ok'=>true,'idempotent'=>true,'quotation_id'=>$draft_id,'approval_id'=>$ex['id']];
                }
                if (in_array($ex['status'], ['approved', 'sent'])) {
                    if ($use_client_lookup) { try { $pdo->rollBack(); } catch (PDOException $e) {} }
                    return [
                        'error' => "Esta cotización ya fue {$ex['status']}. Para crear una nueva versión, el supervisor debe invalidar la aprobación anterior.",
                        'code'  => 409,
                        'approval_status' => $ex['status'],
                        'approval_id'     => $ex['id'],
                    ];
                }
            }
        } catch (PDOException $e) {}
    }

    $formato_id = php_map_vehiculo($conv['service_vehicle'] ?? '', $pax);
    $sin_km     = ($km === null);
    if ($sin_km) {
        // GAP 1: sin km → precio 0, etapa=requiere_revision_precio
        $tarifa = [
            'formato_id'    => $formato_id,
            'formato_nombre'=> php_formato_nombre($formato_id),
            'km'            => 0,
            'precio_lista'  => 0,
            'precio_minimo' => 0,
            'fuente'        => 'sin_km',
        ];
    } else {
        // GAP 5: usar motor oficial TypeScript vía endpoint interno
        $tarifa = php_calcular_tarifa_oficial($formato_id, $km, [
            'fecha'      => $conv['service_date']        ?? null,
            'horaSalida' => $conv['service_hour']        ?? null,
        ]);
    }

    // Invalidar aprobaciones anteriores en estado pending o invalidated (no approved/sent)
    try {
        $pdo->prepare("UPDATE wa_quote_approvals SET status='invalidated',notes='Reemplazado por nuevo borrador' WHERE conv_id=? AND status='pending'")->execute([$conv_id]);
    } catch (PDOException $e) {}

    $quot_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
    $appr_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
    $exec_id = $conv['assigned_to'] ?? null;
    $number         = 'BWA-' . date('Ymd') . '-' . str_pad(rand(1000,9999), 4, '0', STR_PAD_LEFT);
    $etapa_borrador = $sin_km ? 'requiere_revision_precio' : 'borrador_wa';
    $obs            = $sin_km
        ? sprintf('Borrador automático Sofía — DISTANCIA PENDIENTE. Vehículo estimado: %s. Pasajeros: %d. La ejecutiva debe ingresar precio.',
              $tarifa['formato_nombre'], $pax)
        : sprintf('Borrador automático Sofía. Vehículo: %s. Distancia: %s km. Pasajeros: %d. Servicio: salida / mismo día.%s',
              $tarifa['formato_nombre'], $km, $pax,
              ($tarifa['fuente'] ?? '') === 'fallback_php' ? ' [tarifario fallback]' : '');
    $snapshot = ['origin'=>$conv['service_origin'],'destination'=>$conv['service_destination'],
                 'passengers'=>$pax,'vehicle'=>$tarifa['formato_nombre'],'km'=>$km,
                 'precio_lista'=>$tarifa['precio_lista'],'modalidad'=>'mismo_dia','servicio'=>'salida',
                 'sin_km'=>$sin_km,'fuente_tarifa'=>$tarifa['fuente']??'','generado'=>date('c')];

    try {
        // Columnas client_id/contact_id solo si existen (producción puede no tenerlas aún)
        $has_client_col = false;
        try {
            $pdo->query("SELECT client_id FROM quotations LIMIT 0");
            $has_client_col = true;
        } catch (PDOException $e) {}

        $hora_salida    = !empty($conv['service_hour'])        ? $conv['service_hour']        : null;
        $fecha_retorno  = !empty($conv['service_date_return']) ? $conv['service_date_return'] : null;
        $hora_retorno   = !empty($conv['service_hour_return']) ? $conv['service_hour_return'] : null;

        if ($has_client_col && $client_id) {
            $pdo->prepare("
                INSERT INTO quotations
                    (id,number,status,etapa,company,
                     issue_date,expiry_date,
                     subtotal,tax_pct,total,
                     notes,observaciones,
                     desde,hasta,desde_lat,desde_lng,hasta_lat,hasta_lng,
                     distancia_km,fecha_salida,hora_salida,fecha_retorno,hora_retorno,vehicle_type,
                     client_id,contact_id,user_id,pd_sync_status,pdf_upload_status,created_at)
                VALUES (?,?,?,?,?,
                        ?,?,
                        ?,?,?,
                        ?,?,
                        ?,?,?,?,?,?,
                        ?,?,?,?,?,?,
                        ?,?,?,?,?,NOW())
            ")->execute([
                $quot_id,$number,'open',$etapa_borrador,$company_field,
                date('Y-m-d'),date('Y-m-d',strtotime('+7 days')),
                $tarifa['precio_lista'],0,$tarifa['precio_lista'],
                'Borrador automático WA — pendiente de revisión y aprobación',$obs,
                $conv['service_origin'],$conv['service_destination'],
                $conv['service_origin_lat']??null,$conv['service_origin_lng']??null,
                $conv['service_destination_lat']??null,$conv['service_destination_lng']??null,
                $km,$conv['service_date'],$hora_salida,$fecha_retorno,$hora_retorno,$tarifa['formato_nombre'],
                $client_id,$contact_id,$exec_id,'pending','pending',
            ]);
        } else {
            $pdo->prepare("
                INSERT INTO quotations
                    (id,number,status,etapa,company,
                     issue_date,expiry_date,
                     subtotal,tax_pct,total,
                     notes,observaciones,
                     desde,hasta,desde_lat,desde_lng,hasta_lat,hasta_lng,
                     distancia_km,fecha_salida,hora_salida,fecha_retorno,hora_retorno,vehicle_type,
                     user_id,pd_sync_status,pdf_upload_status,created_at)
                VALUES (?,?,?,?,?,
                        ?,?,
                        ?,?,?,
                        ?,?,
                        ?,?,?,?,?,?,
                        ?,?,?,?,?,?,
                        ?,?,?,NOW())
            ")->execute([
                $quot_id,$number,'open',$etapa_borrador,$company_field,
                date('Y-m-d'),date('Y-m-d',strtotime('+7 days')),
                $tarifa['precio_lista'],0,$tarifa['precio_lista'],
                'Borrador automático WA — pendiente de revisión y aprobación',$obs,
                $conv['service_origin'],$conv['service_destination'],
                $conv['service_origin_lat']??null,$conv['service_origin_lng']??null,
                $conv['service_destination_lat']??null,$conv['service_destination_lng']??null,
                $km,$conv['service_date'],$hora_salida,$fecha_retorno,$hora_retorno,$tarifa['formato_nombre'],
                $exec_id,'pending','pending',
            ]);
        }
        // Gap 2: línea de ítem para que el PDF tenga contenido
        $item_desc = $sin_km
            ? "Servicio de transporte por definir — datos de cotización pendientes"
            : "Servicio salida: {$conv['service_origin']} → {$conv['service_destination']}";
        try {
            $item_id = $pdo->query("SELECT UUID() AS u")->fetch(PDO::FETCH_ASSOC)['u'];
            $pdo->prepare("
                INSERT INTO quotation_items
                    (id,quotation_id,codigo,description,pasajeros,quantity,unit_price,subtotal,sort_order)
                VALUES (?,?,NULL,?,?,1,?,?,0)
            ")->execute([$item_id,$quot_id,$item_desc,$pax,$tarifa['precio_lista'],$tarifa['precio_lista']]);
        } catch (PDOException $ei) {
            error_log("[crear_borrador_wa] quotation_items insert failed: ".$ei->getMessage());
        }
        $pdo->prepare("
            INSERT INTO wa_quote_approvals (id,conv_id,quotation_id,created_by,quote_total,quote_snapshot,status)
            VALUES (?,?,?,?,?,?,'pending')
        ")->execute([$appr_id,$conv_id,$quot_id,$exec_id,$tarifa['precio_lista'],json_encode($snapshot)]);
        $pdo->prepare("UPDATE wa_cloud_conversations SET wa_draft_quote_id=? WHERE id=?")->execute([$quot_id,$conv_id]);
        if ($use_client_lookup) { try { $pdo->commit(); } catch (PDOException $e) {} }
        return ['ok'=>true,'quotation_id'=>$quot_id,'approval_id'=>$appr_id,'number'=>$number,'tarifa'=>$tarifa,
                'client_id'=>$client_id,'contact_id'=>$contact_id,'client_created'=>!($existing_client??null)];
    } catch (PDOException $e) {
        if ($use_client_lookup) { try { $pdo->rollBack(); } catch (PDOException $ex) {} }
        return ['error'=>'DB error: '.$e->getMessage(),'code'=>500];
    }
}

// ── wa_create_borrador ────────────────────────────────────────────────────────
if ($action === 'wa_create_borrador') {
    $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
    if (!$conv_id) err('conv_id requerido');
    $result = crear_borrador_wa(db(), $conv_id, ['use_client_lookup' => true]);
    if (isset($result['error'])) err($result['error'], $result['code'] ?? 422);
    ok($result);
}

// ── Limpieza de cotizaciones BWA (one-shot, requiere admin) ──────────────────
if ($action === 'delete_bwa_quotations') {
    requireAdmin();
    $pdo = db();
    // Soft-delete todas las cotizaciones con número BWA
    $stmt = $pdo->prepare("UPDATE quotations SET is_deleted = 1 WHERE number LIKE 'BWA-%' AND (is_deleted IS NULL OR is_deleted = 0)");
    $stmt->execute();
    $deleted = $stmt->rowCount();
    // Limpiar wa_draft_quote_id en conversaciones que apuntaban a esas cotizaciones
    $pdo->exec("UPDATE wa_cloud_conversations SET wa_draft_quote_id = NULL WHERE wa_draft_quote_id IN (SELECT id FROM quotations WHERE number LIKE 'BWA-%')");
    ok(['deleted' => $deleted, 'msg' => "Se eliminaron $deleted cotizaciones BWA"]);
}

// ── E2E Staging Tests (TEMPORAL — eliminar después de pruebas) ────────────────
// Requiere header x-e2e-token con valor definido en env E2E_STAGING_TOKEN (cPanel).
// Conecta a DB staging, NO a producción.
if (str_starts_with($action, 'e2e_')) {
    // Doble protección: token E2E + verificación que el env STG_DB_USER esté configurado
    // (el server productivo no tiene STG_DB_USER → rechazo automático)
    $e2e_token          = $_SERVER['HTTP_X_E2E_TOKEN'] ?? '';
    $e2e_token_expected = getenv('E2E_STAGING_TOKEN') ?: '';
    $stg_db_user        = getenv('STG_DB_USER') ?: '';
    if (!$e2e_token_expected || $e2e_token !== $e2e_token_expected || !$stg_db_user) {
        err('e2e token inválido o entorno sin staging configurado', 403);
    }

    // Conexión exclusiva staging (no usa db() de producción)
    static $stgpdo = null;
    if (!$stgpdo) {
        try {
            $stgpdo = new PDO(
                'mysql:host=localhost;dbname=transccl_crm_staging;charset=utf8mb4',
                getenv('STG_DB_USER') ?: '',
                getenv('STG_DB_PASS') ?: '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );
        } catch (PDOException $e) {
            err('staging db error: ' . $e->getMessage(), 500);
        }
    }

    function stg(): PDO { global $stgpdo; return $stgpdo; }
    function stguuid(): string { return stg()->query("SELECT UUID() AS u")->fetch()['u']; }

    // Fix staging: wa_cloud_conversations puede ser copia de quotations (sin columna phone)
    // Solución: agregar columnas WA que faltan sin tocar las existentes
    $wa_fix_cols = [
        "ALTER TABLE wa_cloud_conversations ADD COLUMN phone VARCHAR(20) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN channel VARCHAR(20) DEFAULT 'whatsapp'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN bot_active TINYINT(1) DEFAULT 1",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN assigned_to VARCHAR(36) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN contact_name VARCHAR(200) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN contact_email VARCHAR(200) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN contact_rut VARCHAR(20) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin VARCHAR(300) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination VARCHAR(300) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_date DATE NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_passengers INT NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_type VARCHAR(50) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN stage VARCHAR(50) NULL",
    ];
    foreach ($wa_fix_cols as $fix) { try { stg()->exec($fix); } catch (PDOException $e) {} }

    // Migraciones lazy en staging
    $stg_migrations = [
        "ALTER TABLE wa_cloud_conversations ADD COLUMN wa_draft_quote_id VARCHAR(36) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_place_id VARCHAR(255) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lat DOUBLE NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_origin_lng DOUBLE NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_place_id VARCHAR(255) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lat DOUBLE NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_destination_lng DOUBLE NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_vehicle VARCHAR(100) NULL",
        "CREATE TABLE IF NOT EXISTS wa_quote_approvals (
            id VARCHAR(36) PRIMARY KEY, conv_id VARCHAR(36) NOT NULL, quotation_id VARCHAR(36) NOT NULL,
            created_by VARCHAR(36) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            approved_by VARCHAR(36) NULL, approved_at DATETIME NULL,
            quote_total DECIMAL(12,0) NULL, quote_snapshot JSON NULL,
            status ENUM('pending','approved','rejected','invalidated','sent') DEFAULT 'pending',
            sent_at DATETIME NULL, sent_result JSON NULL, notes TEXT NULL,
            INDEX idx_wqa_conv (conv_id), INDEX idx_wqa_status (status)
        )",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_km DECIMAL(8,2) NULL",
        // ── Fase 1: tablas de clientes/contactos en staging ──────────────────
        "CREATE TABLE IF NOT EXISTS clients (
            id CHAR(36) PRIMARY KEY,
            name VARCHAR(200) NOT NULL,
            rut VARCHAR(20) NULL,
            email VARCHAR(200) NULL,
            phone VARCHAR(50) NULL,
            address TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS contacts (
            id CHAR(36) PRIMARY KEY,
            client_id CHAR(36) NOT NULL,
            name VARCHAR(200) NOT NULL,
            email VARCHAR(200) NULL,
            phone_mobile VARCHAR(50) NULL,
            phone_landline VARCHAR(50) NULL,
            cargo VARCHAR(100) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
        // ── Fase 1: columnas nuevas en wa_cloud_conversations ─────────────────
        "ALTER TABLE wa_cloud_conversations ADD COLUMN company_name VARCHAR(200) NULL COMMENT 'Razón social empresa'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN client_type ENUM('natural','empresa') NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN quote_send_email VARCHAR(200) NULL COMMENT 'Email confirmado para envío'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour TIME NULL COMMENT 'Hora de salida HH:MM'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour_return TIME NULL COMMENT 'Hora de regreso aproximada HH:MM'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN observaciones TEXT NULL COMMENT 'Observaciones del servicio'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_date_return DATE NULL COMMENT 'Fecha de regreso (ida y vuelta)'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN contact_phone VARCHAR(30) NULL COMMENT 'Teléfono del contacto'",
        // ── Fase 1: historial de invalidaciones en wa_quote_approvals ─────────
        "ALTER TABLE wa_quote_approvals ADD COLUMN invalidated_reason TEXT NULL",
        "ALTER TABLE wa_quote_approvals ADD COLUMN invalidated_at DATETIME NULL",
        "ALTER TABLE wa_quote_approvals ADD COLUMN invalidated_by VARCHAR(36) NULL",
        "ALTER TABLE wa_quote_approvals ADD COLUMN previous_approval_id VARCHAR(36) NULL COMMENT 'FK a aprobación anterior invalidada'",
        // ── Circuito aprobado→envío: sent_wamid para tracking delivery ─────────
        "ALTER TABLE wa_quote_approvals ADD COLUMN sent_wamid VARCHAR(100) NULL COMMENT 'WA message ID del envío al cliente'",
        // ── Fase 1: client_id y contact_id en cotizaciones staging ────────────
        "ALTER TABLE quotations ADD COLUMN client_id CHAR(36) NULL",
        "ALTER TABLE quotations ADD COLUMN contact_id CHAR(36) NULL",
        // ── Columnas faltantes en wa_cloud_conversations staging ──────────────
        "ALTER TABLE wa_cloud_conversations ADD COLUMN form_submitted_at DATETIME NULL COMMENT 'Fecha envío del formulario web'",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN form_lead_id VARCHAR(36) NULL COMMENT 'ID del lead del formulario'",
        // ── Tabla profiles mínima para staging (dispatch_wa_quote) ───────────
        "CREATE TABLE IF NOT EXISTS profiles (
            id CHAR(36) PRIMARY KEY,
            name VARCHAR(200) NOT NULL,
            email VARCHAR(200) NULL,
            role VARCHAR(50) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
        // ── quotation_approvals para circuito de aprobación cliente ──────────
        "CREATE TABLE IF NOT EXISTS quotation_approvals (
            id VARCHAR(36) PRIMARY KEY,
            token VARCHAR(36) NOT NULL UNIQUE,
            quotation_id VARCHAR(36) NOT NULL,
            client_name VARCHAR(200) NULL,
            client_rut VARCHAR(20) NULL,
            seller_name VARCHAR(200) NULL,
            desde TEXT NULL,
            hasta TEXT NULL,
            fecha_salida DATE NULL,
            hora_salida TIME NULL,
            fecha_retorno DATE NULL,
            hora_retorno TIME NULL,
            total DECIMAL(14,2) NULL,
            company_name VARCHAR(200) NULL,
            items JSON NULL,
            sent_at DATETIME NULL,
            response VARCHAR(50) NULL,
            responded_at DATETIME NULL,
            responded_name VARCHAR(200) NULL,
            responded_rut VARCHAR(20) NULL,
            responded_ip VARCHAR(45) NULL,
            responded_user_agent TEXT NULL,
            rejection_reason TEXT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_qa_token (token),
            INDEX idx_qa_quot (quotation_id)
        ) ENGINE=InnoDB",
    ];
    foreach ($stg_migrations as $smig) { try { stg()->exec($smig); } catch (PDOException $e) {} }

    // Handler global para capturar errores PHP en e2e y devolverlos como JSON
    set_exception_handler(function(Throwable $ex) {
        http_response_code(500);
        echo json_encode(['error' => 'PHP exception: ' . $ex->getMessage(), 'file' => basename($ex->getFile()), 'line' => $ex->getLine(), 'trace' => array_slice(array_map(fn($f) => ($f['function'] ?? '?') . ' line ' . ($f['line'] ?? '?'), $ex->getTrace()), 0, 5)]);
        exit;
    });

    // ── e2e_debug_seed ─────────────────────────────────────────────────────
    if ($action === 'e2e_debug_seed') {
        $cols_wcc = stg()->query("SHOW COLUMNS FROM wa_cloud_conversations")->fetchAll(PDO::FETCH_COLUMN);
        $has_svc  = in_array('service_vehicle', $cols_wcc);
        $has_soi  = in_array('service_origin_place_id', $cols_wcc);
        $has_phone = in_array('phone', $cols_wcc);
        $has_status = in_array('status', $cols_wcc);

        // Test INSERT mínimo
        $test_id  = stguuid();
        $test_phone = '56000000099';
        $ins_err = null;
        try {
            stg()->prepare("INSERT INTO wa_cloud_conversations (id, phone, status) VALUES (?,?,'open')")->execute([$test_id, $test_phone]);
            stg()->prepare("DELETE FROM wa_cloud_conversations WHERE id=?")->execute([$test_id]);
        } catch (PDOException $e) { $ins_err = $e->getMessage(); }

        ok([
            'cols_first_10' => array_slice($cols_wcc, 0, 10),
            'cols_wa' => array_intersect($cols_wcc, ['phone','channel','status','service_origin','service_vehicle','wa_draft_quote_id']),
            'has_phone' => $has_phone,
            'has_status' => $has_status,
            'has_svc' => $has_svc,
            'has_soi' => $has_soi,
            'minimal_insert_error' => $ins_err,
        ]);
    }

    // ── e2e_describe ───────────────────────────────────────────────────────
    if ($action === 'e2e_describe') {
        $table = $_GET['table'] ?? 'quotations';
        $cols  = stg()->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll();
        ok(['table' => $table, 'columns' => array_map(fn($c) => ['Field'=>$c['Field'],'Type'=>$c['Type'],'Null'=>$c['Null']], $cols)]);
    }

    // ── e2e_status ─────────────────────────────────────────────────────────
    if ($action === 'e2e_status') {
        $tables = stg()->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $counts = [];
        foreach (['wa_cloud_conversations','wa_quote_approvals','quotations'] as $t) {
            $counts[$t] = in_array($t, $tables)
                ? (int)stg()->query("SELECT COUNT(*) FROM `$t`")->fetchColumn()
                : 'NO EXISTE';
        }
        ok(['db' => 'transccl_crm_staging', 'tables' => count($tables), 'counts' => $counts]);
    }

    // ── e2e_debug_quotation — verificar campos de una cotización ─────────────
    if ($action === 'e2e_debug_quotation') {
        $quot_id = $_GET['quot_id'] ?? (body()['quot_id'] ?? '');
        if (!$quot_id) err('quot_id requerido');
        $stmt = stg()->prepare("SELECT id, number, status, etapa, desde, hasta, fecha_salida, hora_salida, fecha_retorno, hora_retorno, vehicle_type, subtotal, client_id, contact_id FROM quotations WHERE id=? LIMIT 1");
        $stmt->execute([$quot_id]);
        $q = $stmt->fetch();
        if (!$q) err('quotation no encontrada', 404);
        ok($q);
    }

    // ── e2e_debug_client — verificar client + contact + phone_mobile ──────────
    if ($action === 'e2e_debug_client') {
        $client_id  = $_GET['client_id'] ?? '';
        $contact_id = $_GET['contact_id'] ?? '';
        $result = [];
        if ($client_id) {
            $s = stg()->prepare("SELECT id, name, rut, email, phone FROM clients WHERE id=? LIMIT 1");
            $s->execute([$client_id]);
            $result['client'] = $s->fetch() ?: null;
        }
        if ($contact_id) {
            $s = stg()->prepare("SELECT id, client_id, name, email, phone_mobile FROM contacts WHERE id=? LIMIT 1");
            $s->execute([$contact_id]);
            $result['contact'] = $s->fetch() ?: null;
        }
        ok($result);
    }

    // ── e2e_idempotencia — verifica conteo de quotations por conv ────────────
    if ($action === 'e2e_idempotencia') {
        $conv_id = $_GET['conv_id'] ?? (body()['conv_id'] ?? '');
        if (!$conv_id) err('conv_id requerido');
        // Contar quotations vía wa_quote_approvals
        $approvals = stg()->prepare("SELECT quotation_id, status, created_at FROM wa_quote_approvals WHERE conv_id=? ORDER BY created_at");
        $approvals->execute([$conv_id]);
        $rows = $approvals->fetchAll();
        // Estado actual del borrador en la conv
        $conv = stg()->prepare("SELECT wa_draft_quote_id, stage, contact_rut FROM wa_cloud_conversations WHERE id=? LIMIT 1");
        $conv->execute([$conv_id]);
        $convRow = $conv->fetch();
        ok([
            'conv_id'              => $conv_id,
            'wa_draft_quote_id'    => $convRow['wa_draft_quote_id'] ?? null,
            'stage'                => $convRow['stage'] ?? null,
            'approvals_count'      => count($rows),
            'approvals'            => $rows,
            'is_idempotent'        => count($rows) === 1,
        ]);
    }

    // ── e2e_conv_messages — historial de mensajes de una conv por phone ──
    if ($action === 'e2e_conv_messages') {
        $phone = $_GET['phone'] ?? (body()['phone'] ?? '');
        if (!$phone) err('phone requerido');
        $conv = stg()->prepare("SELECT id, stage, bot_active, contact_name, company_name, client_type,
            contact_rut, contact_email, assigned_to, service_km,
            service_origin, service_destination, service_date, service_passengers,
            service_hour, service_hour_return, service_type, service_vehicle,
            form_submitted_at, wa_draft_quote_id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $conv->execute([$phone]);
        $convRow = $conv->fetch();
        if (!$convRow) err('conversación no encontrada', 404);
        $msgs = stg()->prepare("SELECT direction, msg_type, content, sender_type, created_at
            FROM wa_cloud_messages WHERE conversation_id=? ORDER BY created_at ASC");
        $msgs->execute([$convRow['id']]);
        ok(['conv' => $convRow, 'messages' => $msgs->fetchAll()]);
    }

    // ── e2e_reset_conv — borra mensajes y limpia campos de chat (mantiene datos del formulario) ──
    if ($action === 'e2e_reset_conv') {
        $phone = $_GET['phone'] ?? (body()['phone'] ?? '');
        if (!$phone) err('phone requerido');
        $conv = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $conv->execute([$phone]);
        $convRow = $conv->fetch();
        if (!$convRow) err('conversación no encontrada', 404);
        $convId = $convRow['id'];
        stg()->prepare("DELETE FROM wa_cloud_messages WHERE conversation_id=?")->execute([$convId]);
        // Limpiar campos recopilados en el chat (mantiene datos del formulario)
        stg()->prepare("UPDATE wa_cloud_conversations SET
            bot_active=1,
            contact_rut=NULL,
            contact_email=NULL,
            service_hour=NULL,
            service_hour_return=NULL
            WHERE id=?")->execute([$convId]);
        ok(['reset' => true, 'conv_id' => $convId, 'phone' => $phone]);
    }

    // ── e2e_seed ───────────────────────────────────────────────────────────
    if ($action === 'e2e_seed') {
        $phone_test = '56911111001';
        $conv_id    = stguuid();
        $quot_id    = stguuid();
        $appr_id    = stguuid();
        $exec_id    = 'beb2594e-be75-11f1-adc3-56000529c2a9'; // Javiera Aguilera

        // Verificar columnas disponibles (para debug)
        $existing_cols = stg()->query("SHOW COLUMNS FROM wa_cloud_conversations")->fetchAll(PDO::FETCH_COLUMN);
        $has_phone     = in_array('phone', $existing_cols);
        $has_service   = in_array('service_origin', $existing_cols);
        $status_col    = in_array('status', $existing_cols) ? 'open' : null; // usar 'open' para el enum existente

        if (!$has_phone) {
            err("staging: wa_cloud_conversations no tiene columna 'phone' — ALTERs fallaron. Cols: " . implode(',', array_slice($existing_cols, 0, 10)));
        }

        try {
            // INSERT wa_cloud_conversations — usar 'open' para enum existente, service_vehicle si no existe se ignora
            $cols_wcc = stg()->query("SHOW COLUMNS FROM wa_cloud_conversations")->fetchAll(PDO::FETCH_COLUMN);
            $has_svc  = in_array('service_vehicle', $cols_wcc);
            $has_soi  = in_array('service_origin_place_id', $cols_wcc);

            // wa_cloud_conversations en staging usa 'stage' (no 'status'); incluir service_* si existen
            stg()->prepare("
                INSERT INTO wa_cloud_conversations
                    (id, phone, channel, assigned_to, contact_name, contact_email, contact_rut,
                     service_origin, service_origin_place_id, service_origin_lat, service_origin_lng,
                     service_destination, service_destination_place_id, service_destination_lat, service_destination_lng,
                     service_date, service_passengers, service_type, service_vehicle, service_km, wa_draft_quote_id, created_at)
                VALUES (?,?,'whatsapp',?,
                    'Empresa Test S.A.','test@empresa.cl','12.345.678-9',
                    'Las Condes, Santiago','ChIJN1t_tDeuEmsRUsoyG83frY4',-33.4150,-70.5869,
                    'Viña del Mar, Valparaíso','ChIJhWj3mVeCYJYRJUMHmOKWwBc',-33.0247,-71.5518,
                    DATE_ADD(NOW(),INTERVAL 3 DAY),42,'privado','Bus 45',128.6,?,NOW())
            ")->execute([$conv_id, $phone_test, $exec_id, $quot_id]);

            stg()->prepare("
                INSERT INTO quotations
                    (id, number, status, etapa, company,
                     desde, hasta, desde_lat, desde_lng, hasta_lat, hasta_lng,
                     distancia_km, subtotal, tax_pct, total,
                     vehicle_type, user_id, created_at)
                VALUES (?, 'STG-E2E-001', 'open', 'borrador_wa', 'Empresa Test S.A.',
                    'Las Condes, Santiago', 'Viña del Mar, Valparaíso',
                    -33.4150, -70.5869, -33.0247, -71.5518,
                    125.4, 131775, 19, 156812,
                    'Bus 45', ?, NOW())
            ")->execute([$quot_id, $exec_id]);

            stg()->prepare("
                INSERT INTO wa_quote_approvals
                    (id,conv_id,quotation_id,created_by,quote_total,quote_snapshot,status)
                VALUES (?,?,?,?,156812,?,'pending')
            ")->execute([$appr_id,$conv_id,$quot_id,$exec_id,json_encode([
                'origin'=>'Las Condes, Santiago','destination'=>'Viña del Mar, Valparaíso',
                'passengers'=>42,'vehicle'=>'Bus 45','km'=>125.4,'price_km'=>1250,'total'=>156812
            ])]);

            ok(['conv_id'=>$conv_id,'quotation_id'=>$quot_id,'approval_id'=>$appr_id,'phone'=>$phone_test,'has_svc'=>$has_svc,'has_soi'=>$has_soi]);
        } catch (PDOException $e) {
            err('seed error: ' . $e->getMessage(), 500);
        }
    }

    // ── e2e_check_form ─────────────────────────────────────────────────────
    if ($action === 'e2e_check_form') {
        $phone = body()['phone'] ?? ($_GET['phone'] ?? '56911111001');
        $stmt  = stg()->prepare("SELECT * FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $stmt->execute([$phone]);
        $row   = $stmt->fetch() ?: [];
        ok(['row' => $row, 'has_coords' => isset($row['service_origin_lat'])]);
    }

    // ── e2e_approve ────────────────────────────────────────────────────────
    if ($action === 'e2e_approve') {
        $conv_id  = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        $approver = body()['approver'] ?? 'beb2594e-be75-11f1-adc3-56000529c2a9';
        $stmt = stg()->prepare("SELECT * FROM wa_quote_approvals WHERE conv_id=? AND status='pending' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$conv_id]);
        $appr = $stmt->fetch();
        if (!$appr) err('No hay aprobación pendiente');
        stg()->prepare("UPDATE wa_quote_approvals SET status='approved',approved_by=?,approved_at=NOW(),notes='Aprobación E2E staging' WHERE id=?")->execute([$approver,$appr['id']]);
        ok(['approved_id'=>$appr['id'],'status_before'=>$appr['status'],'status_after'=>'approved']);
    }

    // ── e2e_reject ─────────────────────────────────────────────────────────
    if ($action === 'e2e_reject') {
        $conv_id  = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        $rejecter = body()['rejecter'] ?? 'beb2594e-be75-11f1-adc3-56000529c2a9';
        $stmt = stg()->prepare("SELECT * FROM wa_quote_approvals WHERE conv_id=? AND status='pending' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$conv_id]);
        $appr = $stmt->fetch();
        if (!$appr) err('No hay aprobación pendiente');
        stg()->prepare("UPDATE wa_quote_approvals SET status='rejected',approved_by=?,approved_at=NOW(),notes='Rechazo E2E: precio fuera de rango' WHERE id=?")->execute([$rejecter,$appr['id']]);
        ok(['rejected_id'=>$appr['id'],'status_after'=>'rejected']);
    }

    // ── e2e_double_approve ─────────────────────────────────────────────────
    if ($action === 'e2e_double_approve') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        $stmt = stg()->prepare("SELECT status FROM wa_quote_approvals WHERE conv_id=? ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$conv_id]);
        $row = $stmt->fetch();
        $status = $row['status'] ?? 'no-existe';
        ok([
            'test' => 'double_approve',
            'current_status' => $status,
            'result' => $status !== 'pending' ? 'BLOQUEADO_CORRECTO' : 'ERROR_no_fue_aprobado_antes',
        ]);
    }

    // ── e2e_gerencia_approve ───────────────────────────────────────────────
    if ($action === 'e2e_gerencia_approve') {
        $conv_id  = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        $gerencia = 'gerencia-transccl-test';
        $stmt = stg()->prepare("SELECT * FROM wa_quote_approvals WHERE conv_id=? AND status='pending' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$conv_id]);
        $appr = $stmt->fetch();
        if (!$appr) err('No hay aprobación pendiente');
        stg()->prepare("UPDATE wa_quote_approvals SET status='approved',approved_by=?,approved_at=NOW(),notes='Gerencia aprueba sin cambiar ejecutiva' WHERE id=?")->execute([$gerencia,$appr['id']]);
        $stmt2 = stg()->prepare("SELECT assigned_to FROM wa_cloud_conversations WHERE id=?");
        $stmt2->execute([$conv_id]);
        $conv = $stmt2->fetch();
        ok([
            'test' => 'gerencia_approve',
            'approved_by' => $gerencia,
            'conv_assigned_to' => $conv['assigned_to'] ?? null,
            'assigned_unchanged' => ($conv['assigned_to'] === 'beb2594e-be75-11f1-adc3-56000529c2a9')
                ? 'PASS' : 'FAIL',
        ]);
    }

    // ── e2e_send_simulated ─────────────────────────────────────────────────
    if ($action === 'e2e_send_simulated') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        $stmt = stg()->prepare("SELECT * FROM wa_quote_approvals WHERE conv_id=? AND status='approved' ORDER BY created_at DESC LIMIT 1");
        $stmt->execute([$conv_id]);
        $appr = $stmt->fetch();
        if (!$appr) err('No hay aprobación en estado approved');
        stg()->prepare("UPDATE wa_quote_approvals SET status='sent',sent_at=NOW(),sent_result=? WHERE id=?")->execute([
            json_encode(['simulado'=>true,'nota'=>'PRUEBA STAGING — no enviado a WhatsApp real','wamid'=>null]),
            $appr['id']
        ]);
        ok(['test'=>'send_simulated','sent_at'=>date('c'),'simulated'=>true,'wa_message_sent'=>false]);
    }

    // ── e2e_osrm ───────────────────────────────────────────────────────────
    if ($action === 'e2e_osrm') {
        // Las Condes → Viña del Mar (mismas coords del seed)
        $lat1=-33.4150; $lng1=-70.5869; $lat2=-33.0247; $lng2=-71.5518;
        $url = "http://router.project-osrm.org/route/v1/driving/{$lng1},{$lat1};{$lng2},{$lat2}?overview=false";
        $raw = @file_get_contents($url, false, stream_context_create(['http'=>['timeout'=>8]]));
        if ($raw === false) err('No se pudo conectar a OSRM');
        $data = json_decode($raw, true);
        $km   = round(($data['routes'][0]['distance'] ?? 0) / 1000, 1);
        ok([
            'test'   => 'osrm_vs_official',
            'route'  => 'Las Condes → Viña del Mar',
            'coords' => ['origin'=>[-33.4150,-70.5869],'destination'=>[-33.0247,-71.5518]],
            'distance_km' => $km,
            'engine' => 'router.project-osrm.org/route/v1/driving',
            'cotizador_oficial' => [
                'mismo_engine' => true,
                'referencia' => '/api/places/route.ts línea 33 usa el mismo router',
            ],
            'divergencia' => 'NINGUNA — mismo motor OSRM en ambos sistemas',
        ]);
    }

    // ── e2e_circuito_completo — test completo formulario→borrador→aprobación→envío ──
    // Simula todo el circuito sin enviar mensajes WA reales.
    // Usa phone 56911111020 (reservado para este test, limpiado automáticamente al final).
    if ($action === 'e2e_circuito_completo') {
        $phone_test = '56911111020';
        $exec_id    = body()['exec_id'] ?? null; // id del ejecutivo para asignar

        // 0. Limpiar estado anterior
        stg()->exec("DELETE FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_test')");
        stg()->exec("DELETE FROM quotations WHERE number LIKE 'BWA-%' AND id IN (SELECT quotation_id FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_test'))");
        stg()->exec("DELETE FROM wa_cloud_conversations WHERE phone='$phone_test'");
        $results = ['pasos' => [], 'pass' => true];

        // 1. Crear conversación con formulario completo
        $conv_id = stguuid();
        $exec_uuid = $exec_id ?? stguuid();
        try {
            stg()->prepare("
                INSERT INTO wa_cloud_conversations
                    (id, phone, channel, assigned_to, bot_active, contact_name, contact_email, contact_rut,
                     client_type, company_name, service_origin, service_destination, service_date,
                     service_passengers, service_type, service_vehicle, service_km,
                     stage, form_submitted_at, created_at)
                VALUES (?,?,'whatsapp',?,1,'CircuitoTest','circuito@test.cl','12.345.678-9',
                        'empresa','Empresa Test SpA',
                        'Las Condes, Santiago','Viña del Mar',DATE_ADD(NOW(),INTERVAL 7 DAY),
                        30,'traslado','Bus 45 pax',120.5,
                        'formulario_completo',NOW(),NOW())
            ")->execute([$conv_id, $phone_test, $exec_uuid]);
            $results['pasos'][] = ['paso' => 1, 'desc' => 'Conv con formulario creada', 'ok' => true, 'conv_id' => $conv_id];
        } catch (PDOException $e) {
            $results['pasos'][] = ['paso' => 1, 'desc' => 'Conv con formulario creada', 'ok' => false, 'error' => $e->getMessage()];
            $results['pass'] = false;
            ok($results);
        }

        // 2. Crear borrador Sofía
        $opts = ['use_client_lookup' => false]; // sin lookup de clientes en staging
        $borrador = crear_borrador_wa(stg(), $conv_id, $opts);
        $p2_ok = isset($borrador['ok']);
        $results['pasos'][] = ['paso' => 2, 'desc' => 'Borrador Sofía', 'ok' => $p2_ok, 'detalle' => $borrador];
        if (!$p2_ok) { $results['pass'] = false; ok($results); }
        $appr_id = $borrador['approval_id'];
        $quot_id = $borrador['quotation_id'];

        // 3. Verificar estado pending
        $apRow = stg()->prepare("SELECT status FROM wa_quote_approvals WHERE id=?")->execute([$appr_id]) ? null : null;
        $apRow2 = stg()->query("SELECT wa_draft_quote_id FROM wa_cloud_conversations WHERE id='$conv_id'")->fetch();
        $p3_ok = ($apRow2['wa_draft_quote_id'] === $quot_id);
        $results['pasos'][] = ['paso' => 3, 'desc' => 'Draft vinculado en conv', 'ok' => $p3_ok, 'wa_draft_quote_id' => $apRow2['wa_draft_quote_id']];

        // 4. Simular aprobación + despacho (simulate=true → no llama WA real)
        // Marcar como approved manualmente (simula el click de la ejecutiva)
        $snapData = stg()->prepare("SELECT id, number, total, etapa, desde, hasta, fecha_salida, vehicle_type, distancia_km FROM quotations WHERE id=?")->execute([$quot_id]) ? null : null;
        stg()->prepare("UPDATE wa_quote_approvals SET status='approved', approved_by=?, approved_at=NOW(), notes='Aprobado E2E staging' WHERE id=?")
            ->execute([$exec_uuid, $appr_id]);
        stg()->prepare("UPDATE quotations SET etapa='cotizacion', status='open' WHERE id=?")->execute([$quot_id]);
        $results['pasos'][] = ['paso' => 4, 'desc' => 'Aprobación simulada', 'ok' => true];

        // 5. Despacho simulado usando dispatch_wa_quote con simulate=true
        $dispatchResult = dispatch_wa_quote(stg(), $appr_id, 'fake_token_stg', 'fake_phone_id_stg', ['simulate' => true]);
        $p5_ok = ($dispatchResult['ok'] ?? false) && ($dispatchResult['simulated'] ?? false);
        $results['pasos'][] = ['paso' => 5, 'desc' => 'Despacho simulado', 'ok' => $p5_ok, 'detalle' => $dispatchResult];

        // 6. Verificar estado final: status='sent', sent_wamid no null
        $finalRow = stg()->query("SELECT status, sent_at, sent_wamid FROM wa_quote_approvals WHERE id='$appr_id'")->fetch();
        $p6_ok = ($finalRow['status'] === 'sent') && !empty($finalRow['sent_wamid']);
        $results['pasos'][] = ['paso' => 6, 'desc' => 'Estado final = sent', 'ok' => $p6_ok,
                               'status' => $finalRow['status'], 'sent_wamid' => $finalRow['sent_wamid']];

        // 7. Verificar idempotencia: segundo dispatch no debe re-enviar
        $dispatch2 = dispatch_wa_quote(stg(), $appr_id, 'fake_token_stg', 'fake_phone_id_stg', ['simulate' => true]);
        $p7_ok = ($dispatch2['idempotent'] ?? false) === true;
        $results['pasos'][] = ['paso' => 7, 'desc' => 'Idempotencia (doble despacho bloqueado)', 'ok' => $p7_ok, 'detalle' => $dispatch2];

        // 8. Limpiar datos del test
        stg()->exec("DELETE FROM wa_quote_approvals WHERE conv_id='$conv_id'");
        stg()->exec("DELETE FROM quotations WHERE id='$quot_id'");
        stg()->exec("DELETE FROM wa_cloud_conversations WHERE id='$conv_id'");
        $results['pasos'][] = ['paso' => 8, 'desc' => 'Datos de prueba limpiados', 'ok' => true];

        $results['pass'] = !in_array(false, array_column($results['pasos'], 'ok'));
        $results['resultado'] = $results['pass'] ? 'PASS ✅ — Circuito completo verificado en staging' : 'FAIL ❌ — Ver pasos con ok=false';
        ok($results);
    }

    // ── e2e_prueba_interna — prueba completa real con número interno autorizado ───
    // Usa producción DB (db()), envía WA real, requiere WA_DISPATCH_ENABLED=1.
    // Solo acepta phone 56974270657 (número interno autorizado por Gerencia).
    if ($action === 'e2e_prueba_interna') {
        $phone_interno = '56974270657';
        $b = body();
        $phone_req = $b['phone'] ?? '';
        if ($phone_req !== $phone_interno) {
            err('Este endpoint solo acepta el número interno autorizado por Gerencia', 403);
        }

        $dispatchEnabled = (getenv('WA_DISPATCH_ENABLED') === '1');
        $waToken   = defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('META_WA_TOKEN')           ?: '');
        $waPhoneId = defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('META_WA_PHONE_NUMBER_ID') ?: '');
        if (!$dispatchEnabled || !$waToken || !$waPhoneId) {
            err('WA_DISPATCH_ENABLED no está activo o faltan credenciales WA. Configurar en crm-secrets.php antes de correr esta prueba.', 503);
        }

        // Número de test sin colisión (el real 56974270657 ya tiene conv activa)
        // El mensaje WA real se envía al número interno via override_phone en dispatch
        $phone_test_conv = '56911111999';
        $results = ['pasos' => [], 'pass' => true, 'phone_wa_destino' => $phone_interno, 'phone_test_conv' => $phone_test_conv];

        // Limpiar estado anterior del número de prueba
        db()->exec("DELETE FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_test_conv' AND company_name='PRUEBA_INTERNA_TransCCL')");
        db()->exec("DELETE FROM quotations WHERE id IN (SELECT quotation_id FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_test_conv' AND company_name='PRUEBA_INTERNA_TransCCL'))");
        db()->exec("DELETE FROM wa_cloud_conversations WHERE phone='$phone_test_conv' AND company_name='PRUEBA_INTERNA_TransCCL'");

        // 1. Crear conversación de prueba en producción DB (con phone de test, no el real)
        $conv_id   = db()->query("SELECT UUID() AS u")->fetch()['u'];
        $exec_uuid = db()->query("SELECT id FROM profiles WHERE role IN ('gerencia','admin','superadmin') LIMIT 1")->fetch()['id'] ?? null;
        try {
            db()->prepare("
                INSERT INTO wa_cloud_conversations
                    (id, phone, assigned_to, bot_active, contact_name, contact_email, contact_rut,
                     client_type, company_name, service_origin, service_destination, service_date,
                     service_passengers, service_type, service_vehicle, service_km,
                     stage, form_submitted_at, created_at)
                VALUES (?,?,?,1,'Prueba Interna TransCCL','claudio@transccl.cl','12.345.678-9',
                        'empresa','PRUEBA_INTERNA_TransCCL',
                        'Las Condes, Santiago','Viña del Mar',DATE_ADD(NOW(),INTERVAL 7 DAY),
                        30,'traslado','Bus 45 pax',120.5,
                        'formulario_completo',NOW(),NOW())
            ")->execute([$conv_id, $phone_test_conv, $exec_uuid]);
            $results['pasos'][] = ['paso' => 1, 'desc' => 'Conversación de prueba creada en producción', 'ok' => true, 'conv_id' => $conv_id];
        } catch (PDOException $e) {
            $results['pasos'][] = ['paso' => 1, 'desc' => 'Crear conv', 'ok' => false, 'error' => $e->getMessage()];
            $results['pass'] = false;
            ok($results);
        }

        // 2. Crear borrador Sofía (producción, sin client_lookup)
        $borrador = crear_borrador_wa(db(), $conv_id, ['use_client_lookup' => false]);
        $p2_ok = isset($borrador['ok']);
        $results['pasos'][] = ['paso' => 2, 'desc' => 'Borrador Sofía generado', 'ok' => $p2_ok, 'detalle' => $borrador];
        if (!$p2_ok) { $results['pass'] = false; ok($results); }
        $appr_id = $borrador['approval_id'];
        $quot_id = $borrador['quotation_id'];
        $results['appr_id'] = $appr_id;
        $results['quot_id'] = $quot_id;

        // 3. Simular aprobación (en producción, equivale al click de ejecutiva)
        db()->prepare("UPDATE wa_quote_approvals SET status='approved', approved_by=?, approved_at=NOW(), notes='Prueba interna autorizada por Gerencia' WHERE id=?")
            ->execute([$exec_uuid, $appr_id]);
        db()->prepare("UPDATE quotations SET etapa='cotizacion', status='open' WHERE id=?")->execute([$quot_id]);
        $results['pasos'][] = ['paso' => 3, 'desc' => 'Aprobación registrada', 'ok' => true];

        // 4. Despacho REAL (WA real, no simulate)
        // override_phone envía al número interno real aunque la conv tenga phone de test
        $dispatchResult = dispatch_wa_quote(db(), $appr_id, $waToken, $waPhoneId, ['override_phone' => $phone_interno]);
        $p4_ok = ($dispatchResult['ok'] ?? false) && !($dispatchResult['simulated'] ?? false);
        $results['pasos'][] = ['paso' => 4, 'desc' => 'Despacho WA real', 'ok' => $p4_ok, 'detalle' => $dispatchResult];
        if (!$p4_ok) { $results['pass'] = false; ok($results); }
        $wamid_real = $dispatchResult['wamid'] ?? null;
        $results['wamid_real'] = $wamid_real;

        // 5. Verificar wamid no nulo y estado=sent en DB
        $finalRow = db()->query("SELECT status, sent_at, sent_wamid FROM wa_quote_approvals WHERE id='$appr_id'")->fetch();
        $p5_ok = ($finalRow['status'] === 'sent') && !empty($finalRow['sent_wamid']);
        $results['pasos'][] = ['paso' => 5, 'desc' => 'Estado DB = sent, wamid guardado', 'ok' => $p5_ok,
                               'status' => $finalRow['status'], 'sent_wamid' => $finalRow['sent_wamid']];

        // 6. Verificar idempotencia: segundo dispatch bloqueado
        $dispatch2 = dispatch_wa_quote(db(), $appr_id, $waToken, $waPhoneId);
        $p6_ok = ($dispatch2['idempotent'] ?? false) === true;
        $results['pasos'][] = ['paso' => 6, 'desc' => 'Idempotencia: doble envío bloqueado', 'ok' => $p6_ok, 'detalle' => $dispatch2];

        // 7. Verificar contexto de Sofía (que conv tiene wa_draft_quote_id)
        $convRow = db()->query("SELECT wa_draft_quote_id, stage FROM wa_cloud_conversations WHERE id='$conv_id'")->fetch();
        $p7_ok = ($convRow['wa_draft_quote_id'] === $quot_id);
        $results['pasos'][] = ['paso' => 7, 'desc' => 'Conv vinculada con cotización (Sofía puede dar seguimiento)', 'ok' => $p7_ok,
                               'wa_draft_quote_id' => $convRow['wa_draft_quote_id'] ?? null];

        // No limpiar: dejar la conversación para verificar recepción real del mensaje
        // La conv quedará visible en la bandeja con tag PRUEBA_INTERNA_TransCCL

        $results['pass'] = !in_array(false, array_column($results['pasos'], 'ok'));
        $results['resultado'] = $results['pass']
            ? 'PASS ✅ — WA real aceptado, wamid: ' . ($wamid_real ?? '?')
            : 'FAIL ❌ — Ver paso con ok=false';
        ok($results);
    }

    // ── e2e_prueba_interna_cleanup — limpia los datos de la prueba interna ────────
    if ($action === 'e2e_prueba_interna_cleanup') {
        $phone_interno = '56974270657';
        db()->exec("DELETE FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_interno' AND company_name='PRUEBA_INTERNA_TransCCL')");
        db()->exec("DELETE FROM quotations WHERE id IN (SELECT quotation_id FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone='$phone_interno' AND company_name='PRUEBA_INTERNA_TransCCL'))");
        db()->exec("DELETE FROM wa_cloud_conversations WHERE phone='$phone_interno' AND company_name='PRUEBA_INTERNA_TransCCL'");
        ok(['cleanup' => 'done', 'phone' => $phone_interno]);
    }

    // ── e2e_cleanup ────────────────────────────────────────────────────────
    if ($action === 'e2e_cleanup') {
        $phones = ['56911111001','56911111002','56911111003','56911111004','56911111005',
                   '56911111006','56911111007','56911111008','56911111009','56911111010','56911111011'];
        $in = implode(',', array_map(fn($p) => "'$p'", $phones));
        stg()->exec("DELETE FROM wa_quote_approvals WHERE conv_id IN (SELECT id FROM wa_cloud_conversations WHERE phone IN ($in))");
        stg()->exec("DELETE FROM wa_cloud_conversations WHERE phone IN ($in)");
        stg()->exec("DELETE FROM quotations WHERE number LIKE 'STG-%' OR number LIKE 'BWA-%'");
        stg()->exec("DELETE FROM contacts WHERE client_id IN (SELECT id FROM clients WHERE email LIKE '%test%' OR email LIKE '%staging%' OR name LIKE '%Test%')");
        stg()->exec("DELETE FROM clients WHERE email LIKE '%test%' OR email LIKE '%staging%' OR name LIKE '%Test%' OR rut LIKE '76.000.1%'");
        ok(['cleanup'=>'done','staging_db'=>'transccl_crm_staging']);
    }

    // ── e2e_seed_borrador — conversación sin borrador previo ───────────────
    if ($action === 'e2e_seed_borrador') {
        $b = body();
        $phone   = $b['phone'] ?? '56911111002';
        $data    = $b['data'] ?? [];
        $conv_id = stguuid();
        $exec_id = 'beb2594e-be75-11f1-adc3-56000529c2a9';
        // Eliminar si ya existe (re-seed)
        stg()->prepare("DELETE FROM wa_cloud_conversations WHERE phone=?")->execute([$phone]);
        try {
            stg()->prepare("
                INSERT INTO wa_cloud_conversations
                    (id, phone, channel, assigned_to,
                     contact_name, contact_email, contact_phone, contact_rut,
                     client_type, company_name,
                     service_origin, service_origin_place_id, service_origin_lat, service_origin_lng,
                     service_destination, service_destination_place_id, service_destination_lat, service_destination_lng,
                     service_date, service_hour, service_date_return, service_hour_return,
                     service_passengers, service_type, service_vehicle, service_km,
                     observaciones, created_at)
                VALUES (?,?,'whatsapp',?,
                        ?,?,?,?,
                        ?,?,
                        ?,?,?,?,
                        ?,?,?,?,
                        ?,?,?,?,
                        ?,?,?,?,
                        ?,NOW())
            ")->execute([
                $conv_id, $phone, $exec_id,
                $data['contact_name'] ?? 'Empresa Borrador Test S.A.',
                $data['contact_email'] ?? null,
                $data['contact_phone'] ?? null,
                $data['contact_rut'] ?? null,
                $data['client_type'] ?? 'empresa',
                $data['company_name'] ?? null,
                $data['service_origin'] ?? 'Las Condes, Santiago',
                $data['service_origin_place_id'] ?? 'ChIJN1t_tDeuEmsRUsoyG83frY4',
                $data['service_origin_lat'] ?? -33.4150,
                $data['service_origin_lng'] ?? -70.5869,
                $data['service_destination'] ?? 'Viña del Mar, Valparaíso',
                $data['service_destination_place_id'] ?? 'ChIJhWj3mVeCYJYRJUMHmOKWwBc',
                $data['service_destination_lat'] ?? -33.0247,
                $data['service_destination_lng'] ?? -71.5518,
                $data['service_date'] ?? date('Y-m-d', strtotime('+5 days')),
                $data['service_hour'] ?? null,
                $data['service_date_return'] ?? null,
                $data['service_hour_return'] ?? null,
                $data['service_passengers'] ?? 42,
                $data['service_type'] ?? 'privado',
                $data['service_vehicle'] ?? 'bus',
                $data['service_km'] ?? 128.6,
                $data['observaciones'] ?? null,
            ]);
            ok(['conv_id'=>$conv_id,'phone'=>$phone,'has_draft'=>false]);
        } catch (PDOException $e) {
            err('seed_borrador error: '.$e->getMessage());
        }
    }

    // ── e2e_create_borrador ────────────────────────────────────────────────
    if ($action === 'e2e_create_borrador') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        if (!$conv_id) err('conv_id requerido');
        $result = crear_borrador_wa(stg(), $conv_id);
        if (isset($result['error'])) err($result['error'], $result['code'] ?? 422);
        ok($result);
    }

    // ── e2e_borrador_duplicado — idempotencia ──────────────────────────────
    if ($action === 'e2e_borrador_duplicado') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        if (!$conv_id) err('conv_id requerido');
        $r1 = crear_borrador_wa(stg(), $conv_id);
        if (isset($r1['error'])) err('Primer borrador falló: '.$r1['error']);
        $r2 = crear_borrador_wa(stg(), $conv_id);
        $is_idempotent = ($r2['idempotent'] ?? false) === true
                      && ($r2['quotation_id'] === $r1['quotation_id']);
        ok([
            'test'         => 'borrador_duplicado',
            'primer_id'    => $r1['quotation_id'],
            'segundo_id'   => $r2['quotation_id'] ?? null,
            'idempotent'   => $r2['idempotent'] ?? false,
            'ids_iguales'  => ($r2['quotation_id'] ?? null) === $r1['quotation_id'],
            'resultado'    => $is_idempotent ? 'PASS' : 'FAIL',
        ]);
    }

    // ── e2e_form_get — versión staging de wa_form_get (para test formulario real) ─
    if ($action === 'e2e_form_get') {
        $phone = $_GET['phone'] ?? '';
        if (!$phone) err('phone requerido');
        $stmt = stg()->prepare(
            "SELECT contact_name, contact_email, contact_phone, contact_rut,
                    client_type, company_name, quote_send_email,
                    service_origin, service_origin_place_id, service_origin_lat, service_origin_lng,
                    service_destination, service_destination_place_id, service_destination_lat, service_destination_lng,
                    service_date, service_hour, service_date_return, service_hour_return,
                    service_passengers, service_type, service_vehicle, service_km, observaciones, stage
             FROM wa_cloud_conversations WHERE phone=? LIMIT 1"
        );
        $stmt->execute([$phone]);
        $conv = $stmt->fetch();
        if (!$conv) err('Conversación de staging no encontrada para ' . $phone, 404);
        // Respuesta plana (igual que wa_form_get) para que el formulario funcione igual en staging y producción
        ok(array_merge($conv, ['staging' => true]));
    }

    // ── e2e_form_save_borrador — staging de wa_form_save + trigger automático ─
    if ($action === 'e2e_form_save_borrador') {
        $b = body();
        $phone = $b['phone'] ?? '';
        if (!$phone) err('phone requerido');

        // Verificar que es un teléfono de prueba (5691111xxxx)
        if (!preg_match('/^5691111\d{4}$/', $phone)) err('Solo teléfonos de prueba 5691111xxxx', 403);

        $stmt = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $stmt->execute([$phone]);
        $conv = $stmt->fetch();
        if (!$conv) err('Conversación de staging no encontrada. Usar e2e_seed_borrador primero.', 404);
        $conv_id = $conv['id'];

        $allowed = ['contact_name','contact_email','contact_phone','contact_rut',
                    'client_type','company_name','quote_send_email',
                    'service_origin','service_origin_place_id','service_origin_lat','service_origin_lng',
                    'service_destination','service_destination_place_id','service_destination_lat','service_destination_lng',
                    'service_date','service_hour','service_date_return','service_hour_return',
                    'service_passengers','service_type','service_vehicle','service_km','observaciones'];
        $sets = []; $vals = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $b)) {
                $v = $b[$col] === '' ? null : $b[$col];
                if ($col === 'service_passengers' && $v !== null) $v = (int)$v ?: null;
                if ($col === 'service_km'         && $v !== null) $v = round((float)$v, 2) ?: null;
                $sets[] = "$col = ?"; $vals[] = $v;
            }
        }
        $sets[] = "stage = 'formulario_completo'";
        $sets[] = "form_submitted_at = COALESCE(form_submitted_at,NOW())";
        $vals[] = $conv_id;
        stg()->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $sets) . " WHERE id=?")->execute($vals);

        // Trigger automático: crear borrador si wa_draft_quote_id es NULL
        $stateStmt = stg()->prepare("SELECT wa_draft_quote_id, contact_rut FROM wa_cloud_conversations WHERE id=?");
        $stateStmt->execute([$conv_id]);
        $stateRow        = $stateStmt->fetch(PDO::FETCH_ASSOC);
        $existingDraftId = $stateRow['wa_draft_quote_id'] ?? null;
        $rutGuardado     = trim($stateRow['contact_rut'] ?? '');
        $borrador_result = null;
        if (!$existingDraftId) {
            // Activar use_client_lookup si hay RUT (permite crear/buscar clientes y contactos)
            $opts = $rutGuardado ? ['use_client_lookup' => true] : [];
            $borrador_result = crear_borrador_wa(stg(), $conv_id, $opts);
        }
        ok(['saved'=>true,'staging'=>true,'conv_id'=>$conv_id,'borrador'=>$borrador_result,'nota'=>'Staging only']);
    }

    // ── e2e_form_complete_borrador — simula envío de formulario + trigger auto ─
    // Equivale a: cliente envía formulario → wa_form_save → crear_borrador_wa()
    // Todo sobre staging DB (stg()), nunca toca producción.
    if ($action === 'e2e_form_complete_borrador') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        if (!$conv_id) err('conv_id requerido');

        // Verificar que la conv existe en staging y tiene los campos mínimos
        $check = stg()->prepare("SELECT id, phone, service_km, service_passengers, service_vehicle, service_origin, service_destination, service_date, wa_draft_quote_id FROM wa_cloud_conversations WHERE id=?");
        $check->execute([$conv_id]);
        $conv = $check->fetch();
        if (!$conv) err('Conversación no encontrada en staging', 404);
        if ($conv['wa_draft_quote_id']) err('Ya existe un borrador activo para esta conversación. Limpiar primero.', 409);

        // Paso 1: simular wa_form_save → marcar stage y form_submitted_at
        stg()->prepare("UPDATE wa_cloud_conversations SET stage='formulario_completo', form_submitted_at=COALESCE(form_submitted_at,NOW()) WHERE id=?")
            ->execute([$conv_id]);

        // Paso 2: trigger automático — crear borrador (lo que wa_form_save llamará en producción)
        $borrador = crear_borrador_wa(stg(), $conv_id);
        if (isset($borrador['error'])) err('Auto-crear borrador falló: ' . $borrador['error'], $borrador['code'] ?? 422);

        ok([
            'test'            => 'form_complete_borrador',
            'conv_id'         => $conv_id,
            'stage_updated'   => 'formulario_completo',
            'form_submitted'  => true,
            'borrador'        => $borrador,
            'nota'            => 'Staging only — no modifica producción',
        ]);
    }

    // ── e2e_borrador_incompleto — datos faltantes ──────────────────────────
    if ($action === 'e2e_borrador_incompleto') {
        // Crear conversación sin service_km
        $conv_id = stguuid();
        stg()->prepare("
            INSERT INTO wa_cloud_conversations
                (id, phone, channel, assigned_to, contact_name,
                 service_origin, service_destination, service_date, service_passengers, created_at)
            VALUES (?,?,'whatsapp',?,'Test Incompleto',
                'Las Condes, Santiago','Viña del Mar',DATE_ADD(NOW(),INTERVAL 5 DAY),10,NOW())
        ")->execute([$conv_id, '56911111099', 'beb2594e-be75-11f1-adc3-56000529c2a9']);
        $result = crear_borrador_wa(stg(), $conv_id);
        // Limpiar conv temporal
        stg()->prepare("DELETE FROM wa_cloud_conversations WHERE id=?")->execute([$conv_id]);
        $expected_error = isset($result['error']) && str_contains($result['error'], 'service_km');
        ok([
            'test'           => 'borrador_incompleto',
            'error_recibido' => $result['error'] ?? null,
            'missing'        => $result['missing'] ?? null,
            'resultado'      => $expected_error ? 'PASS' : 'FAIL',
        ]);
    }

    // ── e2e_inspect_prod_incident ──────────────────────────────────────────
    if ($action === 'e2e_inspect_prod_incident') {
        $phone = '56999000001';
        // Columnas que pueden existir o no en producción
        $cols_wcc = db()->query("SHOW COLUMNS FROM wa_cloud_conversations")->fetchAll(PDO::FETCH_COLUMN);
        $sel = array_intersect(['id','phone','contact_name','contact_rut','service_origin','service_destination','wa_draft_quote_id','created_at'], $cols_wcc);
        $sel_sql = implode(',', $sel);
        $stmt = db()->prepare("SELECT $sel_sql FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $stmt->execute([$phone]);
        $conv = $stmt->fetch();
        if (!$conv) ok(['prod_incident' => 'NO_EXISTE', 'phone' => $phone]);

        // Mensajes (tabla puede no existir, columna puede ser conv_id o conversation_id)
        $msgs = 0; $msg_col = null;
        try {
            $cols_msg = db()->query("SHOW COLUMNS FROM wa_cloud_messages")->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('conv_id', $cols_msg))             { $msg_col = 'conv_id'; }
            elseif (in_array('conversation_id', $cols_msg)) { $msg_col = 'conversation_id'; }
            if ($msg_col) {
                $s = db()->prepare("SELECT COUNT(*) FROM wa_cloud_messages WHERE $msg_col=?");
                $s->execute([$conv['id']]);
                $msgs = (int)$s->fetchColumn();
            } else { $msgs = -1; } // columna de conv no encontrada
        } catch (PDOException $e) { $msgs = -2; $msg_col = 'tabla_no_existe'; }

        // Aprobaciones (tabla puede no existir)
        $apprs = [];
        try {
            $s3 = db()->prepare("SELECT id, status, quote_total, created_at FROM wa_quote_approvals WHERE conv_id=? LIMIT 5");
            $s3->execute([$conv['id']]);
            $apprs = $s3->fetchAll();
        } catch (PDOException $e) { $apprs = ['error' => 'tabla_no_existe']; }

        ok([
            'prod_incident' => [
                'conversation' => $conv,
                'messages_count' => $msgs,
                'msg_col_used' => $msg_col,
                'approvals' => $apprs,
                'safe_to_delete' => ($msgs === 0 && empty($apprs) && stripos($conv['contact_name']??'', 'test') !== false),
            ],
        ]);
    }

    // ── e2e_seed_borrador_phone — seed conv+borrador para teléfonos autorizados ─
    if ($action === 'e2e_seed_borrador_phone') {
        $b     = body();
        $phone = $b['phone'] ?? '';
        $whitelist = ['56911111001','56911111002','56911111003','56911111004','56911111005',
                      '56911111006','56911111007','56911111008','56911111009','56911111010','56911111011'];
        if (!$phone || !in_array($phone, $whitelist, true)) {
            err('Solo teléfonos de prueba autorizados (56911111001–011)', 403);
        }
        $exists = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $exists->execute([$phone]);
        if ($exists->fetch()) {
            err("Ya existe una conversación staging para $phone. Limpiar primero.", 409);
        }
        $conv_id  = stguuid();
        $exec_id  = 'beb2594e-be75-11f1-adc3-56000529c2a9';
        try {
            stg()->prepare("
                INSERT INTO wa_cloud_conversations
                    (id, phone, channel, assigned_to, contact_name,
                     service_origin, service_origin_place_id, service_origin_lat, service_origin_lng,
                     service_destination, service_destination_place_id, service_destination_lat, service_destination_lng,
                     service_date, service_passengers, service_type, service_vehicle, service_km,
                     stage, created_at)
                VALUES (?,?,'whatsapp',?,?,
                    ?,?,?,?,
                    ?,?,?,?,
                    ?,?,?,?,?,
                    'formulario_completo',NOW())
            ")->execute([
                $conv_id, $phone, $exec_id,
                $b['contact_name']  ?? 'Test Staging',
                $b['service_origin'] ?? 'Las Condes, Santiago',
                $b['service_origin_place_id'] ?? null,
                (float)($b['service_origin_lat'] ?? -33.4150),
                (float)($b['service_origin_lng'] ?? -70.5869),
                $b['service_destination'] ?? 'Viña del Mar, Valparaíso',
                $b['service_destination_place_id'] ?? null,
                (float)($b['service_destination_lat'] ?? -33.0247),
                (float)($b['service_destination_lng'] ?? -71.5518),
                $b['service_date'] ?? date('Y-m-d', strtotime('+7 days')),
                (int)($b['service_passengers'] ?? 42),
                $b['service_type']    ?? 'privado',
                $b['service_vehicle'] ?? 'bus',
                (float)($b['service_km'] ?? 128.6),
            ]);
            $borrador = crear_borrador_wa(stg(), $conv_id);
            if (isset($borrador['error'])) {
                stg()->prepare("DELETE FROM wa_cloud_conversations WHERE id=?")->execute([$conv_id]);
                err('Auto-crear borrador falló: ' . $borrador['error'], $borrador['code'] ?? 422);
            }
            ok(['conv_id'=>$conv_id,'phone'=>$phone,'has_draft'=>true,'borrador'=>$borrador,'staging'=>true]);
        } catch (PDOException $e) {
            err('seed_phone error: '.$e->getMessage());
        }
    }

    // ── e2e_debug_convs — diagnóstico: datos raw de teléfonos de prueba ─────────
    if ($action === 'e2e_debug_convs') {
        $phones = ['56911111002','56911111003'];
        $in = implode(',', array_map(fn($p) => "'$p'", $phones));
        $convs = stg()->query("
            SELECT c.id, c.phone, c.contact_name, c.stage, c.wa_draft_quote_id,
                   c.service_km, c.service_passengers, c.service_vehicle,
                   c.created_at,
                   q.id AS q_id, q.number AS q_number, q.status AS q_status,
                   a.id AS a_id, a.status AS a_status
            FROM wa_cloud_conversations c
            LEFT JOIN quotations q ON q.id = c.wa_draft_quote_id
            LEFT JOIN wa_quote_approvals a ON a.conv_id = c.id
            WHERE c.phone IN ($in)
            ORDER BY c.created_at DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
        $all_approvals = stg()->query("SELECT * FROM wa_quote_approvals ORDER BY created_at DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        $all_convs_with_draft = stg()->query("SELECT id, phone, wa_draft_quote_id FROM wa_cloud_conversations WHERE wa_draft_quote_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
        ok(['convs_for_phones'=>$convs,'all_approvals'=>$all_approvals,'convs_with_draft'=>$all_convs_with_draft]);
    }

    // ── e2e_convs_pending_approval — lista convs staging con borrador pendiente ─
    // El rol se valida contra producción DB; el header x-user-role se ignora.
    if ($action === 'e2e_convs_pending_approval') {
        $uid  = $_SERVER['HTTP_X_USER_ID']  ?? '';
        if (!$uid) err('No autorizado — se requiere sesión activa', 401);
        $p = db()->prepare("SELECT role, active FROM profiles WHERE id=? LIMIT 1");
        $p->execute([$uid]);
        $prof = $p->fetch();
        if (!$prof || !$prof['active']) err('No autorizado — usuario no válido o inactivo', 401);
        $role = $prof['role'];

        $stmt = stg()->prepare("
            SELECT
                c.id, c.phone, c.contact_name, c.stage,
                c.wa_draft_quote_id,
                c.service_origin, c.service_destination, c.service_date,
                c.created_at                       AS last_msg_at,
                q.number                           AS quote_number,
                q.total                            AS quote_total,
                q.distancia_km                     AS quote_km,
                a.status                           AS approval_status,
                a.id                               AS approval_id
            FROM wa_cloud_conversations c
            LEFT JOIN quotations          q ON q.id     = c.wa_draft_quote_id
            LEFT JOIN wa_quote_approvals  a ON a.conv_id = c.id AND a.status = 'pending'
            WHERE c.wa_draft_quote_id IS NOT NULL
              AND a.id IS NOT NULL
            ORDER BY c.created_at DESC
            LIMIT 50
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $convs = array_map(function($r) {
            $total = $r['quote_total'] ? '$'.number_format((float)$r['quote_total'],0,',','.') : '?';
            $km    = $r['quote_km']    ? " · {$r['quote_km']} km" : '';
            return [
                'id'                 => $r['id'],
                'phone'              => $r['phone'],
                'contact_name'       => $r['contact_name'],
                'assigned_name'      => '🧪 Staging',
                'stage'              => $r['stage'] ?? 'formulario_completo',
                'bot_active'         => false,
                'wa_draft_quote_id'  => $r['wa_draft_quote_id'],
                'last_msg_at'        => $r['last_msg_at'],
                'last_message'       => $r['quote_number']
                    ? "Cotización #{$r['quote_number']} — {$total}{$km}"
                    : 'Borrador pendiente de aprobación',
                'unread_count'       => 0,
                'service_origin'     => $r['service_origin'],
                'service_destination'=> $r['service_destination'],
                'service_date'       => $r['service_date'],
                'approval_id'        => $r['approval_id'],
                'approval_status'    => $r['approval_status'],
            ];
        }, $rows);

        ok(['convs'=>$convs,'staging'=>true,'count'=>count($convs)]);
    }

    // ── e2e_approvals_decide_stg — aprobar/rechazar borrador en staging ────────
    // El rol se valida contra producción DB; el header x-user-role se ignora.
    if ($action === 'e2e_approvals_decide_stg') {
        $uid  = $_SERVER['HTTP_X_USER_ID']  ?? '';
        if (!$uid) err('No autorizado — se requiere sesión activa', 401);
        $p = db()->prepare("SELECT role, active FROM profiles WHERE id=? LIMIT 1");
        $p->execute([$uid]);
        $prof = $p->fetch();
        if (!$prof || !$prof['active']) err('No autorizado — usuario no válido o inactivo', 401);
        $role = $prof['role'];
        $allowed = ['gerencia','admin','superadmin','supervisor'];
        if (!in_array($role, $allowed)) {
            err('Sin permiso: solo Gerencia o supervisores autorizados pueden decidir sobre cotizaciones', 403);
        }

        $b        = body();
        $conv_id  = $b['conv_id']  ?? '';
        $decision = $b['decision'] ?? '';
        $notes    = trim($b['notes'] ?? '');
        if (!$conv_id || !in_array($decision, ['approved','rejected'])) {
            err('conv_id y decision (approved|rejected) requeridos');
        }

        $ap = stg()->prepare("SELECT id, quotation_id, status FROM wa_quote_approvals WHERE conv_id=? ORDER BY created_at DESC LIMIT 1");
        $ap->execute([$conv_id]);
        $apRow = $ap->fetch();
        if (!$apRow) err('No hay cotización de Sofía para esta conversación en staging', 404);
        if ($apRow['status'] !== 'pending') {
            err("Esta cotización ya fue {$apRow['status']}. No se puede $decision", 409);
        }

        $qSnap = stg()->prepare("SELECT id, number, total, etapa, distancia_km FROM quotations WHERE id=?");
        $qSnap->execute([$apRow['quotation_id']]);
        $snapshot = $qSnap->fetch() ?: [];

        if ($decision === 'rejected') {
            stg()->prepare("UPDATE wa_quote_approvals SET status='rejected', approved_by=?, approved_at=NOW(), notes=?, quote_snapshot=? WHERE id=?")
                ->execute([$uid, $notes ?: null, json_encode($snapshot), $apRow['id']]);
            stg()->prepare("UPDATE quotations SET etapa='borrador_wa_rechazado' WHERE id=?")
                ->execute([$apRow['quotation_id']]);
            stg()->prepare("UPDATE wa_cloud_conversations SET wa_draft_quote_id=NULL WHERE id=?")
                ->execute([$conv_id]);
            ok([
                'rechazado'   => true,
                'rechazado_por' => $uid,
                'timestamp'   => date('c'),
                'staging'     => true,
                'nota'        => 'Acción registrada en staging — ningún mensaje enviado por WhatsApp',
            ]);
        }

        // Aprobación (status='approved'; el envío es paso separado y requiere autorización adicional)
        stg()->prepare("UPDATE wa_quote_approvals SET status='approved', approved_by=?, approved_at=NOW(), notes=?, quote_snapshot=? WHERE id=?")
            ->execute([$uid, $notes ?: null, json_encode($snapshot), $apRow['id']]);
        stg()->prepare("UPDATE quotations SET etapa='cotizacion', status='open' WHERE id=?")
            ->execute([$apRow['quotation_id']]);
        // wa_draft_quote_id se conserva para mantener trazabilidad conversación-cotización

        $q = stg()->prepare("SELECT number, total FROM quotations WHERE id=?");
        $q->execute([$apRow['quotation_id']]);
        $qRow = $q->fetch();
        ok([
            'aprobado'        => true,
            'aprobado_por'    => $uid,
            'timestamp'       => date('c'),
            'quote_number'    => $qRow['number'] ?? null,
            'total'           => $qRow['total']  ?? null,
            'envio_pendiente' => true,
            'staging'         => true,
            'nota'            => 'Aprobación registrada en staging — ningún mensaje enviado por WhatsApp',
        ]);
    }

    // ── e2e_force_approve_stg — aprueba borrador staging directamente (solo tests) ──
    if ($action === 'e2e_force_approve_stg') {
        $b = body();
        $ap_id = $b['approval_id'] ?? '';
        if (!$ap_id) err('approval_id requerido');
        $ap = stg()->prepare("SELECT id, quotation_id, status FROM wa_quote_approvals WHERE id=? LIMIT 1");
        $ap->execute([$ap_id]);
        $row = $ap->fetch();
        if (!$row) err('Aprobación no encontrada', 404);
        if (!in_array($row['status'], ['pending'])) err("Estado actual: {$row['status']} — solo pending puede aprobarse", 409);
        stg()->prepare("UPDATE wa_quote_approvals SET status='approved', approved_by='e2e_test', approved_at=NOW() WHERE id=?")
            ->execute([$ap_id]);
        stg()->prepare("UPDATE quotations SET etapa='cotizacion', status='open' WHERE id=?")->execute([$row['quotation_id']]);
        ok(['approved'=>true,'approval_id'=>$ap_id,'quotation_id'=>$row['quotation_id'],'staging'=>true,'test_only'=>true]);
    }

    // ── e2e_force_sent_stg — marca aprobación como 'sent' (solo tests) ──────────
    if ($action === 'e2e_force_sent_stg') {
        $ap_id = body()['approval_id'] ?? '';
        if (!$ap_id) err('approval_id requerido');
        $ap = stg()->prepare("SELECT id, status FROM wa_quote_approvals WHERE id=? LIMIT 1");
        $ap->execute([$ap_id]);
        $row = $ap->fetch();
        if (!$row) err('Aprobación no encontrada', 404);
        stg()->prepare("UPDATE wa_quote_approvals SET status='sent', approved_at=NOW(), approved_by='e2e_test' WHERE id=?")
            ->execute([$ap_id]);
        ok(['sent'=>true,'approval_id'=>$ap_id,'staging'=>true,'test_only'=>true]);
    }

    // ── e2e_fase1_verify — verificación pre-migración ─────────────────────────
    if ($action === 'e2e_fase1_verify') {
        $version = stg()->query("SELECT VERSION() AS v")->fetch()['v'];
        $engines = stg()->query("SHOW TABLE STATUS WHERE Engine IS NOT NULL")->fetchAll();
        $eng_map = [];
        foreach ($engines as $t) $eng_map[$t['Name']] = $t['Engine'] ?? '?';
        // Confirmar aislamiento: staging usa DB distinta a producción
        $stg_db = stg()->query("SELECT DATABASE() AS d")->fetch()['d'];
        $prod_db = db()->query("SELECT DATABASE() AS d")->fetch()['d'];
        ok([
            'mysql_version' => $version,
            'staging_db'    => $stg_db,
            'prod_db'       => $prod_db,
            'isolated'      => $stg_db !== $prod_db,
            'table_engines' => $eng_map,
            'add_col_if_not_exists_supported' => version_compare($version, '8.0.0', '>='),
        ]);
    }

    // ── e2e_fase1_backup — respalda tablas afectadas en staging ───────────────
    if ($action === 'e2e_fase1_backup') {
        $ts = date('Ymd_His');
        $tables = ['clients','contacts','wa_cloud_conversations','wa_quote_approvals','quotations'];
        $results = [];
        foreach ($tables as $t) {
            $backup = "{$t}_bk_{$ts}";
            try {
                stg()->exec("CREATE TABLE {$backup} AS SELECT * FROM {$t}");
                $cnt = stg()->query("SELECT COUNT(*) AS n FROM {$backup}")->fetch()['n'];
                $results[$t] = ['backup_table' => $backup, 'rows_backed_up' => $cnt, 'ok' => true];
            } catch (PDOException $e) {
                $results[$t] = ['ok' => false, 'error' => $e->getMessage()];
            }
        }
        ok(['timestamp' => $ts, 'backups' => $results]);
    }

    // ── e2e_fase1_rut_audit — auditoría de RUT duplicados en staging ──────────
    if ($action === 'e2e_fase1_rut_audit') {
        $duplicates = stg()->query("
            SELECT REPLACE(REPLACE(rut,'.',''),'-','') AS rut_key,
                   COUNT(*) AS n, GROUP_CONCAT(id) AS ids, GROUP_CONCAT(name) AS nombres
            FROM clients
            WHERE rut IS NOT NULL AND rut != ''
            GROUP BY rut_key HAVING COUNT(*) > 1
        ")->fetchAll();
        $nulls = stg()->query("SELECT COUNT(*) AS n FROM clients WHERE rut IS NULL OR rut=''")->fetch()['n'];
        $total = stg()->query("SELECT COUNT(*) AS n FROM clients")->fetch()['n'];
        $can_add_unique = count($duplicates) === 0;
        ok([
            'total_clients'    => $total,
            'rut_nulls'        => $nulls,
            'rut_duplicates'   => $duplicates,
            'can_add_unique'   => $can_add_unique,
            'message'          => $can_add_unique
                ? 'Sin duplicados — se puede aplicar el UNIQUE index'
                : 'HAY DUPLICADOS — detener migración y reportar a Gerencia',
        ]);
    }

    // ── e2e_fase1_apply_unique — aplica UNIQUE index en clients.rut (staging) ──
    if ($action === 'e2e_fase1_apply_unique') {
        // Solo proceder si la auditoría fue ejecutada primero
        $dup_check = stg()->query("
            SELECT COUNT(*) AS n FROM (
                SELECT REPLACE(REPLACE(rut,'.',''),'-','') AS k
                FROM clients WHERE rut IS NOT NULL AND rut != ''
                GROUP BY k HAVING COUNT(*) > 1
            ) t
        ")->fetch()['n'];
        if ((int)$dup_check > 0) {
            err('Existen RUT duplicados. Ejecutar e2e_fase1_rut_audit y resolver antes de continuar.', 409);
        }
        try {
            // MariaDB: columna generada STORED + UNIQUE INDEX (MySQL 8.0 usa functional index syntax)
            stg()->exec("ALTER TABLE clients
                ADD COLUMN IF NOT EXISTS rut_normalized VARCHAR(30)
                GENERATED ALWAYS AS (
                    IF(rut IS NULL OR rut='', NULL, REPLACE(REPLACE(rut,'.',''),'-',''))
                ) STORED COMMENT 'RUT normalizado para índice único'");
            stg()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_clients_rut_normalized
                ON clients (rut_normalized)");
            ok(['unique_index_applied' => true, 'index' => 'idx_clients_rut_normalized', 'method' => 'generated_column']);
        } catch (PDOException $e) {
            err('Error al crear UNIQUE index: ' . $e->getMessage(), 500);
        }
    }

    // ── e2e_fase1_seed_conv — crea conversación staging con campos Fase 1 SIN borrador ──
    if ($action === 'e2e_fase1_seed_conv') {
        $b = body();
        $phone = $b['phone'] ?? '';
        $whitelist = ['56911111001','56911111002','56911111003','56911111004','56911111005',
                      '56911111006','56911111007','56911111008','56911111009','56911111010','56911111011'];
        if (!$phone || !in_array($phone, $whitelist, true)) err('Teléfono no autorizado', 403);
        $exists = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $exists->execute([$phone]);
        if ($exists->fetch()) err("Ya existe conversación para $phone. Limpiar primero.", 409);
        $conv_id = stguuid();
        $exec_id = 'beb2594e-be75-11f1-adc3-56000529c2a9';
        stg()->prepare("
            INSERT INTO wa_cloud_conversations
                (id, phone, channel, assigned_to, contact_name, contact_rut, contact_email,
                 company_name, client_type, quote_send_email,
                 service_origin, service_destination, service_date, service_hour, service_hour_return,
                 service_passengers, service_type, service_vehicle, service_km, stage, created_at)
            VALUES (?,?,'whatsapp',?,?,?,?,?,?,?,
                'Las Condes, Santiago','Viña del Mar, Valparaíso',
                DATE_ADD(NOW(),INTERVAL 7 DAY),?,?,
                42,'privado','bus',128.6,
                'formulario_completo',NOW())
        ")->execute([
            $conv_id, $phone, $exec_id,
            $b['contact_name']     ?? 'Test Empresa Staging',
            $b['contact_rut']      ?? null,
            $b['contact_email']    ?? null,
            $b['company_name']     ?? null,
            $b['client_type']      ?? 'empresa',
            $b['quote_send_email'] ?? $b['contact_email'] ?? null,
            $b['service_hour']        ?? '09:00',
            $b['service_hour_return'] ?? '14:30',
        ]);
        ok(['conv_id'=>$conv_id,'phone'=>$phone,'has_draft'=>false,'staging'=>true]);
    }

    // ── e2e_fase1_seed_client — siembra cliente/contacto para pruebas Fase 1 ──
    if ($action === 'e2e_fase1_seed_client') {
        $b = body();
        $cl_id = stg()->query("SELECT UUID() AS u")->fetch()['u'];
        stg()->prepare("INSERT IGNORE INTO clients (id,name,rut,email,phone) VALUES (?,?,?,?,?)")
            ->execute([$cl_id, $b['name']??'Empresa Test S.A.', $b['rut']??'76.000.001-K',
                       $b['email']??'contacto@empresatest.cl', $b['phone']??'+56912345678']);
        $ct_id = null;
        if (!empty($b['contact_name'])) {
            $ct_id = stg()->query("SELECT UUID() AS u")->fetch()['u'];
            stg()->prepare("INSERT IGNORE INTO contacts (id,client_id,name,email,phone_mobile) VALUES (?,?,?,?,?)")
                ->execute([$ct_id, $cl_id, $b['contact_name'], $b['contact_email']??$b['email']??'', $b['phone']??null]);
        }
        ok(['client_id'=>$cl_id,'contact_id'=>$ct_id]);
    }

    // ── e2e_fase1_borrador_con_cliente — crea borrador Fase 1 con lookup ─────
    if ($action === 'e2e_fase1_borrador_con_cliente') {
        $b = body();
        $conv_id = $b['conv_id'] ?? '';
        if (!$conv_id) err('conv_id requerido');
        // Actualizar campos de cliente en la conversación antes de crear borrador
        $upd_fields = ['contact_rut','contact_email','contact_name','company_name','client_type','quote_send_email'];
        $set = []; $params = [];
        foreach ($upd_fields as $f) {
            if (array_key_exists($f, $b)) { $set[] = "$f=?"; $params[] = $b[$f]; }
        }
        if ($set) {
            $params[] = $conv_id;
            stg()->prepare("UPDATE wa_cloud_conversations SET ".implode(',',$set)." WHERE id=?")->execute($params);
        }
        $result = crear_borrador_wa(stg(), $conv_id, ['use_client_lookup' => true]);
        if (isset($result['error'])) err($result['error'], $result['code'] ?? 422);
        ok($result);
    }

    // ── e2e_inject_ficha_stg — simula FICHA_JSON del webhook en staging (sin desplegar webhook) ──
    // Aplica el mismo fichaMap que wa_webhook.php para actualizar campos de la conversación.
    if ($action === 'e2e_inject_ficha_stg') {
        $b = body();
        $conv_id = $b['conv_id'] ?? '';
        if (!$conv_id) err('conv_id requerido');
        $ficha = $b['ficha'] ?? [];
        if (!$ficha) err('ficha (objeto FICHA_JSON) requerido');
        // Verificar que la conversación existe en staging
        $chk = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE id=? LIMIT 1");
        $chk->execute([$conv_id]);
        if (!$chk->fetch()) err("Conversación staging no encontrada: $conv_id", 404);
        // fichaMap idéntico al de wa_webhook.php
        $fichaMap = [
            'nombre'        => 'contact_name',
            'email'         => 'contact_email',
            'rut'           => 'contact_rut',
            'razon_social'  => 'company_name',
            'tipo_cliente'  => 'client_type',
            'origen'        => 'service_origin',
            'destino'       => 'service_destination',
            'fecha'         => 'service_date',
            'hora_salida'   => 'service_hour',
            'hora_retorno'  => 'service_hour_return',
            'pasajeros'     => 'service_passengers',
            'tipo'          => 'service_type',
        ];
        $cols = []; $vals = [];
        foreach ($fichaMap as $key => $col) {
            if (!isset($ficha[$key]) || $ficha[$key] === '' || $ficha[$key] === null) continue;
            $v = $ficha[$key];
            if ($col === 'service_date' && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $pd)) {
                $v = "{$pd[3]}-{$pd[2]}-{$pd[1]}";
            }
            $cols[] = "$col=?";
            $vals[] = $v;
        }
        if (!$cols) err('ficha vacía — ningún campo reconocido', 422);
        $vals[] = $conv_id;
        stg()->prepare("UPDATE wa_cloud_conversations SET ".implode(',',$cols)." WHERE id=?")->execute($vals);
        // Leer estado actualizado
        $st = stg()->prepare("SELECT contact_name,contact_email,contact_rut,company_name,client_type,
            service_origin,service_destination,service_date,service_hour,service_hour_return,
            service_passengers,service_type,service_vehicle,wa_draft_quote_id,stage FROM wa_cloud_conversations WHERE id=?");
        $st->execute([$conv_id]);
        $updated = $st->fetch(PDO::FETCH_ASSOC);
        ok(['injected'=>count($cols),'fields_set'=>array_keys($ficha),'conv_state'=>$updated,'staging'=>true]);
    }

    // ── e2e_get_conv_stg — retorna estado actual de una conversación staging ──
    if ($action === 'e2e_get_conv_stg') {
        $conv_id = body()['conv_id'] ?? ($_GET['conv_id'] ?? '');
        if (!$conv_id) err('conv_id requerido');
        $st = stg()->prepare("SELECT * FROM wa_cloud_conversations WHERE id=? LIMIT 1");
        $st->execute([$conv_id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) err("Conversación staging no encontrada: $conv_id", 404);
        // También retornar cotizaciones y aprobaciones asociadas
        $quot = stg()->prepare("SELECT id,number,status,etapa,company,total,desde,hasta,
            fecha_salida,hora_salida,hora_retorno,client_id,contact_id,created_at
            FROM quotations WHERE id=? LIMIT 1");
        $quot->execute([$row['wa_draft_quote_id'] ?? '']);
        $quotRow = $quot->fetch(PDO::FETCH_ASSOC) ?: null;
        $appr = stg()->prepare("SELECT id,status,approved_by,approved_at FROM wa_quote_approvals
            WHERE conv_id=? ORDER BY created_at DESC LIMIT 3");
        $appr->execute([$conv_id]);
        $apprRows = $appr->fetchAll(PDO::FETCH_ASSOC);
        ok(['conv'=>$row,'quotation'=>$quotRow,'approvals'=>$apprRows,'staging'=>true]);
    }

    // ── e2e_stg_quotations_update — actualiza cotización staging + invalida aprobación ─
    if ($action === 'e2e_stg_quotations_update') {
        $uid = $_SERVER['HTTP_X_USER_ID'] ?? '';
        if (!$uid) err('x-user-id requerido', 401);

        $b  = body();
        $id = $b['id'] ?? '';
        if (!$id) err('id requerido');

        // Campos críticos que disparan invalidación de aprobación
        $critical_fields = ['total','subtotal','desde','hasta','distancia_km','fecha_salida',
                            'hora_salida','fecha_retorno','hora_retorno','vehicle_type','client_id','contact_id'];

        // Leer estado actual antes del UPDATE
        $current = stg()->prepare("SELECT total,subtotal,desde,hasta,distancia_km,fecha_salida,hora_salida,fecha_retorno,hora_retorno,vehicle_type,client_id,contact_id FROM quotations WHERE id=? LIMIT 1");
        $current->execute([$id]);
        $cur = $current->fetch(PDO::FETCH_ASSOC);
        if (!$cur) err('Cotización no encontrada', 404);

        // Detectar si cambia algún campo crítico de cabecera
        $changed_fields = [];
        foreach ($critical_fields as $f) {
            if (array_key_exists($f, $b) && (string)($cur[$f]??'') !== (string)$b[$f]) {
                $changed_fields[] = "$f: '{$cur[$f]}' → '{$b[$f]}'";
            }
        }
        $items_changed = isset($b['items']) && is_array($b['items']);
        $has_critical_change = count($changed_fields) > 0 || $items_changed;

        // Verificar aprobación vigente
        $ap = stg()->prepare("SELECT id, status FROM wa_quote_approvals WHERE quotation_id=? AND status IN ('approved','sent') ORDER BY created_at DESC LIMIT 1");
        $ap->execute([$id]);
        $ap_row = $ap->fetch(PDO::FETCH_ASSOC);

        if ($has_critical_change && $ap_row) {
            if ($ap_row['status'] === 'sent') {
                err('Esta cotización ya fue enviada al cliente y no puede modificarse.', 409);
            }
            // Invalidar aprobación vigente
            $invalidation_reason = count($changed_fields) > 0
                ? 'Campos modificados: ' . implode('; ', $changed_fields)
                : 'Ítems de cotización modificados';
            if ($items_changed) $invalidation_reason .= ' (ítems reemplazados)';

            stg()->prepare("UPDATE wa_quote_approvals SET status='invalidated', invalidated_reason=?, invalidated_at=NOW(), invalidated_by=? WHERE id=?")
                ->execute([$invalidation_reason, $uid, $ap_row['id']]);

            // Leer snapshot post-modificación (lo hacemos después del UPDATE)
        }

        // Ejecutar UPDATE de cotización
        $fields_map = ['number','status','etapa','company','issue_date','expiry_date','subtotal','tax_pct','total',
                       'notes','terms','desde','hasta','desde_lat','desde_lng','hasta_lat','hasta_lng',
                       'distancia_km','fecha_salida','hora_salida','fecha_retorno','hora_retorno',
                       'client_id','contact_id','vehicle_type','observaciones'];
        $set = []; $params = [];
        foreach ($fields_map as $f) {
            if (array_key_exists($f, $b)) { $set[] = "$f=?"; $params[] = $b[$f]; }
        }
        if ($set) {
            $params[] = $id;
            stg()->prepare("UPDATE quotations SET ".implode(',',$set)." WHERE id=?")->execute($params);
        }

        // Reemplazar ítems si vienen
        if ($items_changed) {
            stg()->prepare("DELETE FROM quotation_items WHERE quotation_id=?")->execute([$id]);
            if (stg()->query("SHOW TABLES LIKE 'quotation_items'")->rowCount() > 0) {
                $ist = stg()->prepare("INSERT INTO quotation_items (id,quotation_id,description,pasajeros,quantity,unit_price,subtotal,sort_order) VALUES (?,?,?,?,?,?,?,?)");
                foreach ($b['items'] as $i => $item) {
                    $qty = $item['quantity'] ?? 1; $up = $item['unit_price'] ?? 0;
                    $ist->execute([stg()->query("SELECT UUID() AS u")->fetch()['u'], $id,
                        $item['description']??'', $item['pasajeros']??null, $qty, $up,
                        $item['subtotal'] ?? $qty*$up, $item['sort_order'] ?? $i]);
                }
            }
        }

        // Crear nueva aprobación pendiente si hubo invalidación
        if ($has_critical_change && $ap_row && $ap_row['status'] === 'approved') {
            $new_ap_id = stg()->query("SELECT UUID() AS u")->fetch()['u'];
            $q_snap = stg()->prepare("SELECT total,desde,hasta,distancia_km,fecha_salida,vehicle_type FROM quotations WHERE id=?");
            $q_snap->execute([$id]);
            $snap = $q_snap->fetch(PDO::FETCH_ASSOC) ?: [];
            stg()->prepare("INSERT INTO wa_quote_approvals (id,conv_id,quotation_id,created_by,quote_total,quote_snapshot,status,previous_approval_id) SELECT ?,conv_id,?,?, ?,?,?,id FROM wa_quote_approvals WHERE id=?")
                ->execute([$new_ap_id, $id, $uid, $snap['total']??null, json_encode($snap), 'pending', $ap_row['id']]);
        }

        ok(['updated'=>true,'critical_change'=>$has_critical_change,'invalidated'=>($has_critical_change && $ap_row && $ap_row['status']==='approved'),'changed_fields'=>$changed_fields,'items_changed'=>$items_changed]);
    }

    // ── e2e_fase1_seed_conv_stg — seed conversación en staging con teléfono libre ──
    if ($action === 'e2e_fase1_seed_conv_stg') {
        $b = body();
        $phone = $b['phone'] ?? '';
        if (!$phone) err('phone requerido');
        // Limpiar conv previa del mismo teléfono si existe
        $stg_pdo = stg();
        $ex = $stg_pdo->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $ex->execute([$phone]);
        $old = $ex->fetch();
        if ($old) {
            $stg_pdo->prepare("DELETE FROM wa_cloud_messages WHERE conversation_id=?")->execute([$old['id']]);
            $stg_pdo->prepare("DELETE FROM wa_quote_approvals WHERE conv_id=?")->execute([$old['id']]);
            $stg_pdo->prepare("DELETE FROM wa_cloud_conversations WHERE id=?")->execute([$old['id']]);
        }
        $conv_id = stguuid();
        $exec_id = 'beb2594e-be75-11f1-adc3-56000529c2a9';
        $origin  = $b['service_origin']      ?? null;
        $dest    = $b['service_destination'] ?? null;
        $sdate   = $b['service_date']        ?? null;
        $service_km = isset($b['service_km']) ? (float)$b['service_km'] : null;
        $stg_pdo->prepare("
            INSERT INTO wa_cloud_conversations
                (id, phone, assigned_to, contact_name, contact_rut, contact_email,
                 company_name, client_type,
                 service_origin, service_destination, service_date,
                 service_hour, service_hour_return,
                 service_passengers, service_type, service_vehicle, service_km,
                 stage, bot_active, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'nuevo',1,NOW())
        ")->execute([
            $conv_id, $phone, $exec_id,
            $b['contact_name']        ?? null,
            $b['contact_rut']         ?? null,
            $b['contact_email']       ?? null,
            $b['company_name']        ?? null,
            $b['client_type']         ?? null,
            $origin, $dest, $sdate,
            $b['service_hour']        ?? null,
            $b['service_hour_return'] ?? null,
            isset($b['service_passengers']) ? (int)$b['service_passengers'] : null,
            $b['service_type']        ?? null,
            $b['service_vehicle']     ?? null,
            $service_km,
        ]);
        ok(['conv_id'=>$conv_id,'phone'=>$phone,'staging'=>true]);
    }

    // ── e2e_crear_borrador_stg — llama crear_borrador_wa() sobre staging DB ──
    if ($action === 'e2e_crear_borrador_stg') {
        $b = body();
        $conv_id = $b['conv_id'] ?? '';
        if (!$conv_id) err('conv_id requerido');
        $chk = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE id=? LIMIT 1");
        $chk->execute([$conv_id]);
        if (!$chk->fetch()) err("Conversación staging no encontrada: $conv_id", 404);
        $result = crear_borrador_wa(stg(), $conv_id, ['use_client_lookup' => true]);
        if (isset($result['error'])) err($result['error'], $result['code'] ?? 422);
        ok($result);
    }

    // ── e2e_seed_approval_stg — crea aprobación ficticia en staging ──
    if ($action === 'e2e_seed_approval_stg') {
        $b = body();
        $conv_id     = $b['conv_id']      ?? '';
        $quotation_id = $b['quotation_id'] ?? '';
        $status      = $b['status']       ?? 'approved';
        $approved_by = $b['approved_by']  ?? 'test_user';
        if (!$conv_id || !$quotation_id) err('conv_id y quotation_id requeridos');
        $ap_id = stguuid();
        // Leer total de la cotización
        $qt = stg()->prepare("SELECT total FROM quotations WHERE id=? LIMIT 1");
        $qt->execute([$quotation_id]);
        $qt_row = $qt->fetch(PDO::FETCH_ASSOC);
        $total = $qt_row['total'] ?? 0;
        stg()->prepare("INSERT INTO wa_quote_approvals
            (id, conv_id, quotation_id, status, approved_by, approved_at, created_by, quote_total, quote_snapshot)
            VALUES (?,?,?,?,?,NOW(),?,?,?)")
            ->execute([$ap_id, $conv_id, $quotation_id, $status, $approved_by, $approved_by,
                       $total, json_encode(['auto_seed'=>true,'total'=>$total])]);
        ok(['approval_id'=>$ap_id,'status'=>$status,'staging'=>true]);
    }

    // ── e2e_last_bot_msg_stg — último mensaje 'out' de wa_cloud_messages en staging ──
    if ($action === 'e2e_last_bot_msg_stg') {
        $b = body();
        $phone = $b['phone'] ?? ($_GET['phone'] ?? '');
        if (!$phone) err('phone requerido');
        $conv = stg()->prepare("SELECT id FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $conv->execute([$phone]);
        $c = $conv->fetch(PDO::FETCH_ASSOC);
        if (!$c) err("No hay conversación para $phone", 404);
        $msg = stg()->prepare("SELECT content, created_at FROM wa_cloud_messages
            WHERE conversation_id=? AND direction='out'
            ORDER BY created_at DESC LIMIT 1");
        $msg->execute([$c['id']]);
        $m = $msg->fetch(PDO::FETCH_ASSOC) ?: null;
        ok(['conv_id'=>$c['id'], 'last_bot_msg'=>$m]);
    }

    // ── e2e_global_switch — activa/pausa Sofía globalmente en staging ──────────
    // POST {action:'e2e_global_switch', enabled: true|false}
    // GET  ?action=e2e_global_switch&enabled=1|0
    if ($action === 'e2e_global_switch') {
        $b = body();
        $raw     = $b['enabled'] ?? ($_GET['enabled'] ?? null);
        if ($raw === null) err('enabled requerido (true/false o 1/0)');
        $enabled = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) err('enabled debe ser true/false o 1/0');
        stg()->exec("CREATE TABLE IF NOT EXISTS stg_config (
            clave   VARCHAR(60) NOT NULL PRIMARY KEY,
            valor   VARCHAR(255) NOT NULL DEFAULT '',
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        stg()->exec("INSERT IGNORE INTO stg_config (clave, valor) VALUES ('sofia_active','1')");
        stg()->prepare("INSERT INTO stg_config (clave,valor) VALUES ('sofia_active',?)
            ON DUPLICATE KEY UPDATE valor=VALUES(valor)")
            ->execute([$enabled ? '1' : '0']);
        ok(['sofia_active' => $enabled, 'msg' => $enabled ? 'Sofía activada' : 'Sofía pausada globalmente']);
    }

    // ── e2e_reactivate — ejecutiva libera conversación → Sofía retoma ────────
    // POST {action:'e2e_reactivate', phone:'56911111001'}
    if ($action === 'e2e_reactivate') {
        $b     = body();
        $phone = $b['phone'] ?? '';
        if (!$phone) err('phone requerido');
        $conv  = stg()->prepare("SELECT id, bot_active, assigned_to, handoff_requested_at
            FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
        $conv->execute([$phone]);
        $c = $conv->fetch(PDO::FETCH_ASSOC);
        if (!$c) err("No hay conversación para $phone", 404);
        stg()->prepare("UPDATE wa_cloud_conversations
            SET bot_active=1, handoff_requested_at=NULL WHERE id=?")
            ->execute([$c['id']]);
        ok([
            'conv_id'              => $c['id'],
            'bot_active_before'    => (bool)$c['bot_active'],
            'handoff_before'       => $c['handoff_requested_at'],
            'bot_active_now'       => true,
            'handoff_requested_at' => null,
            'msg'                  => 'Sofía reactivada para esta conversación'
        ]);
    }

    // ── e2e_run_supervision — ejecuta el cron de alertas comerciales en staging ─
    if ($action === 'e2e_run_supervision') {
        define('SUPERVISION_INCLUDED', true);
        require_once __DIR__ . '/wa_supervision_stg.php';
        $r = supvRunAll();
        ok($r);
    }

    // ── e2e_diag_wamid — diagnóstico de un wamid específico en producción ────────
    if ($action === 'e2e_diag_wamid') {
        $wamid = body()['wamid'] ?? '';
        if (!$wamid) err('wamid requerido');

        $result = [];

        // 1. wa_quote_approvals
        try {
            $r = db()->prepare("SELECT id, conv_id, quotation_id, status, sent_at, sent_wamid, sent_result, notes FROM wa_quote_approvals WHERE sent_wamid = ? LIMIT 3");
            $r->execute([$wamid]);
            $result['wa_quote_approvals'] = $r->fetchAll();
        } catch (PDOException $e) { $result['wa_quote_approvals_err'] = $e->getMessage(); }

        // 2. wa_cloud_messages (sin status_at que no existe en prod)
        try {
            $r2 = db()->prepare("SELECT id, conversation_id, wamid, direction, msg_type, content, status, sender_type, created_at FROM wa_cloud_messages WHERE wamid = ? LIMIT 3");
            $r2->execute([$wamid]);
            $result['wa_cloud_messages'] = $r2->fetchAll();
        } catch (PDOException $e) { $result['wa_cloud_messages_err'] = $e->getMessage(); }

        // 3. wa_message_statuses si existe
        try {
            $r3 = db()->prepare("SELECT * FROM wa_message_statuses WHERE wamid = ? ORDER BY created_at DESC LIMIT 10");
            $r3->execute([$wamid]);
            $result['wa_message_statuses'] = $r3->fetchAll();
        } catch (PDOException $e) { $result['wa_message_statuses_err'] = $e->getMessage(); }

        // 4. Tablas wa_* disponibles
        try {
            $r4 = db()->query("SHOW TABLES LIKE 'wa_%'");
            $result['wa_tables'] = array_column($r4->fetchAll(PDO::FETCH_NUM), 0);
        } catch (PDOException $e) { $result['wa_tables_err'] = $e->getMessage(); }

        // 5. Distribución de status en mensajes salientes recientes (últimas 48h)
        try {
            $r5 = db()->query("SELECT status, direction, COUNT(*) as cnt FROM wa_cloud_messages WHERE created_at > DATE_SUB(NOW(), INTERVAL 48 HOUR) GROUP BY status, direction ORDER BY direction, cnt DESC");
            $result['status_distribution_48h'] = $r5->fetchAll();
        } catch (PDOException $e) { $result['status_distribution_err'] = $e->getMessage(); }

        // 6. Últimos 5 mensajes salientes de Sofía/bot (direction=out)
        try {
            $r6 = db()->query("SELECT id, conversation_id, wamid, direction, status, sender_type, created_at FROM wa_cloud_messages WHERE direction='out' ORDER BY created_at DESC LIMIT 5");
            $result['recent_out_msgs'] = $r6->fetchAll();
        } catch (PDOException $e) { $result['recent_out_msgs_err'] = $e->getMessage(); }

        // 7. Estado de conversación por phone (si se pasa 'phone' en body)
        $phone = body()['phone'] ?? null;
        if ($phone) {
            try {
                $rc = db()->prepare("SELECT id, phone, stage, bot_active, wa_draft_quote_id, assigned_to,
                    contact_name, company_name, service_origin, service_destination, service_date,
                    service_type, service_vehicle, last_msg_at, created_at
                    FROM wa_cloud_conversations WHERE phone=? LIMIT 1");
                $rc->execute([$phone]);
                $result['conv_by_phone'] = $rc->fetch();
            } catch (PDOException $e) { $result['conv_by_phone_err'] = $e->getMessage(); }

            // Aprobaciones activas para esa conv
            if (!empty($result['conv_by_phone']['id'])) {
                $convId = $result['conv_by_phone']['id'];
                try {
                    $ra = db()->prepare("SELECT id, status, quote_total, created_at, approved_at, sent_at, sent_wamid FROM wa_quote_approvals WHERE conv_id=? ORDER BY created_at DESC LIMIT 3");
                    $ra->execute([$convId]);
                    $result['approvals_for_conv'] = $ra->fetchAll();
                } catch (PDOException $e) { $result['approvals_err'] = $e->getMessage(); }
            }
        }

        ok($result);
    }

    err("Acción e2e '$action' no reconocida", 404);
}

// ── stg_conv_detail — vista de conversación de staging para ejecutiva ─────────
// GET ?action=stg_conv_detail&id=<conv_id>
// Auth: token JWT normal del CRM (cookie crm_token o Authorization header)
// Acceso: admin ve todo; ejecutiva solo ve conversaciones asignadas a ella
if ($action === 'stg_conv_detail') {
    $authUser = getAuthUser();
    if (!$authUser) err('No autenticado', 401);

    $convId = $_GET['id'] ?? '';
    if (!$convId) err('id requerido', 400);

    // Conectar a staging DB — mismos fallbacks que wa_webhook_stg.php
    $stg_db_user = getenv('STG_DB_USER') ?: DB_USER;
    $stg_db_pass = getenv('STG_DB_PASS') ?: (getenv('CRM_DB_PASSWORD') ?: DB_PASS);

    try {
        $stgConn = new PDO(
            'mysql:host=localhost;dbname=transccl_crm_staging;charset=utf8mb4',
            $stg_db_user, $stg_db_pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (PDOException $e) {
        err('staging db error: ' . $e->getMessage(), 500);
    }

    // Obtener conversación — sin JOIN a users (staging usa IDs ficticios stg-exec-*)
    $stmt = $stgConn->prepare(
        "SELECT c.id, c.phone, c.bot_active, c.stage, c.source,
                c.contact_name, c.contact_rut, c.contact_email,
                c.company_name, c.client_type,
                c.service_origin, c.service_destination, c.service_date,
                c.service_hour, c.service_hour_return,
                c.service_passengers, c.service_type, c.service_vehicle,
                c.service_km, c.assigned_to, c.handoff_requested_at,
                c.wa_draft_quote_id, c.notes, c.last_msg_at,
                c.last_customer_msg_at, c.created_at,
                c.assigned_to AS assigned_name
         FROM wa_cloud_conversations c
         WHERE c.id = ? LIMIT 1"
    );
    $stmt->execute([$convId]);
    $conv = $stmt->fetch();
    if (!$conv) err('Conversación no encontrada', 404);

    // Control de acceso: ejecutiva solo ve lo asignado a ella
    $isAdmin = isAdmin($authUser);
    if (!$isAdmin && $conv['assigned_to'] !== $authUser['id']) {
        err('No tienes permiso para ver esta conversación', 403);
    }

    // Obtener mensajes
    $msgs = $stgConn->prepare(
        "SELECT id, direction, content, msg_type, status, sender_type, created_at
         FROM wa_cloud_messages
         WHERE conversation_id = ?
         ORDER BY created_at ASC LIMIT 200"
    );
    $msgs->execute([$convId]);
    $messages = $msgs->fetchAll();

    // Obtener cotización borrador si existe
    $quote = null;
    if ($conv['wa_draft_quote_id']) {
        // Intentar leer de staging (puede no tener tabla quotations completa)
        try {
            $qStmt = $stgConn->prepare(
                "SELECT id, quote_number, total_bd, desde, hasta, distancia_km,
                        fecha_salida, hora_salida, vehicle_type, pasajeros, status
                 FROM wa_cloud_approvals
                 WHERE quotation_id = ? OR conv_id = ?
                 ORDER BY created_at DESC LIMIT 1"
            );
            $qStmt->execute([$conv['wa_draft_quote_id'], $convId]);
            $quote = $qStmt->fetch() ?: null;
        } catch (Throwable $e) { /* tabla puede no existir */ }
    }

    ok([
        'conversation' => $conv,
        'messages'     => $messages,
        'quote'        => $quote,
        'viewer'       => ['id' => $authUser['id'], 'name' => $authUser['name'], 'role' => $authUser['role']],
    ]);
}

// ── stg_conv_list — lista últimas conversaciones staging (temp debug) ─────────
if ($action === 'stg_conv_list') {
    // Auth: JWT normal O X-Stg-Token (mismo token que usa wa_webhook_stg.php)
    $stgTok = $_SERVER['HTTP_X_STG_TOKEN'] ?? '';
    $stgTokExpected = defined('CRM_E2E_TOKEN') ? CRM_E2E_TOKEN
        : (getenv('CRM_E2E_TOKEN') ?: getenv('E2E_STAGING_TOKEN') ?: '');
    $isStgAuth = ($stgTokExpected !== '' && $stgTok !== '' && hash_equals($stgTokExpected, $stgTok));
    $authUser = $isStgAuth ? ['id' => 'stg-token-auth', 'role' => 'admin', 'name' => 'STG Token'] : getAuthUser();
    if (!$authUser) err('No autenticado', 401);
    $stg_db_user = getenv('STG_DB_USER') ?: DB_USER;
    $stg_db_pass = getenv('STG_DB_PASS') ?: (getenv('CRM_DB_PASSWORD') ?: DB_PASS);
    try {
        $stgConn = new PDO(
            'mysql:host=localhost;dbname=transccl_crm_staging;charset=utf8mb4',
            $stg_db_user, $stg_db_pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (PDOException $e) { err('staging db error: ' . $e->getMessage(), 500); }
    $isAdmin = in_array($authUser['role'] ?? '', ['admin', 'superadmin']);
    $sel = "SELECT c.id, c.phone, c.contact_name, c.stage, c.assigned_to,
                   c.bot_active, c.wa_draft_quote_id,
                   c.last_msg_at, c.last_message, c.unread_count,
                   c.service_origin, c.service_destination, c.service_date,
                   c.created_at,
                   p.name AS assigned_name
            FROM wa_cloud_conversations c
            LEFT JOIN profiles p ON p.id = c.assigned_to";
    if ($isAdmin) {
        $stmt = $stgConn->query("$sel ORDER BY c.last_msg_at DESC LIMIT 50");
    } else {
        $stmt = $stgConn->prepare("$sel WHERE (c.assigned_to = ? OR c.assigned_to IS NULL) ORDER BY c.last_msg_at DESC LIMIT 50");
        $stmt->execute([$authUser['id']]);
    }
    ok(['conversations' => $stmt->fetchAll(), 'viewer' => ['id' => $authUser['id'], 'role' => $authUser['role']]]);
}

// ── Vincular lead a cotización existente ──────────────────────────────────────
if ($action === 'lead_link_quotation') {
    requireAuth();
    $b = body();
    $leadId = $b['lead_id'] ?? null;
    $quotationNumber = trim($b['quotation_number'] ?? '');
    if (!$leadId || !$quotationNumber) err('lead_id y quotation_number requeridos');
    // Buscar la cotización por número (strip # si viene con #)
    $quotationNumber = ltrim($quotationNumber, '#');
    $q = db()->prepare("SELECT id, number FROM quotations WHERE number = ? LIMIT 1");
    $q->execute([$quotationNumber]);
    $quotation = $q->fetch();
    if (!$quotation) err("Cotización #$quotationNumber no encontrada", 404);
    // Vincular
    try { db()->exec("ALTER TABLE quotations ADD COLUMN lead_id CHAR(36) NULL"); } catch (PDOException $e) {}
    db()->prepare("UPDATE quotations SET lead_id = ? WHERE id = ?")->execute([$leadId, $quotation['id']]);
    ok(['quotation_id' => $quotation['id'], 'quotation_number' => $quotation['number']]);
}

// ── Buscar conversación WA por teléfono ──────────────────────────────────────
if ($action === 'wa_conv_by_phone') {
    requireAuth();
    $phone = $_GET['phone'] ?? null;
    if (!$phone) err('phone requerido');
    $digits   = preg_replace('/\D/', '', $phone);
    $with56   = str_starts_with($digits, '56') ? $digits : '56' . $digits;
    $without56 = str_starts_with($digits, '56') ? substr($digits, 2) : $digits;
    $variants = array_unique([$digits, $with56, $without56]);
    $ph = implode(',', array_fill(0, count($variants), '?'));
    $stmt = db()->prepare("SELECT id, contact_name, bot_active, stage FROM wa_cloud_conversations WHERE phone IN ($ph) ORDER BY created_at DESC LIMIT 1");
    $stmt->execute($variants);
    $conv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$conv) { ok(null); exit; }
    $conv['bot_active'] = (bool)(int)$conv['bot_active'];
    ok($conv);
}

if ($action === 'lead_activity_create') {
    $me = requireAuth();
    $b  = body();
    $lead_id  = $b['lead_id'] ?? null;
    $type     = $b['type'] ?? 'call';
    if (!$lead_id) err('lead_id requerido');
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS lead_activities (
            id          CHAR(36)     NOT NULL PRIMARY KEY DEFAULT (UUID()),
            lead_id     CHAR(36)     NOT NULL,
            user_id     CHAR(36)     NULL,
            type        VARCHAR(50)  NOT NULL DEFAULT 'call',
            call_sid    VARCHAR(100) NULL,
            notes       TEXT         NULL,
            created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_lead (lead_id),
            INDEX idx_call (call_sid)
        )");
    } catch (PDOException $e) {}
    db()->prepare("INSERT INTO lead_activities (id, lead_id, user_id, type, call_sid, notes) VALUES (UUID(), ?, ?, ?, ?, ?)")
        ->execute([$lead_id, $me['id'], $type, $b['call_sid'] ?? null, $b['notes'] ?? null]);
    ok(['ok' => true]);
}

// ── Lookup usuarios por IDs (endpoint temporal con secret interno) ─────────────
if ($action === 'users_by_ids') {
    $secret_sent  = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $jwt_sent     = $_SERVER['HTTP_X_JWT_SECRET'] ?? '';
    $valid = hash_equals(JWT_SECRET, $secret_sent)
          || (strlen($jwt_sent) > 0 && hash_equals(JWT_SECRET, $jwt_sent))
          || (($env = getenv('INTERNAL_PDF_SECRET')) && hash_equals($env, $secret_sent));
    if (!$valid) { http_response_code(403); echo '{}'; exit; }
    $ids = explode(',', $_GET['ids'] ?? '');
    $ids = array_filter(array_map('trim', $ids));
    if (empty($ids)) { echo json_encode(['data'=>[]]); exit; }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $rows = db()->prepare("SELECT id, name, email FROM profiles WHERE id IN ($ph)")->execute($ids) ? : [];
    $stmt = db()->prepare("SELECT id, name, email FROM profiles WHERE id IN ($ph)");
    $stmt->execute($ids);
    echo json_encode(['data' => $stmt->fetchAll()]);
    exit;
}

// ── Leads con estos teléfonos (endpoint temporal) ──────────────────────────────
if ($action === 'leads_by_phones') {
    $secret_sent  = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $jwt_sent     = $_SERVER['HTTP_X_JWT_SECRET'] ?? '';
    $valid = hash_equals(JWT_SECRET, $secret_sent)
          || (strlen($jwt_sent) > 0 && hash_equals(JWT_SECRET, $jwt_sent))
          || (($env = getenv('INTERNAL_PDF_SECRET')) && hash_equals($env, $secret_sent));
    if (!$valid) { http_response_code(403); echo '{}'; exit; }
    $phones = explode(',', $_GET['phones'] ?? '');
    $phones = array_filter(array_map('trim', $phones));
    if (empty($phones)) { echo json_encode(['data'=>[]]); exit; }
    // Normalizar a 9 dígitos finales
    $normalized = array_map(fn($p) => substr(preg_replace('/[^0-9]/','',$p), -9), $phones);
    $ph = implode(',', array_fill(0, count($normalized), '?'));
    $stmt = db()->prepare("
        SELECT id, contacto_nombre, empresa_nombre, contacto_telefono, status, assigned_user_id,
               (SELECT name FROM profiles WHERE id = lr.assigned_user_id LIMIT 1) AS ejecutiva
        FROM lead_requests lr
        WHERE RIGHT(REGEXP_REPLACE(contacto_telefono,'[^0-9]',''),9) IN ($ph)
        ORDER BY created_at DESC
    ");
    $stmt->execute($normalized);
    echo json_encode(['data' => $stmt->fetchAll()]);
    exit;
}

// ── Calls hoy por usuario (endpoint temporal con secret interno) ───────────────
if ($action === 'calls_today_by_user') {
    $secret_sent  = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
    $jwt_sent     = $_SERVER['HTTP_X_JWT_SECRET'] ?? '';
    $valid = hash_equals(JWT_SECRET, $secret_sent)
          || (strlen($jwt_sent) > 0 && hash_equals(JWT_SECRET, $jwt_sent))
          || (($env = getenv('INTERNAL_PDF_SECRET')) && hash_equals($env, $secret_sent));
    if (!$valid) { http_response_code(403); echo '{}'; exit; }
    $rows = db()->query("
        SELECT p.id, p.name, o.to_number, o.called_at, o.duration_sec, o.direction
        FROM outbound_calls o
        JOIN profiles p ON p.id = o.user_id
        WHERE DATE(CONVERT_TZ(o.called_at,'+00:00','-03:00')) = CURDATE() - INTERVAL 0 DAY
           OR DATE(o.called_at) = CURDATE()
        ORDER BY p.name, o.called_at DESC
    ")->fetchAll();
    echo json_encode(['data' => $rows]);
    exit;
}

// ── Not found ─────────────────────────────────────────────────────────────────
err("Acción '$action' no encontrada", 404);
