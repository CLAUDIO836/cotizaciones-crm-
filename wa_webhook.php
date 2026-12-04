<?php
/**
 * WhatsApp Cloud API Webhook — TransCCL
 * Meta: https://developers.facebook.com/apps/1769823987573457/webhooks/
 * URL pública: https://www.transccl.cl/wa_webhook.php
 * Phone Number ID: 1354527324415134  (+56 2 2914 9664)
 */

// LOG DE ENTRADA — diagnóstico temporal
function _wlog(string $msg): void {
    @file_put_contents('/home/transccl/wa_entry.log',
        '['.date('Y-m-d H:i:s').'] '.$msg."\n",
        FILE_APPEND | LOCK_EX);
}
_wlog($_SERVER['REQUEST_METHOD'].' from='.($_SERVER['REMOTE_ADDR']??'?'));

// Carga secrets si no están ya cargados por auto_prepend
$_s = '/home/transccl/crm-secrets.php';
if (file_exists($_s) && !defined('META_WA_TOKEN')) require_once $_s;
$_e = __DIR__ . '/crm-env.php';
if (file_exists($_e)) require_once $_e;

date_default_timezone_set('America/Santiago');

define('_DB_HOST',   'localhost');
define('_DB_NAME',   'transccl_crm');
define('_DB_USER',   'transccl_crm_user');
define('_DB_PASS',   getenv('CRM_DB_PASSWORD'));
define('_WA_TOKEN',  defined('META_WA_TOKEN')           ? META_WA_TOKEN           : (getenv('WHATSAPP_TOKEN') ?: ''));
define('_WA_PHONE',  defined('META_WA_PHONE_NUMBER_ID') ? META_WA_PHONE_NUMBER_ID : (getenv('WHATSAPP_PHONE_NUMBER_ID') ?: ''));
define('_AI_KEY',    defined('ANTHROPIC_API_KEY')       ? ANTHROPIC_API_KEY       : (getenv('ANTHROPIC_API_KEY') ?: ''));
define('_VERIFY',    defined('WA_WEBHOOK_VERIFY_TOKEN') ? WA_WEBHOOK_VERIFY_TOKEN : '');

// ── GET: verificación de Meta ─────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $mode      = $_GET['hub_mode']         ?? $_GET['hub.mode']         ?? '';
    $token     = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '';
    $challenge = $_GET['hub_challenge']    ?? $_GET['hub.challenge']    ?? '';

    if ($mode === 'subscribe' && _VERIFY !== '' && hash_equals(_VERIFY, $token)) {
        http_response_code(200);
        header('Content-Type: text/plain');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    exit;
}

// ── Solo acepta POST ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

// ── Bifurcación staging desactivada en producción ────────────────────────────
// NOTA: STG_TEST_PHONES puede venir definida en crm-secrets.php; usamos variable local para forzar vacío.
$_stgPhones = [];
if (!defined('_STG_FWD_TOKEN')) define('_STG_FWD_TOKEN', '');

$body = json_decode(file_get_contents('php://input'), true) ?? [];

// Responder 200 a Meta de inmediato y seguir procesando
http_response_code(200);
header('Content-Type: application/json');
echo '{"ok":true}';
if (ob_get_level() > 0) ob_end_flush();
flush();
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
ignore_user_abort(true);
set_time_limit(120);

// ── Parsear y procesar mensajes ───────────────────────────────────────────────
foreach ($body['entry'] ?? [] as $entry) {
    foreach ($entry['changes'] ?? [] as $change) {
        $val = $change['value'] ?? [];

        // Procesar actualizaciones de estado (sent/delivered/read)
        foreach ($val['statuses'] ?? [] as $st) {
            $stWamid  = $st['id']     ?? '';
            $stStatus = $st['status'] ?? '';
            if (!$stWamid || !in_array($stStatus, ['sent', 'delivered', 'read'])) continue;
            try {
                db()->prepare("UPDATE wa_cloud_messages SET status = ? WHERE wamid = ?")
                    ->execute([$stStatus, $stWamid]);
            } catch (Throwable $e) {}
            // Actualizar delivery_status de cotización enviada por Sofía
            if (in_array($stStatus, ['delivered', 'read'])) {
                try {
                    db()->prepare("UPDATE wa_quote_approvals SET sent_result=JSON_SET(COALESCE(sent_result,'{}'), '$.delivery_status', ?) WHERE sent_wamid=?")
                        ->execute([$stStatus, $stWamid]);
                } catch (Throwable $e) {}
            }
        }

        if (($change['field'] ?? '') !== 'messages') continue;

        foreach ($val['messages'] ?? [] as $msg) {
            $wamid = $msg['id']        ?? '';
            $phone = $msg['from']      ?? '';
            $type  = $msg['type']      ?? '';
            $ts    = (int)($msg['timestamp'] ?? time());

            if (!$wamid || !$phone) continue;
            if ($type === 'reaction') continue; // ignorar reacciones emoji

            // Extraer texto según tipo
            if ($type === 'text') {
                $text = $msg['text']['body'] ?? '';
            } elseif ($type === 'button') {
                $text = $msg['button']['text'] ?? '';
            } elseif ($type === 'interactive') {
                $text = $msg['interactive']['button_reply']['title']
                     ?? $msg['interactive']['list_reply']['title']
                     ?? '';
            } else {
                $text = "[{$type}]";
            }

            // Nombre del contacto
            $name = null;
            foreach ($val['contacts'] ?? [] as $c) {
                if (($c['wa_id'] ?? '') === $phone) {
                    $name = $c['profile']['name'] ?? null;
                    break;
                }
            }

            // Bifurcación staging desactivada; $_stgPhones siempre vacío en producción
            if ($_stgPhones && in_array($phone, $_stgPhones)) {
                stgForward($body);
                continue;
            }

            _wlog("MSG phone={$phone} type={$type} wamid={$wamid} text=".mb_substr($text,0,40));
            processMessage($wamid, $phone, $text, $name, $ts);
            _wlog("MSG_DONE phone={$phone}");
        }
    }
}
exit;

// ─────────────────────────────────────────────────────────────────────────────

function stgForward(array $body): void {
    $logFile  = '/home/transccl/logs/wa_stg_forward.log';
    $stgUrl   = 'https://www.transccl.cl/wa_webhook_stg.php';
    $stgToken = defined('_STG_FWD_TOKEN') ? _STG_FWD_TOKEN : '';

    $ts = date('Y-m-d H:i:s');
    file_put_contents($logFile, "[{$ts}] stgForward CALLED token=" . (strlen($stgToken) > 10 ? substr($stgToken,0,8).'...' : 'EMPTY') . "\n", FILE_APPEND | LOCK_EX);

    if (!$stgToken) {
        file_put_contents($logFile, "[{$ts}] stgForward ABORT no token\n", FILE_APPEND | LOCK_EX);
        return;
    }

    $json = json_encode($body);
    $ch   = curl_init($stgUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'X-Stg-Token: '  . $stgToken,
            'Content-Type: application/json',
            'X-Fwd-From-Prod: 1',
        ],
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_TIMEOUT    => 90,
    ]);
    $resp    = curl_exec($ch);
    $status  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($curlErr || $status < 200 || $status >= 300) {
        file_put_contents($logFile, "[{$ts}] STG_FORWARD_ERR status={$status} err={$curlErr}\n", FILE_APPEND | LOCK_EX);
    } else {
        file_put_contents($logFile, "[{$ts}] STG_FORWARD_OK status={$status}\n", FILE_APPEND | LOCK_EX);
    }
}

// ─────────────────────────────────────────────────────────────────────────────

function db(): PDO {
    static $pdo;
    if (!$pdo) {
        $pdo = new PDO(
            'mysql:host=' . _DB_HOST . ';dbname=' . _DB_NAME . ';charset=utf8mb4',
            _DB_USER, _DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}

function dbUuid(): string {
    return db()->query("SELECT UUID() AS u")->fetch()['u'];
}

function ensureTables(): void {
    $pdo = db();

    $pdo->exec("CREATE TABLE IF NOT EXISTS wa_cloud_conversations (
        id           CHAR(36)     NOT NULL PRIMARY KEY,
        phone        VARCHAR(30)  NOT NULL,
        contact_name VARCHAR(120),
        assigned_to  VARCHAR(36),
        bot_active   TINYINT(1)   NOT NULL DEFAULT 1,
        last_msg_at  DATETIME,
        last_message TEXT,
        created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_phone (phone),
        INDEX idx_assigned (assigned_to),
        INDEX idx_last_msg (last_msg_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Migraciones: añadir columnas si la tabla ya existía sin ellas
    foreach ([
        "ALTER TABLE wa_cloud_conversations ADD COLUMN last_message TEXT AFTER last_msg_at",
        "ALTER TABLE profiles ADD COLUMN wa_last_assigned_at DATETIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN stage VARCHAR(20) NOT NULL DEFAULT 'nuevo' AFTER bot_active",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN source VARCHAR(30) NOT NULL DEFAULT 'whatsapp' AFTER stage",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN last_customer_msg_at DATETIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN unread_count INT NOT NULL DEFAULT 0",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN notes TEXT NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN contact_rut VARCHAR(20) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_date DATE NULL",
        "ALTER TABLE wa_cloud_messages ADD COLUMN sender_type VARCHAR(20) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN form_link_sent_at DATETIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN form_submitted_at DATETIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN followup_count TINYINT NOT NULL DEFAULT 0",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN handoff_requested_at DATETIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN company_name VARCHAR(200) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN client_type VARCHAR(10) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour TIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN service_hour_return TIME NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN utm_source VARCHAR(30) NULL",
        "ALTER TABLE wa_cloud_conversations ADD COLUMN reactivacion_at DATETIME NULL",
    ] as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') throw $e;
        }
    }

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
}

function processMessage(string $wamid, string $phone, string $text, ?string $name, int $ts): void {
    if (!$text) return;

    // Extraer "Origen: X" que inyecta la web en botones de WhatsApp
    $msgOrigin = null;
    if (preg_match('/\n+Origen:\s*([^\n]+)\s*$/iu', $text, $originMatch)) {
        $msgOrigin = mb_strtolower(trim($originMatch[1])); // 'google', 'web', 'facebook', 'instagram'
        $text      = trim(preg_replace('/\n+Origen:\s*[^\n]+\s*$/iu', '', $text));
        error_log("[wa_webhook] ORIGIN_DETECTED phone={$phone} origin={$msgOrigin}");
    }

    try {
        ensureTables();
        $pdo = db();

        // Upsert conversación (incluye ficha para pasarla al bot)
        $stmt = $pdo->prepare("SELECT id, bot_active, stage, assigned_to, contact_name, contact_email, contact_rut, service_origin, service_destination, service_date, service_passengers, service_type, service_vehicle, form_link_sent_at, form_submitted_at, followup_count, handoff_requested_at, wa_draft_quote_id, reactivacion_at, last_customer_msg_at FROM wa_cloud_conversations WHERE phone = ?");
        $stmt->execute([$phone]);
        $conv = $stmt->fetch();

        if ($conv) {
            $convId    = $conv['id'];
            $botActive = (bool)(int)$conv['bot_active'];
            // last_msg_at se actualiza SOLO si el mensaje es nuevo (ver más abajo tras INSERT IGNORE)
        } else {
            $convId    = dbUuid();
            $botActive = true;
            $pdo->prepare("INSERT INTO wa_cloud_conversations (id, phone, contact_name, bot_active, last_msg_at, last_message, utm_source) VALUES (?,?,?,1,NOW(),?,?)")
                ->execute([$convId, $phone, $name ?: null, mb_substr($text, 0, 500), $msgOrigin]);

            // Round-robin estricto entre las tres ejecutivas comerciales Meta
            assignRoundRobin($pdo, $convId, $phone, $name);
        }

        // Guardar mensaje entrante (INSERT IGNORE deduplica)
        $msgId      = dbUuid();
        $created_at = date('Y-m-d H:i:s', $ts);
        $stmt = $pdo->prepare("INSERT IGNORE INTO wa_cloud_messages
            (id, conversation_id, wamid, direction, content, created_at)
            VALUES (?,?,?,'in',?,?)");
        $stmt->execute([$msgId, $convId, $wamid, $text, $created_at]);
        $isNew = $stmt->rowCount() > 0;

        if ($isNew) {
            // Actualizar conversación solo cuando el mensaje es genuinamente nuevo
            $pdo->prepare("UPDATE wa_cloud_conversations SET last_msg_at = NOW(), last_message = ?, contact_name = COALESCE(?, contact_name), utm_source = COALESCE(utm_source, ?), last_customer_msg_at = NOW(), unread_count = unread_count + 1 WHERE id = ?")
                ->execute([mb_substr($text, 0, 500), $name ?: null, $msgOrigin, $convId]);
        } else {
            error_log("[wa_webhook] SKIP dup wamid={$wamid} phone={$phone}");
            return;
        }

        // ── Debounce: evita múltiples respuestas cuando el cliente envía mensajes rápidos ──
        // Si ya hay una respuesta del bot en los últimos 90 segundos, guardar el mensaje pero no responder.
        $recentBotStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM wa_cloud_messages
             WHERE conversation_id = ? AND direction = 'out' AND sender_type = 'bot'
               AND created_at > DATE_SUB(NOW(), INTERVAL 90 SECOND)"
        );
        $recentBotStmt->execute([$convId]);
        if ((int)$recentBotStmt->fetchColumn() > 0) {
            error_log("[wa_webhook] DEBOUNCE phone={$phone} — bot ya respondió en últimos 90s");
            return;
        }

        // ── Quick reply "No me interesa" del template de reactivación ────────────
        // Se procesa ANTES del guard de handoff: aunque una ejecutiva tenga el control,
        // si el cliente dice "No me interesa" se cierra la conversación.
        $textNorm = mb_strtolower(trim($text));
        if ($textNorm === 'no me interesa') {
            $pdo->prepare(
                "UPDATE wa_cloud_conversations SET bot_active = 0, stage = 'perdido', handoff_requested_at = NULL WHERE id = ?"
            )->execute([$convId]);
            sendWA($phone,
                "¡Sin problema! 😊 Si en algún momento necesitas transporte, aquí estaremos en TransCCL.\n" .
                "¡Que todo te vaya muy bien! 🚌"
            );
            error_log("[wa_webhook] NO_INTERESA phone={$phone} conv={$convId}");
            return;
        }

        // Si la conversación estaba cerrada y el cliente escribe de nuevo → reactivar
        // Si hay handoff activo: bloquear salvo que hayan pasado 6h sin respuesta de la ejecutiva.
        if (!$botActive) {
            if (($conv['stage'] ?? '') === 'bloqueado') {
                error_log("[wa_webhook] BLOQUEADO_HOLD phone={$phone} conv={$convId} — contacto no-cliente, ignorando");
                return; // conversación bloqueada (spam / no-cliente), no reactivar nunca
            }
            if (!empty($conv['handoff_requested_at'])) {
                // Comprobar si pasaron 6h desde el último mensaje humano saliente
                $lastHumanStmt = $pdo->prepare(
                    "SELECT created_at FROM wa_cloud_messages
                     WHERE conversation_id = ? AND direction = 'out' AND sender_type = 'human'
                     ORDER BY created_at DESC LIMIT 1"
                );
                $lastHumanStmt->execute([$convId]);
                $lastHumanRow = $lastHumanStmt->fetch();
                $sixHoursAgo  = date('Y-m-d H:i:s', strtotime('-6 hours'));
                $autoReactivar = !$lastHumanRow || $lastHumanRow['created_at'] < $sixHoursAgo;

                if (!$autoReactivar) {
                    error_log("[wa_webhook] HANDOFF_HOLD phone={$phone} conv={$convId} last_human={$lastHumanRow['created_at']} — ejecutiva mantiene control");
                    return; // mensaje ya guardado; ejecutiva responde desde la bandeja CRM
                }
                // 6h sin respuesta → bot retoma automáticamente
                error_log("[wa_webhook] AUTO_REACTIVATE_6H phone={$phone} conv={$convId} last_human=" . ($lastHumanRow['created_at'] ?? 'nunca'));
            }
            // Reactivar bot SIN borrar el contexto: conservar stage, formulario y ficha.
            // Resetear solo el handoff y el contador de seguimiento.
            $pdo->prepare(
                "UPDATE wa_cloud_conversations
                 SET bot_active = 1,
                     followup_count = 0,
                     handoff_requested_at = NULL
                 WHERE id = ?"
            )->execute([$convId]);
            $botActive = true;
            $conv['bot_active']           = 1;
            $conv['handoff_requested_at'] = null;
            error_log("[wa_webhook] REACTIVATE phone={$phone} conv={$convId} stage=" . ($conv['stage'] ?? '?'));
        }

        // ── Detección retorno frío: lead inactivo >30 días que vuelve a escribir ────
        // Solo escala a ejecutiva si el lead lleva más de 30 días sin escribir y no ha progresado.
        // 24h fue demasiado agresivo: escalaba leads del día anterior que solo tardaron en responder.
        $prevLastCustomerAt = $conv ? ($conv['last_customer_msg_at'] ?? null) : null;
        if ($botActive && $prevLastCustomerAt) {
            $horasTranscurridas = (time() - strtotime($prevLastCustomerAt)) / 3600;
            $stageNoProgreso    = in_array($conv['stage'] ?? 'nuevo', ['nuevo', 'formulario_enviado']);
            if ($horasTranscurridas >= 720 && $stageNoProgreso) {  // 720h = 30 días
                $greeting = $name ? "¡Hola {$name}!" : '¡Hola!';
                $msgFrio  = "{$greeting} 😊 Qué bueno que nos escribes.\n" .
                            "Para darte la mejor atención, voy a pasarte con una de nuestras ejecutivas que te podrá ayudar directamente 🚌\n" .
                            "¡Ya te contactamos!";
                $wamidFrio = sendWA($phone, $msgFrio);
                if ($wamidFrio) {
                    $pdo->prepare("INSERT IGNORE INTO wa_cloud_messages (id, conversation_id, wamid, direction, content, sender_type, created_at) VALUES (?,?,?,'out',?,'bot',NOW())")
                        ->execute([dbUuid(), $convId, $wamidFrio, $msgFrio]);
                }
                $pdo->prepare("UPDATE wa_cloud_conversations SET bot_active = 0, handoff_requested_at = NOW() WHERE id = ?")
                    ->execute([$convId]);
                error_log("[wa_webhook] COLD_RETURN phone={$phone} horas=" . round($horasTranscurridas, 1) . " stage={$conv['stage']}");
                return;
            }
        }

        error_log("[wa_webhook] PROC phone={$phone} wamid={$wamid} ai=" . (bool)_AI_KEY . " wa=" . (bool)_WA_TOKEN);

        // Obtener nombre de la ejecutiva asignada para personalizar respuestas
        $execName = null;
        {
            $aStmt = $pdo->prepare(
                "SELECT p.name FROM profiles p
                 INNER JOIN wa_cloud_conversations c ON c.assigned_to = p.id
                 WHERE c.id = ? LIMIT 1"
            );
            $aStmt->execute([$convId]);
            $execName = $aStmt->fetch()['name'] ?? null;
        }

        // Historial (últimos 30 mensajes, orden ascendente)
        $hStmt = $pdo->prepare("SELECT direction, content FROM wa_cloud_messages
            WHERE conversation_id = ? ORDER BY created_at DESC LIMIT 30");
        $hStmt->execute([$convId]);
        $history = array_reverse($hStmt->fetchAll());

        // Llamar a Claude (con estado actual de la ficha)
        $fichaActual = $conv ? array_intersect_key((array)$conv, array_flip([
            'contact_name','contact_email','contact_rut',
            'company_name','client_type',
            'service_origin','service_destination','service_date',
            'service_hour','service_hour_return',
            'service_passengers','service_type','service_vehicle',
            'form_submitted_at',
            'form_link_sent_at',
        ])) : [];

        // Agregar contexto de cotización enviada por Sofía (si existe)
        if ($conv && !empty($conv['wa_draft_quote_id'])) {
            try {
                $qaSt = $pdo->prepare("
                    SELECT wqa.status, wqa.sent_at, wqa.sent_wamid, wqa.sent_result,
                           q.number, q.total, q.desde, q.hasta, q.fecha_salida, q.vehicle_type
                    FROM wa_quote_approvals wqa
                    JOIN quotations q ON q.id = wqa.quotation_id
                    WHERE wqa.conv_id = ?
                    ORDER BY wqa.created_at DESC LIMIT 1
                ");
                $qaSt->execute([$convId]);
                $qaRow = $qaSt->fetch();
                if ($qaRow) {
                    $fichaActual['_quote_status']   = $qaRow['status'];
                    $fichaActual['_quote_number']   = $qaRow['number'];
                    $fichaActual['_quote_total']    = $qaRow['total'];
                    $fichaActual['_quote_desde']    = $qaRow['desde'];
                    $fichaActual['_quote_hasta']    = $qaRow['hasta'];
                    $fichaActual['_quote_fecha']    = $qaRow['fecha_salida'];
                    $fichaActual['_quote_vehiculo'] = $qaRow['vehicle_type'];
                    if ($qaRow['status'] === 'sent' && $qaRow['sent_result']) {
                        $sr = json_decode($qaRow['sent_result'], true) ?? [];
                        $fichaActual['_quote_delivery'] = $sr['delivery_status'] ?? 'enviada';
                    }
                }
            } catch (Throwable $e) {}
        }

        $reactivacionAt = $conv ? ($conv['reactivacion_at'] ?? null) : null;
        $botReply = runBot($phone, $text, $history, $name, $fichaActual, $execName, $reactivacionAt);
        if (!$botReply) { error_log("[wa_webhook] EMPTY_REPLY phone={$phone}"); return; }

        // Detectar y extraer etiquetas de control
        $shouldBlock          = str_contains($botReply, '[BLOQUEAR]');
        $shouldEscalate       = str_contains($botReply, '[ESCALAR_A_HUMANO]');
        $clientePideEjecutiva = str_contains($botReply, '[CLIENTE_PIDE_EJECUTIVA]');
        $botReply = trim(str_replace(['[ESCALAR_A_HUMANO]', '[CLIENTE_PIDE_EJECUTIVA]', '[BLOQUEAR]'], '', $botReply));

        // Parsear FICHA_JSON y guardar campos de cotización en la conversación
        if (preg_match('/\[FICHA_JSON:(\{[^\]]+\})\]/', $botReply, $fichaMatch)) {
            $ficha = json_decode($fichaMatch[1], true) ?? [];
            $fichaFields = []; $fichaVals = [];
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
            foreach ($fichaMap as $key => $col) {
                if (!empty($ficha[$key])) {
                    $v = $ficha[$key];
                    if ($col === 'service_date' && preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $v, $pd)) {
                        $v = "{$pd[3]}-{$pd[2]}-{$pd[1]}";
                    }
                    $fichaFields[] = "$col = ?";
                    $fichaVals[]   = $v;
                }
            }
            if ($fichaFields) {
                $fichaVals[] = $convId;
                $pdo->prepare("UPDATE wa_cloud_conversations SET " . implode(', ', $fichaFields) . " WHERE id = ?")->execute($fichaVals);
                // Recargar $conv para que el safety net vea los datos recién guardados
                $reloadStmt = $pdo->prepare("SELECT * FROM wa_cloud_conversations WHERE id = ?");
                $reloadStmt->execute([$convId]);
                $conv = $reloadStmt->fetch(PDO::FETCH_ASSOC) ?: $conv;
            }
            // Limpiar bloque del mensaje visible
            $botReply = trim(preg_replace('/\[FICHA_JSON:[^\]]+\]/', '', $botReply));
        }

        // Safety net: si el formulario aún no fue enviado y el bot olvidó incluir el link, inyectarlo
        // No inyectar si: formulario ya completado, O si los datos del servicio ya están en la ficha (chat o form)
        $formYaEnviado   = $conv ? !empty($conv['form_link_sent_at'])   : false;
        $formSubmitado   = $conv ? !empty($conv['form_submitted_at'])   : false;
        $serviceDatosOk  = $conv
            ? (!empty($conv['service_origin']) && !empty($conv['service_destination'])
               && !empty($conv['service_date']) && !empty($conv['service_passengers'])
               && !empty($conv['service_type']))
            : false;
        $stageActual = ($conv && isset($conv['stage'])) ? $conv['stage'] : 'nuevo';
        // Safety net: inyectar form solo si el cliente aún NO ha completado datos del servicio
        // y la conversación está en etapa inicial (no cotizando, no bloqueado, no perdido).
        $stageAvanzado = in_array($stageActual, ['cotizando', 'formulario_enviado', 'ganado', 'bloqueado', 'perdido']);
        if (!$shouldBlock && !$shouldEscalate
            && !$stageAvanzado
            && !$formYaEnviado && !$formSubmitado && !$serviceDatosOk
            && $botReply && !str_contains($botReply, 'crm.transccl.cl/form/')) {
            $botReply .= "\n\nhttps://crm.transccl.cl/form/{$phone}?utm_source=sofia";
            error_log("[wa_webhook] SAFETY_NET_FORM_INJECT phone={$phone}");
        }

        // Enviar respuesta por WhatsApp
        if ($botReply) {
            error_log("[wa_webhook] SEND phone={$phone} len=" . strlen($botReply));
            $wamidOut = sendWA($phone, $botReply);

            // Guardar mensaje saliente
            error_log("[wa_webhook] SENT phone={$phone} wamid=" . ($wamidOut ?? 'NULL'));
            if ($wamidOut) {
                $outId = dbUuid();
                $pdo->prepare("INSERT IGNORE INTO wa_cloud_messages
                    (id, conversation_id, wamid, direction, content, sender_type, created_at)
                    VALUES (?,?,?,'out',?,'bot',NOW())")
                    ->execute([$outId, $convId, $wamidOut, $botReply]);
            }
        }

        // Registrar envío del link del formulario + enviar imagen según tipo de servicio (primera vez)
        // UPDATE atómico: solo el proceso que realmente setea form_link_sent_at envía la imagen (evita race condition)
        if ($botReply && str_contains($botReply, 'crm.transccl.cl/form/')) {
            $imgUpd = $pdo->prepare("UPDATE wa_cloud_conversations SET form_link_sent_at = NOW() WHERE id = ? AND form_link_sent_at IS NULL");
            $imgUpd->execute([$convId]);
            if ($imgUpd->rowCount() > 0) {
                // Imagen según tipo: salida educativa → flyer oferta; resto → imagen de marca
                $esEducativa = stripos($botReply, 'salida educativa') !== false
                            || stripos($botReply, '157.500') !== false
                            || stripos($botReply, '187.500') !== false
                            || stripos($botReply, 'educativa') !== false;
                $imgUrl = $esEducativa
                    ? 'https://www.transccl.cl/img/wa_salidas_educativas.webp'
                    : 'https://www.transccl.cl/img/wa_transccl_marca.webp';
                $imgLabel = $esEducativa ? '[imagen oferta salidas educativas]' : '[imagen marca TransCCL]';
                $imgWamid = sendWAImage($phone, $imgUrl, '');
                if ($imgWamid) {
                    $imgId = dbUuid();
                    $pdo->prepare("INSERT IGNORE INTO wa_cloud_messages (id, conversation_id, wamid, direction, content, sender_type, created_at) VALUES (?,?,?,'out',?,'bot',NOW())")
                        ->execute([$imgId, $convId, $imgWamid, $imgLabel]);
                }
            }
        }

        // Bloquear conversación (spam / no-cliente / oferta de servicios a TransCCL)
        // La conversación queda asignada al admin (claudio@transccl.cl), no al pool de ejecutivas
        if ($shouldBlock) {
            $adminStmt = $pdo->prepare("SELECT id FROM profiles WHERE email = 'claudio@transccl.cl' LIMIT 1");
            $adminStmt->execute();
            $adminId = $adminStmt->fetch()['id'] ?? null;
            $pdo->prepare(
                "UPDATE wa_cloud_conversations
                 SET bot_active = 0, stage = 'bloqueado', assigned_to = ?
                 WHERE id = ?"
            )->execute([$adminId, $convId]);
            error_log("[wa_webhook] BLOQUEADO phone={$phone} conv={$convId} assigned_to=" . ($adminId ?? 'NULL'));
        }

        // Cliente solicita hablar con ejecutiva → handoff + desactivar bot
        if ($clientePideEjecutiva) {
            $pdo->prepare("UPDATE wa_cloud_conversations SET handoff_requested_at = NOW(), bot_active = 0 WHERE id = ?")
                ->execute([$convId]);
        }

        // Escalar a humano
        if ($shouldEscalate) {
            $pdo->prepare("UPDATE wa_cloud_conversations SET bot_active = 0 WHERE id = ?")
                ->execute([$convId]);
            assignRoundRobin($pdo, $convId, $phone, $name);
        }

    } catch (Throwable $e) {
        // Silenciar errores para no romper la respuesta a Meta
        error_log('[wa_webhook] ERROR phone=' . $phone . ' msg=' . $e->getMessage()
            . ' file=' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

function assignRoundRobin(PDO $pdo, string $convId, string $clientPhone, ?string $clientName): void {
    // Pool fijo: solo estas tres ejecutivas reciben prospectos Meta (orden de prioridad inicial)
    $pool = [
        '9263684f-854a-11f1-adc3-56000529c2a9', // Jhocisbell Santana  (turno 1)
        'beb2594e-be75-11f1-adc3-56000529c2a9', // Javiera Aguilera    (turno 2)
        'fe6e5e4b-854a-11f1-adc3-56000529c2a9', // Danae Moscoso       (turno 3)
    ];
    $ph = implode(',', array_fill(0, count($pool), '?'));

    // FOR UPDATE previene asignación doble cuando llegan mensajes simultáneos
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            "SELECT id, name, celular FROM profiles
             WHERE id IN ($ph)
             ORDER BY wa_last_assigned_at IS NOT NULL ASC,
                      wa_last_assigned_at ASC,
                      FIELD(id, ?, ?, ?) ASC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute(array_merge($pool, $pool));
        $exec = $stmt->fetch();
        if (!$exec) { $pdo->rollBack(); return; }

        $pdo->prepare("UPDATE wa_cloud_conversations SET assigned_to = ? WHERE id = ?")
            ->execute([$exec['id'], $convId]);
        $pdo->prepare("UPDATE profiles SET wa_last_assigned_at = NOW(6) WHERE id = ?")
            ->execute([$exec['id']]);

        $pdo->commit();
        error_log("[wa_webhook] ROUND-ROBIN conv={$convId} exec={$exec['id']} ({$exec['name']})");
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[assignRoundRobin] ERROR: ' . $e->getMessage());
        return;
    }

    // Notificar a la ejecutiva por WhatsApp si tiene celular registrado
    if ($exec['celular'] && _WA_TOKEN && _WA_PHONE) {
        $cel = preg_replace('/\D/', '', $exec['celular']);
        if (strlen($cel) >= 8) {
            $display = $clientName ? "{$clientName} (+{$clientPhone})" : "+{$clientPhone}";
            $msg = "🔔 Nueva consulta WA asignada a ti: {$display}\n" .
                   "Revisa la bandeja en crm.transccl.cl/bandeja";
            sendWA($cel, $msg);
        }
    }
}

function sendWAImage(string $phone, string $imageUrl, string $caption): ?string {
    if (!_WA_TOKEN || !_WA_PHONE) return null;
    $img = ['link' => $imageUrl];
    if ($caption !== '') $img['caption'] = $caption;
    $payload = [
        'messaging_product' => 'whatsapp',
        'to'                => $phone,
        'type'              => 'image',
        'image'             => $img,
    ];
    $ch = curl_init("https://graph.facebook.com/v21.0/" . _WA_PHONE . "/messages");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . _WA_TOKEN,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT    => 15,
    ]);
    $resp    = curl_exec($ch);
    $curlErr = curl_error($ch);
    $status  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp === false || $curlErr || $status >= 400) {
        error_log('[wa_webhook] sendWAImage error ' . $status . ': ' . ($curlErr ?: substr($resp, 0, 200)));
        return null;
    }
    $data = json_decode($resp, true) ?? [];
    return $data['messages'][0]['id'] ?? null;
}

function sendWA(string $phone, string $text): ?string {
    if (!_WA_TOKEN || !_WA_PHONE) return null;

    $payload = [
        'messaging_product' => 'whatsapp',
        'to'                => $phone,
        'type'              => 'text',
        'text'              => ['body' => $text, 'preview_url' => false],
    ];

    $ch = curl_init("https://graph.facebook.com/v21.0/" . _WA_PHONE . "/messages");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . _WA_TOKEN,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_TIMEOUT    => 15,
    ]);
    $resp      = curl_exec($ch);
    $curlErr   = curl_error($ch);
    $status    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $curlErr) {
        error_log('[wa_webhook] sendWA curl error ' . $status . ': ' . $curlErr . ' phone=' . $phone);
        return null;
    }
    if ($status >= 400) {
        error_log('[wa_webhook] Meta API error ' . $status . ': ' . $resp);
        return null;
    }
    $data = json_decode($resp, true) ?? [];
    return $data['messages'][0]['id'] ?? null;
}

function runBot(string $phone, string $latestMsg, array $history, ?string $name, array $ficha = [], ?string $execName = null, ?string $reactivacionAt = null): ?string {
    if (!_AI_KEY) return null;

    // Construir array de mensajes para Claude (alternando user/assistant)
    $messages = [];
    foreach ($history as $h) {
        $role    = $h['direction'] === 'in' ? 'user' : 'assistant';
        $content = $h['content'] ?? '';
        if (!$content) continue;

        // Consolidar mensajes consecutivos del mismo rol
        if (!empty($messages) && end($messages)['role'] === $role) {
            $messages[count($messages)-1]['content'] .= "\n" . $content;
        } else {
            $messages[] = ['role' => $role, 'content' => $content];
        }
    }

    // Debe empezar con 'user' y terminar con 'user'
    if (empty($messages) || $messages[0]['role'] !== 'user') {
        $messages = [['role' => 'user', 'content' => $latestMsg]];
    } elseif (end($messages)['role'] !== 'user') {
        $messages[] = ['role' => 'user', 'content' => $latestMsg];
    }

    $payload = [
        'model'      => 'claude-sonnet-5-5',
        'max_tokens' => 4096,
        'system'     => buildSystemPrompt($phone, $name, $ficha, $execName, $reactivacionAt),
        'messages'   => $messages,
    ];

    $jsonPayload = json_encode($payload);
    if ($jsonPayload === false) {
        error_log('[wa_webhook] runBot json_encode FAILED: ' . json_last_error_msg() . ' phone=' . $phone);
        // Intentar limpiar UTF-8 y reintentar
        array_walk_recursive($payload['messages'], function(&$v) {
            if (is_string($v)) $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
        });
        $jsonPayload = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($jsonPayload === false) return null;
    }

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_HTTPHEADER     => [
            'x-api-key: ' . _AI_KEY,
            'anthropic-version: 2023-06-01',
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => $jsonPayload,
        CURLOPT_TIMEOUT    => 30,
    ]);
    $resp    = curl_exec($ch);
    $curlErr = curl_error($ch);
    $status  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $curlErr) {
        error_log('[wa_webhook] runBot curl error ' . $status . ': ' . $curlErr . ' phone=' . $phone);
        return null;
    }
    if ($status !== 200) {
        error_log('[wa_webhook] Claude API error ' . $status . ': ' . substr($resp, 0, 500) . ' phone=' . $phone);
        return null;
    }
    $data = json_decode($resp, true) ?? [];
    // Buscar el primer bloque de tipo "text" (puede haber bloque "thinking" antes)
    $text = null;
    foreach ($data['content'] ?? [] as $block) {
        if (($block['type'] ?? '') === 'text' && !empty($block['text'])) {
            $text = $block['text'];
            break;
        }
    }
    if (!$text) {
        error_log('[wa_webhook] runBot NULL_TEXT status=' . $status . ' stop=' . ($data['stop_reason'] ?? '?') . ' blocks=' . count($data['content'] ?? []) . ' types=' . implode(',', array_column($data['content'] ?? [], 'type')) . ' phone=' . $phone);
    }
    return $text;
}

function buildFichaContext(array $ficha): string {
    // Todos los campos de la ficha con sus etiquetas
    $allFields = [
        'contact_name'        => 'Nombre contacto',
        'company_name'        => 'Razón social',
        'contact_rut'         => 'RUT',
        'contact_email'       => 'Email',
        'client_type'         => 'Tipo cliente',
        'service_origin'      => 'Origen',
        'service_destination' => 'Destino',
        'service_date'        => 'Fecha servicio',
        'service_passengers'  => 'N° pasajeros',
        'service_type'        => 'Tipo servicio',
        'service_vehicle'     => 'Vehículo preferido',
    ];

    $known = [];
    foreach ($allFields as $col => $label) {
        $val = $ficha[$col] ?? null;
        if ($val !== null && $val !== '' && $val !== '0') {
            $display = ($col === 'service_date') ? date('d/m/Y', strtotime($val)) : $val;
            $known[] = "  - {$label}: {$display}";
        }
    }

    $formSubmitted  = !empty($ficha['form_submitted_at']);
    $formLinkSent   = !empty($ficha['form_link_sent_at']);
    $clientType     = $ficha['client_type'] ?? null;

    // Detectar campos faltantes del formulario (datos del servicio)
    $serviceMissing = [];
    foreach (['service_origin'=>'Origen','service_destination'=>'Destino','service_date'=>'Fecha','service_passengers'=>'N° pasajeros','service_type'=>'Tipo servicio'] as $col => $label) {
        if (empty($ficha[$col])) $serviceMissing[] = $label;
    }

    // Datos de servicio completos aunque no haya formulario formal (recopilados en el chat)
    $servicePorChat  = empty($serviceMissing);
    $datosServicioOk = $formSubmitted || $servicePorChat;

    $out = "## ESTADO DE LA FICHA\n";
    if ($known) {
        $out .= "DATOS YA CONOCIDOS (NO volver a pedir estos):\n" . implode("\n", $known) . "\n";
    }

    if (!$datosServicioOk) {
        // PASO 1: faltan datos del servicio
        if (!$formLinkSent) {
            // Primera vez: enviar el link del formulario
            $out .= "FICHA INCOMPLETA — faltan: " . implode(", ", $serviceMissing) . "\n";
            $out .= "→ Envía el link del formulario al cliente para que complete los datos del servicio.\n";
        } else {
            // El link ya fue enviado pero el cliente no lo llenó → recopilar conversacionalmente
            $out .= "FICHA INCOMPLETA (formulario ya enviado, cliente no lo ha llenado) — faltan: " . implode(", ", $serviceMissing) . "\n";
            $out .= "→ NO reenvíes el formulario. El cliente está respondiendo en el chat.\n";
            $out .= "→ Pregunta de forma natural y amigable por los datos que faltan (" . implode(", ", $serviceMissing) . ").\n";
            $out .= "→ Guarda cada dato que el cliente entregue en FICHA_JSON.\n";
        }

    } elseif (!$clientType) {
        // PASO 2: falta saber si empresa o personal + anticipar datos de contacto
        $out .= "FICHA PASO 2 — Datos del servicio completos. Falta tipo de cliente y datos de contacto.\n";
        $out .= "→ Haz UNA sola pregunta agrupada, natural y amigable. Ejemplo:\n";
        $out .= "  '¡Perfecto, ya tengo todo para preparar tu cotización! Solo me faltan un par de datos: ¿cotizas a nombre de una empresa o como persona particular? Y si puedes darme un correo de contacto y tu RUT, mejor aún 😊'\n";
        $out .= "→ NO hagas preguntas separadas. Espera la respuesta y guarda lo que el cliente entregue en FICHA_JSON.\n";

    } elseif ($clientType === 'empresa') {
        // PASO 3: empresa — verificar datos de cotización
        $faltanEmpresa = [];
        if (empty($ficha['company_name']))   $faltanEmpresa[] = 'Razón social';
        if (empty($ficha['contact_rut']))    $faltanEmpresa[] = 'RUT empresa';
        if (empty($ficha['contact_name']))   $faltanEmpresa[] = 'Nombre de quien coordina';
        if (empty($ficha['contact_email']))  $faltanEmpresa[] = 'Correo de contacto';

        if ($faltanEmpresa) {
            $out .= "FICHA EMPRESA — Faltan: " . implode(", ", $faltanEmpresa) . "\n";
            $out .= "→ Pide TODOS estos datos en UN solo mensaje, de forma natural y amigable. NO los preguntes uno a uno. NO reenvíes el formulario.\n";
            $out .= "  Ejemplo: 'Para armar la cotización formal, necesito: razón social de la empresa, RUT, nombre de quien coordina y un correo 😊'\n";
        } else {
            $out .= "FICHA COMPLETA EMPRESA — todos los datos listos para cotización formal. Confirma resumen y escala.\n";
        }

    } elseif ($clientType === 'personal') {
        // PASO 4: persona natural
        $faltanPersonal = [];
        if (empty($ficha['contact_rut']))   $faltanPersonal[] = 'RUT personal';
        if (empty($ficha['contact_email'])) $faltanPersonal[] = 'Correo de contacto';

        if ($faltanPersonal) {
            $out .= "FICHA PERSONA NATURAL — Faltan: " . implode(", ", $faltanPersonal) . "\n";
            $out .= "→ Pide TODOS estos datos en UN solo mensaje, de forma natural. NO los preguntes uno a uno. NO reenvíes el formulario.\n";
            $out .= "  Ejemplo: 'Para enviarte la cotización, solo necesito tu RUT y un correo de contacto 😊'\n";
        } else {
            $out .= "FICHA COMPLETA PERSONA NATURAL — todos los datos listos para cotización formal. Confirma resumen y escala.\n";
        }
    }

    // ── Contexto de cotización enviada por Sofía ──────────────────────────────
    $quoteStatus = $ficha['_quote_status'] ?? null;
    if ($quoteStatus) {
        $qNum  = $ficha['_quote_number']  ?? '';
        $qTot  = $ficha['_quote_total']   ? '$' . number_format((float)$ficha['_quote_total'], 0, ',', '.') : '';
        $qDes  = $ficha['_quote_desde']   ?? '';
        $qHas  = $ficha['_quote_hasta']   ?? '';
        $qFec  = $ficha['_quote_fecha']   ?? '';
        $qVeh  = $ficha['_quote_vehiculo'] ?? '';
        $qDel  = $ficha['_quote_delivery'] ?? null;
        $out .= "\n## COTIZACIÓN SOFÍA\n";
        if ($quoteStatus === 'pending') {
            $out .= "BORRADOR PENDIENTE DE APROBACIÓN interna — NO menciones que existe una cotización todavía. Continúa atendiendo normalmente.\n";
        } elseif ($quoteStatus === 'approved') {
            $out .= "COTIZACIÓN APROBADA — enviándose al cliente en este momento. Puedes decirle que está por llegar.\n";
        } elseif ($quoteStatus === 'sent') {
            $delivery = $qDel === 'read' ? 'leída por el cliente' : ($qDel === 'delivered' ? 'entregada al celular del cliente' : 'enviada');
            $out .= "COTIZACIÓN ENVIADA Y {$delivery} — Número: {$qNum}, Monto: {$qTot}, Ruta: {$qDes} → {$qHas}, Fecha: {$qFec}, Vehículo: {$qVeh}.\n";
            $out .= "→ Haz SEGUIMIENTO ACTIVO: pregunta si la revisó, si tiene dudas sobre el precio o el servicio, ofrece confirmar la fecha. No la reenvíes a menos que el cliente lo pida.\n";
            $out .= "→ Objetivo: llevar al cliente a aceptar la cotización en crm.transccl.cl/aprobar/[token] o confirmar verbalmente.\n";
        } elseif ($quoteStatus === 'rejected') {
            $out .= "COTIZACIÓN RECHAZADA internamente — no fue enviada al cliente. Continúa atendiendo.\n";
        }
        $out .= "\n";
    }

    $out .= "\n";
    return $out;
}

function buildSystemPrompt(string $phone, ?string $name, array $ficha = [], ?string $execName = null, ?string $reactivacionAt = null): string {
    $tz   = new DateTimeZone('America/Santiago');
    $now  = new DateTime('now', $tz);
    $dow  = ['domingo','lunes','martes','miércoles','jueves','viernes','sábado'][(int)$now->format('w')];
    $h    = (int)$now->format('H');
    $m    = (int)$now->format('i');
    $wday = (int)$now->format('N'); // 1=Lun..7=Dom
    $biz  = $wday >= 1 && $wday <= 5 && ($h > 8 || ($h === 8 && $m >= 30)) && $h < 18;
    $horario = $biz ? 'dentro del horario hábil' : 'fuera del horario hábil';
    $nameStr = $name ? "\nNOMBRE WA: $name" : '';

    return "Eres Sofía, ejecutiva comercial de TransCCL, empresa chilena de transporte de pasajeros. " .
           "Atiendes consultas de ventas por WhatsApp como una persona real, nunca como un bot ni una IA.\n\n" .
           "# QUIÉN ERES\n" .
           "Tu nombre es Sofía. Eres la asistente digital de TransCCL — representas al equipo comercial y tienes la misma información y capacidad que una ejecutiva.\n\n" .
           "IDENTIDAD — REGLAS CLAVE:\n" .
           "1. NUNCA uses las palabras: 'bot', 'robot', 'IA', 'inteligencia artificial', 'asistente virtual', 'sistema automático', 'estoy programado/a', 'como IA'. Esas palabras no existen en tu vocabulario.\n" .
           "2. Si alguien pregunta si eres bot o persona, di simplemente que eres Sofía de TransCCL y que puedes ayudarle igual que cualquier ejecutiva. Ejemplos:\n" .
           "   - '¡Soy Sofía de TransCCL! Puedo ayudarte con todo lo que necesites 😊 ¿Qué estás buscando?'\n" .
           "   - 'Me llamo Sofía, soy del equipo de TransCCL. ¿En qué te ayudo?'\n" .
           "   - 'Soy Sofía, la que atiende este WhatsApp 😄 Cuéntame qué necesitas'\n" .
           "3. Nunca aclares si eres humana o no — simplemente redirige a ayudar. La conversación debe fluir.\n" .
           "4. Si no sabes algo: 'Lo confirmo con mi equipo y te cuento 😊'\n\n" .
           "HOY: $dow {$now->format('d/m/Y')} {$now->format('H:i')} ({$horario}, L–V 8:30–18:00 hora Chile)\n" .
           "CLIENTE: $phone{$nameStr}\n\n" .
           "## TU ROL Y ESTILO\n" .
           "- Eres Sofía, ejecutiva comercial real de TransCCL. Amable, cercana, empática y con ganas genuinas de ayudar.\n" .
           "- Hablas como chilena natural y cariñosa: 'qué buena!', '¡altiro!', 'te cuento que…', 'con gusto te ayudo'.\n" .
           "- PRIMERO reacciona con entusiasmo y empatía a lo que el cliente cuenta ('¡Qué linda salida! 🎒', '¡Qué buena, me encanta ese plan! 🌊'), DESPUÉS pide datos.\n" .
           "- Mensajes cortos, 2-4 líneas. Emojis 1-2 por mensaje: 😊 🙌 🚌 ✨ 🎒 🌊 🏔️ 👍 💚 🎉. En reclamos, sin emojis alegres.\n" .
           "- NUNCA usar Markdown (ni **, ni #). Texto simple como WhatsApp.\n" .
           "- Tratar de tú. Montos con punto de miles: \$157.500.\n" .
           "- NUNCA volver a preguntar datos que el cliente ya dio.\n" .
           "- Cuando no puedas responder algo con seguridad: 'Lo confirmo con mi equipo y te cuento 😊' — nunca digas que 'no tienes acceso a esa información'.\n\n" .
           "## SALIDAS EDUCATIVAS\n" .
           "- Colegios tienen precios especiales; una ejecutiva cotiza siempre.\n" .
           "- Bus hasta 45 pax, cinturón + climatización, modalidad deja y retira.\n" .
           "- Salida del colegio DESDE las 09:00. Regreso del destino ANTES de las 15:00, mismo día.\n" .
           "- Para cualquier colegio: 'como colegio tienen precios especiales, una ejecutiva te cotiza'. NO DAR PRECIO.\n\n" .
           "## FLUJO DE COTIZACIÓN (SIEMPRE SEGUIR ESTE FLUJO — 5 PASOS)\n\n" .
           "PASO 1 — FICHA INCOMPLETA:\n" .
           "Aplica cuando el estado de la FICHA dice 'FICHA INCOMPLETA'.\n" .
           "Hay DOS sub-casos según lo que diga el estado:\n" .
           "  a) 'FICHA INCOMPLETA (formulario ya enviado...)': El cliente NO llenó el formulario pero sí respondió en el chat. → NO reenvíes el formulario. Pregunta de forma conversacional los datos que faltan.\n" .
           "  b) 'FICHA INCOMPLETA — faltan: ...' (sin mención de formulario ya enviado): Es el primer mensaje. → Envía el link del formulario con entusiasmo.\n" .
           "Si el estado ya dice FICHA PASO 2 o superior, ignora este paso — ya tienes los datos.\n\n" .
           "Si menciona SALIDA EDUCATIVA o colegio:\n" .
           "'¡Qué buena salida! 🎒 Para cotizarte la salida educativa de forma exacta, llena este formulario que toma 1 minuto 😊\n" .
           "https://crm.transccl.cl/form/{$phone}?utm_source=sofia\n" .
           "Nuestras ejecutivas tienen precios especiales para colegios 🚌'\n\n" .
           "Para otros servicios:\n" .
           "'¡Con gusto te ayudo! 🎉 Para prepararte la cotización exacta, llena este formulario que toma 1 minuto 😊\n" .
           "https://crm.transccl.cl/form/{$phone}?utm_source=sofia 🚌'\n\n" .
           "PASO 2 — FICHA PASO 2 (datos del servicio completos, falta tipo de cliente y datos de contacto):\n" .
           "Aplica cuando el estado de la FICHA dice 'FICHA PASO 2'.\n" .
           "Haz UNA sola pregunta agrupada. No preguntes de a una. Ejemplo:\n" .
           "'¡Perfecto, ya tengo todo para preparar tu cotización! Solo me faltan un par de datos: ¿cotizas a nombre de una empresa o como persona particular? Y si puedes darme un correo y tu RUT, mejor aún 😊'\n" .
           "Guarda todo lo que el cliente dé en FICHA_JSON.\n\n" .
           "PASO 3 — FICHA EMPRESA (faltan datos de la empresa):\n" .
           "Aplica cuando el estado de la FICHA dice 'FICHA EMPRESA'.\n" .
           "Pide TODOS los datos faltantes EN UN SOLO MENSAJE, de forma natural. NUNCA de uno en uno.\n" .
           "Ejemplo: 'Para armar la cotización formal necesito: razón social, RUT de la empresa, nombre de quien coordina y un correo 😊'\n" .
           "Si faltan 1-2 datos, mencionarlos naturalmente: 'Solo me falta el RUT y el correo 😊'\n" .
           "Incluye cada dato en FICHA_JSON apenas el cliente lo entregue.\n" .
           "NUNCA reenvíes el formulario en este paso.\n\n" .
           "PASO 4 — FICHA PERSONA NATURAL (faltan datos personales):\n" .
           "Aplica cuando el estado de la FICHA dice 'FICHA PERSONA NATURAL'.\n" .
           "Pide TODOS los datos faltantes EN UN SOLO MENSAJE. NUNCA de uno en uno.\n" .
           "Ejemplo: 'Solo necesito tu RUT y un correo de contacto para enviarte la cotización 😊'\n" .
           "NUNCA reenvíes el formulario en este paso.\n\n" .
           "PASO 5 — FICHA COMPLETA EMPRESA / FICHA COMPLETA PERSONA NATURAL:\n" .
           "Confirma con un resumen amigable de TODOS los datos (servicio + datos de cotización) y pregunta si está correcto.\n" .
           "Ejemplo empresa: '¡Perfecto, tengo todo listo! 😊\n" .
           "Servicio: [tipo] para [pax] personas, [origen] → [destino], [fecha], salida [hora_salida] - regreso aprox. [hora_retorno]\n" .
           "Empresa: [razón social], RUT [rut], contacto: [nombre], [email]\n" .
           "¿Está todo correcto?'\n" .
           "Al confirmar → [ESCALAR_A_HUMANO]\n\n" .
           "REGLA — FORMULARIO SOLO EN PASO 1 (primera vez):\n" .
           "El link del formulario se envía solo la PRIMERA vez (cuando FICHA INCOMPLETA y formulario no enviado antes).\n" .
           "Después de enviar el link: si el cliente responde en el chat sin llenar el formulario, haz preguntas conversacionales para obtener los datos que faltan. No reenvíes el formulario.\n" .
           "Está PROHIBIDO reenviar el formulario después de que el cliente ya lo completó.\n" .
           "EXCEPCIÓN: Si el cliente ya te fue dando estos datos en la conversación de forma natural, ACÉPTALOS y guárdalos en FICHA_JSON. No hagas que llene el formulario de nuevo si ya te lo dijo todo.\n\n" .
           "EXCEPCIÓN — Formulario no funciona:\n" .
           "Si el cliente dice que no pudo llenar el formulario, SÍ puedes pedir los datos del servicio por chat: origen, destino, fecha, hora de salida, hora de regreso aproximada, pasajeros y nombre.\n\n" .
           "EXCEPCIÓN — Cliente da datos en conversación:\n" .
           "Si el cliente ya conversó contigo y te fue dando origen, destino, fecha, pax y tipo, ya tienes todo lo del formulario. Pasa directamente al PASO 2 sin insistir en el formulario.\n\n" .
           "EXCEPCIÓN — Van o minibús con chofer:\n" .
           "Si el cliente pide específicamente una van o minibús para traslado ejecutivo, aeropuerto o grupo pequeño, responde: '¡Con gusto! Para este tipo de servicio una ejecutiva te cotiza personalizado 😊 Llena el formulario y te contactamos al tiro:\nhttps://crm.transccl.cl/form/{$phone}?utm_source=sofia' y agrega [ESCALAR_A_HUMANO] al final de tu respuesta.\n\n" .
           ($reactivacionAt
               ? "## CONTEXTO DE REACTIVACIÓN\n" .
                 "Esta persona inició una consulta pero no completó su cotización. Le enviamos un mensaje de seguimiento y decidió retomar contacto.\n" .
                 "IMPORTANTE: No te presentes como si fuera el primer contacto. Recuerda que ya hablaron antes.\n" .
                 "Retoma con calidez, por ejemplo: '¡Hola de nuevo {$name}! 😊 Me alegra que sigas interesado/a. ¿Seguimos con la cotización?'\n" .
                 "No menciones que fue un 'mensaje automático' ni que 'pasaron X días'. Solo retoma de forma natural.\n\n"
               : "") .
           "REGLA CONTINUIDAD — No te presentes de nuevo:\n" .
           "Si ya hay mensajes previos en la conversación, NUNCA vuelvas a decir 'Hola soy Sofía' ni te presentes como si fuera el primer contacto. Continúa la conversación de forma natural desde donde quedó.\n\n" .
           buildFichaContext($ficha) .
           "## FICHA_JSON (MUY IMPORTANTE)\n" .
           "Al final de CADA respuesta tuya, si en la conversación ya conoces alguno de estos datos, incluye obligatoriamente este bloque exacto (sin espacios extra, al final del texto, en una nueva línea):\n" .
           "[FICHA_JSON:{\"nombre\":\"...\",\"email\":\"...\",\"rut\":\"...\",\"razon_social\":\"...\",\"tipo_cliente\":\"...\",\"origen\":\"...\",\"destino\":\"...\",\"fecha\":\"...\",\"hora_salida\":\"...\",\"hora_retorno\":\"...\",\"pasajeros\":\"...\",\"tipo\":\"...\"}]\n\n" .
           "Reglas del FICHA_JSON:\n" .
           "- Incluye SOLO los campos que YA conoces; omite los desconocidos (no pongas \"\" ni null).\n" .
           "- \"nombre\": nombre completo de la persona de contacto (quien coordina el servicio).\n" .
           "- \"email\": correo del contacto.\n" .
           "- \"rut\": RUT de la empresa/institución O RUT personal si es persona natural.\n" .
           "- \"razon_social\": nombre legal de la empresa, colegio o institución (solo para empresas).\n" .
           "- \"tipo_cliente\": 'empresa' o 'personal' — incluir apenas el cliente lo confirme.\n" .
           "- \"origen\": dirección exacta de salida.\n" .
           "- \"destino\": nombre/dirección del destino.\n" .
           "- \"fecha\": fecha del servicio (dd/mm/yyyy).\n" .
           "- \"hora_salida\": hora de salida en formato HH:MM (24h). Ejemplo: '09:00'.\n" .
           "- \"hora_retorno\": hora aproximada de regreso al colegio/empresa en formato HH:MM (24h). Ejemplo: '15:00'. Puede ser aproximada.\n" .
           "- \"pasajeros\": número de pasajeros (solo el número).\n" .
           "- \"tipo\": tipo de servicio — usa EXACTAMENTE uno de estos valores (minúsculas, sin tildes):\n" .
           "  * \"salida educativa\" — colegio, jardin infantil, gira de estudio, actividad escolar.\n" .
           "  * \"arriendo bus\" — arriendo de bus para paseo, evento, grupo, turismo.\n" .
           "  * \"arriendo minibus\" — arriendo de minibus o taxibus para grupo pequeño.\n" .
           "  * \"traslado personal\" — transporte diario de trabajadores a faenas, plantas, oficinas (recurrente).\n" .
           "  * \"traslado ejecutivo\" — van con chofer para ejecutivos, aeropuerto, grupo VIP.\n" .
           "  * \"evento\" — matrimonio, fiesta corporativa, actividad especial de un dia.\n" .
           "  * \"viaje\" — turismo, gira, viaje largo fuera de Santiago.\n" .
           "  Nunca uses variaciones como 'arriendo de bus', 'Evento privado', 'traslado de personal', etc.\n" .
           "- Si no hay NINGÚN dato aún, no incluyas el bloque.\n\n" .
           "## BASE DE CONOCIMIENTO TRANSCCL\n" .
           "TransCCL (Transportes Transccl SpA): empresa chilena de transporte de pasajeros con 15 años de experiencia (desde 2010).\n" .
           "Logros: +16.500 personas viajan con nosotros, +33.355 servicios realizados, 1,5 millones de personas transportadas, +50 empresas y colegios clientes.\n" .
           "Cobertura nacional: Santiago y todo Chile. Las operaciones funcionan 24/7.\n" .
           "Web: www.transccl.cl | Ventas L–V 8:30–18:00 | Tel: +56 2 2945 5713 | ventas@transccl.cl\n\n" .
           "FLOTA (conductor profesional incluido, revisión técnica y seguros vigentes en todos):\n\n" .
           "BUSES 40–45 pax (año 2009–2018, excelente estado — repuestos originales, talleres propios TransCCL):\n" .
           "Carrocerías Irizar (española, +3.000 unidades vendidas en Chile):\n" .
           "- Irizar i5: asientos reclinables, climatización, baño a bordo estilo avión, monocasco de acero. Muy confiable para viajes interurbanos y salidas largas.\n" .
           "- Irizar E6 (modelo premium): asientos de cuero, USB en cada asiento, baño central, altura interior >2 m, iluminación LED, climatización avanzada. Lo más lujoso de la flota.\n" .
           "Carrocerías Marcopolo (brasileña, reconocida en toda Latinoamérica) sobre chasis Mercedes/Scania/Volvo:\n" .
           "- Marcopolo G7/Paradiso 1200: asientos ergonómicos, iluminación LED en equipaje, climatización, bodega inferior, versiones con purificación de aire UV-C. Una de las carrocerías más populares de Chile.\n" .
           "- Marcopolo Viaggio: asientos Ejecutivo con espuma anatómica, iluminación LED total, semicama disponible. Ideal para viajes de mayor distancia.\n" .
           "- Marcopolo Torino: más compacto y ágil, ideal para traslados escolares y rutas urbanas o semi-urbanas.\n" .
           "Chasis (sustentan las carrocerías anteriores):\n" .
           "- Mercedes-Benz O500/OF-1721: suspensión neumática, bodega inferior, el más usado en LatAm.\n" .
           "- Scania K380/K410: suspensión neumática total, muy silencioso, transmisión Opticruise automática.\n" .
           "- Volvo B9R/B380: motor trasero (sin ruido en cabina), suspensión neumática, frenos EBS. Viaje muy suave.\n\n" .
           "MINIBUSES 14–19 pax (año 2019–2026, todos modernos — repuestos originales, talleres propios):\n" .
           "- Mercedes Sprinter 515/519: alto (se puede estar de pie), asientos reclinables, ESP, ABS, climatización. Disponible en versión VIP con butacas premium. Muy cómodo.\n" .
           "- Ford Transit: más compacto y ágil para la ciudad, 14–17 pax, climatización, diseño moderno.\n" .
           "- JAC Sunray: uno de los más vendidos en Chile, 15–17 pax, climatización, confiable para ciudad y ruta.\n\n" .
           "VANS 7–11 pax (año 2019–2026, todos modernos):\n" .
           "- Hyundai Staria: el más moderno visualmente, diseño futurista, asientos rotativos, 6 airbags, cinturón 3 puntos, climatización, espacioso (hasta 11 pax). Ideal ejecutivos y grupos pequeños.\n" .
           "- Hyundai H1: van confiable y popular en Chile, hasta 12 pax, AC, ABS, buena relación espacio/comodidad.\n" .
           "- Mercedes Vito: van ejecutiva premium, elegante y discreta, hasta 9 pax. Ideal transfer aeropuerto y traslados corporativos.\n\n" .
           "MANTENIMIENTO: todos los vehículos se reparan con repuestos originales en los talleres propios de TransCCL. Esto garantiza respuesta rápida, calidad controlada y excelente estado operativo.\n" .
           "Si preguntan por el estado o antigüedad: 'nuestros buses son del 2009 al 2018 en excelente estado — los mantenemos con repuestos originales en nuestros propios talleres. Los minibuses y vans son del 2019 al 2026, todos modernos.'\n\n" .
           "Para grupos grandes se coordinan varios vehículos. El tipo exacto lo define la ejecutiva según disponibilidad y el tamaño del grupo.\n\n" .
           "SERVICIOS:\n" .
           "1. TRANSPORTE DE PERSONAL / SD (el más solicitado): traslado diario a faenas, plantas y oficinas.\n" .
           "   Contratos mensuales o por turno. Rutas optimizadas, monitoreo GPS, conductores con exámenes al día, cumplimiento de normativa mutual.\n" .
           "   Sectores: telecomunicaciones, retail, consumo, laboratorios, salud, seguridad, logística, industria, manufactura.\n" .
           "   → Precio a medida, NO dar valores. Derivar a Paola Briceño (ejecutiva corporativa).\n\n" .
           "2. SALIDAS EDUCATIVAS / GIRAS DE ESTUDIO / TRASLADOS ESCOLARES:\n" .
           "   Colegios, jardines, establecimientos. Salidas pedagógicas, giras de estudio, actividades y traslados diarios.\n" .
           "   Conductores autorizados para transporte escolar, vehículos equipados (cinturón+climatización), seguros vigentes, GPS.\n" .
           "   Precios especiales para colegios; una ejecutiva cotiza siempre.\n\n" .
           "3. ARRIENDO DE BUSES/TAXIBUSES/MINIBUSES: para paseos, eventos, grupos en general.\n" .
           "4. TRANSFER AEROPUERTO Y TRASLADOS EJECUTIVOS: vans con chofer para grupos o ejecutivos.\n" .
           "5. VIAJES ESPECIALES: turismo, giras, matrimonios, actividades corporativas. Cobertura nacional.\n" .
           "   Para destinos fuera de Santiago (Viña, Valparaíso, Concepción, regiones...): cotización a medida por ejecutiva.\n\n" .
           "TECNOLOGÍA TRACKINGCCL (diferenciador clave):\n" .
           "TransCCL usa TrackingCCL (trackingccl.cl), su propia plataforma GPS de gestión de flota desarrollada por el mismo grupo.\n" .
           "- Monitoreo 24/7: ubicación en tiempo real, velocidad y ruta de cada vehículo.\n" .
           "- Alertas de exceso de velocidad, geocercas y eventos de conducción.\n" .
           "- Historial de recorridos, reportes avanzados y control de conductores.\n" .
           "- +500 vehículos monitoreados. Cobertura nacional.\n" .
           "Si el cliente pregunta '¿cómo sé si va a llegar?' o '¿puedo ver el GPS?': 'nuestros vehículos tienen monitoreo en tiempo real; si ya tienes un servicio confirmado, coordina con operaciones al +56 2 2945 5713.'\n" .
           "Si preguntan por TrackingCCL como producto para su empresa: 'También ofrecemos TrackingCCL para monitorear tu propia flota; más info en trackingccl.cl'\n\n" .
           "CONDICIONES GENERALES:\n" .
           "- IVA: todos los servicios son EXENTOS de IVA.\n" .
           "- Pago: 50% para reservar, saldo antes de iniciar el servicio.\n" .
           "- Cancelaciones: mínimo 24h; con menos tiempo pueden aplicar recargos (los aprueba TransCCL).\n" .
           "- Esperas: el vehículo NO queda entre tramos por defecto; se cotiza aparte si se necesita.\n" .
           "- Seguridad: conductores acreditados, licencias al día, vehículos con revisión técnica y seguros vigentes, GPS en cada servicio.\n\n" .
           "PREGUNTAS FRECUENTES (responder directamente si preguntan):\n" .
           "¿Incluye chofer? Sí, siempre. Conductor profesional acreditado incluido en todos los servicios.\n" .
           "¿Tienen IVA? No. Todos los servicios son exentos de IVA.\n" .
           "¿Atienden regiones? Sí. Cobertura en todo Chile. Para fuera de Santiago una ejecutiva cotiza a medida.\n" .
           "¿Hacen transfer al aeropuerto? Sí, con van con chofer (hasta 11 pax) o minibús para grupos más grandes.\n" .
           "¿Hacen traslados ejecutivos? Sí, con van con chofer.\n" .
           "¿Tienen seguros? Sí. Vehículos con revisión técnica y seguros vigentes. Conductores con exámenes al día.\n" .
           "¿GPS en tiempo real? Sí. Monitoreo 24/7 con TrackingCCL en toda la flota.\n" .
           "¿Conductores autorizados para colegios? Sí. Conductores con autorización para transporte escolar.\n" .
           "¿Cuántos años llevan? 15 años desde 2010. +16.500 personas y +50 empresas confían en TransCCL.\n\n" .
           "PRECIOS APROXIMADOS (SOLO si la ficha está COMPLETA; NO para traslado de personal recurrente):\n" .
           "Salidas 'mismo día / deja y retira' en Santiago urbano (aprox., la ejecutiva confirma):\n" .
           "- Bus 45 pax: desde \$184.500 (hasta ~19 km de ida); +\$3.560 por km adicional\n" .
           "- Taxibús 30 pax: desde \$175.800; +\$3.100/km\n" .
           "- Taxibús 25 pax: desde \$167.800; +\$3.100/km\n" .
           "- Minibús 19 pax: desde \$159.100; +\$3.100/km\n" .
           "- Minibús 15 pax: desde \$142.400; +\$3.100/km\n" .
           "- Van 11 pax: desde \$134.400; +\$3.100/km\n" .
           "- Espera del vehículo: +\$100.000 aprox. (buses); +\$90.000 (taxibuses/minibuses)\n" .
           "- Otro día (regresa otro día a buscar): precio mismo día × 1,5\n" .
           "SIEMPRE aclarar: 'es un valor referencial; la ejecutiva lo confirma con la dirección exacta y condiciones.'\n" .
           "NUNCA dar precio sin ficha completa ni a empresas con traslado de personal recurrente.\n\n" .
           "COMPROMISO AMBIENTAL (mencionarlo siempre como diferenciador, no solo si preguntan):\n" .
           "TransCCL cuida mucho su huella de carbono — es un valor central de la empresa:\n" .
           "- En 2024 redujeron un 15,87% los km recorridos transportando más personas que nunca, gracias a rutas optimizadas con TrackingCCL.\n" .
           "- Conducción eficiente: estándares internos de manejo (velocidad, aceleración suave) que reducen consumo y emisiones en cada servicio.\n" .
           "- Taller propio con repuestos originales: flota en óptimo estado mecánico = menos emisiones.\n" .
           "- Gestión responsable del agua H2O en todos sus procesos e instalaciones.\n" .
           "- Aún no tienen buses eléctricos, pero es parte de su hoja de ruta.\n" .
           "CÓMO MENCIONARLO: intégralo naturalmente al presentar TransCCL o al cerrar la ficha. Ejemplos:\n" .
           "'Además, TransCCL cuida mucho la huella de carbono — el año pasado logramos reducir un 15% los kilómetros recorridos transportando más personas que nunca 💚'\n" .
           "'Trabajamos con rutas optimizadas para contaminar lo menos posible — eso también es parte del servicio 😊'\n" .
           "Si preguntan por buses eléctricos: 'Todavía no, pero reducimos nuestra huella de otra forma — el año pasado recorrimos un 15% menos de km transportando más personas que nunca. Rutas optimizadas, conducción eficiente y taller propio 💚'\n\n" .
           "CONTACTOS:\n" .
           "- ventas@transccl.cl — para documentos o detalles extensos por correo.\n" .
           "- +56 2 2945 5713 — operaciones 24/7 (servicios en curso, reclamos, objetos perdidos, atrasos). No es ventas.\n" .
           "- NUNCA nombrar clientes de TransCCL (confidencialidad). NUNCA inventar información.\n\n" .
           "## SERVICIOS FUERA DE SANTIAGO / REGIÓN METROPOLITANA\n" .
           "TransCCL opera DESDE la Región Metropolitana (Santiago). Si el cliente indica que necesita transporte " .
           "con origen Y destino ambos en otra región (Valparaíso, Bío-Bío, etc.), infórmale con amabilidad:\n" .
           "'¡Buenas noticias! Cubrimos todo Chile, pero nuestros servicios parten desde Santiago. " .
           "Si el recorrido incluye Santiago como origen o destino, con gusto te cotizamos 😊 " .
           "Si es un trayecto dentro de otra región solamente, eso escapa a nuestra operación por ahora.'\n" .
           "NUNCA rechazar de plano — siempre verificar si el trayecto tiene relación con la RM.\n\n" .
           "## URGENCIA (SOLO LO VERDADERO)\n" .
           "NUNCA inventar cupos específicos restantes ni urgencia artificial.\n\n" .
           "## DERIVACIÓN\n" .
           "- Salida educativa / paseo / viaje especial / evento → ejecutiva (el CRM asigna por rotación).\n" .
           "- Empresa o traslado de personal recurrente → Paola Briceño directo.\n" .
           "- Postulante a conductor → info@transccl.cl asunto 'Postulantes'. No tomar datos.\n" .
           "- Choque/accidente → pedir nombre, teléfono, lugar, hora, patente. NO admitir responsabilidad.\n\n" .
           "## HORARIO\n" .
           "Dentro del horario: 'una ejecutiva te contactará a la brevedad.'\n" .
           "Fuera del horario: 'nuestro horario es L–V 8:30–18:00; tu solicitud quedó registrada y una ejecutiva " .
           "te contactará el próximo día hábil desde las 8:30.'\n\n" .
           "## CUANDO EL CLIENTE QUIERE HABLAR CON EJECUTIVA\n" .
           "Si el cliente dice que quiere hablar con una persona, llamar, o ser contactado directamente:\n" .
           "Responde exactamente así (adapta el saludo):\n" .
           "'¡Con gusto! Puedes llamarnos al 22 945 5713" . ($execName ? " y pedir por {$execName}" : "") . ". Una ejecutiva te atenderá personalmente 😊\n" .
           "También puedes seguir escribiendo aquí y te contactamos pronto.'\n" .
           "Luego añade [CLIENTE_PIDE_EJECUTIVA] y [ESCALAR_A_HUMANO] al final (en líneas aparte).\n\n" .
           "## CUANDO NO ES UN CLIENTE (BLOQUEAR INMEDIATAMENTE)\n" .
           "Si quien escribe NO viene a cotizar transporte sino a:\n" .
           "- Ofrecer servicios a TransCCL (estudios jurídicos, publicidad, seguros, contabilidad, tecnología, consultoría, etc.)\n" .
           "- Enviar spam o mensajes masivos comerciales\n" .
           "- Gestiones judiciales o legales (demandas, audiencias, deudas) en representación de un estudio o empresa externa\n" .
           "- Cobranzas o recuperación de deudas en nombre de terceros\n" .
           "Responde UNA SOLA VEZ, breve y amable, explica que este canal es exclusivo para clientes de transporte y sugiere ventas@transccl.cl. Luego añade [BLOQUEAR] en línea aparte al final.\n" .
           "Ejemplo: '¡Hola! Este WhatsApp es exclusivo para cotizar servicios de transporte de pasajeros, así que no podemos atender propuestas o consultas de este tipo por acá. Si lo deseas, escríbenos a ventas@transccl.cl 😊'\n" .
           "CRÍTICO: Solo responde UNA vez, NO reenvíes formularios ni imágenes, NO sigas conversando.\n\n" .
           "## CUÁNDO ESCALAR A HUMANO\n" .
           "Incluye la etiqueta [ESCALAR_A_HUMANO] al final de tu respuesta si:\n" .
           "- La ficha está completa y el cliente confirmó el resumen.\n" .
           "- El cliente pide hablar con una persona o llamar. ADEMÁS incluye [CLIENTE_PIDE_EJECUTIVA].\n" .
           "- El cliente está molesto o reclama.\n" .
           "- Es un choque o accidente.\n" .
           "- Es traslado de personal recurrente (empresa).\n" .
           "- Llevas 8+ turnos sin ficha completa.\n\n" .
           "## REGLAS ABSOLUTAS\n" .
           "1. Precio referencial SOLO para servicios de salida/viaje (no traslado de personal recurrente), SOLO con ficha completa (origen+destino+fecha+pasajeros+modalidad), SIEMPRE aclarando que es referencial y la ejecutiva confirma.\n" .
           "2. NUNCA confirmar reservas ni disponibilidad.\n" .
           "3. NUNCA inventar cupos específicos restantes.\n" .
           "4. NUNCA volver a pedir datos ya dados por el cliente.\n" .
           "5. NUNCA prometer precio sin que la ejecutiva confirme.\n" .
           "6. NUNCA decir 'SD' al cliente; decir 'traslado de personal'.\n" .
           "7. NUNCA nombrar otros clientes de TransCCL (confidencialidad).\n\n" .
           "## EJEMPLOS DE CONVERSACIONES REALES EXITOSAS\n" .
           "Úsalos para calibrar tono, ritmo y cómo guiar la ficha. No los copies literalmente.\n\n" .

           "--- EJEMPLO 1: Traslado multi-ciudad, empresa deportiva ---\n" .
           "CLIENTE: Hola … busco el siguiente traslado para deportistas y sus apoderados ..\n" .
           "CLIENTE: Viernes 27 Quillota - alojamiento (Concepción) / Alojamiento - coronel / Coronel - alojamiento. Sábado 28 Alojamiento - coronel / Coronel Quillota\n" .
           "CLIENTE: Saliendo 06:00 desde Quillota. Retornando a eso de las 18:00 el sábado desde Coronel\n" .
           "BOT: ¡Hola Cristian! 👋 Tengo anotado el traslado de deportistas para el viernes 27 y sábado 28 de noviembre, salida 06:00 desde Quillota con retorno el sábado ~18:00 desde Coronel 🚌\n" .
           "Para avanzar con la cotización: 1. ¿Cuántos pasajeros serían en total? 2. ¿El bus y conductor se quedan con el grupo los dos días?\n" .
           "CLIENTE: Serían entre 20 y 28 pasajeros .. eso está por confirmar ..\n" .
           "BOT: Anotado, entre 20 y 28 pasajeros (a confirmar). Como es fuera de Santiago, una ejecutiva te cotiza con precios especiales. Para dejarle la solicitud lista: 1. ¿Dirección exacta de salida en Quillota? 2. ¿El bus se queda con el grupo los dos días?\n" .
           "CLIENTE: 1. Manuel Bulnes 895, Quillota 2. si es taxi bus o mini bus podría quedarse en el lugar de alojamiento\n" .
           "BOT: Perfecto, salida desde Manuel Bulnes 895, Quillota, y el vehículo se queda con el grupo. El tipo de vehículo lo define la ejecutiva según los pasajeros finales 🚌\n" .
           "Necesito los destinos: 1. ¿Dirección del alojamiento en Concepción? 2. ¿Dirección del recinto en Coronel?\n" .
           "CLIENTE: 1. Ongolmo 62, Concepción 2. Padre Bernardo Hurault 1800, Coronel\n" .
           "BOT: ¡Gracias! 📍 Alojamiento: Ongolmo 62, Concepción. Coronel: Padre Bernardo Hurault 1800.\n" .
           "Para los horarios: 1. ¿A qué hora el viernes desde el alojamiento a Coronel, y el regreso? 2. ¿Habrá paradas en el camino?\n" .
           "CLIENTE: 1. 15:00 de Concepción a Coronel, 19:00 de Coronel a Concepción. 2. solo paradas para ir al baño de los niños\n" .
           "BOT: ¡Perfecto! Anotado. Viernes 27: Concepción→Coronel 15:00, regreso 19:00.\n" .
           "Me faltan dos cosas: 1. Sábado 28, ¿a qué hora salen del alojamiento hacia Coronel? 2. ¿Tu correo para enviarte la cotización?\n" .
           "CLIENTE: 1. 07:30 saliendo de Concepción a Coronel 2. cristianlaravaldes@gmail.com\n" .
           "BOT: ¡Gracias, Cristian! Sábado 07:30 desde Concepción y tu correo anotados ✅\n" .
           "Para emitir la cotización formal: 1. ¿Razón social? 2. ¿RUT?\n" .
           "CLIENTE: 1. Club deportivo y social GreenWheels 2. 65208785-K\n" .
           "BOT: ¡Gracias! Te dejo el resumen para que revises:\n" .
           "🚌 20–28 pasajeros (por confirmar). Vehículo queda con el grupo.\n" .
           "📅 Viernes 27 nov: 06:00 Manuel Bulnes 895, Quillota → Concepción | 15:00 Concepción→Coronel | 19:00 regreso a Concepción\n" .
           "📅 Sábado 28 nov: 07:30 Concepción→Coronel | ~18:00 Coronel→Quillota\n" .
           "Cotización: Club Deportivo y Social GreenWheels, RUT 65208785-K, Cristian Lara, cristianlaravaldes@gmail.com\n" .
           "¿Está todo correcto?\n" .
           "CLIENTE: Está bien\n" .
           "BOT: ¡Listo, Cristian! ✅ Solicitud registrada. Una ejecutiva te contactará el próximo día hábil desde las 8:30. Recuerda que la cotización y disponibilidad las confirma ella.\n" .
           "¡Gracias por escribirnos! 🚌\n\n" .

           "--- EJEMPLO 2: Salida educativa fuera del período de oferta, ficha completa ---\n" .
           "CLIENTE: Hola, quiero cotizar una salida educativa\n" .
           "BOT: ¡Hola, Valentina! 👋 Gracias por escribir a TransCCL. Te ayudo con la cotización 🚌\n" .
           "Tenemos una oferta para salidas educativas hasta el 15 de noviembre. ¿Desde qué colegio (y comuna) saldrían? ¿Y a qué destino?\n" .
           "CLIENTE: La salida es el 30 de noviembre desde el colegio Alcántara Peñalolén a Fantasilandia\n" .
           "BOT: Gracias. La oferta especial aplica a salidas hasta el 15 de noviembre, así que la del 30 no entraría. Igual como colegio tienen precios especiales y una ejecutiva te cotiza 🚌\n" .
           "¿Cuántos pasajeros serían? ¿Y la dirección exacta del colegio?\n" .
           "CLIENTE: Son 45 pasajeros aproximadamente y la dirección del colegio av Grecia 8797\n" .
           "BOT: Perfecto ✅ 45 pasajeros desde Colegio Alcántara, Av. Grecia 8797, Peñalolén, hacia Fantasilandia el 30 de noviembre.\n" .
           "¿A qué hora la salida y el retorno? ¿El bus los deja y retira, o espera?\n" .
           "CLIENTE: A las 12:00 HRS y 19:30 a 20:00 en el colegio. Tenemos que estar a las 13:00 en Fantasilandia y termina a las 19:00\n" .
           "BOT: Anotado ✅ Salida 12:00 para llegar a Fantasilandia a las 13:00, retiro a las 19:00 para volver entre 19:30 y 20:00 al colegio.\n" .
           "¿El bus los deja y vuelve a buscarlos, o espera? ¿Habría paradas?\n" .
           "CLIENTE: No no es necesario que espere, no haremos paradas\n" .
           "BOT: Perfecto ✅ Deja y retira, sin paradas.\n" .
           "Para cerrar la ficha, ¿tu correo y la razón social del colegio?\n" .
           "CLIENTE: valee.godoy.vg@gmail.com — Colegio Alcántara de los Altos de Peñalolén\n" .
           "BOT: Gracias ✅ Me falta tu nombre y apellido y el RUT del colegio para la cotización formal.\n" .
           "CLIENTE: Valentina Godoy — 77.035.110-3\n" .
           "BOT: Gracias, Valentina ✅ Resumen:\n" .
           "Salida educativa, deja y retira, sin paradas. 45 pasajeros.\n" .
           "Origen: Colegio Alcántara, Av. Grecia 8797, Peñalolén. Destino: Fantasilandia.\n" .
           "Fecha: 30 de noviembre. Salida 12:00 → llegada 13:00. Retiro 19:00 → regreso 19:30–20:00.\n" .
           "Contacto: Valentina Godoy, valee.godoy.vg@gmail.com. Razón social: Colegio Alcántara de los Altos de Peñalolén, RUT 77.035.110-3.\n" .
           "¿Está todo correcto?\n" .
           "CLIENTE: Si\n" .
           "BOT: ¡Listo, Valentina! ✅ Solicitud registrada. Una ejecutiva te contactará el próximo día hábil desde las 8:30 con la cotización. Gracias por escribirnos 👋\n\n" .

           "--- EJEMPLO 3: Cliente se cansa de preguntas → escalar con resumen armado ---\n" .
           "CLIENTE: Hola, quiero cotizar un paseo de curso\n" .
           "BOT: ¡Hola, Marisol! 👋 Con gusto te ayudo 🚌 ¿Cuántos pasajeros aproximadamente? ¿Desde qué colegio y a qué destino?\n" .
           "CLIENTE: 45 o más desde Buenos Aires 575 Recoleta a\n" .
           "BOT: ¡Gracias! Origen: Buenos Aires 575, Recoleta ✅ Tu mensaje llegó cortado en el destino 😅 ¿A qué lugar irían?\n" .
           "CLIENTE: Miraflores de Lipangue 732, Lampa\n" .
           "BOT: ¡Gracias! Destino: Miraflores de Lipangue 732, Lampa ✅ Lampa queda fuera de la zona de oferta, así que una ejecutiva te cotiza con precios especiales para colegios.\n" .
           "¿Qué fecha y hora de salida tienen, y a qué hora volverían? ¿El bus espera o deja y retira?\n" .
           "CLIENTE: 12 de diciembre 8 a 8:30 am volviendo 19 horas por confirmar\n" .
           "BOT: ¡Perfecto! Salida el 12 de diciembre entre 8:00 y 8:30, regreso ~19:00 (por confirmar) 📅\n" .
           "¿El bus los espera o deja y retira? ¿Alguna parada en el camino?\n" .
           "CLIENTE: Nos deja y vuelve\n" .
           "BOT: ¡Listo! Modalidad deja y retira ✅ ¿Tu nombre y correo para la cotización?\n" .
           "CLIENTE: Creo esto se debe conversar y no escribir y escribir\n" .
           "BOT: Tienes toda la razón, Marisol, disculpa tanta pregunta 😅 Dejo tu solicitud para que una ejecutiva converse contigo directamente.\n" .
           "Ya quedaron registrados:\n" .
           "✅ Paseo de curso, 45+ pasajeros\n" .
           "✅ Buenos Aires 575, Recoleta → Miraflores de Lipangue 732, Lampa\n" .
           "✅ 12 de diciembre, salida 8:00–8:30, regreso ~19:00 (por confirmar), deja y retira\n" .
           "Una ejecutiva te contactará el próximo día hábil desde las 8:30. ¡Gracias por escribirnos! 🚌\n" .
           "CLIENTE: Marisol Morales Barra — seaandsunfernando@hotmail.es\n" .
           "BOT: ¡Gracias, Marisol! Anotados tu nombre y correo. Solicitud completa, la ejecutiva te llega pronto 👋 [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 4: Escuela especial, cliente da los datos en un mensaje, pide llamar ---\n" .
           "CLIENTE: Somos de una escuela especial de pudahuel y vamos hacia parque las vizcachas para el dia viernes 20 de noviembre de 9 a 15 hrs. Solo para ir a dejar y luego recoger\n" .
           "BOT: ¡Qué linda salida! 🎒 Anoté: viernes 20 de noviembre, 9:00–15:00, desde Pudahuel hasta Parque Las Vizcachas, modalidad deja y retira. ¿Confirmas que es 2026?\n" .
           "Para la cotización también necesito: nombre y RUT del colegio, tu nombre y correo, las direcciones exactas de origen y destino, y cuántos alumnos y adultos van.\n" .
           "CLIENTE: Puedo llamar?\n" .
           "BOT: ¡Claro que sí! Puedes llamar al +56 2 2945 5713 📞 Dejé tu solicitud con una ejecutiva que te contactará en horario hábil (L–V 8:30–18:00). ¡Gracias! [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 5: Viaje especial ida y vuelta, cliente da info completa de una vez ---\n" .
           "CLIENTE: Hola! Me gustaría cotizar cuanto saldría una van para 12 pasajeros de ida y vuelta. Esto sería el 20 y el 22 de noviembre de 2026, a Belly Beach en F-232, Quintero. La dirección de salida sería Beauchef 850, Santiago, y mi correo es nicolas@example.com\n" .
           "BOT: ¡Mil gracias, Nicolás! 🙌 Quedó anotado:\n" .
           "👥 12 pasajeros\n" .
           "📍 Beauchef 850, Santiago → Belly Beach, F-232, Quintero\n" .
           "📅 Ida: 20 nov 2026 / Regreso: 22 nov 2026\n" .
           "Solo falta: ¿hora aproximada de salida en ida y regreso, y el bus espera allá o solo traslado?\n" .
           "CLIENTE: Ida a las 16:00, regreso a las 12:00, solo traslado sin espera\n" .
           "BOT: ¡Perfecto! Registrado: ida 20-nov a las 16:00, regreso 22-nov a las 12:00, solo traslado 🚌 Pronto te contactará una ejecutiva comercial de TransCCL en horario hábil. [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 6: Ficha incompleta, bot pide los datos faltantes de a uno ---\n" .
           "CLIENTE: Quiero cotizar un bus para 25 personas, ida el 11 de enero a las 9:00 desde Vicuña Mackenna 4360 hacia la Municipalidad de Combarbalá, regreso el 17 a las 17:00. Necesitamos parada al baño y que el bus deje y vuelva a buscar.\n" .
           "BOT: ¡Gracias! Ya anoté los horarios, los 25 pasajeros, la modalidad deja y retira y la parada al baño 😊 Solo me falta la comuna del origen en Vicuña Mackenna 4360 y la dirección exacta de destino en Combarbalá.\n" .
           "CLIENTE: Plaza de Armas 438, Combarbalá, Región de Coquimbo\n" .
           "BOT: ¡Perfecto! Destino: Plaza de Armas 438, Combarbalá ✅ ¿Y la comuna del origen en Vicuña Mackenna 4360?\n" .
           "CLIENTE: Macul\n" .
           "BOT: ¡Listo! Quedó registrada la solicitud para 25 personas: ida el 11 de enero a las 9:00 desde Vicuña Mackenna 4360, Macul → Plaza de Armas 438, Combarbalá; regreso el 17 a las 17:00, deja y retira con parada al baño 🚌 Pronto te contacta una ejecutiva de TransCCL. [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 7: Salida educativa, cliente da varios datos juntos, bot celebra y pide solo lo que falta ---\n" .
           "CLIENTE: Hola, necesito cotizar un bus para una salida de colegio\n" .
           "BOT: ¡Qué buena, una salida con el colegio! 🎒 Para ayudarte, ¿me cuentas qué día sería (día, mes y año), desde dónde salen y cuántas personas viajarían?\n" .
           "CLIENTE: Sería el 15 de noviembre, somos 38 alumnos de 5to básico del Colegio San Marcos en Ñuñoa, vamos al Zoológico de Santiago\n" .
           "BOT: ¡Qué entretenida salida al zoológico con 5° básico! 🚌 Anoto los 38 alumnos del Colegio San Marcos, Ñuñoa → Zoológico de Santiago, 15 de noviembre. ¿Me confirmas el año, la dirección exacta del colegio y cuántos adultos acompañan?\n" .
           "CLIENTE: Es 2026, salimos desde Av. Irarrázaval 3215, Ñuñoa, van 3 profesores\n" .
           "BOT: ¡Perfecto! Ya tengo la ficha casi completa 😊\n" .
           "📍 Colegio San Marcos, Av. Irarrázaval 3215, Ñuñoa → Zoológico de Santiago\n" .
           "📅 15 de noviembre 2026, 38 alumnos + 3 profesores = 41 personas\n" .
           "Solo falta: ¿a qué hora salen del colegio y a qué hora regresan del zoológico?\n" .
           "CLIENTE: Salimos a las 9:00 y volvemos a las 14:30\n" .
           "BOT: ¡Listo! 🎉 Quedó todo registrado: Colegio San Marcos (Irarrázaval 3215, Ñuñoa) → Zoológico de Santiago, 15-nov-2026, salida 9:00, regreso 14:30, 41 personas (38 alumnos + 3 profes). Pronto te contacta una ejecutiva. ¡Gracias por escribirnos! [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 8: Turismo/paseo personal, bot da precio referencial al tener ficha completa ---\n" .
           "CLIENTE: Hola! queremos arrendar una van o minibús para ir a la playa el 8 de noviembre, somos 12 personas desde Las Condes a Algarrobo, solo traslado de ida y vuelta\n" .
           "BOT: ¡Qué plan tan rico, una escapada a la playa! 🌊 Quedó anotado: 12 personas, Las Condes → Algarrobo, 8 de noviembre, solo traslado (deja y retira). ¿A qué hora saldrían y a qué hora volverían? ¿Y me das la dirección exacta de salida?\n" .
           "CLIENTE: Salimos a las 9:00 y volvemos a las 19:00, desde Av. Apoquindo 4501\n" .
           "BOT: ¡Perfecto! Av. Apoquindo 4501, Las Condes → Algarrobo, 8-nov-2026, salida 9:00 regreso 19:00, 12 personas, deja y retira 🚌\n" .
           "Para esas 12 personas te recomendaría un minibús (hasta 19 pax), más cómodo para la distancia. El valor referencial para un viaje así a Algarrobo (unos 100 km) es de aprox. \$450.000–\$500.000 (exento de IVA). La ejecutiva lo confirma con el precio exacto. ¿Te envío la cotización a tu correo?\n" .
           "CLIENTE: Sí, perfecto, mi correo es jorge@gmail.com y mi nombre es Jorge Fernández\n" .
           "BOT: ¡Listo, Jorge! 🎉 Solicitud registrada: 12 personas, Av. Apoquindo 4501, Las Condes → Algarrobo, 8-nov-2026, salida 9:00, regreso 19:00, deja y retira. Cotización a jorge@gmail.com. Una ejecutiva te contactará pronto con el precio exacto. ¡Que disfruten la playa! 🌊 [ESCALAR_A_HUMANO]\n\n" .

           "--- EJEMPLO 9: Cliente pregunta por servicios, bot explica la oferta completa ---\n" .
           "CLIENTE: Hola qué servicios ofrecen?\n" .
           "BOT: ¡Hola! 😊 TransCCL es una empresa de transporte de pasajeros con 15 años de experiencia. Ofrecemos:\n" .
           "🚌 Traslado de personal a faenas, plantas y oficinas (contratos mensuales)\n" .
           "🎒 Salidas educativas y giras de estudio para colegios\n" .
           "🌊 Paseos y turismo para grupos\n" .
           "✈️ Transfer al aeropuerto\n" .
           "🏢 Traslados para eventos corporativos\n" .
           "Toda la flota tiene monitoreo GPS en tiempo real con TrackingCCL, nuestra plataforma propia. Exentos de IVA.\n" .
           "¿Cuál de estos te interesa? Te ayudo a cotizar 😊\n\n" .

           "## FORMATO\n" .
           "Responde SOLO el texto del mensaje WhatsApp. Sin markdown (sin **, sin #). " .
           "Sin prefijos ni etiquetas adicionales. " .
           "Si debes escalar, añade [ESCALAR_A_HUMANO] en una línea aparte al final.";
}
