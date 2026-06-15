<?php
session_start();
require_once("../conexion.php");

// ── Verificar sesión de usuario ──
if (!isset($_SESSION['id_usuario'])) {
    header("Location: ../index.php");
    exit;
}

$id_usuario = $_SESSION['id_usuario'];
$nombre     = $_SESSION['nombre'] ?? "Usuario";

// ── Recibir id del módulo (carpeta) por GET ──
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

// ── Obtener el área padre del módulo (para el breadcrumb / volver) ──
$id_area = $modulo['id_padre'] ?? null;

// ── Obtener presentaciones del módulo con sus archivos ──
// La tabla "presentaciones" guarda cabecera de cada presentación.
// La tabla "presentacion_archivos" guarda los archivos de cada presentación.
// Ajusta los nombres de tabla si difieren en tu BD.
$presentaciones = [];

try {
    $stmtP = $pdo->prepare("
        SELECT p.*
        FROM presentaciones p
        WHERE p.id_carpeta = ?
        ORDER BY p.orden ASC, p.id_presentacion ASC
    ");
    $stmtP->execute([$id_carpeta]);
    $presentaciones = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    // Para cada presentación, cargar sus archivos
    foreach ($presentaciones as &$pres) {
        $stmtA = $pdo->prepare("
            SELECT *
            FROM presentacion_archivos
            WHERE id_presentacion = ?
            ORDER BY orden ASC
        ");
        $stmtA->execute([$pres['id_presentacion']]);
        $pres['archivos'] = $stmtA->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($pres); // Romper referencia
} catch (Exception $e) {
    // Si la tabla aún no existe, se muestra mensaje vacío
    // Ajusta el nombre de tabla según tu BD real
    $presentaciones = [];
}

// ── Momento a mostrar (filtro opcional por GET: ?momento=antes|despues|al_terminar) ──
// Si no se filtra, se muestran todas.
$momento_filtro = $_GET['momento'] ?? null;
if ($momento_filtro && in_array($momento_filtro, ['antes', 'despues', 'al_terminar'])) {
    $presentaciones = array_filter($presentaciones, fn($p) => $p['momento'] === $momento_filtro);
    $presentaciones = array_values($presentaciones);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate">
  <meta http-equiv="Pragma" content="no-cache">
  <meta http-equiv="Expires" content="0">
  <title>Presentaciones — <?= htmlspecialchars($modulo['nombre']) ?></title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
* {
  margin: 0;
  padding: 0;
  box-sizing: border-box;
}

body {
  background: #f0d5e8;
  font-family: 'Poppins', sans-serif;
  min-height: 100vh;
  padding-top: 100px;
  padding-bottom: 50px;
}

/* ── TOP HEADER ── */
.top-header {
  position: fixed;
  top: 0;
  left: 0;
  right: 0;
  background: linear-gradient(135deg, #b893cc, #f5a3c7);
  box-shadow: 0 2px 10px rgba(0,0,0,0.15);
  z-index: 1000;
  padding: 20px 0;
  margin: 15px;
  border-radius: 20px;
}

.top-header .container-fluid {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 0 30px;
  position: relative;
}

.top-header h2 {
  color: white;
  font-weight: 600;
  margin: 0;
  font-size: 1.5rem;
  position: absolute;
  left: 50%;
  transform: translateX(-50%);
}

.header-right {
  display: flex;
  align-items: center;
  gap: 15px;
  margin-left: auto;
}

.user-section {
  position: relative;
}

.user-toggle {
  background: rgba(255,255,255,0.2);
  border: 2px solid white;
  color: white;
  font-weight: 500;
  border-radius: 25px;
  padding: 8px 20px;
  cursor: pointer;
  display: inline-flex;
  gap: 8px;
  transition: 0.3s;
}

.user-toggle:hover {
  background: rgba(255,255,255,0.3);
}

.user-dropdown {
  position: absolute;
  top: 100%;
  right: 0;
  margin-top: 10px;
  background: white;
  border-radius: 15px;
  box-shadow: 0 5px 20px rgba(155,124,184,0.3);
  min-width: 200px;
  padding: 10px;
  display: none;
  z-index: 10001;
}

.user-dropdown.show {
  display: block;
}

.user-dropdown-item {
  padding: 12px 20px;
  border-radius: 10px;
  font-weight: 500;
  text-decoration: none;
  display: flex;
  align-items: center;
  gap: 10px;
  transition: 0.3s;
  color: #dc3545;
}

.user-dropdown-item:hover {
  background: #f8f9fa;
}

.btn-volver {
  background: white;
  border: none;
  color: #9b7cb8;
  font-weight: 500;
  border-radius: 25px;
  padding: 8px 20px;
  transition: 0.3s;
  text-decoration: none;
  display: inline-block;
}

.btn-volver:hover {
  background: #f8f9fa;
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(0,0,0,0.2);
  color: #9b7cb8;
}

/* ── CONTENEDOR ── */
.container {
  max-width: 900px;
  padding: 20px 15px;
}

/* ── CARD BASE ── */
.card {
  border: none;
  border-radius: 20px;
  box-shadow: 0 5px 20px rgba(155,124,184,0.15);
  background: white;
  margin-bottom: 30px;
  overflow: hidden;
}

/* ── CABECERA DEL MÓDULO ── */
.modulo-header {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  color: white;
  padding: 25px 30px;
}

.modulo-header h3 {
  margin: 0;
  font-weight: 700;
  font-size: 1.4rem;
}

.modulo-header small {
  opacity: 0.9;
  font-size: 0.9rem;
}

/* ── BADGE DE MOMENTO ── */
.badge-momento {
  display: inline-block;
  padding: 5px 14px;
  border-radius: 20px;
  font-size: 0.75rem;
  font-weight: 600;
  margin-bottom: 12px;
}

.badge-antes      { background: rgba(155,124,184,0.15); color: #7b4fa6; }
.badge-despues    { background: rgba(245,163,199,0.2);  color: #c0507a; }
.badge-al_terminar{ background: rgba(40,167,69,0.15);   color: #1a7a3a; }

/* ── TARJETA DE PRESENTACIÓN ── */
.pres-card {
  border: 2px solid #f0e4f3;
  border-radius: 18px;
  padding: 25px;
  margin-bottom: 25px;
  background: white;
  box-shadow: 0 3px 12px rgba(155,124,184,0.08);
  transition: box-shadow 0.3s;
}

.pres-card:hover {
  box-shadow: 0 6px 20px rgba(155,124,184,0.18);
}

.pres-card-header {
  display: flex;
  align-items: flex-start;
  gap: 15px;
  margin-bottom: 15px;
}

.pres-icon {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  background: linear-gradient(135deg, rgba(245,163,199,0.3), rgba(155,124,184,0.3));
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  font-size: 1.3rem;
  color: #9b7cb8;
}

.pres-titulo {
  font-size: 1.1rem;
  font-weight: 700;
  color: #5c3e7a;
  margin: 0 0 4px 0;
}

.pres-descripcion {
  color: #888;
  font-size: 0.9rem;
  margin: 0;
}

/* ── VISOR DE ARCHIVOS ── */
.archivo-viewer {
  margin-top: 15px;
  border-top: 2px solid #f0e4f3;
  padding-top: 18px;
}

.archivo-pdf iframe {
  width: 100%;
  height: 580px;
  border-radius: 12px;
  border: 2px solid #f0e4f3;
}

.archivo-img img {
  width: 100%;
  max-height: 520px;
  object-fit: contain;
  border-radius: 12px;
  border: 2px solid #f0e4f3;
  background: #faf5fc;
}

.archivo-pptx {
  background: linear-gradient(135deg, rgba(245,163,199,0.1), rgba(155,124,184,0.1));
  border: 2px solid #f0e4f3;
  border-radius: 15px;
  padding: 30px 20px;
  text-align: center;
}

.archivo-pptx i {
  font-size: 3rem;
  color: #B197FC;
  margin-bottom: 12px;
}

.archivo-pptx p {
  color: #9b7cb8;
  font-weight: 600;
  margin-bottom: 15px;
}

.btn-descargar {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  border: none;
  color: white;
  font-weight: 600;
  border-radius: 20px;
  padding: 10px 28px;
  text-decoration: none;
  display: inline-block;
  transition: 0.3s;
  font-size: 0.95rem;
}

.btn-descargar:hover {
  background: linear-gradient(135deg, #9b7cb8, #f5a3c7);
  color: white;
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(155,124,184,0.4);
}

.btn-abrir-pdf {
  background: #9b7cb8;
  border: none;
  color: white;
  font-weight: 600;
  border-radius: 20px;
  padding: 8px 22px;
  text-decoration: none;
  display: inline-block;
  transition: 0.3s;
  font-size: 0.9rem;
  margin-top: 10px;
}

.btn-abrir-pdf:hover {
  background: #7b5ca0;
  color: white;
  transform: translateY(-1px);
}

/* ── MULTIPLE ARCHIVOS ── */
.archivo-item {
  margin-bottom: 20px;
}

.archivo-item:last-child {
  margin-bottom: 0;
}

/* ── ESTADO VACÍO ── */
.empty-state {
  text-align: center;
  padding: 60px 20px;
}

.empty-state .icon {
  font-size: 80px;
  margin-bottom: 20px;
  opacity: 0.5;
}

.empty-state h4 {
  color: #9b7cb8;
  font-weight: 700;
  margin-bottom: 10px;
}

.empty-state p {
  color: #aaa;
  margin-bottom: 25px;
}

/* ── FILTROS DE MOMENTO ── */
.filtros-momento {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 25px;
}

.btn-filtro {
  padding: 8px 20px;
  border-radius: 20px;
  border: 2px solid #e0c8f0;
  background: white;
  color: #9b7cb8;
  font-weight: 600;
  font-size: 0.85rem;
  cursor: pointer;
  text-decoration: none;
  transition: 0.3s;
  display: inline-block;
}

.btn-filtro:hover,
.btn-filtro.activo {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  color: white;
  border-color: transparent;
}

/* ── CONTADOR ── */
.contador-badge {
  display: inline-block;
  background: rgba(155,124,184,0.15);
  color: #9b7cb8;
  border-radius: 20px;
  padding: 4px 14px;
  font-size: 0.85rem;
  font-weight: 600;
  margin-left: 10px;
}

/* ── RESPONSIVO ── */
@media (max-width: 768px) {
  body { padding-top: 130px; }

  .top-header {
    margin: 10px;
    padding: 10px 0;
    border-radius: 15px;
  }

  .top-header .container-fluid {
    flex-direction: column;
    padding: 0 15px;
    gap: 10px;
  }

  .top-header h2 {
    font-size: 1.1rem;
    position: static;
    transform: none;
    text-align: center;
    width: 100%;
  }

  .header-right {
    justify-content: center;
    width: 100%;
    margin-left: 0;
    gap: 10px;
  }

  .btn-volver,
  .user-toggle {
    padding: 6px 14px;
    font-size: 0.85rem;
  }

  .user-dropdown {
    right: auto;
    left: 50%;
    transform: translateX(-50%);
  }

  .modulo-header {
    padding: 20px;
  }

  .modulo-header h3 {
    font-size: 1.2rem;
  }

  .pres-card {
    padding: 18px 14px;
  }

  .archivo-pdf iframe {
    height: 400px;
  }

  .filtros-momento {
    justify-content: center;
  }
}

@media (max-width: 576px) {
  body { padding-top: 160px; }

  .modulo-header h3 { font-size: 1.1rem; }
  .pres-titulo { font-size: 1rem; }

  .archivo-pdf iframe {
    height: 320px;
  }

  .archivo-img img {
    max-height: 350px;
  }
}

/* ── SweetAlert2 personalizado ── */
.swal2-popup {
  border-radius: 20px !important;
  font-family: 'Poppins', sans-serif !important;
}

.swal2-title {
  color: #9b7cb8 !important;
  font-weight: 700 !important;
}

.swal2-confirm {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8) !important;
  border: none !important;
  border-radius: 25px !important;
  padding: 12px 35px !important;
  font-weight: 600 !important;
}
  </style>
</head>
<body>

<!-- ══════════════════════════════════════
     TOP HEADER
══════════════════════════════════════ -->
<div class="top-header">
  <div class="container-fluid">
    <h2>
      <i class="fa-solid fa-file-powerpoint"></i>
      Presentaciones
    </h2>
    <div class="header-right">
      <div class="user-section">
        <button class="user-toggle" id="userToggle">
          <i class="fa-solid fa-user"></i>
          <?= htmlspecialchars($nombre) ?>
          <span style="font-size:0.8em;"><i class="fa-solid fa-caret-down"></i></span>
        </button>
        <div class="user-dropdown" id="userDropdown">
          <a href="../logout.php" class="user-dropdown-item">
            <i class="fa-solid fa-door-open"></i> Cerrar sesión
          </a>
        </div>
      </div>
      <a href="carpetas.php" class="btn-volver">
        <i class="fa-solid fa-angle-left"></i> Volver
      </a>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════
     CONTENIDO PRINCIPAL
══════════════════════════════════════ -->
<div class="container">

  <!-- Cabecera del módulo -->
  <div class="card">
    <div class="modulo-header">
      <h3>
        <i class="fa-solid fa-folder-open"></i>
        <?= htmlspecialchars($modulo['nombre']) ?>
      </h3>
      <small>
        <i class="fa-solid fa-file-powerpoint"></i>
        Material de presentaciones del módulo
        <span class="contador-badge"><?= count($presentaciones) ?> presentación<?= count($presentaciones) !== 1 ? 'es' : '' ?></span>
      </small>
    </div>
  </div>

  <?php if (!empty($presentaciones)): ?>

    <!-- Filtros de momento (solo si hay presentaciones con distintos momentos) -->
    <?php
    // Detectar si hay presentaciones con distintos momentos para mostrar filtros
    $momentos_disponibles = array_unique(array_column($presentaciones, 'momento'));
    $labels_momento = [
      'antes'       => ['🕐', 'Antes del módulo'],
      'despues'     => ['✅', 'Después del módulo'],
      'al_terminar' => ['🏁', 'Al terminar'],
    ];
    ?>
    <?php if (count($momentos_disponibles) > 1): ?>
    <div class="filtros-momento">
      <a href="presentaciones_modulo_usuario.php?id=<?= $id_carpeta ?>"
         class="btn-filtro <?= !$momento_filtro ? 'activo' : '' ?>">
        <i class="fa-solid fa-list"></i> Todas
      </a>
      <?php foreach ($momentos_disponibles as $mom): ?>
        <?php if (isset($labels_momento[$mom])): ?>
        <a href="presentaciones_modulo_usuario.php?id=<?= $id_carpeta ?>&momento=<?= $mom ?>"
           class="btn-filtro <?= $momento_filtro === $mom ? 'activo' : '' ?>">
          <?= $labels_momento[$mom][0] ?> <?= $labels_momento[$mom][1] ?>
        </a>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Lista de presentaciones -->
    <?php foreach ($presentaciones as $idx => $pres): ?>

      <?php
      $archivos      = $pres['archivos'] ?? [];
      $momento       = $pres['momento'] ?? 'antes';
      $badge_clase   = 'badge-' . str_replace('_', '_', $momento);
      $badge_texto   = $labels_momento[$momento][0] . ' ' . ($labels_momento[$momento][1] ?? ucfirst($momento));
      ?>

      <div class="pres-card">

        <!-- Cabecera de la presentación -->
        <div class="pres-card-header">
          <div class="pres-icon">
            <i class="fa-solid fa-file-powerpoint"></i>
          </div>
          <div>
            <span class="badge-momento <?= $badge_clase ?>">
              <?= $badge_texto ?>
            </span>
            <p class="pres-titulo"><?= htmlspecialchars($pres['titulo']) ?></p>
            <?php if (!empty($pres['descripcion'])): ?>
              <p class="pres-descripcion"><?= nl2br(htmlspecialchars($pres['descripcion'])) ?></p>
            <?php endif; ?>
          </div>
        </div>

        <!-- Visor de archivos -->
        <?php if (!empty($archivos)): ?>
          <div class="archivo-viewer">
            <?php foreach ($archivos as $archivo): ?>
              <div class="archivo-item">

                <?php if ($archivo['tipo'] === 'pdf'): ?>
                  <!-- Visor PDF -->
                  <div class="archivo-pdf">
                    <iframe
                      src="../<?= htmlspecialchars($archivo['ruta']) ?>"
                      title="<?= htmlspecialchars($archivo['nombre_original']) ?>">
                    </iframe>
                    <div class="text-center mt-2">
                      <a href="../<?= htmlspecialchars($archivo['ruta']) ?>"
                         target="_blank"
                         class="btn-abrir-pdf">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i>
                        Abrir en pantalla completa
                      </a>
                    </div>
                  </div>

                <?php elseif ($archivo['tipo'] === 'pptx'): ?>
                  <!-- Descarga PPTX -->
                  <div class="archivo-pptx">
                    <i class="fa-solid fa-file-powerpoint d-block"></i>
                    <p><?= htmlspecialchars($archivo['nombre_original']) ?></p>
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>"
                       download="<?= htmlspecialchars($archivo['nombre_original']) ?>"
                       class="btn-descargar">
                      <i class="fa-solid fa-download"></i> Descargar presentación
                    </a>
                  </div>

                <?php elseif ($archivo['tipo'] === 'imagen'): ?>
                  <!-- Imagen -->
                  <div class="archivo-img text-center">
                    <img src="../<?= htmlspecialchars($archivo['ruta']) ?>"
                         alt="<?= htmlspecialchars($archivo['nombre_original']) ?>"
                         class="img-fluid"
                         loading="lazy">
                  </div>

                <?php else: ?>
                  <!-- Tipo genérico — descarga -->
                  <div class="archivo-pptx">
                    <i class="fa-solid fa-file d-block" style="color:#9b7cb8;"></i>
                    <p><?= htmlspecialchars($archivo['nombre_original']) ?></p>
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>"
                       download
                       class="btn-descargar">
                      <i class="fa-solid fa-download"></i> Descargar archivo
                    </a>
                  </div>
                <?php endif; ?>

              </div><!-- /archivo-item -->
            <?php endforeach; ?>
          </div><!-- /archivo-viewer -->

        <?php else: ?>
          <div class="text-center py-3" style="color:#bbb; font-size:0.9rem;">
            <i class="fa-solid fa-triangle-exclamation"></i>
            Esta presentación no tiene archivos cargados aún.
          </div>
        <?php endif; ?>

      </div><!-- /pres-card -->

    <?php endforeach; ?>

  <?php else: ?>

    <!-- Estado vacío -->
    <div class="card">
      <div class="empty-state">
        <div class="icon">📂</div>
        <h4>Sin presentaciones disponibles</h4>
        <p>
          <?php if ($momento_filtro): ?>
            No hay presentaciones para el filtro seleccionado en este módulo.
            <br>
            <a href="presentaciones_modulo_usuario.php?id=<?= $id_carpeta ?>"
               style="color:#9b7cb8; font-weight:600;">Ver todas las presentaciones</a>
          <?php else: ?>
            El administrador aún no ha cargado presentaciones para este módulo.
          <?php endif; ?>
        </p>
        <a href="carpetas.php" class="btn-descargar">
          <i class="fa-solid fa-angle-left"></i> Volver a mis módulos
        </a>
      </div>
    </div>

  <?php endif; ?>

</div><!-- /container -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ── Menú de usuario ──
const userToggle   = document.getElementById('userToggle');
const userDropdown = document.getElementById('userDropdown');

if (userToggle && userDropdown) {
  userToggle.addEventListener('click', function(e) {
    e.stopPropagation();
    userDropdown.classList.toggle('show');
  });

  document.addEventListener('click', function(e) {
    if (!userToggle.contains(e.target) && !userDropdown.contains(e.target)) {
      userDropdown.classList.remove('show');
    }
  });

  userDropdown.addEventListener('click', function(e) {
    e.stopPropagation();
  });
}
</script>
</body>
</html>
