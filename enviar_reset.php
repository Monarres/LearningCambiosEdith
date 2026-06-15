<?php
session_start();
require_once("conexion.php");
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit;
}

$email = trim($_POST['email'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['success' => false, 'message' => 'Correo no válido']);
    exit;
}

// Buscar usuario en la tabla usuarios (admin, franquiciatario y usuario están todos ahí)
$stmt = $pdo->prepare("SELECT id_usuario, nombre, email FROM usuarios WHERE email = ?");
$stmt->execute([$email]);
$user = $stmt->fetch();

// Por seguridad: siempre responder igual aunque no exista el correo
if (!$user) {
    echo json_encode(['success' => true, 'message' => 'Si el correo existe, recibirás un enlace.']);
    exit;
}

// Generar token seguro y guardarlo en la BD con expiración de 1 hora
$token   = bin2hex(random_bytes(32));
$expira  = date('Y-m-d H:i:s', strtotime('+1 hour'));

// Crear tabla si no existe
$pdo->exec("CREATE TABLE IF NOT EXISTS password_resets (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    id_usuario  INT NOT NULL,
    token       VARCHAR(64) NOT NULL UNIQUE,
    expira_en   DATETIME NOT NULL,
    usado       TINYINT(1) DEFAULT 0,
    creado_en   TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Invalidar tokens anteriores del mismo usuario
$pdo->prepare("UPDATE password_resets SET usado = 1 WHERE id_usuario = ?")->execute([$user['id_usuario']]);

// Insertar nuevo token
$pdo->prepare("INSERT INTO password_resets (id_usuario, token, expira_en) VALUES (?, ?, ?)")
    ->execute([$user['id_usuario'], $token, $expira]);

// ── Construir URL del reset ──
$protocolo = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$dominio   = $_SERVER['HTTP_HOST'];
$ruta      = dirname($_SERVER['PHP_SELF']);
$baseUrl   = $protocolo . '://' . $dominio . $ruta;
$resetUrl  = $baseUrl . '/reset_password.php?token=' . $token;

// ── Enviar correo con PHPMailer ──
// Instalar PHPMailer: descarga phpmailer de https://github.com/PHPMailer/PHPMailer
// y coloca la carpeta src/ en proyecto_web/phpmailer/src/
$phpmailerPath = __DIR__ . '/phpmailer/src/';

if (!file_exists($phpmailerPath . 'PHPMailer.php')) {
    // Si PHPMailer no está instalado, usar mail() nativo como fallback
    $asunto  = "Recuperación de contraseña";
    $mensaje = "Hola {$user['nombre']},\n\nHaz clic en el siguiente enlace para restablecer tu contraseña:\n\n$resetUrl\n\nEste enlace expirará en 1 hora.\n\nSi no solicitaste esto, ignora este correo.";
    $headers = "From: no-reply@" . $_SERVER['HTTP_HOST'] . "\r\nContent-Type: text/plain; charset=UTF-8";
    
    $enviado = mail($email, $asunto, $mensaje, $headers);
    
    if ($enviado) {
        echo json_encode(['success' => true]);
    } else {
        // En localhost mail() no funciona — devolver el link para pruebas
        echo json_encode([
            'success' => true,
            '_debug_url' => $resetUrl,  // Solo en desarrollo
            'message'    => 'Enlace generado (configura PHPMailer para envío real)'
        ]);
    }
    exit;
}

// PHPMailer disponible
require $phpmailerPath . 'PHPMailer.php';
require $phpmailerPath . 'SMTP.php';
require $phpmailerPath . 'Exception.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

$mail = new PHPMailer(true);
try {
    // ── CONFIGURACIÓN SMTP ── 
    // Ajusta estos datos con los de tu proveedor de correo
    $mail->isSMTP();
    $mail->Host       = 'smtp.gmail.com';       // Cambia según tu proveedor
    $mail->SMTPAuth   = true;
    $mail->Username   = 'tucorreo@gmail.com';   // Tu correo
    $mail->Password   = 'tu_app_password';       // Contraseña de aplicación de Google
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port       = 587;
    $mail->CharSet    = 'UTF-8';

    $mail->setFrom('tucorreo@gmail.com', 'PC Learning');
    $mail->addAddress($email, $user['nombre']);
    $mail->isHTML(true);
    $mail->Subject = 'Recuperación de contraseña — PC Learning';
    $mail->Body    = "
    <div style='font-family:Poppins,sans-serif;max-width:500px;margin:0 auto;background:#fff;border-radius:16px;padding:32px;border:2px solid #f0e4f3;'>
      <div style='text-align:center;margin-bottom:24px;'>
        <div style='background:linear-gradient(135deg,#9b7cb8,#b893cc);width:60px;height:60px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;'>
          <span style='font-size:1.8rem;'>🔑</span>
        </div>
        <h2 style='color:#7c5a9e;margin-top:12px;'>Recuperar contraseña</h2>
      </div>
      <p style='color:#555;'>Hola <strong>{$user['nombre']}</strong>,</p>
      <p style='color:#555;margin:12px 0;'>Recibimos una solicitud para restablecer la contraseña de tu cuenta. Haz clic en el botón para continuar:</p>
      <div style='text-align:center;margin:28px 0;'>
        <a href='$resetUrl'
           style='background:linear-gradient(135deg,#f5a3c7,#9b7cb8);color:white;text-decoration:none;
                  padding:14px 32px;border-radius:12px;font-weight:700;font-size:1rem;display:inline-block;'>
          Restablecer contraseña
        </a>
      </div>
      <p style='color:#999;font-size:0.85rem;'>Este enlace expirará en <strong>1 hora</strong>. Si no solicitaste esto, ignora este correo.</p>
      <hr style='border:none;border-top:2px solid #f0e4f3;margin:20px 0;'>
      <p style='color:#bbb;font-size:0.8rem;text-align:center;'>PC Learning · Sistema de Capacitación</p>
    </div>";
    $mail->AltBody = "Hola {$user['nombre']}, copia este enlace para restablecer tu contraseña: $resetUrl (expira en 1 hora)";

    $mail->send();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    error_log("Error PHPMailer: " . $mail->ErrorInfo);
    echo json_encode(['success' => false, 'message' => 'Error al enviar el correo. Contacta al administrador.']);
}
