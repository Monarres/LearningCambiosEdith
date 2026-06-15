<?php
session_start();
require_once("conexion.php");

$token = trim($_GET['token'] ?? '');
$error = '';
$exito = false;

if (!$token) {
    header("Location: index.php");
    exit;
}

// Verificar token válido, no usado y no expirado
$stmt = $pdo->prepare("
    SELECT pr.*, u.nombre, u.email 
    FROM password_resets pr
    JOIN usuarios u ON pr.id_usuario = u.id_usuario
    WHERE pr.token = ? AND pr.usado = 0 AND pr.expira_en > NOW()
");
$stmt->execute([$token]);
$reset = $stmt->fetch();

if (!$reset) {
    $error = 'Este enlace no es válido o ya expiró. Solicita uno nuevo.';
}

// Procesar nueva contraseña
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reset) {
    $nueva    = $_POST['password']    ?? '';
    $confirma = $_POST['confirmar']   ?? '';

    if (strlen($nueva) < 8) {
        $error = 'La contraseña debe tener al menos 8 caracteres.';
    } elseif ($nueva !== $confirma) {
        $error = 'Las contraseñas no coinciden.';
    } else {
        $hash = password_hash($nueva, PASSWORD_BCRYPT);
        $pdo->prepare("UPDATE usuarios SET contrasena = ? WHERE id_usuario = ?")
            ->execute([$hash, $reset['id_usuario']]);
        $pdo->prepare("UPDATE password_resets SET usado = 1 WHERE token = ?")
            ->execute([$token]);
        $exito = true;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Nueva contraseña</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <style>
    * { margin:0; padding:0; box-sizing:border-box; }
    body {
      min-height: 100vh;
      background: linear-gradient(135deg, #f5c6d9, #e8b4d4);
      font-family: 'Poppins', sans-serif;
      display: flex; align-items: center; justify-content: center;
    }
    .card {
      background: white; border-radius: 24px; padding: 40px 36px;
      box-shadow: 0 8px 40px rgba(155,124,184,0.2); width: 100%; max-width: 420px;
    }
    .card-header-custom { text-align: center; margin-bottom: 30px; }
    .card-header-custom .icon {
      background: linear-gradient(135deg, #9b7cb8, #b893cc);
      width: 65px; height: 65px; border-radius: 50%;
      display: flex; align-items: center; justify-content: center;
      margin: 0 auto 16px; font-size: 1.6rem; color: white;
    }
    .card-header-custom h4 { color: #7c5a9e; font-weight: 700; margin-bottom: 6px; }
    .card-header-custom p  { color: #999; font-size: 0.88rem; }
    .form-label { font-weight: 600; color: #555; }
    .form-control {
      border: 2px solid #f0e4f3; border-radius: 12px;
      padding: 12px 16px; font-size: 0.95rem; transition: border-color 0.2s;
    }
    .form-control:focus { border-color: #9b7cb8; box-shadow: none; outline: none; }
    .input-wrapper { position: relative; }
    .toggle-pass {
      position: absolute; right: 14px; top: 50%; transform: translateY(-50%);
      cursor: pointer; color: #9b7cb8; font-size: 1rem; background: none; border: none;
    }
    .password-strength { margin-top: 6px; height: 4px; border-radius: 4px; background: #f0e4f3; }
    .password-strength .bar { height: 4px; border-radius: 4px; transition: all 0.3s; }
    .strength-label { font-size: 0.78rem; color: #999; margin-top: 4px; }
    .btn-primary-custom {
      background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
      color: white; border: none; border-radius: 12px; padding: 13px;
      font-weight: 600; font-size: 1rem; width: 100%; cursor: pointer; transition: all 0.3s;
    }
    .btn-primary-custom:hover { transform: translateY(-2px); box-shadow: 0 5px 20px rgba(155,124,184,0.4); }
    .alert-error   { background: #ffeaea; border: 2px solid #f5c6c6; border-radius: 12px; padding: 12px 16px; color: #c0392b; font-size: 0.9rem; margin-bottom: 18px; }
    .alert-success { background: #eafaf1; border: 2px solid #c6f0d6; border-radius: 12px; padding: 12px 16px; color: #27ae60; font-size: 0.9rem; margin-bottom: 18px; }
    .link-volver { color: #9b7cb8; font-size: 0.88rem; text-decoration: none; font-weight: 500; }
    .link-volver:hover { color: #7c5a9e; }
  </style>
</head>
<body>
<div class="card">
  <div class="card-header-custom">
    <div class="icon"><i class="fa-solid fa-key"></i></div>
    <h4>Nueva contraseña</h4>
    <?php if ($reset && !$exito): ?>
      <p>Hola <strong><?= htmlspecialchars($reset['nombre']) ?></strong>, crea tu nueva contraseña.</p>
    <?php endif; ?>
  </div>

  <?php if ($error): ?>
    <div class="alert-error"><i class="fa-solid fa-circle-exclamation"></i> <?= htmlspecialchars($error) ?></div>
    <div class="text-center">
      <a href="olvide_contrasena.php" class="btn-primary-custom" style="display:inline-block;text-decoration:none;padding:13px 24px;">
        Solicitar nuevo enlace
      </a>
    </div>

  <?php elseif ($exito): ?>
    <div class="alert-success">
      <i class="fa-solid fa-circle-check"></i> ¡Contraseña actualizada correctamente!
    </div>
    <div class="text-center mt-2">
      <a href="index.php" class="btn-primary-custom" style="display:inline-block;text-decoration:none;padding:13px 24px;">
        <i class="fa-solid fa-right-to-bracket"></i> Iniciar sesión
      </a>
    </div>

  <?php else: ?>
    <form method="post" id="formReset">
      <div class="mb-3">
        <label class="form-label">Nueva contraseña</label>
        <div class="input-wrapper">
          <input type="password" name="password" id="password" class="form-control"
                 placeholder="Mínimo 8 caracteres" required minlength="8">
          <button type="button" class="toggle-pass" onclick="toggleVer('password', this)">
            <i class="fa-solid fa-eye"></i>
          </button>
        </div>
        <div class="password-strength mt-2">
          <div class="bar" id="strengthBar" style="width:0%;background:#e74c3c;"></div>
        </div>
        <div class="strength-label" id="strengthLabel"></div>
      </div>

      <div class="mb-4">
        <label class="form-label">Confirmar contraseña</label>
        <div class="input-wrapper">
          <input type="password" name="confirmar" id="confirmar" class="form-control"
                 placeholder="Repite la contraseña" required>
          <button type="button" class="toggle-pass" onclick="toggleVer('confirmar', this)">
            <i class="fa-solid fa-eye"></i>
          </button>
        </div>
        <div class="strength-label" id="matchLabel"></div>
      </div>

      <button type="submit" class="btn-primary-custom">
        <i class="fa-solid fa-shield-halved"></i> Guardar nueva contraseña
      </button>
    </form>
  <?php endif; ?>

  <div class="text-center mt-3">
    <a href="index.php" class="link-volver">
      <i class="fa-solid fa-angle-left"></i> Volver al inicio de sesión
    </a>
  </div>
</div>

<script>
function toggleVer(id, btn) {
  const input = document.getElementById(id);
  const icon  = btn.querySelector('i');
  if (input.type === 'password') {
    input.type = 'text';
    icon.className = 'fa-solid fa-eye-slash';
  } else {
    input.type = 'password';
    icon.className = 'fa-solid fa-eye';
  }
}

// Indicador de fortaleza
document.getElementById('password')?.addEventListener('input', function() {
  const val   = this.value;
  const bar   = document.getElementById('strengthBar');
  const label = document.getElementById('strengthLabel');
  let score   = 0;
  if (val.length >= 8)               score++;
  if (/[A-Z]/.test(val))            score++;
  if (/[0-9]/.test(val))            score++;
  if (/[^A-Za-z0-9]/.test(val))     score++;

  const niveles = [
    { w: '0%',   color: '#e74c3c', texto: '' },
    { w: '25%',  color: '#e74c3c', texto: 'Muy débil' },
    { w: '50%',  color: '#f39c12', texto: 'Débil' },
    { w: '75%',  color: '#f1c40f', texto: 'Buena' },
    { w: '100%', color: '#27ae60', texto: '¡Fuerte!' },
  ];
  bar.style.width       = niveles[score].w;
  bar.style.background  = niveles[score].color;
  label.textContent     = niveles[score].texto;
  label.style.color     = niveles[score].color;
});

// Validar coincidencia
document.getElementById('confirmar')?.addEventListener('input', function() {
  const pass  = document.getElementById('password').value;
  const label = document.getElementById('matchLabel');
  if (this.value === pass) {
    label.textContent = '✓ Las contraseñas coinciden';
    label.style.color = '#27ae60';
  } else {
    label.textContent = '✗ No coinciden';
    label.style.color = '#e74c3c';
  }
});
</script>
</body>
</html>
