<?php
session_start();
require_once("../conexion.php");

// Headers anti-caché
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// ── Verificar sesión de usuario ──
if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'usuario') {
    header('Location: ../login.php');
    exit;
}

$id_usuario = $_SESSION['id_usuario'];
$nombre     = $_SESSION['nombre'] ?? 'Usuario';

// ── Recibir id del módulo por GET ──
$id_carpeta = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$id_carpeta) {
    header("Location: carpetas.php");
    exit;
}

// ── Obtener datos del módulo ──
$stmtC = $pdo->prepare("SELECT * FROM carpetas WHERE id_carpeta = ?");
$stmtC->execute([$id_carpeta]);
$modulo = $stmtC->fetch(PDO::FETCH_ASSOC);

if (!$modulo) {
    header("Location: carpetas.php");
    exit;
}

// ════════════════════════════════════════════════════════════
// VERIFICAR QUE EL USUARIO COMPLETÓ TODOS LOS VIDEOS DEL MÓDULO
// ════════════════════════════════════════════════════════════
$stmtV = $pdo->prepare("SELECT id_video FROM videos WHERE id_carpeta = ?");
$stmtV->execute([$id_carpeta]);
$videos = $stmtV->fetchAll(PDO::FETCH_COLUMN);

$todosCompletos = true;

foreach ($videos as $id_video) {
    $stmtPI = $pdo->prepare("SELECT COUNT(*) FROM cuestionarios WHERE id_video = ? AND tipo_pregunta = 'incisos'");
    $stmtPI->execute([$id_video]);
    $totalIncisos = (int)$stmtPI->fetchColumn();

    if ($totalIncisos > 0) {
        $stmtRI = $pdo->prepare("SELECT COUNT(*) FROM respuestas_usuario ru JOIN cuestionarios c ON ru.id_cuestionario = c.id_cuestionario WHERE c.id_video = ? AND ru.id_usuario = ?");
        $stmtRI->execute([$id_video, $id_usuario]);
        if ((int)$stmtRI->fetchColumn() < $totalIncisos) { $todosCompletos = false; break; }
    }

    $stmtPA = $pdo->prepare("SELECT COUNT(*) FROM cuestionarios WHERE id_video = ? AND tipo_pregunta = 'archivo'");
    $stmtPA->execute([$id_video]);
    $totalArchivo = (int)$stmtPA->fetchColumn();

    if ($totalArchivo > 0) {
        $stmtRA = $pdo->prepare("SELECT COUNT(*) FROM respuestas_archivo ra JOIN cuestionarios c ON ra.id_cuestionario = c.id_cuestionario WHERE c.id_video = ? AND ra.id_usuario = ?");
        $stmtRA->execute([$id_video, $id_usuario]);
        if ((int)$stmtRA->fetchColumn() < $totalArchivo) { $todosCompletos = false; break; }
    }
}

if (!$todosCompletos) {
    $_SESSION['error_acceso'] = 'Debes completar todos los cuestionarios de los videos antes de acceder al cuestionario del módulo.';
    header("Location: videos_usuario.php?carpeta=$id_carpeta");
    exit;
}

// ════════════════════════════════════════════════════════════
// OBTENER PREGUNTAS DEL CUESTIONARIO DEL MÓDULO
// ════════════════════════════════════════════════════════════
$stmtQ = $pdo->prepare("SELECT * FROM cuestionario_modulo WHERE id_carpeta = ? ORDER BY orden ASC");
$stmtQ->execute([$id_carpeta]);
$preguntas = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

// ── Control de intentos (máximo 3, luego solo el admin puede resetear) ──
$MAX_INTENTOS   = 3;
$intentos       = 0;
$bloqueado      = false;
$yaRespondio    = false;
$resultado_previo = null;
$puede_reintentar = false;

if (count($preguntas) > 0) {
    try {
        // COUNT(DISTINCT intento) = número real de intentos (igual que cuestionario_video.php)
        $stmtInt = $pdo->prepare("SELECT COUNT(DISTINCT intento) FROM respuestas_modulo WHERE id_usuario = ? AND id_carpeta = ?");
        $stmtInt->execute([$id_usuario, $id_carpeta]);
        $intentos = (int)$stmtInt->fetchColumn();

        $yaRespondio      = $intentos > 0;
        $bloqueado        = $intentos >= $MAX_INTENTOS;
        $puede_reintentar = $yaRespondio && !$bloqueado;

        if ($yaRespondio) {
            // MAX(intento) para saber cuál fue el último y leer su resultado
            $stmtUlt = $pdo->prepare("SELECT COALESCE(MAX(intento), 0) FROM respuestas_modulo WHERE id_usuario = ? AND id_carpeta = ?");
            $stmtUlt->execute([$id_usuario, $id_carpeta]);
            $ultimo_intento = (int)$stmtUlt->fetchColumn();

            $stmtRes = $pdo->prepare("
                SELECT SUM(correcta) AS correctas, COUNT(*) AS total
                FROM respuestas_modulo
                WHERE id_usuario = ? AND id_carpeta = ? AND intento = ?
                  AND id_cuestionario_modulo IN (
                      SELECT id_cuestionario_modulo FROM cuestionario_modulo
                      WHERE id_carpeta = ? AND tipo_pregunta = 'incisos'
                  )
            ");
            $stmtRes->execute([$id_usuario, $id_carpeta, $ultimo_intento, $id_carpeta]);
            $resultado_previo = $stmtRes->fetch(PDO::FETCH_ASSOC);
            $resultado_previo['intento_actual']     = $ultimo_intento;
            $resultado_previo['intentos_restantes'] = max(0, $MAX_INTENTOS - $intentos);
        }
    } catch (Exception $e) {
        $yaRespondio = false;
        $bloqueado   = false;
    }
}

// Si viene ?reintentar=1 y aún tiene intentos, mostrar el formulario
if (isset($_GET['reintentar']) && !$bloqueado) {
    $yaRespondio = false;
}


?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
  <title>Cuestionario del módulo — <?= htmlspecialchars($modulo['nombre']) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
* { margin:0; padding:0; box-sizing:border-box; }
body { background:#f0d5e8; font-family:'Poppins',sans-serif; min-height:100vh; padding-top:100px; padding-bottom:50px; }

.top-header { position:fixed; top:0; left:0; right:0; background:linear-gradient(135deg,#b893cc,#f5a3c7); box-shadow:0 2px 10px rgba(0,0,0,0.15); z-index:1000; padding:20px 0; margin:15px; border-radius:20px; }
.top-header .container-fluid { display:flex; justify-content:space-between; align-items:center; padding:0 30px; position:relative; }
.top-header h2 { color:white; font-weight:600; margin:0; font-size:1.5rem; position:absolute; left:50%; transform:translateX(-50%); }
.header-right { display:flex; align-items:center; gap:15px; margin-left:auto; }
.user-section { position:relative; }
.user-toggle { background:rgba(255,255,255,0.2); border:2px solid white; color:white; font-weight:500; border-radius:25px; padding:8px 20px; cursor:pointer; display:inline-flex; gap:8px; transition:0.3s; }
.user-toggle:hover { background:rgba(255,255,255,0.3); }
.user-dropdown { position:absolute; top:100%; right:0; margin-top:10px; background:white; border-radius:15px; box-shadow:0 5px 20px rgba(155,124,184,0.3); min-width:200px; padding:10px; display:none; z-index:10001; }
.user-dropdown.show { display:block; }
.user-dropdown-item { padding:12px 20px; border-radius:10px; font-weight:500; text-decoration:none; display:flex; align-items:center; gap:10px; transition:0.3s; color:#dc3545; }
.user-dropdown-item:hover { background:#f8f9fa; }
.btn-volver { background:white; border:none; color:#9b7cb8; font-weight:500; border-radius:25px; padding:8px 20px; transition:0.3s; text-decoration:none; display:inline-block; }
.btn-volver:hover { background:#f8f9fa; transform:translateY(-2px); box-shadow:0 5px 15px rgba(0,0,0,0.2); color:#9b7cb8; }

.container { max-width:820px; padding:20px 15px; }
.card { border:none; border-radius:20px; box-shadow:0 5px 20px rgba(155,124,184,0.15); background:white; margin-bottom:30px; overflow:hidden; }

.modulo-header { background:linear-gradient(135deg,#f5a3c7,#9b7cb8); color:white; padding:25px 30px; }
.modulo-header h3 { margin:0; font-weight:700; font-size:1.35rem; }
.modulo-header small { opacity:0.9; font-size:0.9rem; }
.instrucciones-box { background:rgba(155,124,184,0.06); border-bottom:2px solid #f0e4f3; padding:18px 25px; }
.instrucciones-box p { margin:0; color:#555; font-size:0.95rem; }

.cuestionario-header { text-align:center; margin-bottom:30px; padding:22px; background:linear-gradient(135deg,rgba(245,163,199,0.15),rgba(155,124,184,0.15)); border-radius:15px; }
.cuestionario-header h4 { color:#9b7cb8; font-weight:700; margin-bottom:8px; }
.cuestionario-header p { color:#888; margin:0; font-size:0.95rem; }

.pregunta-card { background:white; border:2px solid #f0e4f3; border-left:5px solid #9b7cb8; border-radius:18px; padding:25px; margin-bottom:22px; transition:box-shadow 0.3s; }
.pregunta-card:hover { box-shadow:0 4px 16px rgba(155,124,184,0.14); }
.pregunta-card h5 { color:#5c3e7a; font-weight:600; margin-bottom:18px; font-size:1.05rem; line-height:1.5; }

.form-check { padding:12px 15px; border-radius:12px; transition:0.2s; margin-bottom:10px; background:white; border:2px solid #f0e4f3; cursor:pointer; }
.form-check:hover { background:rgba(155,124,184,0.08); border-color:#d0b0e8; transform:translateX(4px); }
.form-check.selected { background:rgba(155,124,184,0.12); border-color:#9b7cb8; }
.form-check-input { cursor:pointer; width:20px; height:20px; }
.form-check-input:checked { background-color:#9b7cb8; border-color:#9b7cb8; }
.form-check-label { cursor:pointer; margin-left:10px; font-size:0.98rem; color:#444; }

.file-upload-container { background:white; padding:20px; border-radius:12px; border:2px solid #f0e4f3; margin-top:10px; }
.file-upload-container .form-label { font-weight:600; color:#9b7cb8; margin-bottom:10px; }
.file-upload-container .form-control { border:2px dashed #9b7cb8; border-radius:12px; padding:10px; cursor:pointer; transition:0.3s; }
.file-upload-container .form-control:hover { border-color:#f5a3c7; background:rgba(155,124,184,0.04); }
.file-name-preview { margin-top:10px; padding:10px 14px; background:rgba(155,124,184,0.1); border-radius:10px; border-left:4px solid #9b7cb8; font-size:0.9rem; display:none; color:#555; }
.file-name-preview i { margin-right:8px; color:#9b7cb8; }
.instrucciones-archivo { background:rgba(155,124,184,0.08); border-left:4px solid #9b7cb8; padding:14px 18px; border-radius:0 12px 12px 0; margin-bottom:16px; font-size:0.92rem; color:#555; }

.btn-enviar { background:linear-gradient(135deg,#f5a3c7,#9b7cb8); border:none; color:white; font-weight:700; border-radius:25px; padding:14px 50px; font-size:1.1rem; transition:0.3s; box-shadow:0 4px 15px rgba(155,124,184,0.35); }
.btn-enviar:hover { background:linear-gradient(135deg,#9b7cb8,#f5a3c7); transform:translateY(-2px); box-shadow:0 6px 20px rgba(155,124,184,0.45); color:white; }
.btn-primary-custom { background:linear-gradient(135deg,#f5a3c7,#9b7cb8); border:none; color:white; font-weight:600; border-radius:25px; padding:12px 35px; font-size:1rem; transition:0.3s; text-decoration:none; display:inline-block; }
.btn-primary-custom:hover { background:linear-gradient(135deg,#9b7cb8,#f5a3c7); color:white; transform:translateY(-2px); box-shadow:0 5px 15px rgba(155,124,184,0.4); }

.resultado-previo-card { text-align:center; padding:45px 20px; }
.resultado-previo-card .check-icon { font-size:5rem; color:#28a745; margin-bottom:15px; }
.resultado-previo-card h4 { color:#9b7cb8; font-weight:700; margin-bottom:10px; }
.porcentaje-grande { font-size:3.5rem; font-weight:700; margin:15px 0; }
.badge-aprobado { display:inline-block; background:rgba(40,167,69,0.12); color:#1a7a3a; border:2px solid #28a745; border-radius:20px; padding:8px 24px; font-weight:700; font-size:1rem; margin-bottom:20px; }
.badge-reprobado { display:inline-block; background:rgba(255,107,107,0.12); color:#cc2200; border:2px solid #ff6b6b; border-radius:20px; padding:8px 24px; font-weight:700; font-size:1rem; margin-bottom:20px; }

.empty-state { text-align:center; padding:55px 20px; }
.empty-state .icon { font-size:80px; margin-bottom:18px; opacity:0.45; }
.empty-state h4 { color:#9b7cb8; font-weight:700; margin-bottom:10px; }
.empty-state p { color:#aaa; margin-bottom:25px; }

.swal2-popup { border-radius:20px !important; font-family:'Poppins',sans-serif !important; padding:30px !important; }
.swal2-title { color:#9b7cb8 !important; font-weight:700 !important; }
.swal2-confirm { background:linear-gradient(135deg,#f5a3c7,#9b7cb8) !important; border:none !important; border-radius:25px !important; padding:12px 35px !important; font-weight:600 !important; }
.swal2-cancel { background:white !important; border:2px solid #9b7cb8 !important; border-radius:25px !important; padding:12px 35px !important; color:#9b7cb8 !important; font-weight:600 !important; }

@media (max-width:768px) {
  body { padding-top:135px; }
  .top-header { margin:10px; padding:10px 0; border-radius:15px; }
  .top-header .container-fluid { flex-direction:column; padding:0 15px; gap:10px; }
  .top-header h2 { font-size:1.1rem; position:static; transform:none; text-align:center; width:100%; }
  .header-right { justify-content:center; width:100%; margin-left:0; gap:10px; }
  .btn-volver,.user-toggle { padding:6px 14px; font-size:0.85rem; }
  .user-dropdown { right:auto; left:50%; transform:translateX(-50%); }
  .pregunta-card { padding:18px 14px; }
  .btn-enviar { padding:12px 35px; font-size:1rem; }
}
@media (max-width:576px) {
  body { padding-top:158px; }
  .pregunta-card { padding:14px 10px; }
  .pregunta-card h5 { font-size:0.92rem; }
  .form-check { padding:10px 12px; }
  .form-check-label { font-size:0.88rem; }
  .btn-enviar { padding:11px 30px; font-size:0.95rem; }
}
  </style>
</head>
<body>

<div class="top-header">
  <div class="container-fluid">
    <h2><i class="fa-solid fa-clipboard-list fa-beat"></i> Cuestionario del módulo</h2>
    <div class="header-right">
      <div class="user-section">
        <button class="user-toggle" id="userToggle">
          <i class="fa-solid fa-user"></i> <?= htmlspecialchars($nombre) ?>
          <span style="font-size:0.8em;"><i class="fa-solid fa-caret-down"></i></span>
        </button>
        <div class="user-dropdown" id="userDropdown">
          <a href="../logout.php" class="user-dropdown-item">
            <i class="fa-solid fa-door-open"></i> Cerrar sesión
          </a>
        </div>
      </div>
      <a href="carpetas.php" class="btn-volver"><i class="fa-solid fa-angle-left"></i> Volver</a>
    </div>
  </div>
</div>

<div class="container">

  <div class="card">
    <div class="modulo-header">
      <h3><i class="fa-solid fa-clipboard-list"></i> <?= htmlspecialchars($modulo['nombre']) ?></h3>
      <small><i class="fa-solid fa-circle-info"></i> Cuestionario general del módulo</small>
    </div>
    <?php if (!empty($modulo['instrucciones_cuestionario'])): ?>
      <div class="instrucciones-box">
        <p><i class="fa-solid fa-circle-info" style="color:#9b7cb8;"></i>
        <strong> Instrucciones:</strong> <?= nl2br(htmlspecialchars($modulo['instrucciones_cuestionario'])) ?></p>
      </div>
    <?php endif; ?>
  </div>

  <?php if (count($preguntas) === 0): ?>
    <div class="card"><div class="empty-state">
      <div class="icon">📋</div>
      <h4>Este módulo aún no tiene cuestionario</h4>
      <p>El administrador todavía no ha agregado preguntas para este módulo.</p>
      <a href="carpetas.php" class="btn-primary-custom"><i class="fa-solid fa-angle-left"></i> Volver a mis módulos</a>
    </div></div>

  <?php elseif ($bloqueado): ?>
    <?php
      $correctas_previas = (int)($resultado_previo['correctas'] ?? 0);
      $total_previo      = (int)($resultado_previo['total'] ?? 0);
      $porcentaje_previo = $total_previo > 0 ? round(($correctas_previas / $total_previo) * 100) : 0;
      $aprobado          = $porcentaje_previo >= 70 || $total_previo === 0;
    ?>
    <div class="card"><div class="resultado-previo-card">
      <div class="check-icon" style="color:#ff6b6b;"><i class="fa-solid fa-lock"></i></div>
      <h4 style="color:#ff6b6b;">Intentos agotados</h4>
      <?php if ($total_previo > 0): ?>
        <div class="porcentaje-grande" style="color:<?= $aprobado ? '#28a745' : '#ff6b6b' ?>"><?= $porcentaje_previo ?>%</div>
        <div class="<?= $aprobado ? 'badge-aprobado' : 'badge-reprobado' ?>"><?= $aprobado ? '✓ APROBADO' : '✗ NO APROBADO' ?></div>
        <p class="text-muted" style="margin-bottom:10px;">
          Último intento: <strong><?= $correctas_previas ?></strong> de <strong><?= $total_previo ?></strong> correctas.
        </p>
      <?php endif; ?>
      <div style="background:#fff3f3;border:2px solid #ffcdd2;border-radius:12px;padding:16px;margin:16px 0;font-size:0.92rem;color:#c0392b;">
        <i class="fa-solid fa-triangle-exclamation"></i>
        Has utilizado los <strong>3 intentos</strong> disponibles. Contacta a tu administrador para que pueda habilitarte un nuevo intento.
      </div>
      <a href="carpetas.php" class="btn-primary-custom"><i class="fa-solid fa-angle-left"></i> Volver a mis módulos</a>
    </div></div>

  <?php elseif ($yaRespondio): ?>
    <?php
      $correctas_previas = (int)($resultado_previo['correctas'] ?? 0);
      $total_previo      = (int)($resultado_previo['total'] ?? 0);
      $porcentaje_previo = $total_previo > 0 ? round(($correctas_previas / $total_previo) * 100) : 0;
      $aprobado          = $porcentaje_previo >= 70 || $total_previo === 0;
      $restantes         = (int)($resultado_previo['intentos_restantes'] ?? 0);
    ?>
    <div class="card"><div class="resultado-previo-card">
      <div class="check-icon" style="color:<?= $aprobado ? '#28a745' : '#ff6b6b' ?>;"><i class="fa-solid fa-circle-check"></i></div>
      <h4>Intento <?= $resultado_previo['intento_actual'] ?> de 3 completado</h4>
      <?php if ($total_previo > 0): ?>
        <div class="porcentaje-grande" style="color:<?= $aprobado ? '#28a745' : '#ff6b6b' ?>"><?= $porcentaje_previo ?>%</div>
        <div class="<?= $aprobado ? 'badge-aprobado' : 'badge-reprobado' ?>"><?= $aprobado ? '✓ APROBADO' : '✗ NO APROBADO' ?></div>
        <p class="text-muted" style="margin-bottom:10px;">
          Respondiste correctamente <strong><?= $correctas_previas ?></strong> de <strong><?= $total_previo ?></strong> preguntas.
        </p>
      <?php else: ?>
        <p class="text-muted">Tus archivos han sido enviados y están pendientes de revisión.</p>
      <?php endif; ?>

      <div style="background:#f0e4f3;border-radius:12px;padding:12px 18px;margin:16px 0;font-size:0.9rem;color:#7c5a9e;">
        <i class="fa-solid fa-rotate-right"></i>
        Te quedan <strong><?= $restantes ?> intento<?= $restantes !== 1 ? 's' : '' ?></strong> disponible<?= $restantes !== 1 ? 's' : '' ?>.
      </div>

      <div class="d-flex gap-3 justify-content-center flex-wrap mt-3">
        <a href="carpetas.php" style="background:#eee;color:#555;border:none;padding:12px 24px;border-radius:12px;font-weight:600;text-decoration:none;">
          <i class="fa-solid fa-angle-left"></i> Volver
        </a>
        <a href="cuestionario_modulo_usuario.php?id=<?= $id_carpeta ?>&reintentar=1" class="btn-primary-custom" style="display:inline-block;text-decoration:none;padding:12px 24px;">
          <i class="fa-solid fa-rotate-right"></i> Volver a intentar
        </a>
      </div>
    </div></div>

  <?php else: ?>

    <?php if (isset($_SESSION['error_modulo'])): ?>
      <div class="alert alert-danger" style="border-radius:15px; margin-bottom:20px;">
        <i class="fa-solid fa-triangle-exclamation"></i> <?= $_SESSION['error_modulo'] ?>
      </div>
      <?php unset($_SESSION['error_modulo']); ?>
    <?php endif; ?>

    <form id="formCuestionarioModulo" method="post" action="guardar_respuestas_modulo.php" enctype="multipart/form-data">
      <input type="hidden" name="id_carpeta" value="<?= $id_carpeta ?>">
      <div class="cuestionario-header">
        <h4><i class="fa-solid fa-pen-to-square"></i> Responde las preguntas</h4>
        <p><?= count($preguntas) ?> pregunta<?= count($preguntas) !== 1 ? 's' : '' ?> en total. Asegúrate de completar todas antes de enviar.</p>
      </div>

      <?php $num = 1; foreach ($preguntas as $p): ?>
        <div class="pregunta-card" data-pregunta="<?= $num ?>" data-tipo="<?= htmlspecialchars($p['tipo_pregunta']) ?>">
          <h5>
            <span style="background:#9b7cb8; color:white; padding:5px 13px; border-radius:50%; margin-right:10px; font-size:0.88rem; display:inline-block; min-width:34px; text-align:center;">
              <?= $num ?>
            </span>
            <?= htmlspecialchars($p['pregunta']) ?>
          </h5>

          <?php if ($p['tipo_pregunta'] === 'archivo'): ?>
            <?php if (!empty($p['instrucciones_archivo'])): ?>
              <div class="instrucciones-archivo">
                <strong><i class="fa-solid fa-thumbtack"></i> Instrucciones:</strong><br>
                <?= nl2br(htmlspecialchars($p['instrucciones_archivo'])) ?>
              </div>
            <?php endif; ?>
            <div class="file-upload-container">
              <label class="form-label"><i class="fa-solid fa-paperclip"></i> Sube tu archivo:</label>
              <input type="file"
                     name="archivo_modulo[<?= $p['id_cuestionario_modulo'] ?>]"
                     class="form-control file-input"
                     id="archivo_<?= $p['id_cuestionario_modulo'] ?>"
                     accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.zip"
                     required
                     data-pregunta-id="<?= $p['id_cuestionario_modulo'] ?>">
              <small class="form-text text-muted d-block mt-1">Formatos: PDF, Word, Imágenes, ZIP. Máx. 10MB.</small>
              <div class="file-name-preview" id="preview_<?= $p['id_cuestionario_modulo'] ?>">
                <i class="fa-solid fa-file"></i><span class="filename-text"></span>
              </div>
            </div>

          <?php else: ?>
            <?php
            $opciones = json_decode($p['opciones_json'], true);
            if ($opciones && is_array($opciones)):
              foreach ($opciones as $letra => $texto):
                $inputId = "modq_{$p['id_cuestionario_modulo']}_" . strtolower($letra);
            ?>
              <div class="form-check">
                <input class="form-check-input" type="radio"
                       name="resp[<?= $p['id_cuestionario_modulo'] ?>]"
                       value="<?= htmlspecialchars($letra) ?>"
                       id="<?= $inputId ?>" required>
                <label class="form-check-label" for="<?= $inputId ?>">
                  <strong><?= htmlspecialchars($letra) ?>)</strong> <?= htmlspecialchars($texto) ?>
                </label>
              </div>
            <?php endforeach; else: ?>
              <div class="alert alert-warning" style="border-radius:12px;">
                <i class="fa-solid fa-triangle-exclamation"></i> Esta pregunta no tiene opciones configuradas.
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      <?php $num++; endforeach; ?>

      <div class="text-center mt-4 mb-4">
        <p style="color:#999; margin-bottom:18px; font-size:0.93rem;">
          <i class="fa-solid fa-circle-info"></i> Una vez enviadas no podrás modificar tus respuestas.
        </p>
        <button type="submit" class="btn-enviar">
          <i class="fa-solid fa-paper-plane"></i> Enviar respuestas
        </button>
      </div>
    </form>

  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Resaltar opción seleccionada ──
document.querySelectorAll('.form-check').forEach(function(fc) {
  const radio = fc.querySelector('input[type="radio"]');
  if (!radio) return;
  fc.addEventListener('click', function(e) {
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'LABEL') return;
    radio.checked = true;
    radio.dispatchEvent(new Event('change', { bubbles: true }));
  });
  radio.addEventListener('change', function() {
    if (this.checked) {
      const card = fc.closest('.pregunta-card');
      if (card) card.querySelectorAll('.form-check').forEach(x => x.classList.remove('selected'));
      fc.classList.add('selected');
    }
  });
});

// ── Preview nombre de archivo ──
document.querySelectorAll('.file-input').forEach(function(input) {
  input.addEventListener('change', function() {
    const file    = this.files[0];
    const id      = this.getAttribute('data-pregunta-id');
    const preview = document.getElementById('preview_' + id);
    if (!preview) return;
    if (file) {
      preview.style.display = 'block';
      preview.querySelector('.filename-text').textContent = file.name + ' (' + (file.size / 1024).toFixed(1) + ' KB)';
    } else {
      preview.style.display = 'none';
    }
  });
});

// ── Validación y confirmación ──
const form = document.getElementById('formCuestionarioModulo');
let enviando = false;
if (form) {
  form.addEventListener('submit', function(e) {
    if (enviando) return true;
    e.preventDefault();
    const sinResponder = [];
    document.querySelectorAll('.pregunta-card').forEach(function(card, i) {
      const tipo = card.getAttribute('data-tipo');
      if (tipo === 'archivo') {
        const file = card.querySelector('input[type="file"]');
        if (!file || !file.files || file.files.length === 0) sinResponder.push(i + 1);
      } else {
        if (!card.querySelector('input[type="radio"]:checked')) sinResponder.push(i + 1);
      }
    });
    if (sinResponder.length > 0) {
      Swal.fire({
        title: 'Preguntas sin responder',
        html:  'Te falta responder ' + sinResponder.length + ' pregunta' + (sinResponder.length > 1 ? 's' : '') + '.<br><br><strong>Pregunta' + (sinResponder.length > 1 ? 's' : '') + ': ' + sinResponder.join(', ') + '</strong>',
        icon:  'warning',
        confirmButtonText: 'Entendido'
      });
      const primera = document.querySelector('.pregunta-card[data-pregunta="' + sinResponder[0] + '"]');
      if (primera) {
        primera.scrollIntoView({ behavior: 'smooth', block: 'center' });
        primera.style.borderColor = '#ff6b6b';
        primera.style.borderLeftColor = '#ff6b6b';
        setTimeout(function() { primera.style.borderColor = '#f0e4f3'; primera.style.borderLeftColor = '#9b7cb8'; }, 2500);
      }
      return false;
    }
    Swal.fire({
      title: '¿Enviar respuestas?',
      text:  'Una vez enviadas no podrás modificarlas.',
      icon:  'question',
      showCancelButton: true,
      confirmButtonText: 'Sí, enviar',
      cancelButtonText:  'Revisar de nuevo'
    }).then(function(result) {
      if (result.isConfirmed) {
        Swal.fire({ title: 'Enviando...', text: 'Por favor espera', allowOutsideClick: false, allowEscapeKey: false, showConfirmButton: false, didOpen: () => Swal.showLoading() });
        enviando = true;
        permitirSalida = true;
        form.submit();
      }
    });
  });
}

// ── Mostrar resultado tras envío ──
<?php if (isset($_SESSION['resultado_modulo'])): ?>
  const resultado = <?= json_encode($_SESSION['resultado_modulo']) ?>;
  if (resultado.tipo === 'archivo') {
    Swal.fire({ title: '¡Respuestas enviadas!', html: '<div style="text-align:center;padding:15px;"><div style="font-size:3.5rem;margin:15px 0;color:#9b7cb8;"><i class="fa-solid fa-clipboard-check"></i></div><h3 style="color:#9b7cb8;margin-bottom:15px;">En revisión</h3><p style="color:#666;">Un administrador revisará tus archivos y asignará tu calificación.</p></div>', icon: 'success', confirmButtonText: 'Entendido', allowOutsideClick: false });
  } else {
    const aprobado = resultado.porcentaje >= 70;
    const color    = aprobado ? '#28a745' : '#ff6b6b';
    const extra    = resultado.tipo === 'mixto' ? '<p style="color:#9b7cb8;margin-top:10px;"><i class="fa-solid fa-file"></i> Tus archivos fueron enviados y serán revisados.</p>' : '';
    Swal.fire({
      title: aprobado ? '¡Felicidades!' : 'Resultado del cuestionario',
      html: `<div style="text-align:center;padding:15px;"><h3 style="color:#9b7cb8;margin-bottom:15px;">Cuestionario del módulo</h3><div style="font-size:3.5rem;color:${color};font-weight:700;margin:15px 0;">${resultado.porcentaje}%</div><div style="background:${aprobado?'rgba(40,167,69,0.1)':'rgba(255,107,107,0.1)'};border-radius:12px;border-left:4px solid ${color};padding:14px 18px;margin-top:12px;"><strong style="color:${color};font-size:1.15rem;">${aprobado?'✓ APROBADO':'✗ NO APROBADO'}</strong><p style="margin-top:8px;color:#666;margin-bottom:0;">${aprobado?'Superaste el 70% mínimo requerido.':'Necesitas al menos 70% para aprobar.'}</p></div>${extra}</div>`,
      icon: aprobado ? 'success' : 'warning',
      confirmButtonText: 'Continuar',
      allowOutsideClick: false
    });
  }
  <?php unset($_SESSION['resultado_modulo']); ?>
<?php endif; ?>

// ── Menú de usuario ──
const userToggle   = document.getElementById('userToggle');
const userDropdown = document.getElementById('userDropdown');
if (userToggle && userDropdown) {
  userToggle.addEventListener('click', function(e) { e.stopPropagation(); userDropdown.classList.toggle('show'); });
  document.addEventListener('click', function(e) {
    if (!userToggle.contains(e.target) && !userDropdown.contains(e.target)) userDropdown.classList.remove('show');
  });
}

// ── Aviso al salir con formulario abierto ──
let permitirSalida = false;
window.addEventListener('beforeunload', function(e) {
  if (!permitirSalida && document.getElementById('formCuestionarioModulo')) { e.preventDefault(); e.returnValue = ''; }
});
document.querySelectorAll('a').forEach(function(a) { a.addEventListener('click', function() { permitirSalida = true; }); });
</script>
</body>
</html>
