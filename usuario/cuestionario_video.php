<?php
session_start();
require_once("../conexion.php");

if (!isset($_SESSION['id_usuario'])) {
    header("Location: ../index.php");
    exit;
}

$id_usuario      = $_SESSION['id_usuario'];
$nombre          = $_SESSION['nombre'] ?? 'Usuario';
$id_video        = isset($_GET['id_video'])    ? (int)$_GET['id_video']    : 0;
$id_carpeta      = isset($_GET['id_carpeta'])  ? (int)$_GET['id_carpeta']  : 0;

if (!$id_video || !$id_carpeta) {
    header("Location: carpetas.php");
    exit;
}

// Obtener datos del video
$stmtV = $pdo->prepare("SELECT * FROM videos WHERE id_video = ?");
$stmtV->execute([$id_video]);
$video = $stmtV->fetch(PDO::FETCH_ASSOC);
if (!$video) { header("Location: carpetas.php"); exit; }

// Obtener preguntas
$stmtQ = $pdo->prepare("SELECT * FROM cuestionarios WHERE id_video = ? ORDER BY id_cuestionario ASC");
$stmtQ->execute([$id_video]);
$preguntas = $stmtQ->fetchAll(PDO::FETCH_ASSOC);

if (empty($preguntas)) {
    header("Location: videos_usuario.php?id_carpeta=$id_carpeta");
    exit;
}

// ── Control de intentos (máximo 3) ──
$MAX_INTENTOS = 3;
$intentos     = 0;
$bloqueado    = false;
$yaRespondio  = false;
$resultado_previo = null;

$stmtInt = $pdo->prepare("SELECT COUNT(DISTINCT intento) FROM respuestas_usuario WHERE id_usuario = ? AND id_cuestionario IN (SELECT id_cuestionario FROM cuestionarios WHERE id_video = ?)");
$stmtInt->execute([$id_usuario, $id_video]);
$intentos = (int)$stmtInt->fetchColumn();

$yaRespondio = $intentos > 0;
$bloqueado   = $intentos >= $MAX_INTENTOS;

if ($yaRespondio) {
    $stmtMaxInt = $pdo->prepare("SELECT MAX(intento) FROM respuestas_usuario WHERE id_usuario = ? AND id_cuestionario IN (SELECT id_cuestionario FROM cuestionarios WHERE id_video = ?)");
    $stmtMaxInt->execute([$id_usuario, $id_video]);
    $ultimo_intento = (int)$stmtMaxInt->fetchColumn();

    $stmtRes = $pdo->prepare("
        SELECT SUM(ru.correcta) AS correctas, COUNT(*) AS total
        FROM respuestas_usuario ru
        JOIN cuestionarios q ON ru.id_cuestionario = q.id_cuestionario
        WHERE ru.id_usuario = ? AND q.id_video = ? AND ru.intento = ? AND q.tipo_pregunta = 'incisos'
    ");
    $stmtRes->execute([$id_usuario, $id_video, $ultimo_intento]);
    $resultado_previo = $stmtRes->fetch(PDO::FETCH_ASSOC);
    $resultado_previo['intento_actual']     = $ultimo_intento;
    $resultado_previo['intentos_restantes'] = $MAX_INTENTOS - $intentos;
}

// Permitir reintentar si viene ?reintentar=1 y no está bloqueado
if (isset($_GET['reintentar']) && !$bloqueado) {
    $yaRespondio = false;
}

// Mostrar resultado si acaba de enviar
$resultado = null;
if (isset($_SESSION['resultado_cuestionario'])) {
    $resultado = $_SESSION['resultado_cuestionario'];
    unset($_SESSION['resultado_cuestionario']);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Cuestionario - <?= htmlspecialchars($video['titulo'] ?? 'Video') ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body {
      background: #f0d5e8;
      font-family: 'Poppins', sans-serif;
      min-height: 100vh;
      padding-top: 110px;
      padding-bottom: 50px;
    }
    .top-header {
      position: fixed; top: 0; left: 0; right: 0;
      background: linear-gradient(135deg, #b893cc, #f5a3c7);
      box-shadow: 0 2px 10px rgba(0,0,0,0.15);
      z-index: 1000; padding: 20px 0; margin: 15px; border-radius: 20px;
    }
    .top-header .container-fluid {
      display: flex; justify-content: space-between; align-items: center; padding: 0 30px;
    }
    .logo { color: white; font-weight: 700; font-size: 1.3rem; }
    .btn-volver {
      background: rgba(255,255,255,0.2); color: white; border: 2px solid rgba(255,255,255,0.5);
      padding: 8px 18px; border-radius: 20px; font-weight: 600; text-decoration: none;
      transition: all 0.2s;
    }
    .btn-volver:hover { background: rgba(255,255,255,0.35); color: white; }
    .main-container { max-width: 800px; margin: 0 auto; padding: 0 20px; }
    .card {
      background: white; border-radius: 20px; padding: 30px;
      box-shadow: 0 4px 20px rgba(155,124,184,0.15); margin-bottom: 20px;
    }
    .cuestionario-header {
      text-align: center; margin-bottom: 30px; padding-bottom: 20px;
      border-bottom: 2px solid #f0e4f3;
    }
    .cuestionario-header h4 { color: #7c5a9e; font-weight: 700; font-size: 1.4rem; }
    .cuestionario-header p  { color: #999; font-size: 0.9rem; margin-top: 5px; }
    .pregunta-card {
      background: #fdf8ff; border: 2px solid #f0e4f3; border-radius: 15px;
      padding: 25px; margin-bottom: 20px;
    }
    .pregunta-card h5 { color: #555; font-size: 1rem; margin-bottom: 15px; }
    .form-check {
      background: white; border: 2px solid #f0e4f3; border-radius: 10px;
      padding: 12px 15px; margin-bottom: 10px; cursor: pointer; transition: all 0.2s;
    }
    .form-check:hover { border-color: #9b7cb8; background: #fdf8ff; }
    .form-check.selected { border-color: #9b7cb8; background: rgba(155,124,184,0.1); }
    .form-check-input { accent-color: #9b7cb8; }
    .file-upload-container { margin-top: 10px; }
    .file-name-preview {
      display: none; background: #f0e4f3; border-radius: 8px;
      padding: 8px 12px; margin-top: 8px; font-size: 0.85rem; color: #7c5a9e;
    }
    .btn-enviar {
      background: linear-gradient(135deg, #9b7cb8, #B197FC);
      color: white; border: none; padding: 14px 40px; border-radius: 25px;
      font-weight: 700; font-size: 1rem; cursor: pointer; transition: all 0.3s;
    }
    .btn-enviar:hover { transform: translateY(-2px); box-shadow: 0 5px 20px rgba(155,124,184,0.4); }
  </style>
</head>
<body>

<div class="top-header">
  <div class="container-fluid">
    <div class="logo"><i class="fa-solid fa-pen-to-square"></i> Cuestionario</div>
    <a href="videos_usuario.php?id_carpeta=<?= $id_carpeta ?>" class="btn-volver">
      <i class="fa-solid fa-angle-left"></i> Volver al video
    </a>
  </div>
</div>

<div class="main-container">
  <div class="card">
    <div class="cuestionario-header">
      <h4><i class="fa-solid fa-pen-to-square" style="color:#B197FC;"></i> Cuestionario del Video</h4>
      <p><?= htmlspecialchars($video['titulo'] ?? '') ?></p>
    </div>

  <?php if ($bloqueado): ?>
    <?php
      $cp = (int)($resultado_previo['correctas'] ?? 0);
      $tp = (int)($resultado_previo['total'] ?? 0);
      $pp = $tp > 0 ? round(($cp / $tp) * 100) : 0;
      $ap = $pp >= 70 || $tp === 0;
    ?>
    <div style="text-align:center;padding:20px 0;">
      <div style="font-size:3rem;color:#ff6b6b;margin-bottom:12px;"><i class="fa-solid fa-lock"></i></div>
      <h4 style="color:#ff6b6b;margin-bottom:8px;">Intentos agotados</h4>
      <?php if ($tp > 0): ?>
        <div style="font-size:2.5rem;font-weight:800;color:<?= $ap ? '#28a745' : '#ff6b6b' ?>;"><?= $pp ?>%</div>
        <div style="display:inline-block;padding:5px 18px;border-radius:20px;font-weight:700;margin:8px 0;background:<?= $ap ? '#d4edda' : '#ffeaea' ?>;color:<?= $ap ? '#155724' : '#c0392b' ?>;">
          <?= $ap ? '✓ APROBADO' : '✗ NO APROBADO' ?>
        </div>
        <p style="color:#999;margin-bottom:16px;">Último resultado: <strong><?= $cp ?>/<?= $tp ?></strong> correctas</p>
      <?php endif; ?>
      <div style="background:#fff3f3;border:2px solid #ffcdd2;border-radius:12px;padding:16px;margin:16px auto;max-width:400px;font-size:0.92rem;color:#c0392b;">
        <i class="fa-solid fa-triangle-exclamation"></i>
        Has utilizado los <strong>3 intentos</strong>. Contacta a tu administrador para habilitar un nuevo intento.
      </div>
      <a href="videos_usuario.php?id_carpeta=<?= $id_carpeta ?>" style="background:#eee;color:#555;padding:12px 24px;border-radius:12px;font-weight:600;text-decoration:none;display:inline-block;">
        <i class="fa-solid fa-angle-left"></i> Volver al video
      </a>
    </div>

  <?php elseif ($yaRespondio): ?>
    <?php
      $cp = (int)($resultado_previo['correctas'] ?? 0);
      $tp = (int)($resultado_previo['total'] ?? 0);
      $pp = $tp > 0 ? round(($cp / $tp) * 100) : 0;
      $ap = $pp >= 70 || $tp === 0;
      $re = (int)($resultado_previo['intentos_restantes'] ?? 0);
    ?>
    <div style="text-align:center;padding:20px 0;">
      <div style="font-size:3rem;color:<?= $ap ? '#28a745' : '#ff6b6b' ?>;margin-bottom:12px;">
        <i class="fa-solid fa-circle-check"></i>
      </div>
      <h4 style="margin-bottom:8px;">Intento <?= $resultado_previo['intento_actual'] ?> de 3</h4>
      <?php if ($tp > 0): ?>
        <div style="font-size:2.5rem;font-weight:800;color:<?= $ap ? '#28a745' : '#ff6b6b' ?>;"><?= $pp ?>%</div>
        <div style="display:inline-block;padding:5px 18px;border-radius:20px;font-weight:700;margin:8px 0;background:<?= $ap ? '#d4edda' : '#ffeaea' ?>;color:<?= $ap ? '#155724' : '#c0392b' ?>;">
          <?= $ap ? '✓ APROBADO' : '✗ NO APROBADO' ?>
        </div>
        <p style="color:#999;margin-bottom:10px;">Respondiste correctamente <strong><?= $cp ?>/<?= $tp ?></strong></p>
      <?php else: ?>
        <p style="color:#999;">Archivos enviados, pendientes de revisión.</p>
      <?php endif; ?>
      <div style="background:#f0e4f3;border-radius:12px;padding:12px 18px;margin:16px auto;max-width:360px;font-size:0.9rem;color:#7c5a9e;">
        <i class="fa-solid fa-rotate-right"></i>
        Te quedan <strong><?= $re ?> intento<?= $re !== 1 ? 's' : '' ?></strong> disponible<?= $re !== 1 ? 's' : '' ?>.
      </div>
      <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-top:8px;">
        <a href="videos_usuario.php?id_carpeta=<?= $id_carpeta ?>" style="background:#eee;color:#555;padding:12px 24px;border-radius:12px;font-weight:600;text-decoration:none;">
          <i class="fa-solid fa-angle-left"></i> Volver
        </a>
        <a href="cuestionario_video.php?id_video=<?= $id_video ?>&id_carpeta=<?= $id_carpeta ?>&reintentar=1"
           style="background:linear-gradient(135deg,#9b7cb8,#B197FC);color:white;padding:12px 24px;border-radius:12px;font-weight:600;text-decoration:none;">
          <i class="fa-solid fa-rotate-right"></i> Volver a intentar
        </a>
      </div>
    </div>

  <?php else: ?>
    <form id="formCuestionario" method="post" action="guardar_respuestas.php" enctype="multipart/form-data">
      <?php $numero_pregunta = 1; foreach ($preguntas as $p): $tipo = $p['tipo_pregunta'] ?? 'incisos'; ?>
        <div class="pregunta-card" data-pregunta="<?= $numero_pregunta ?>" data-tipo="<?= $tipo ?>">
          <h5>
            <span style="background:#9b7cb8;color:white;padding:5px 12px;border-radius:50%;margin-right:10px;">
              <?= $numero_pregunta ?>
            </span>
            <?= htmlspecialchars($p['pregunta']) ?>
          </h5>

          <?php if ($tipo === 'archivo'): ?>
            <?php if (!empty($p['instrucciones_archivo'])): ?>
              <div style="background:rgba(155,124,184,0.1);border-left:4px solid #9b7cb8;padding:15px;margin-bottom:15px;border-radius:8px;">
                <strong><i class="fa-solid fa-thumbtack"></i> Instrucciones:</strong><br>
                <?= nl2br(htmlspecialchars($p['instrucciones_archivo'])) ?>
              </div>
            <?php endif; ?>
            <div class="file-upload-container">
              <label class="form-label" style="font-weight:600;color:#9b7cb8;">Sube tu archivo:</label>
              <input type="file" class="form-control file-input"
                     name="archivo[<?= $p['id_cuestionario'] ?>]"
                     id="archivo_<?= $p['id_cuestionario'] ?>"
                     accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.zip" required
                     data-cuestionario-id="<?= $p['id_cuestionario'] ?>"
                     style="border:2px dashed #9b7cb8;padding:10px;">
              <small class="text-muted">PDF, Word, Imágenes, ZIP. Máx 10MB</small>
              <div class="file-name-preview" id="preview_<?= $p['id_cuestionario'] ?>">
                <i class="fa-solid fa-file"></i> <span class="filename-text"></span>
              </div>
            </div>
          <?php else: ?>
            <div class="opciones-container">
              <?php
              $opciones = json_decode($p['opciones_json'], true);
              if ($opciones && is_array($opciones)):
                foreach ($opciones as $letra => $texto):
                  $id_input = "q" . $p['id_cuestionario'] . strtolower($letra);
              ?>
                <div class="form-check">
                  <input class="form-check-input" type="radio"
                         name="resp[<?= $p['id_cuestionario'] ?>]"
                         value="<?= htmlspecialchars($letra) ?>"
                         id="<?= $id_input ?>" required>
                  <label class="form-check-label" for="<?= $id_input ?>">
                    <strong><?= htmlspecialchars($letra) ?>)</strong> <?= htmlspecialchars($texto) ?>
                  </label>
                </div>
              <?php endforeach; else: ?>
                <div class="alert alert-danger">Esta pregunta no tiene opciones configuradas.</div>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php $numero_pregunta++; endforeach; ?>

      <input type="hidden" name="id_video"   value="<?= $id_video ?>">
      <input type="hidden" name="id_carpeta" value="<?= $id_carpeta ?>">

      <div class="text-center mt-4">
        <p style="color:#666;margin-bottom:20px;">¡Responde todas las preguntas antes de enviar!</p>
        <button type="submit" class="btn-enviar">
          <i class="fa-solid fa-paper-plane"></i> Enviar Respuestas
        </button>
      </div>
    </form>
  <?php endif; ?>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Opciones clickeables
document.querySelectorAll('.form-check').forEach(fc => {
  const radio = fc.querySelector('input[type="radio"]');
  if (!radio) return;
  fc.addEventListener('click', e => {
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'LABEL') return;
    radio.checked = true;
    radio.dispatchEvent(new Event('change', { bubbles: true }));
  });
  radio.addEventListener('change', () => {
    fc.closest('.opciones-container')?.querySelectorAll('.form-check').forEach(o => o.classList.remove('selected'));
    fc.classList.add('selected');
  });
});

// Preview archivo
document.querySelectorAll('.file-input').forEach(input => {
  input.addEventListener('change', () => {
    const preview = document.getElementById('preview_' + input.dataset.cuestionarioId);
    if (input.files[0]) {
      preview.style.display = 'flex';
      preview.querySelector('.filename-text').textContent = input.files[0].name;
    } else {
      preview.style.display = 'none';
    }
  });
});

// Validación al enviar
let enviando = false;
document.getElementById('formCuestionario').addEventListener('submit', function(e) {
  if (enviando) return true;
  e.preventDefault();

  const cards = this.querySelectorAll('.pregunta-card');
  const sinResponder = [];
  cards.forEach((card, i) => {
    const tipo = card.dataset.tipo;
    if (tipo === 'archivo') {
      const inp = card.querySelector('.file-input');
      if (!inp || !inp.files.length) sinResponder.push(i + 1);
    } else {
      if (!card.querySelector('input[type="radio"]:checked')) sinResponder.push(i + 1);
    }
  });

  if (sinResponder.length > 0) {
    Swal.fire({
      title: 'Preguntas sin responder',
      html: `Te falta responder las preguntas: <strong>${sinResponder.join(', ')}</strong>`,
      icon: 'warning', confirmButtonText: 'Entendido'
    });
    return;
  }

  Swal.fire({
    title: '¿Enviar respuestas?',
    text: 'Una vez enviadas no podrás modificarlas.',
    icon: 'question', showCancelButton: true,
    confirmButtonText: 'Sí, enviar', cancelButtonText: 'Revisar'
  }).then(r => {
    if (r.isConfirmed) {
      enviando = true;
      Swal.fire({ title: 'Enviando...', text: 'Por favor espera', allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() });
      this.submit();
    }
  });
});

<?php if ($resultado): ?>
  <?php if ($resultado['tipo'] === 'archivo'): ?>
    Swal.fire({ title: 'Respuestas Enviadas', text: 'Tu calificación será revisada por el administrador.', icon: 'success', confirmButtonText: 'OK' });
  <?php else: ?>
    Swal.fire({
      title: '¡Cuestionario completado!',
      html: `Obtuviste <strong><?= $resultado['correctas'] ?>/<?= $resultado['total'] ?></strong> correctas (<?= $resultado['porcentaje'] ?>%)`,
      icon: <?= $resultado['porcentaje'] >= 70 ? "'success'" : "'warning'" ?>,
      confirmButtonText: 'OK'
    });
  <?php endif; ?>
<?php endif; ?>
</script>
</body>
</html>
