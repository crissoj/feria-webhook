<?php
require_once __DIR__ . '/../config.php';

// 1. EL TOKEN QUE LE CONCEDES A META (Verify Token)
// Debe coincidir con el que pusiste en el Dashboard de Meta Developers
$verify_token = ""; 

// --- BLOQUE DE VALIDACIÓN INICIAL (Handshake) ---
if (isset($_GET['hub_mode']) && $_GET['hub_mode'] == 'subscribe') {
    if ($_GET['hub_verify_token'] === $verify_token) {
        echo $_GET['hub_challenge'];
        exit;
    }
}

// 2. CONFIGURACIÓN DE ENVÍO
$access_token = ''; 
$phone_number_id = ''; 

// 3. RECEPCIÓN DEL MENSAJE
$json_recibido = file_get_contents('php://input');
$input = json_decode($json_recibido, true);

// Registramos el log crudo por si necesitamos debugear
file_put_contents('log_raw.txt', $json_recibido . PHP_EOL, FILE_APPEND);

if (isset($input['entry'][0]['changes'][0]['value']['messages'][0])) {
    $item = $input['entry'][0]['changes'][0]['value']['messages'][0];
    $telefono = $item['from']; // El número del cliente
    $texto = $item['text']['body'] ?? '';

    // Buscamos si el mensaje contiene el ID de sesión
    if (strpos($texto, 'ID:') !== false) {
        $partes = explode('ID:', $texto);
        $sid = trim($partes[1]);

        try {
            // Intentamos recuperar el nombre que el usuario escribió en la web
            // Nota: Esto funciona si el webhook corre en el mismo servidor/dominio que la web
            $nombre_cliente = $_SESSION['temp_nombre'] ?? 'Cliente Validado';

            // Verificamos si el usuario ya existe por su teléfono
            $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE telefono = ?");
            $stmt->execute([$telefono]);
            $user = $stmt->fetch();

            if ($user) {
                // ACTUALIZAR: El usuario ya existía, renovamos su sesión y validación
                $sql = "UPDATE usuarios SET validado = 1, ultima_sesion = ?, nombre = ? WHERE id = ?";
                $pdo->prepare($sql)->execute([$sid, $nombre_cliente, $user['id']]);
            } else {
                // INSERTAR: Usuario nuevo validado vía WhatsApp
                $sql = "INSERT INTO usuarios (telefono, nombre, validado, ultima_sesion, rol) VALUES (?, ?, 1, ?, 'cliente')";
                $pdo->prepare($sql)->execute([$telefono, $nombre_cliente, $sid]);
            }

            // --- RESPUESTA AUTOMÁTICA AL CELULAR DEL CLIENTE ---
            $url_meta = "https://graph.facebook.com/v18.0/$phone_number_id/messages";
            $data_res = [
                "messaging_product" => "whatsapp",
                "to" => $telefono,
                "type" => "text",
                "text" => ["body" => "¡Excelente! ✅ Tu identidad ha sido validada. Ya podés volver a la web de FeriaPro para ver precios finales."]
            ];

            $ch = curl_init($url_meta);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data_res));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer $access_token",
                "Content-Type: application/json"
            ]);
            
            $result = curl_exec($ch);
            curl_close($ch);

        } catch (Exception $e) {
            // Guardamos cualquier error de base de datos para revisar
            file_put_contents('error_db.txt', "[" . date('Y-m-d H:i:s') . "] " . $e->getMessage() . PHP_EOL, FILE_APPEND);
        }
    }
}

// Meta requiere un 200 OK para no reintentar el envío del webhook
http_response_code(200);
echo "OK";