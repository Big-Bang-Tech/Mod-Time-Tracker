<?php
/**
 * MOD Tracker - Backend API (MySQL Persistent - Multi-user Independent Tracking)
 */

error_reporting(0);
ini_set('display_errors', 0);

// Hash de contraseñas con coste fijo: igual en PHP 7.4 y 8.x, y el mismo que el hash ficticio
// del login, para que un usuario inexistente no tarde distinto que uno real.
const PASSWORD_ALGO = PASSWORD_BCRYPT;
const PASSWORD_OPTIONS = ['cost' => 12];

// Configuración: prioridad a variables de entorno del servidor; si no existen,
// se lee de config.php (archivo NO versionado, ver config.example.php).
// No se incluyen credenciales por defecto en el código fuente.
$fileConfig = is_file(__DIR__ . '/config.php') ? (include_once __DIR__ . '/config.php') : [];
if (!is_array($fileConfig)) {
    $fileConfig = [];
}

function cfg(string $key, array $fileConfig, ?string $default = null): ?string {
    $env = getenv($key);
    if ($env !== false && $env !== '') {
        return $env;
    }
    if (isset($fileConfig[$key]) && $fileConfig[$key] !== '') {
        return (string)$fileConfig[$key];
    }
    return $default;
}

// Cabeceras de seguridad en todas las respuestas.
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store");
header("X-Frame-Options: DENY");
header("Referrer-Policy: no-referrer");

// CORS: sin comodín. La SPA es del mismo origen y la extensión usa permisos de host, así que no
// necesitan CORS. Solo se devuelve Access-Control-Allow-Origin si el Origin de la petición está en
// ALLOWED_ORIGINS (lista separada por comas, en entorno o config.php).
header("Vary: Origin");
$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (is_string($requestOrigin) && $requestOrigin !== '') {
    foreach (explode(',', (string)cfg('ALLOWED_ORIGINS', $fileConfig, '')) as $allowed) {
        $allowed = rtrim(trim($allowed), '/');
        if ($allowed !== '' && $allowed !== '*' && $allowed === $requestOrigin) {
            header("Access-Control-Allow-Origin: " . $requestOrigin);
            break;
        }
    }
}
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Auth-Token, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$host    = cfg('DB_HOST', $fileConfig);
$port    = cfg('DB_PORT', $fileConfig, '3306');
$db      = cfg('DB_NAME', $fileConfig);
$user    = cfg('DB_USER', $fileConfig);
$pass    = cfg('DB_PASS', $fileConfig);
$charset = cfg('DB_CHARSET', $fileConfig, 'utf8mb4');

if (!$host || !$db || !$user) {
    echo json_encode([
        "error" => "DB_CONFIG_MISSING",
        "details" => "Faltan credenciales de BD. Define variables de entorno (DB_HOST, DB_NAME, DB_USER, DB_PASS) o crea config.php a partir de config.example.php."
    ]);
    exit;
}

try {
    $dsn = "mysql:host=$host;port=$port;dbname=$db;charset=$charset";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $e) {
    // El mensaje real puede incluir host/usuario: solo al log del servidor, nunca al cliente.
    error_log('MOD Tracker: DB_CONNECTION_FAILED: ' . $e->getMessage());
    echo json_encode(["error" => "DB_CONNECTION_FAILED", "details" => "No se pudo conectar con la base de datos."]);
    exit;
}

try {
    // 1. Tabla de Usuarios
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id VARCHAR(50) PRIMARY KEY,
        username VARCHAR(100) UNIQUE,
        password VARCHAR(255),
        role VARCHAR(20),
        avatar_seed VARCHAR(100),
        last_login DATETIME,
        project_order TEXT,
        can_modify_logs TINYINT(1) DEFAULT 1
    ) ENGINE=InnoDB;");
    try { $pdo->exec("ALTER TABLE users ADD COLUMN can_modify_logs TINYINT(1) DEFAULT 1"); } catch (Exception $e) {}

    // 2. Tabla de Proyectos (Metadatos Globales)
    $pdo->exec("CREATE TABLE IF NOT EXISTS projects (
        id VARCHAR(50) PRIMARY KEY, 
        creator_id VARCHAR(50), 
        name VARCHAR(255), 
        category VARCHAR(255), 
        color VARCHAR(50), 
        is_global TINYINT(1) DEFAULT 0, 
        is_active TINYINT(1) DEFAULT 1,
        sort_order INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB;");

    // Asegurar columnas para compatibilidad con versiones previas
    try { $pdo->exec("ALTER TABLE projects ADD COLUMN creator_id VARCHAR(50) AFTER id"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE projects ADD COLUMN is_global TINYINT(1) DEFAULT 0"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE projects ADD COLUMN is_active TINYINT(1) DEFAULT 1"); } catch (Exception $e) {}
    // Global admin order. Backfill (alphabetical) runs only when the column is newly added.
    try {
        $pdo->exec("ALTER TABLE projects ADD COLUMN sort_order INT NOT NULL DEFAULT 0");
        $pdo->exec("SET @i := -1");
        $pdo->exec("UPDATE projects SET sort_order = (@i := @i + 1) ORDER BY name, id");
    } catch (Exception $e) {}

    // 3. NUEVA Tabla de Rastreo Individual por Usuario
    $pdo->exec("CREATE TABLE IF NOT EXISTS user_projects (
        user_id VARCHAR(50),
        project_id VARCHAR(50),
        running_since VARCHAR(50) NULL, 
        current_day_seconds INT DEFAULT 0,
        session_comment VARCHAR(500) NULL,
        hidden_by_user TINYINT(1) DEFAULT 0,
        PRIMARY KEY (user_id, project_id)
    ) ENGINE=InnoDB;");
    try { $pdo->exec("ALTER TABLE user_projects ADD COLUMN session_comment VARCHAR(500) NULL AFTER current_day_seconds"); } catch (Exception $e) {}

    // 4. Tabla de Logs Históricos
    $pdo->exec("CREATE TABLE IF NOT EXISTS logs (
        id VARCHAR(50) PRIMARY KEY, 
        user_id VARCHAR(50), 
        project_id VARCHAR(50), 
        project_name VARCHAR(255), 
        date_str VARCHAR(50), 
        duration_seconds INT, 
        status VARCHAR(50), 
        comment TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB;");
    try { $pdo->exec("ALTER TABLE logs ADD COLUMN comment TEXT NULL AFTER status"); } catch (Exception $e) {}

    // 5. Historial de modificaciones de logs (para que Admin vea ediciones)
    $pdo->exec("CREATE TABLE IF NOT EXISTS log_modification_history (
        id VARCHAR(50) PRIMARY KEY,
        log_id VARCHAR(50) NOT NULL,
        modified_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        modified_by_user_id VARCHAR(50) NOT NULL,
        old_duration_seconds INT NOT NULL,
        new_duration_seconds INT NOT NULL,
        old_date_str VARCHAR(50) NOT NULL,
        new_date_str VARCHAR(50) NOT NULL,
        old_comment TEXT NULL,
        new_comment TEXT NULL,
        INDEX idx_log_id (log_id)
    ) ENGINE=InnoDB;");

    // 6. Sesiones (tokens opacos; solo se guarda sha256 del token)
    $pdo->exec("CREATE TABLE IF NOT EXISTS sessions (
        token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
        user_id VARCHAR(50) NOT NULL,
        created_at DATETIME NOT NULL,
        last_seen DATETIME NOT NULL,
        expires_at DATETIME NOT NULL,
        INDEX idx_sessions_user (user_id),
        INDEX idx_sessions_expires (expires_at)
    ) ENGINE=InnoDB;");

    // 7. Intentos de login fallidos (limitación de fuerza bruta, ver action=login)
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(100) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        attempted_at DATETIME NOT NULL,
        INDEX idx_login_attempts_user (username, attempted_at),
        INDEX idx_login_attempts_ip (ip, attempted_at)
    ) ENGINE=InnoDB;");

    // Usuario Admin por defecto: solo si la tabla de usuarios está vacía (instalación nueva).
    // Si se borra o renombra el Admin en una instalación existente, no reaparece.
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    if ((int)$stmt->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO users (id, username, password, role, avatar_seed, last_login, project_order) VALUES (?,?,?,?,?,?,?)")
            ->execute(['admin-001', 'Admin', password_hash('123456789', PASSWORD_ALGO, PASSWORD_OPTIONS), 'ADMIN', 'admin-default', date('Y-m-d H:i:s'), '[]']);
    }
} catch (Exception $e) {}

// Migración idempotente: hashear contraseñas que aún están en texto plano.
try {
    $legacy = $pdo->query("SELECT id, password FROM users WHERE password NOT LIKE '\$2y\$%' AND password NOT LIKE '\$argon2%'")->fetchAll(PDO::FETCH_ASSOC);
    $upPw = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
    foreach ($legacy as $row) {
        $plain = (string)$row['password'];
        if (password_get_info($plain)['algoName'] === 'unknown') {
            $upPw->execute([password_hash($plain, PASSWORD_ALGO, PASSWORD_OPTIONS), $row['id']]);
        }
    }
} catch (Exception $e) {}

// Comprueba si $modifierId puede modificar/borrar $logId.
// Permite a ADMIN siempre. Permite al dueño solo si users.can_modify_logs = 1.
function canUserModifyLog(PDO $pdo, string $logId, ?string $modifierId): bool {
    if (!$modifierId) return false;
    $u = $pdo->prepare("SELECT role, can_modify_logs FROM users WHERE id = ?");
    $u->execute([$modifierId]);
    $userRow = $u->fetch(PDO::FETCH_ASSOC);
    if (!$userRow) return false;
    if (($userRow['role'] ?? '') === 'ADMIN') return true;
    $l = $pdo->prepare("SELECT user_id FROM logs WHERE id = ?");
    $l->execute([$logId]);
    $logRow = $l->fetch(PDO::FETCH_ASSOC);
    if (!$logRow) return false;
    if ($logRow['user_id'] !== $modifierId) return false;
    return (int)($userRow['can_modify_logs'] ?? 1) === 1;
}

// Columnas de usuario seguras para devolver al cliente (nunca incluir password).
const USER_PUBLIC_COLUMNS = "id, username, role, avatar_seed, last_login, project_order, can_modify_logs";

function jsonError(int $code, string $err, string $details): void {
    http_response_code($code);
    echo json_encode(["error" => $err, "details" => $details]);
    exit;
}

// Token de la petición. Un Bearer válido en Authorization gana; si no lo hay (Plesk/FastCGI puede
// quitar Authorization, o el host usa HTTP Basic y Authorization lleva "Basic ..."), se usa X-Auth-Token.
function readToken(): ?string {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($auth === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strtolower((string)$name) === 'authorization') { $auth = (string)$value; break; }
        }
    }
    if ($auth !== '' && preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($auth), $m)) {
        return strtolower($m[1]);
    }
    $x = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    if (is_string($x) && preg_match('/^[a-f0-9]{64}$/', $x)) return $x;
    return null;
}

// Sesión válida (idle 7d + absoluta 30d, reloj UTC en SQL) con rol vivo desde users.
function currentSession(PDO $pdo): ?array {
    $token = readToken();
    if ($token === null) return null;
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare("SELECT u.id, u.username, u.role FROM sessions s JOIN users u ON u.id = s.user_id
        WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP() AND s.last_seen > UTC_TIMESTAMP() - INTERVAL 7 DAY");
    $stmt->execute([$hash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $pdo->prepare("UPDATE sessions SET last_seen = UTC_TIMESTAMP() WHERE token_hash = ? AND last_seen < UTC_TIMESTAMP() - INTERVAL 5 MINUTE")->execute([$hash]);
    $row['token_hash'] = $hash;
    return $row;
}

function requireSession(PDO $pdo): array {
    $s = currentSession($pdo);
    if (!$s) jsonError(401, "UNAUTHENTICATED", "Sesión no válida o caducada.");
    return $s;
}

function createSession(PDO $pdo, string $userId): string {
    $token = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO sessions (token_hash, user_id, created_at, last_seen, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 30 DAY)")
        ->execute([hash('sha256', $token), $userId]);
    return $token;
}

// Borra las sesiones del usuario salvo $keepHash (null = todas).
function revokeOtherSessions(PDO $pdo, string $userId, ?string $keepHash): void {
    if ($keepHash === null) {
        $pdo->prepare("DELETE FROM sessions WHERE user_id = ?")->execute([$userId]);
    } else {
        $pdo->prepare("DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?")->execute([$userId, $keepHash]);
    }
}

// password_verify si el valor almacenado es un hash; hash_equals si es texto plano heredado.
function verifyPassword(string $plain, string $stored): bool {
    if (password_get_info($stored)['algoName'] !== 'unknown') {
        return password_verify($plain, $stored);
    }
    return hash_equals($stored, $plain);
}

function forbidden(string $details = "No tienes permiso para realizar esta operación."): void {
    jsonError(403, "FORBIDDEN", $details);
}

// Cuerpo JSON de la petición: debe ser un objeto ({...}); cualquier otra cosa es 400 INVALID_BODY.
function readJsonObject(): array {
    $raw = (string)file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data) || substr(ltrim($raw), 0, 1) !== '{') {
        jsonError(400, "INVALID_BODY", "El cuerpo de la petición debe ser un objeto JSON.");
    }
    return $data;
}

// Cancela la transacción abierta (si la hay) y responde con error.
function abortWith(PDO $pdo, int $code, string $err, string $details): void {
    if ($pdo->inTransaction()) $pdo->rollBack();
    jsonError($code, $err, $details);
}

// Duración en segundos: entero (o decimal sin fracción) entre 0 y 86400; null si no es válida.
function validDuration($v): ?int {
    if (is_string($v) && preg_match('/^\d{1,6}$/', $v)) $v = (int)$v;
    if (is_float($v) && is_finite($v) && floor($v) === $v) $v = (int)$v;
    if (!is_int($v) || $v < 0 || $v > 86400) return null;
    return $v;
}

// Fecha de un log: YYYY-MM-DD, o el formato toDateString ("Thu Dec 11 2026") que la SPA y el cron
// ya guardan en logs.date_str. Se guarda tal cual se recibe.
function validLogDate($v): bool {
    if (!is_string($v)) return false;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    return (bool)preg_match('/^(Mon|Tue|Wed|Thu|Fri|Sat|Sun) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) (0[1-9]|[12]\d|3[01]) \d{4}$/', $v);
}

function userExists(PDO $pdo, string $id): bool {
    $st = $pdo->prepare("SELECT 1 FROM users WHERE id = ?");
    $st->execute([$id]);
    return (bool)$st->fetchColumn();
}

// Límite de login en una ventana de 15 min:
// - 5 fallos para el mismo usuario desde la misma IP bloquean ese par. Va por par y no solo por
//   usuario para que un tercero no pueda dejar bloqueada una cuenta ajena (p. ej. "Admin").
// - 50 fallos desde una IP bloquean esa IP. Es más alto porque muchos usuarios pueden compartir IP
//   (oficina con NAT, proxy delante del servidor) y los despistes de unos no deben bloquear a todos.
const LOGIN_MAX_FAILURES = 5;
const LOGIN_MAX_FAILURES_PER_IP = 50;
const LOGIN_WINDOW_MINUTES = 15;

function loginFailureCount(PDO $pdo, string $ip, ?string $username = null): int {
    $sql = "SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND attempted_at > UTC_TIMESTAMP() - INTERVAL " . LOGIN_WINDOW_MINUTES . " MINUTE";
    $params = [substr($ip, 0, 45)];
    if ($username !== null) {
        $sql .= " AND username = ?";
        $params[] = $username;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
}

// Clave única del contador por usuario: la misma normalización (minúsculas + 100 caracteres) al
// registrar, contar y borrar, para que nombres largos o no ASCII no esquiven el límite.
function loginKey(string $username): string {
    if (function_exists('mb_strtolower')) {
        return mb_substr(mb_strtolower($username, 'UTF-8'), 0, 100, 'UTF-8');
    }
    return substr(strtolower($username), 0, 100);
}

function recordLoginFailure(PDO $pdo, string $username, string $ip): void {
    try {
        $pdo->prepare("INSERT INTO login_attempts (username, ip, attempted_at) VALUES (?, ?, UTC_TIMESTAMP())")
            ->execute([loginKey($username), substr($ip, 0, 45)]);
    } catch (Exception $e) {}
}

$action = $_GET['action'] ?? 'status';

// S1: toda acción exige sesión salvo status, login, logout (idempotente) y cron_autosave
// (que se protege con CRON_SECRET). Las acciones desconocidas también pasan por la puerta.
$sess = null;
if (!in_array($action, ['status', 'login', 'logout', 'cron_autosave'], true)) {
    $sess = requireSession($pdo);
}
$isAdmin = $sess !== null && $sess['role'] === 'ADMIN';

switch($action) {
    case 'status':
        echo json_encode(["status" => "online", "db" => "ok", "server_time" => date('c')]);
        break;

    case 'get_users':
        // Admin ve todos los usuarios; un usuario normal solo el suyo.
        if ($isAdmin) {
            echo json_encode($pdo->query("SELECT " . USER_PUBLIC_COLUMNS . " FROM users")->fetchAll());
        } else {
            $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
            $stmt->execute([$sess['id']]);
            echo json_encode($stmt->fetchAll());
        }
        break;

    case 'login':
        $data = json_decode(file_get_contents('php://input'), true);
        $u = (is_array($data) && isset($data['username']) && is_string($data['username'])) ? $data['username'] : '';
        $p = (is_array($data) && isset($data['password']) && is_string($data['password'])) ? $data['password'] : '';
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        // Bloqueo antes de verificar la contraseña: un intento bloqueado no se registra ni se evalúa,
        // así que el bloqueo caduca solo cuando los fallos salen de la ventana de 15 minutos.
        if (loginFailureCount($pdo, $ip, loginKey($u)) >= LOGIN_MAX_FAILURES
            || loginFailureCount($pdo, $ip) >= LOGIN_MAX_FAILURES_PER_IP) {
            header("Retry-After: " . (LOGIN_WINDOW_MINUTES * 60));
            jsonError(429, "TOO_MANY_ATTEMPTS", "Demasiados intentos fallidos. Inténtalo de nuevo en unos minutos.");
        }
        $stmt = $pdo->prepare("SELECT id, password FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1");
        $stmt->execute([$u]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            // Mismo coste que un usuario real para no revelar su existencia por tiempos
            password_verify($p, '$2y$12$wXeXQ/KMypO16SWXXFllvOhriHeRE3BFRtyalM81ySBnfXruRtyRa');
            recordLoginFailure($pdo, $u, $ip);
            jsonError(401, "INVALID_CREDENTIALS", "Usuario o contraseña incorrectos.");
        }
        $stored = (string)$row['password'];
        if ($u === '' || !verifyPassword($p, $stored)) {
            recordLoginFailure($pdo, $u, $ip);
            jsonError(401, "INVALID_CREDENTIALS", "Usuario o contraseña incorrectos.");
        }
        // Un login correcto borra solo los fallos de ESE usuario desde ESA IP: quien acierta la
        // contraseña no queda penalizado por sus despistes, pero los fallos contra otras cuentas
        // siguen contando para la IP, así que entrar con una cuenta propia no "resetea" un ataque.
        try {
            $pdo->prepare("DELETE FROM login_attempts WHERE (username = ? AND ip = ?) OR attempted_at <= UTC_TIMESTAMP() - INTERVAL 1 DAY")->execute([loginKey($u), substr($ip, 0, 45)]);
        } catch (Exception $e) {}
        if (password_get_info($stored)['algoName'] === 'unknown' || password_needs_rehash($stored, PASSWORD_ALGO, PASSWORD_OPTIONS)) {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($p, PASSWORD_ALGO, PASSWORD_OPTIONS), $row['id']]);
        }
        $pdo->prepare("UPDATE users SET last_login = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $row['id']]);
        $pdo->prepare("DELETE FROM sessions WHERE expires_at <= UTC_TIMESTAMP() OR last_seen <= UTC_TIMESTAMP() - INTERVAL 7 DAY")->execute();
        $token = createSession($pdo, $row['id']);
        $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
        $stmt->execute([$row['id']]);
        echo json_encode(["token" => $token, "user" => $stmt->fetch(PDO::FETCH_ASSOC)]);
        break;

    case 'logout':
        $token = readToken();
        if ($token !== null) {
            $pdo->prepare("DELETE FROM sessions WHERE token_hash = ?")->execute([hash('sha256', $token)]);
        }
        echo json_encode(["status" => "ok"]);
        break;

    case 'me':
        $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
        $stmt->execute([$sess['id']]);
        echo json_encode(["user" => $stmt->fetch(PDO::FETCH_ASSOC)]);
        break;

    case 'save_user':
        $actor = $sess;
        $data = readJsonObject();
        if (!isset($data['id']) || !is_string($data['id']) || $data['id'] === '') {
            jsonError(400, "ID_REQUIRED", "Falta el id de usuario.");
        }
        if (isset($data['role']) && (!is_string($data['role']) || !in_array($data['role'], ['ADMIN', 'USER'], true))) {
            jsonError(400, "INVALID_INPUT", "El rol debe ser ADMIN o USER.");
        }
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$data['id']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // Fusionar el payload sobre la fila almacenada (campo ausente = conservar)
        $newPassword = (isset($data['password']) && is_string($data['password']) && $data['password'] !== '') ? $data['password'] : null;
        $merged = [
            'username' => isset($data['username']) ? (string)$data['username'] : ($existing['username'] ?? ''),
            'role' => isset($data['role']) ? (string)$data['role'] : ($existing['role'] ?? 'USER'),
            'avatar_seed' => isset($data['avatarSeed']) ? (string)$data['avatarSeed'] : ($existing['avatar_seed'] ?? $data['id']),
            'can_modify_logs' => isset($data['canModifyLogs']) ? ($data['canModifyLogs'] ? 1 : 0) : (int)($existing['can_modify_logs'] ?? 1),
            'project_order' => isset($data['projectOrder']) ? json_encode($data['projectOrder']) : ($existing['project_order'] ?? '[]'),
        ];

        $usernameChanged = $existing && $merged['username'] !== $existing['username'];
        $otherChanged = $existing && (
            $merged['role'] !== $existing['role']
            || $merged['avatar_seed'] !== $existing['avatar_seed']
            || $merged['can_modify_logs'] !== (int)($existing['can_modify_logs'] ?? 1)
        );
        $sensitive = !$existing || $newPassword !== null || $usernameChanged || $otherChanged;

        if (!$sensitive) {
            // Solo project_order: requiere sesión; un no-admin solo puede tocar el suyo
            if ($actor['role'] !== 'ADMIN' && (!$existing || $actor['id'] !== $existing['id'])) {
                jsonError(403, "FORBIDDEN", "No tienes permiso para realizar esta operación.");
            }
            $pdo->prepare("UPDATE users SET project_order = ? WHERE id = ?")->execute([$merged['project_order'], $data['id']]);
        } else {
            $isSelf = $existing && $actor['id'] === $existing['id'];
            if ($actor['role'] === 'ADMIN') {
                if ($isSelf && $merged['role'] !== 'ADMIN') {
                    jsonError(403, "FORBIDDEN", "Un administrador no puede quitarse a sí mismo el rol ADMIN.");
                }
            } else {
                $onlyPassword = $existing && !$usernameChanged && !$otherChanged;
                if (!($isSelf && $onlyPassword)) {
                    jsonError(403, "FORBIDDEN", "No tienes permiso para realizar esta operación.");
                }
            }
            if (!$existing && $newPassword === null) {
                jsonError(400, "PASSWORD_REQUIRED", "La contraseña es obligatoria al crear un usuario.");
            }
            if ($newPassword !== null && $existing && $isSelf) {
                $cur = (isset($data['currentPassword']) && is_string($data['currentPassword']) && $data['currentPassword'] !== '') ? $data['currentPassword'] : null;
                if ($cur === null && $actor['role'] !== 'ADMIN') {
                    jsonError(401, "INVALID_CREDENTIALS", "Se requiere la contraseña actual.");
                }
                if ($cur !== null && !verifyPassword($cur, (string)$existing['password'])) {
                    jsonError(401, "INVALID_CREDENTIALS", "La contraseña actual no es correcta.");
                }
            }
            $finalPassword = $newPassword !== null ? password_hash($newPassword, PASSWORD_ALGO, PASSWORD_OPTIONS) : $existing['password'];
            $pdo->prepare("INSERT INTO users (id, username, password, role, avatar_seed, last_login, project_order, can_modify_logs) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE username=VALUES(username), password=VALUES(password), role=VALUES(role), avatar_seed=VALUES(avatar_seed), project_order=VALUES(project_order), can_modify_logs=VALUES(can_modify_logs)")
                ->execute([$data['id'], $merged['username'], $finalPassword, $merged['role'], $merged['avatar_seed'], $existing['last_login'] ?? null, $merged['project_order'], $merged['can_modify_logs']]);
            if ($newPassword !== null && $existing) {
                revokeOtherSessions($pdo, $existing['id'], $isSelf ? $actor['token_hash'] : null);
            }
        }
        $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
        $stmt->execute([$data['id']]);
        echo json_encode(["status" => "ok", "user" => $stmt->fetch(PDO::FETCH_ASSOC)]);
        break;

    case 'get_projects':
        // Con userId (forzado al propio para un no-admin): proyectos visibles para ese usuario
        // (globales + personales suyos) con su estado de cronómetro. Admin sin userId: todos.
        $requestUserId = (isset($_GET['userId']) && is_string($_GET['userId']) && $_GET['userId'] !== '') ? $_GET['userId'] : null;
        if (!$isAdmin) {
            if ($requestUserId !== null && $requestUserId !== $sess['id']) forbidden();
            $requestUserId = $sess['id'];
        }
        $visible = $requestUserId === null ? '' : 'AND (p.is_global = 1 OR p.creator_id = ?)';
        $stmt = $pdo->prepare("
            SELECT 
                p.*, 
                up.running_since, 
                up.current_day_seconds,
                up.session_comment,
                up.hidden_by_user
            FROM projects p
            LEFT JOIN user_projects up ON p.id = up.project_id AND up.user_id = ?
            WHERE p.is_active = 1 $visible
            ORDER BY p.sort_order ASC, p.name ASC
        ");
        $stmt->execute($requestUserId === null ? ['none'] : [$requestUserId, $requestUserId]);
        echo json_encode($stmt->fetchAll());
        break;

    case 'save_project':
        $data = readJsonObject();
        $pid = $data['id'] ?? null;
        if (!is_string($pid) || $pid === '') jsonError(400, "INVALID_INPUT", "Falta el id del proyecto.");
        // userId del payload = dueño de la fila de cronómetro. Sin userId no se toca ningún cronómetro.
        $timerUser = (isset($data['userId']) && $data['userId'] !== '') ? $data['userId'] : null;
        $payloadCreator = (isset($data['creatorId']) && $data['creatorId'] !== '') ? $data['creatorId'] : null;
        if (($timerUser !== null && !is_string($timerUser)) || ($payloadCreator !== null && !is_string($payloadCreator))) {
            jsonError(400, "INVALID_INPUT", "userId y creatorId deben ser cadenas.");
        }
        if (!$isAdmin && (($timerUser !== null && $timerUser !== $sess['id']) || ($payloadCreator !== null && $payloadCreator !== $sess['id']))) {
            forbidden();
        }
        $hasName = isset($data['name']) && $data['name'] !== null && $data['name'] !== '' && $data['name'] !== 'null';
        $category = isset($data['category']) ? (string)$data['category'] : null;
        $color = isset($data['color']) ? (string)$data['color'] : null;

        try {
            $pdo->beginTransaction();
            $stmtE = $pdo->prepare("SELECT creator_id, is_global FROM projects WHERE id = ? FOR UPDATE");
            $stmtE->execute([$pid]);
            $proj = $stmtE->fetch(PDO::FETCH_ASSOC);

            if ($proj) {
                $owned = $proj['creator_id'] !== null && $proj['creator_id'] === $sess['id'];
                $isGlobalNow = (int)$proj['is_global'] === 1;
                if (!$isAdmin && !$isGlobalNow && !$owned) {
                    abortWith($pdo, 403, "FORBIDDEN", "No tienes permiso para realizar esta operación.");
                }
                // Sin name solo se toca el cronómetro del llamante, nunca los metadatos.
                if ($hasName) {
                    if ($isAdmin) {
                        // Solo un admin cambia el ámbito: global, personal de un usuario o traspaso.
                        $newGlobal = isset($data['isGlobal']) ? ($data['isGlobal'] ? 1 : 0) : (int)$proj['is_global'];
                        $owner = $proj['creator_id'];
                        if ($newGlobal === 0) {
                            $owner = $payloadCreator ?? $proj['creator_id'];
                            if ($owner === null || $owner === '') {
                                abortWith($pdo, 400, "INVALID_INPUT", "Un proyecto personal necesita un propietario (creatorId).");
                            }
                            if (!userExists($pdo, $owner)) {
                                abortWith($pdo, 400, "INVALID_INPUT", "El propietario indicado no existe.");
                            }
                        }
                        $active = isset($data['isActive']) ? (($data['isActive'] === false) ? 0 : 1) : null;
                        $pdo->prepare("UPDATE projects SET name = ?, category = COALESCE(?, category), color = COALESCE(?, color), is_global = ?, creator_id = ?, is_active = COALESCE(?, is_active) WHERE id = ?")
                            ->execute([$data['name'], $category, $color, $newGlobal, $owner, $active, $pid]);
                    } elseif ($owned && !$isGlobalNow) {
                        // El dueño edita solo nombre/categoría/color; is_global, is_active y dueño no se tocan.
                        $pdo->prepare("UPDATE projects SET name = ?, category = COALESCE(?, category), color = COALESCE(?, color) WHERE id = ?")
                            ->execute([$data['name'], $category, $color, $pid]);
                    }
                }
            } else {
                // Proyecto nuevo. Un no-admin solo crea personales suyos y activos, diga lo que diga el payload.
                if ($isAdmin) {
                    $newGlobal = ($hasName && isset($data['isGlobal']) && $data['isGlobal']) ? 1 : 0;
                    $owner = $payloadCreator ?? $timerUser ?? $sess['id'];
                    if ($newGlobal === 0 && !userExists($pdo, $owner)) {
                        abortWith($pdo, 400, "INVALID_INPUT", "El propietario indicado no existe.");
                    }
                    $active = ($hasName && isset($data['isActive']) && $data['isActive'] === false) ? 0 : 1;
                } else {
                    $newGlobal = 0;
                    $owner = $sess['id'];
                    $active = 1;
                }
                // Los proyectos nuevos van los primeros en el orden de admin; los existentes nunca tocan sort_order
                $nextSort = (int)$pdo->query("SELECT COALESCE(MIN(sort_order), 0) - 1 FROM projects")->fetchColumn();
                $pdo->prepare("INSERT INTO projects (id, creator_id, name, category, color, is_global, is_active, sort_order) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id = id")
                    ->execute([
                        $pid,
                        $owner,
                        $hasName ? $data['name'] : 'Temporal',
                        $hasName ? ($category ?? 'General') : 'General',
                        $hasName ? ($color ?? 'vibrant-blue') : 'vibrant-blue',
                        $newGlobal,
                        $active,
                        $nextSort
                    ]);
            }

            if ($timerUser !== null) {
                // running_since=VALUES(running_since) para que null pare el cronómetro (reset/pausa)
                $stmtUP = $pdo->prepare("INSERT INTO user_projects (user_id, project_id, running_since, current_day_seconds, session_comment, hidden_by_user) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE running_since=VALUES(running_since), current_day_seconds=VALUES(current_day_seconds), session_comment=COALESCE(VALUES(session_comment), session_comment), hidden_by_user=VALUES(hidden_by_user)");
                $stmtUP->execute([
                    $timerUser,
                    $pid,
                    $data['runningSince'] ?? null,
                    $data['currentDaySeconds'] ?? 0,
                    $data['sessionComment'] ?? null,
                    isset($data['isHiddenForUser']) ? ($data['isHiddenForUser'] ? 1 : 0) : 0
                ]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError(500, "SAVE_FAILED", "No se pudo guardar el proyecto.");
        }
        echo json_encode(["status" => "ok"]);
        break;

    case 'update_log':
        $data = readJsonObject();
        $logId = (isset($data['id']) && is_string($data['id'])) ? $data['id'] : '';
        if ($logId === '') jsonError(400, "INVALID_INPUT", "Falta el id del registro.");
        // El modificador es siempre el usuario de la sesión; un modifiedByUserId ajeno solo vale para admin y se ignora.
        if (!$isAdmin && isset($data['modifiedByUserId']) && $data['modifiedByUserId'] !== $sess['id']) forbidden();
        $modifiedByUserId = $sess['id'];
        if (!canUserModifyLog($pdo, $logId, $modifiedByUserId)) {
            forbidden("El usuario no tiene permiso para modificar este registro.");
        }
        $newDuration = validDuration($data['durationSeconds'] ?? null);
        $newDate = $data['date'] ?? null;
        if ($newDuration === null || !validLogDate($newDate)) {
            jsonError(400, "INVALID_INPUT", "durationSeconds debe ser un entero entre 0 y 86400 y date una fecha válida (YYYY-MM-DD).");
        }
        $newComment = isset($data['comment']) ? (string)$data['comment'] : null;
        $current = $pdo->prepare("SELECT duration_seconds, date_str, comment FROM logs WHERE id = ?");
        $current->execute([$logId]);
        $row = $current->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            // Sufijo aleatorio: dos ediciones del mismo log en el mismo segundo no deben chocar en la clave primaria
            $histId = 'HIST-' . $logId . '-' . time() . '-' . bin2hex(random_bytes(2));
            $ins = $pdo->prepare("INSERT INTO log_modification_history (id, log_id, modified_by_user_id, old_duration_seconds, new_duration_seconds, old_date_str, new_date_str, old_comment, new_comment) VALUES (?,?,?,?,?,?,?,?,?)");
            $ins->execute([$histId, $logId, $modifiedByUserId, (int)$row['duration_seconds'], $newDuration, $row['date_str'], $newDate, $row['comment'], $newComment]);
        }
        $stmt = $pdo->prepare("UPDATE logs SET duration_seconds = ?, date_str = ?, comment = ? WHERE id = ?");
        $stmt->execute([$newDuration, $newDate, $newComment, $logId]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_project':
        if (!$isAdmin) forbidden("Solo un administrador puede eliminar proyectos.");
        $id = $_GET['id'] ?? '';
        if ($id) {
            $pdo->beginTransaction();
            $pdo->prepare("DELETE FROM logs WHERE project_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM user_projects WHERE project_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM projects WHERE id = ?")->execute([$id]);
            $pdo->commit();
            echo json_encode(["status" => "ok"]);
        } else {
            echo json_encode(["error" => "ID_REQUIRED"]);
        }
        break;

    case 'get_logs':
        // Un usuario solo ve sus logs (userId ajeno = 403); admin ve todos o los de un usuario.
        $userId = (isset($_GET['userId']) && is_string($_GET['userId']) && $_GET['userId'] !== '') ? $_GET['userId'] : null;
        if (!$isAdmin) {
            if ($userId !== null && $userId !== $sess['id']) forbidden();
            $userId = $sess['id'];
        }
        if ($userId !== null) {
            $stmt = $pdo->prepare("SELECT * FROM logs WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->execute([$userId]);
            echo json_encode($stmt->fetchAll());
        } else {
            echo json_encode($pdo->query("SELECT * FROM logs ORDER BY created_at DESC")->fetchAll());
        }
        break;

    case 'save_log':
        $data = readJsonObject();
        foreach (['id', 'projectId'] as $k) {
            if (!isset($data[$k]) || !is_string($data[$k]) || $data[$k] === '') {
                jsonError(400, "INVALID_INPUT", "Falta el campo obligatorio $k.");
            }
        }
        $duration = validDuration($data['durationSeconds'] ?? null);
        if ($duration === null || !validLogDate($data['date'] ?? null)) {
            jsonError(400, "INVALID_INPUT", "durationSeconds debe ser un entero entre 0 y 86400 y date una fecha válida (YYYY-MM-DD).");
        }
        // user_id es el usuario de la sesión; solo un admin puede registrar el log a nombre de otro.
        $logUser = $sess['id'];
        if (isset($data['userId']) && $data['userId'] !== '' && $data['userId'] !== $sess['id']) {
            if (!$isAdmin) forbidden();
            if (!is_string($data['userId'])) jsonError(400, "INVALID_INPUT", "userId debe ser una cadena.");
            $logUser = $data['userId'];
        }
        // El proyecto debe ser visible para el dueño del log (global o personal suyo); un admin puede
        // usar cualquiera. El nombre guardado sale del proyecto, no del payload.
        $stmtP = $pdo->prepare("SELECT id, name, is_global, creator_id FROM projects WHERE id = ?");
        $stmtP->execute([$data['projectId']]);
        $logProject = $stmtP->fetch(PDO::FETCH_ASSOC);
        if (!$isAdmin && (!$logProject || ((int)$logProject['is_global'] !== 1 && $logProject['creator_id'] !== $logUser))) {
            forbidden("No puedes registrar tiempo en este proyecto.");
        }
        // Id y nombre canónicos de la fila: la comparación de la BD ignora mayúsculas, el cliente no.
        $projectId = $logProject ? $logProject['id'] : $data['projectId'];
        $projectName = $logProject ? $logProject['name'] : (isset($data['projectName']) ? (string)$data['projectName'] : null);
        $stmt = $pdo->prepare("INSERT INTO logs (id, user_id, project_id, project_name, date_str, duration_seconds, status, comment) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$data['id'], $logUser, $projectId, $projectName, $data['date'], $duration, $data['status'] ?? 'NORMAL', isset($data['comment']) ? (string)$data['comment'] : null]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_log':
        $id = $_GET['id'] ?? '';
        if (!$id) { echo json_encode(["error" => "ID_REQUIRED"]); break; }
        // El modificador es la sesión; un modifiedByUserId ajeno solo es 403 para no-admin.
        if (!$isAdmin && isset($_GET['modifiedByUserId']) && $_GET['modifiedByUserId'] !== $sess['id']) forbidden();
        if (!canUserModifyLog($pdo, $id, $sess['id'])) {
            forbidden("El usuario no tiene permiso para borrar este registro.");
        }
        $stmt = $pdo->prepare("DELETE FROM logs WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_user':
        $actor = $sess;
        if ($actor['role'] !== 'ADMIN') jsonError(403, "FORBIDDEN", "Solo un administrador puede eliminar usuarios.");
        $data = readJsonObject();
        $id = (isset($data['id']) && is_string($data['id'])) ? $data['id'] : '';
        if (!$id) jsonError(400, "ID_REQUIRED", "Falta el id de usuario.");
        if ($actor['id'] === $id) jsonError(403, "FORBIDDEN", "No puedes eliminar tu propia cuenta.");
        $pdo->beginTransaction();
        // Borrar historial de modificaciones de los logs del usuario, luego sus datos
        $pdo->prepare("DELETE h FROM log_modification_history h JOIN logs l ON l.id = h.log_id WHERE l.user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM logs WHERE user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM user_projects WHERE user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM sessions WHERE user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        $pdo->commit();
        echo json_encode(["status" => "ok"]);
        break;

    case 'reorder_projects':
        $actor = $sess;
        if ($actor['role'] !== 'ADMIN') jsonError(403, "FORBIDDEN", "Solo un administrador puede reordenar proyectos.");
        $data = readJsonObject();
        $ids = $data['orderedIds'] ?? null;
        if (!is_array($ids) || array_values($ids) !== $ids || count($ids) === 0 || count($ids) > 1000
            || count($ids) !== count(array_unique($ids))) {
            jsonError(400, "INVALID_ORDER", "orderedIds debe ser una lista no vacía de ids únicos.");
        }
        foreach ($ids as $v) {
            if (!is_string($v)) jsonError(400, "INVALID_ORDER", "orderedIds debe contener solo cadenas.");
        }
        try {
            $pdo->beginTransaction();
            // Previous order (all projects, incl. inactive) to place omitted ids after the listed ones
            $existing = $pdo->query("SELECT id FROM projects ORDER BY sort_order ASC, name ASC")->fetchAll(PDO::FETCH_COLUMN);
            $known = array_flip($existing);
            $final = array_values(array_filter($ids, fn($id) => isset($known[$id])));
            $listed = array_flip($final);
            foreach ($existing as $id) {
                if (!isset($listed[$id])) $final[] = $id;
            }
            $upd = $pdo->prepare("UPDATE projects SET sort_order = ? WHERE id = ?");
            foreach ($final as $pos => $id) {
                $upd->execute([$pos, $id]);
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError(500, "REORDER_FAILED", "No se pudo guardar el orden.");
        }
        echo json_encode(["status" => "ok"]);
        break;

    case 'cron_autosave':
        // Guardado automático de fin de día (pensado para un cron a las 23:59).
        // Vuelca a `logs` el tiempo acumulado de cada usuario/proyecto y resetea los
        // contadores, de modo que nada se pierda aunque nadie tenga la app abierta.
        // Protegido con un token secreto (CRON_SECRET).
        $expectedToken = cfg('CRON_SECRET', $fileConfig, '');
        $providedToken = $_GET['token'] ?? '';
        if ($expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            http_response_code(403);
            echo json_encode(["error" => "FORBIDDEN", "details" => "Token de cron inválido o CRON_SECRET no configurado."]);
            break;
        }
        // Fecha del día que se cierra, en el mismo formato que usa el frontend (toDateString).
        // Se puede forzar con &date=... ; por defecto la fecha actual del servidor.
        $dateStr = $_GET['date'] ?? date('D M d Y');
        $nowMillis = (int) round(microtime(true) * 1000);

        $rows = $pdo->query("
            SELECT up.user_id, up.project_id, up.running_since, up.current_day_seconds,
                   up.session_comment, p.name AS project_name
            FROM user_projects up
            JOIN projects p ON p.id = up.project_id
            WHERE up.current_day_seconds > 0 OR up.running_since IS NOT NULL
        ")->fetchAll();

        $committed = 0;
        $pdo->beginTransaction();
        foreach ($rows as $r) {
            $seconds = (int) $r['current_day_seconds'];
            // Si el cronómetro estaba en marcha, sumar el tiempo transcurrido desde el arranque
            if (!empty($r['running_since'])) {
                $start = (int) $r['running_since'];
                if ($start > 0 && $nowMillis > $start) {
                    $seconds += intdiv($nowMillis - $start, 1000);
                }
            }
            if ($seconds <= 0) { continue; }

            $logId = 'AUTO-' . bin2hex(random_bytes(6)) . '-' . $committed;
            $ins = $pdo->prepare("INSERT INTO logs (id, user_id, project_id, project_name, date_str, duration_seconds, status, comment) VALUES (?,?,?,?,?,?,?,?)");
            $ins->execute([$logId, $r['user_id'], $r['project_id'], $r['project_name'], $dateStr, $seconds, 'NORMAL', $r['session_comment'] ?? null]);

            $upd = $pdo->prepare("UPDATE user_projects SET running_since = NULL, current_day_seconds = 0, session_comment = NULL WHERE user_id = ? AND project_id = ?");
            $upd->execute([$r['user_id'], $r['project_id']]);
            $committed++;
        }
        $pdo->commit();
        echo json_encode(["status" => "ok", "committed" => $committed, "date" => $dateStr]);
        break;

    case 'get_log_modification_history':
        if (!$isAdmin) forbidden("Solo un administrador puede ver el historial de modificaciones.");
        $logId = $_GET['logId'] ?? '';
        if (!$logId) { echo json_encode([]); break; }
        $stmt = $pdo->prepare("SELECT id, log_id, modified_at, modified_by_user_id, old_duration_seconds, new_duration_seconds, old_date_str, new_date_str, old_comment, new_comment FROM log_modification_history WHERE log_id = ? ORDER BY modified_at DESC");
        $stmt->execute([$logId]);
        echo json_encode($stmt->fetchAll());
        break;

    default:
        http_response_code(404);
        echo json_encode(["error" => "Acción no válida"]);
        break;
}
?>