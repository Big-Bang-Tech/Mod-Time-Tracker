<?php
/**
 * MOD Tracker - Backend API (MySQL Persistent - Multi-user Independent Tracking)
 */

error_reporting(0);
ini_set('display_errors', 0);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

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
    echo json_encode(["error" => "DB_CONNECTION_FAILED", "details" => $e->getMessage()]);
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

    // Usuario Admin por defecto
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = 'Admin'");
    $stmt->execute();
    if ($stmt->fetchColumn() == 0) {
        $pdo->prepare("INSERT INTO users (id, username, password, role, avatar_seed, last_login, project_order) VALUES (?,?,?,?,?,?,?)")
            ->execute(['admin-001', 'Admin', '123456789', 'ADMIN', 'admin-default', date('Y-m-d H:i:s'), '[]']);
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

// Verifica {username, password}: usuario sin distinguir mayúsculas, password exacta (hash_equals).
// Devuelve la fila (id, username, role) sin password, o null si no es válido.
function verifyActor(PDO $pdo, $actor): ?array {
    if (!is_array($actor) || !isset($actor['username'], $actor['password'])
        || !is_string($actor['username']) || !is_string($actor['password'])) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT id, username, password, role FROM users WHERE LOWER(username) = LOWER(?) LIMIT 1");
    $stmt->execute([$actor['username']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || !hash_equals((string)$row['password'], $actor['password'])) {
        return null;
    }
    unset($row['password']);
    return $row;
}

$action = $_GET['action'] ?? 'status';

switch($action) {
    case 'status':
        echo json_encode(["status" => "online", "db" => "ok", "server_time" => date('c')]);
        break;

    case 'get_users':
        echo json_encode($pdo->query("SELECT " . USER_PUBLIC_COLUMNS . " FROM users")->fetchAll());
        break;

    case 'login':
        $data = json_decode(file_get_contents('php://input'), true);
        $actor = verifyActor($pdo, $data);
        if (!$actor) {
            jsonError(401, "INVALID_CREDENTIALS", "Usuario o contraseña incorrectos.");
        }
        $pdo->prepare("UPDATE users SET last_login = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $actor['id']]);
        $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
        $stmt->execute([$actor['id']]);
        echo json_encode($stmt->fetch(PDO::FETCH_ASSOC));
        break;

    case 'save_user':
        $data = json_decode(file_get_contents('php://input'), true);
        if (!is_array($data) || !isset($data['id']) || !is_string($data['id']) || $data['id'] === '') {
            jsonError(400, "ID_REQUIRED", "Falta el id de usuario.");
        }
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$data['id']]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $actor = null;
        if (isset($data['actor'])) {
            $actor = verifyActor($pdo, $data['actor']);
            if (!$actor) jsonError(401, "INVALID_CREDENTIALS", "Credenciales inválidas.");
        }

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
            // Solo project_order: permitido sin credenciales
            $pdo->prepare("UPDATE users SET project_order = ? WHERE id = ?")->execute([$merged['project_order'], $data['id']]);
        } else {
            if (!$actor) jsonError(401, "INVALID_CREDENTIALS", "Se requieren credenciales para esta operación.");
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
            $finalPassword = $newPassword ?? $existing['password'];
            $pdo->prepare("INSERT INTO users (id, username, password, role, avatar_seed, last_login, project_order, can_modify_logs) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE username=VALUES(username), password=VALUES(password), role=VALUES(role), avatar_seed=VALUES(avatar_seed), project_order=VALUES(project_order), can_modify_logs=VALUES(can_modify_logs)")
                ->execute([$data['id'], $merged['username'], $finalPassword, $merged['role'], $merged['avatar_seed'], $existing['last_login'] ?? null, $merged['project_order'], $merged['can_modify_logs']]);
        }
        $stmt = $pdo->prepare("SELECT " . USER_PUBLIC_COLUMNS . " FROM users WHERE id = ?");
        $stmt->execute([$data['id']]);
        echo json_encode(["status" => "ok", "user" => $stmt->fetch(PDO::FETCH_ASSOC)]);
        break;

    case 'get_projects':
        $requestUserId = $_GET['userId'] ?? 'none';
        // Terminal: todos los usuarios ven todos los proyectos activos; el estado (cronómetro, oculto) es por usuario vía user_projects
        $stmt = $pdo->prepare("
            SELECT 
                p.*, 
                up.running_since, 
                up.current_day_seconds,
                up.session_comment,
                up.hidden_by_user
            FROM projects p
            LEFT JOIN user_projects up ON p.id = up.project_id AND up.user_id = ?
            WHERE p.is_active = 1
            ORDER BY p.sort_order ASC, p.name ASC
        ");
        $stmt->execute([$requestUserId]);
        echo json_encode($stmt->fetchAll());
        break;

    case 'save_project':
        $data = json_decode(file_get_contents('php://input'), true);
        $userId = $data['userId'] ?? null;
        
        $pdo->beginTransaction();

        // New projects go first in admin order; existing rows never touch sort_order
        $nextSort = (int)$pdo->query("SELECT COALESCE(MIN(sort_order), 0) - 1 FROM projects")->fetchColumn();

        // Solo actualizar campos de projects si están presentes y no son NULL/vacíos
        // Esto previene sobrescribir datos existentes con NULL
        if (isset($data['name']) && $data['name'] !== null && $data['name'] !== '' && $data['name'] !== 'null') {
            // Si tenemos name, también necesitamos los otros campos básicos
            $stmtP = $pdo->prepare("INSERT INTO projects (id, creator_id, name, category, color, is_global, is_active, sort_order) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name), category=VALUES(category), color=VALUES(color), is_global=VALUES(is_global), is_active=VALUES(is_active)");
            $stmtP->execute([
                $data['id'], 
                $data['creatorId'] ?? $userId, 
                $data['name'], 
                $data['category'] ?? 'General', 
                $data['color'] ?? 'vibrant-blue', 
                isset($data['isGlobal']) ? ($data['isGlobal'] ? 1 : 0) : 0, 
                isset($data['isActive']) ? (($data['isActive'] === false) ? 0 : 1) : 1,
                $nextSort
            ]);
        } else {
            // Si no hay name, solo asegurar que el proyecto existe (no actualizar campos)
            $stmtP = $pdo->prepare("INSERT IGNORE INTO projects (id, creator_id, name, category, color, is_global, is_active, sort_order) VALUES (?,?,?,?,?,?,?,?)");
            $stmtP->execute([
                $data['id'],
                $data['creatorId'] ?? $userId, 
                'Temporal', 
                'General', 
                'vibrant-blue', 
                0,
                1,
                $nextSort
            ]);
        }

        if ($userId) {
            // running_since=VALUES(running_since) para que null pare el cronómetro (reset/pausa)
            $stmtUP = $pdo->prepare("INSERT INTO user_projects (user_id, project_id, running_since, current_day_seconds, session_comment, hidden_by_user) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE running_since=VALUES(running_since), current_day_seconds=VALUES(current_day_seconds), session_comment=COALESCE(VALUES(session_comment), session_comment), hidden_by_user=VALUES(hidden_by_user)");
            $stmtUP->execute([
                $userId,
                $data['id'],
                $data['runningSince'] ?? null,
                $data['currentDaySeconds'] ?? 0,
                $data['sessionComment'] ?? null,
                isset($data['isHiddenForUser']) ? ($data['isHiddenForUser'] ? 1 : 0) : 0
            ]);
        }
        
        $pdo->commit();
        echo json_encode(["status" => "ok"]);
        break;

    case 'update_log':
        $data = json_decode(file_get_contents('php://input'), true);
        $logId = $data['id'] ?? '';
        $newDuration = (int)($data['durationSeconds'] ?? 0);
        $newDate = $data['date'] ?? '';
        $newComment = $data['comment'] ?? null;
        $modifiedByUserId = $data['modifiedByUserId'] ?? null;
        if (!$logId) { echo json_encode(["error" => "ID_REQUIRED"]); break; }
        if (!canUserModifyLog($pdo, $logId, $modifiedByUserId)) {
            http_response_code(403);
            echo json_encode(["error" => "FORBIDDEN", "details" => "El usuario no tiene permiso para modificar este registro."]);
            break;
        }
        $current = $pdo->prepare("SELECT duration_seconds, date_str, comment FROM logs WHERE id = ?");
        $current->execute([$logId]);
        $row = $current->fetch(PDO::FETCH_ASSOC);
        if ($row && $modifiedByUserId) {
            $histId = 'HIST-' . $logId . '-' . time();
            $ins = $pdo->prepare("INSERT INTO log_modification_history (id, log_id, modified_by_user_id, old_duration_seconds, new_duration_seconds, old_date_str, new_date_str, old_comment, new_comment) VALUES (?,?,?,?,?,?,?,?,?)");
            $ins->execute([$histId, $logId, $modifiedByUserId, (int)$row['duration_seconds'], $newDuration, $row['date_str'], $newDate, $row['comment'], $newComment]);
        }
        $stmt = $pdo->prepare("UPDATE logs SET duration_seconds = ?, date_str = ?, comment = ? WHERE id = ?");
        $stmt->execute([$newDuration, $newDate, $newComment, $logId]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_project':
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
        $userId = $_GET['userId'] ?? null;
        if ($userId) {
            $stmt = $pdo->prepare("SELECT * FROM logs WHERE user_id = ? ORDER BY created_at DESC");
            $stmt->execute([$userId]);
            echo json_encode($stmt->fetchAll());
        } else {
            echo json_encode($pdo->query("SELECT * FROM logs ORDER BY created_at DESC")->fetchAll());
        }
        break;

    case 'save_log':
        $data = json_decode(file_get_contents('php://input'), true);
        $stmt = $pdo->prepare("INSERT INTO logs (id, user_id, project_id, project_name, date_str, duration_seconds, status, comment) VALUES (?,?,?,?,?,?,?,?)");
        $stmt->execute([$data['id'], $data['userId'], $data['projectId'], $data['projectName'], $data['date'], $data['durationSeconds'], $data['status'], $data['comment'] ?? null]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_log':
        $id = $_GET['id'] ?? '';
        $modifiedByUserId = $_GET['modifiedByUserId'] ?? null;
        if (!$id) { echo json_encode(["error" => "ID_REQUIRED"]); break; }
        if (!canUserModifyLog($pdo, $id, $modifiedByUserId)) {
            http_response_code(403);
            echo json_encode(["error" => "FORBIDDEN", "details" => "El usuario no tiene permiso para borrar este registro."]);
            break;
        }
        $stmt = $pdo->prepare("DELETE FROM logs WHERE id = ?");
        $stmt->execute([$id]);
        echo json_encode(["status" => "ok"]);
        break;

    case 'delete_user':
        $data = json_decode(file_get_contents('php://input'), true);
        $id = (is_array($data) && isset($data['id']) && is_string($data['id'])) ? $data['id'] : '';
        $actor = verifyActor($pdo, is_array($data) ? ($data['actor'] ?? null) : null);
        if (!$actor) jsonError(401, "INVALID_CREDENTIALS", "Credenciales inválidas.");
        if ($actor['role'] !== 'ADMIN') jsonError(403, "FORBIDDEN", "Solo un administrador puede eliminar usuarios.");
        if (!$id) jsonError(400, "ID_REQUIRED", "Falta el id de usuario.");
        if ($actor['id'] === $id) jsonError(403, "FORBIDDEN", "No puedes eliminar tu propia cuenta.");
        $pdo->beginTransaction();
        // Borrar historial de modificaciones de los logs del usuario, luego sus datos
        $pdo->prepare("DELETE h FROM log_modification_history h JOIN logs l ON l.id = h.log_id WHERE l.user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM logs WHERE user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM user_projects WHERE user_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        $pdo->commit();
        echo json_encode(["status" => "ok"]);
        break;

    case 'reorder_projects':
        $data = json_decode(file_get_contents('php://input'), true);
        $actor = verifyActor($pdo, is_array($data) ? ($data['actor'] ?? null) : null);
        if (!$actor) jsonError(401, "INVALID_CREDENTIALS", "Credenciales inválidas.");
        if ($actor['role'] !== 'ADMIN') jsonError(403, "FORBIDDEN", "Solo un administrador puede reordenar proyectos.");
        $ids = is_array($data) ? ($data['orderedIds'] ?? null) : null;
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