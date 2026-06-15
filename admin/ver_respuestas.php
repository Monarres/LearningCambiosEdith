<?php
session_start();
require_once("../conexion.php");

// Seguridad: solo accesible por administradores
if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'admin') {
    header("Location: ../index.php");
    exit;
}

// Procesar calificación de archivo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['calificar'])) {
    $id_respuesta = $_POST['id_respuesta_archivo'];
    $calificacion = $_POST['calificacion'];
    $comentario = $_POST['comentario'] ?? '';
    
    $sql = "UPDATE respuestas_archivo SET 
            calificacion = ?, 
            comentario_calificacion = ?,
            fecha_calificacion = NOW(),
            calificado_por = ?
            WHERE id_respuesta_archivo = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$calificacion, $comentario, $_SESSION['id_usuario'], $id_respuesta]);
    
    header("Location: " . $_SERVER['PHP_SELF'] . "?" . http_build_query($_GET));
    exit;
}

// Obtener áreas
$areas = $pdo->query("SELECT id_carpeta, nombre FROM carpetas WHERE id_padre IS NULL ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC);

// Obtener filtros
$id_area = $_GET['id_area'] ?? null;
$id_usuario = $_GET['id_usuario'] ?? null;

// Obtener usuarios según área seleccionada
$usuarios = [];
if ($id_area) {
    $sql = "SELECT DISTINCT u.id_usuario, u.nombre 
            FROM usuarios u
            WHERE u.id_carpeta = ?
            ORDER BY u.nombre ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id_area]);
    $usuarios = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Obtener respuestas organizadas por módulo
$respuestas_por_modulo = [];
$datos_graficas = [];
if ($id_usuario) {
    // RESPUESTAS DE CUESTIONARIO (opción múltiple - tipo_pregunta = 'incisos')
    $sql = "SELECT 
                v.titulo AS video,
                v.id_video,
                c.pregunta,
                c.id_cuestionario,
                c.tipo_pregunta,
                ru.respuesta,
                c.respuesta_correcta,
                cp.nombre AS modulo,
                cp.id_carpeta AS id_modulo,
                'cuestionario' AS tipo_respuesta,
                NULL AS archivo,
                NULL AS calificacion,
                NULL AS id_respuesta_archivo,
                NULL AS comentario_calificacion,
                ru.fecha_creacion AS orden_fecha
            FROM respuestas_usuario ru
            JOIN cuestionarios c ON ru.id_cuestionario = c.id_cuestionario
            JOIN videos v ON c.id_video = v.id_video
            JOIN carpetas cp ON v.id_carpeta = cp.id_carpeta
            WHERE ru.id_usuario = ? AND c.tipo_pregunta = 'incisos'";
    
    // RESPUESTAS DE ARCHIVO (tipo_pregunta = 'archivo')
    $sql .= " UNION ALL
            SELECT 
                v.titulo AS video,
                v.id_video,
                c.pregunta,
                c.id_cuestionario,
                c.tipo_pregunta,
                NULL AS respuesta,
                NULL AS respuesta_correcta,
                cp.nombre AS modulo,
                cp.id_carpeta AS id_modulo,
                'archivo' AS tipo_respuesta,
                ra.ruta_archivo AS archivo,
                ra.calificacion,
                ra.id_respuesta_archivo,
                ra.comentario_calificacion,
                ra.fecha_subida AS orden_fecha
            FROM respuestas_archivo ra
            JOIN cuestionarios c ON ra.id_cuestionario = c.id_cuestionario
            JOIN videos v ON c.id_video = v.id_video
            JOIN carpetas cp ON v.id_carpeta = cp.id_carpeta
            WHERE ra.id_usuario = ? AND c.tipo_pregunta = 'archivo'";
    
    $sql .= " ORDER BY id_modulo, id_video, orden_fecha";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$id_usuario, $id_usuario]);
    $todas_respuestas = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── Respuestas del cuestionario del MÓDULO ──
    $stmtM = $pdo->prepare("
        SELECT 
            rm.id_cuestionario_modulo,
            rm.respuesta,
            rm.correcta,
            rm.intento,
            cm.pregunta,
            cm.respuesta_correcta,
            cm.tipo_pregunta,
            cm.opciones_json,
            cp.nombre AS modulo,
            cp.id_carpeta AS id_modulo
        FROM respuestas_modulo rm
        JOIN cuestionario_modulo cm ON rm.id_cuestionario_modulo = cm.id_cuestionario_modulo
        JOIN carpetas cp ON rm.id_carpeta = cp.id_carpeta
        WHERE rm.id_usuario = ?
        ORDER BY cp.id_carpeta, rm.intento ASC
    ");
    $stmtM->execute([$id_usuario]);
    $respuestas_modulo_raw = $stmtM->fetchAll(PDO::FETCH_ASSOC);

    // Organizar respuestas de módulo por módulo y luego por intento
    $respuestas_cuestionario_modulo = [];
    foreach ($respuestas_modulo_raw as $rm) {
        $mod = $rm['modulo'];
        $int = $rm['intento'];
        if (!isset($respuestas_cuestionario_modulo[$mod])) {
            $respuestas_cuestionario_modulo[$mod] = [];
        }
        if (!isset($respuestas_cuestionario_modulo[$mod][$int])) {
            $respuestas_cuestionario_modulo[$mod][$int] = [];
        }
        $respuestas_cuestionario_modulo[$mod][$int][] = $rm;
    }

    // Organizar por módulo y preparar datos para gráficas
    foreach ($todas_respuestas as $resp) {
        $modulo = $resp['modulo'];
        if (!isset($respuestas_por_modulo[$modulo])) {
            $respuestas_por_modulo[$modulo] = [];
            $datos_graficas[$modulo] = [
                'correctas' => 0,
                'incorrectas' => 0,
                'pendientes' => 0
            ];
        }
        $respuestas_por_modulo[$modulo][] = $resp;
        
        // Preparar datos para la gráfica
        if ($resp['tipo_respuesta'] === 'cuestionario') {
            $es_correcto = strtoupper($resp['respuesta'] ?? '') === strtoupper($resp['respuesta_correcta'] ?? '');
            if ($es_correcto) {
                $datos_graficas[$modulo]['correctas']++;
            } else {
                $datos_graficas[$modulo]['incorrectas']++;
            }
        } else {
            // Respuesta de archivo
            if ($resp['calificacion'] === null) {
                $datos_graficas[$modulo]['pendientes']++;
            } elseif ($resp['calificacion'] >= 7) {
                $datos_graficas[$modulo]['correctas']++;
            } else {
                $datos_graficas[$modulo]['incorrectas']++;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>

<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<link rel="stylesheet" href="https://use.fontawesome.com/releases/v6.5.1/css/all.css">


    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Respuestas de Usuarios</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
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
  padding-bottom: 40px;
}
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
.user-info {
  display: flex;
  align-items: center;
  gap: 15px;
  margin-left: auto;
}
.btn-logout {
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
.btn-logout:hover {
  background: #f8f9fa;
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(0,0,0,0.2);
  color: #9b7cb8;
}
.container {
  max-width: 1400px;
  padding: 20px 15px;
}
.card {
  border: none;
  border-radius: 15px;
  box-shadow: 0 2px 10px rgba(0,0,0,0.1);
  background: white;
  margin-bottom: 20px;
}
.form-control, .form-select {
  border-radius: 25px;
  padding: 10px 20px;
  border: 1px solid #ddd;
}
.btn-primary {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  border: none;
  color: white;
  font-weight: 500;
  border-radius: 25px;
  padding: 10px 25px;
  transition: 0.3s;
}
.btn-primary:hover {
  background: linear-gradient(135deg, #9b7cb8, #f5a3c7);
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(155, 124, 184, 0.3);
}
.module-section {
  margin-bottom: 40px;
}
.module-header {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  color: white;
  padding: 15px 20px;
  border-radius: 15px;
  margin-bottom: 20px;
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.module-header h4 {
  margin: 0;
  font-weight: 600;
  font-size: 1.3rem;
}
.stats-badge {
  background: white;
  color: #9b7cb8;
  padding: 8px 15px;
  border-radius: 20px;
  font-weight: 600;
  font-size: 0.9rem;
}
.module-content {
  display: flex;
  gap: 20px;
  align-items: flex-start;
}
.chart-container {
  background: #fff;
  padding: 20px;
  border-radius: 10px;
  box-shadow: 0 2px 6px rgba(0,0,0,0.08);
  flex: 0 0 350px;
}
.chart-container h5 {
  font-size: 16px;
  margin-bottom: 15px;
  color: #9b7cb8;
  font-weight: 600;
}
.chart-wrapper {
  position: relative;
  height: 300px;
}
.table-container {
  flex: 1;
  min-width: 0;
}
.table {
  border-radius: 15px;
  overflow: hidden;
  margin-bottom: 0;
}
.table thead {
  background: linear-gradient(135deg, rgba(245, 163, 199, 0.3), rgba(155, 124, 184, 0.3));
  color: #9b7cb8;
}
.table thead th {
  border: none;
  padding: 15px;
  font-weight: 600;
}
.table tbody td {
  padding: 12px 15px;
  vertical-align: middle;
}
.table tbody tr {
  transition: 0.3s;
}
.table tbody tr:hover {
  background: rgba(155, 124, 184, 0.05);
}
.correct {
  background: #d4edda;
  color: #155724;
  font-weight: 600;
  padding: 5px 10px;
  border-radius: 10px;
  font-size: 1.2rem;
}
.incorrect {
  background: #f8d7da;
  color: #721c24;
  font-weight: 600;
  padding: 5px 10px;
  border-radius: 10px;
  font-size: 1.2rem;
}
.pending {
  background: #fff3cd;
  color: #856404;
  font-weight: 600;
  padding: 5px 10px;
  border-radius: 10px;
  font-size: 1.2rem;
}
.filter-card {
  background: linear-gradient(135deg, rgba(245, 163, 199, 0.1), rgba(155, 124, 184, 0.1));
  border: 2px solid #9b7cb8;
}
.empty-state {
  text-align: center;
  padding: 60px 20px;
  color: #9b7cb8;
}
.empty-state .icon {
  font-size: 80px;
  opacity: 0.3;
}
.file-response-row {
  background: rgba(255, 243, 205, 0.2);
}
.btn-calificar {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  border: none;
  color: white;
  font-weight: 500;
  border-radius: 15px;
  padding: 5px 15px;
  font-size: 0.85rem;
  transition: 0.3s;
}
.btn-calificar:hover {
  transform: scale(1.05);
  box-shadow: 0 3px 10px rgba(155, 124, 184, 0.3);
}
.btn-ver-archivo {
  background: #17a2b8;
  border: none;
  color: white;
  font-weight: 500;
  border-radius: 15px;
  padding: 5px 15px;
  font-size: 0.85rem;
  transition: 0.3s;
  text-decoration: none;
  display: inline-block;
}
.btn-ver-archivo:hover {
  background: #138496;
  color: white;
  transform: scale(1.05);
}
.calificacion-display {
  font-weight: 700;
  font-size: 1.1rem;
  padding: 5px 12px;
  border-radius: 10px;
  display: inline-block;
}
.calificacion-aprobado {
  background: #d4edda;
  color: #155724;
}
.calificacion-reprobado {
  background: #f8d7da;
  color: #721c24;
}
.modal-content {
  border-radius: 20px;
  border: none;
}
.modal-header {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  color: white;
  border-radius: 20px 20px 0 0;
}
.btn-close {
  filter: brightness(0) invert(1);
}
.comentario-box {
  background: #f8f9fa;
  border-left: 4px solid #9b7cb8;
  padding: 10px;
  border-radius: 5px;
  margin-top: 5px;
  font-size: 0.85rem;
}
@media (max-width: 1200px) {
  .module-content {
    flex-direction: column;
  }
  .chart-container {
    flex: 1;
    width: 100%;
  }
}
@media (max-width: 768px) {
  body {
    padding-top: 90px;
  }
  .top-header {
    margin: 10px;
    border-radius: 15px;
  }
  .top-header h2 {
    font-size: 1.2rem;
  }
  .btn-logout {
    padding: 6px 15px;
    font-size: 0.9rem;
  }
  .chart-wrapper {
    height: 250px;
  }
  .table {
    font-size: 0.85rem;
  }
  .module-header {
    flex-direction: column;
    gap: 10px;
    text-align: center;
  }
}
/* ========== RESPONSIVO ========== */

/* Tablets y pantallas grandes */
@media (max-width: 1200px) {
  .module-content {
    flex-direction: column;
  }
  
  .chart-container {
    flex: 1;
    width: 100%;
    max-width: 500px;
    margin: 0 auto;
  }
  
  .table-container {
    width: 100%;
  }
}

/* Tablets medianas */
@media (max-width: 992px) {
  .table thead th,
  .table tbody td {
    font-size: 0.8rem;
    padding: 10px 8px;
  }
  
  .btn-calificar,
  .btn-ver-archivo {
    font-size: 0.75rem;
    padding: 4px 10px;
  }
  
  .module-header h4 {
    font-size: 1.1rem;
  }
  
  .stats-badge {
    font-size: 0.8rem;
    padding: 6px 12px;
  }
}

/* Móviles */
@media (max-width: 768px) {
  body {
    padding-top: 140px;
  }
  
  .top-header {
    margin: 10px;
    padding: 10px 0;
    border-radius: 15px;
  }
  
  .top-header .container-fluid {
    flex-direction: column;
    padding: 0 15px;
    gap: 8px;
  }
  
  .top-header h2 {
    font-size: 1.1rem;
    position: static;
    transform: none;
    text-align: center;
    width: 100%;
  }
  
  .user-info {
    justify-content: center;
    width: 100%;
  }
  
  .btn-logout {
    padding: 6px 12px;
    font-size: 0.8rem;
  }
  
  .container {
    padding: 15px 10px;
  }
  
  .card {
    padding: 15px !important;
    border-radius: 12px;
  }
  
  /* Filtros responsivos */
  .filter-card .row.g-3 > div {
    margin-bottom: 10px;
  }
  
  /* Módulos */
  .module-header {
    flex-direction: column;
    gap: 10px;
    text-align: center;
    padding: 12px 15px;
  }
  
  .module-header h4 {
    font-size: 1rem;
  }
  
  .stats-badge {
    font-size: 0.75rem;
    padding: 5px 10px;
    width: 100%;
  }
  
  /* Gráfica más compacta */
  .chart-container {
    padding: 15px;
  }
  
  .chart-container h5 {
    font-size: 14px;
    margin-bottom: 10px;
  }
  
  .chart-wrapper {
    height: 250px;
  }
  
  /* Tabla responsiva */
  .table {
    font-size: 0.75rem;
    min-width: 650px;
  }
  
  .table thead th {
    padding: 8px 5px;
    font-size: 0.7rem;
  }
  
  .table tbody td {
    padding: 8px 5px;
    font-size: 0.75rem;
  }
  
  /* Badges y estados más pequeños */
  .correct,
  .incorrect,
  .pending {
    font-size: 1rem;
    padding: 4px 8px;
  }
  
  .calificacion-display {
    font-size: 0.9rem;
    padding: 4px 8px;
  }
  
  .badge {
    font-size: 0.7rem;
    padding: 3px 8px;
  }
  
  /* Botones de acción */
  .btn-calificar,
  .btn-ver-archivo {
    font-size: 0.7rem;
    padding: 4px 8px;
    margin-top: 5px;
  }
  
  /* Comentarios */
  .comentario-box {
    font-size: 0.75rem;
    padding: 8px;
  }
  
  /* Resumen general */
  .row.text-center .col-md-3 {
    margin-bottom: 15px;
  }
  
  .row.text-center h3 {
    font-size: 1.5rem;
  }
  
  /* Empty state */
  .empty-state .icon {
    font-size: 60px;
  }
  
  .empty-state h4 {
    font-size: 1.2rem;
  }
  
  /* Modal */
  .modal-dialog {
    margin: 10px;
  }
  
  .modal-body {
    padding: 15px;
  }
  
  .form-label {
    font-size: 0.85rem;
    margin-bottom: 5px;
  }
  
  .form-control,
  .form-select {
    font-size: 0.9rem;
    padding: 8px 15px;
  }
}

/* Móviles pequeños */
@media (max-width: 576px) {
  body {
    padding-top: 150px;
  }
  
  .top-header h2 {
    font-size: 1rem;
  }
  
  .btn-logout {
    font-size: 0.75rem;
    padding: 5px 10px;
  }
  
  /* Ocultar texto en botones, solo iconos */
  .btn-calificar,
  .btn-ver-archivo {
    padding: 6px 8px;
    font-size: 0.7rem;
  }
  
  .table {
    min-width: 600px;
    font-size: 0.7rem;
  }
  
  .table thead th,
  .table tbody td {
    padding: 6px 4px;
  }
  
  /* Ajustar anchos de columnas */
  .table thead th:nth-child(1),
  .table tbody td:nth-child(1) {
    width: 15%;
  }
  
  .table thead th:nth-child(2),
  .table tbody td:nth-child(2) {
    width: 30%;
  }
  
  .table thead th:nth-child(3),
  .table tbody td:nth-child(3) {
    width: 12%;
  }
  
  .table thead th:nth-child(4),
  .table tbody td:nth-child(4) {
    width: 20%;
  }
  
  .table thead th:nth-child(5),
  .table tbody td:nth-child(5) {
    width: 23%;
  }
  
  /* Resumen general más compacto */
  .row.text-center h3 {
    font-size: 1.3rem;
  }
  
  .row.text-center p {
    font-size: 0.85rem;
  }
  
  /* Chart más pequeño */
  .chart-wrapper {
    height: 220px;
  }
  
  /* Estados más compactos */
  .correct i,
  .incorrect i,
  .pending i {
    font-size: 0.9rem;
  }
}

/* Orientación horizontal en móviles */
@media (max-width: 768px) and (orientation: landscape) {
  body {
    padding-top: 100px;
  }
  
  .top-header {
    padding: 8px 0;
  }
  
  .top-header .container-fluid {
    flex-direction: row;
  }
  
  .top-header h2 {
    font-size: 1rem;
    position: absolute;
    left: 50%;
    transform: translateX(-50%);
  }
  
  .chart-wrapper {
    height: 200px;
  }
}

/* Accesibilidad táctil */
@media (hover: none) and (pointer: coarse) {
  .btn-calificar,
  .btn-ver-archivo,
  .btn-primary,
  .btn-logout {
    min-height: 44px;
    min-width: 44px;
  }
  
  .form-control,
  .form-select {
    min-height: 44px;
  }
}

/* Ajuste para impresión */
@media print {
  body {
    padding-top: 0;
  }
  
  .top-header,
  .filter-card,
  .btn-calificar,
  .btn-ver-archivo {
    display: none;
  }
  
  .module-content {
    page-break-inside: avoid;
  }
}
</style>
</head>
<body>
<div class="top-header">
  <div class="container-fluid">
    <h2>Respuestas de Usuarios</h2>
    <div class="user-info">
      <a href="dashboard.php" class="btn-logout"><i class="fa-solid fa-angle-left" style="color: #B197FC;"></i> Volver</a>
    </div>
  </div>
</div>
<div class="container">
  <!-- Filtros -->
  <div class="card filter-card p-4 mb-4">
    <h5 class="mb-3" style="color: #9b7cb8; font-weight: 600;"><i class="fa-solid fa-magnifying-glass" style="color: #B197FC;"></i> Filtrar Resultados</h5>
    <form method="get" id="filterForm">
      <div class="row g-3">
        <div class="col-md-5">
          <label class="form-label fw-bold">Seleccionar Área:</label>
          <select name="id_area" id="areaSelect" class="form-select" required>
            <option value="">-- Seleccionar área --</option>
            <?php foreach ($areas as $area): ?>
              <option value="<?= $area['id_carpeta'] ?>" <?= $id_area == $area['id_carpeta'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($area['nombre']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-5">
          <label class="form-label fw-bold">Seleccionar Usuario:</label>
          <select name="id_usuario" id="usuarioSelect" class="form-select" <?= !$id_area ? 'disabled' : '' ?> required>
            <option value="">-- Seleccionar usuario --</option>
            <?php foreach ($usuarios as $user): ?>
              <option value="<?= $user['id_usuario'] ?>" <?= $id_usuario == $user['id_usuario'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($user['nombre']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-2 d-flex align-items-end">
          <button type="submit" class="btn btn-primary w-100">Ver Respuestas</button>
        </div>
      </div>
    </form>
  </div>
  <!-- Mostrar respuestas por módulo -->
  <?php if ($id_usuario): ?>
    <?php if (!empty($respuestas_por_modulo)): ?>
      <?php 
      $modulo_index = 0;
      foreach ($respuestas_por_modulo as $modulo => $respuestas): 
        $total = count($respuestas);
        $correctas = 0;
        $pendientes = 0;
        
        foreach ($respuestas as $r) {
          if ($r['tipo_respuesta'] === 'cuestionario') {
            if (strtoupper($r['respuesta'] ?? '') === strtoupper($r['respuesta_correcta'] ?? '')) {
              $correctas++;
            }
          } else {
            if ($r['calificacion'] === null) {
              $pendientes++;
            } elseif ($r['calificacion'] >= 7) {
              $correctas++;
            }
          }
        }
        
        $evaluables = $total - $pendientes;
        $porcentaje = $evaluables > 0 ? round(($correctas / $evaluables) * 100) : 0;
        $modulo_index++;
      ?>
        <div class="module-section">
          <div class="module-header">
            <h4><i class="fa-solid fa-book icono-libro" style="color: #B197FC;"></i> <?= htmlspecialchars($modulo) ?></h4>
            <div class="stats-badge">
              <i class="fa-solid fa-circle-check" style="color: #02fd38ff;"></i> <?= $correctas ?>/<?= $evaluables ?> correctas (<?= $porcentaje ?>%)
              <?php if ($pendientes > 0): ?>
                | <i class="fa-solid fa-hourglass-half" style="color: #B197FC;"></i> <?= $pendientes ?> pendientes
              <?php endif; ?>
            </div>
          </div>
          
          <!-- Contenedor con gráfica y tabla lado a lado -->
          <div class="module-content">
            <!-- Gráfica del módulo -->
            <div class="chart-container">
              <h5><i class="fa-solid fa-list" style="color: #B197FC;"></i> Resultados por Pregunta</h5>
              <div class="chart-wrapper">
                <canvas id="chart<?= $modulo_index ?>"></canvas>
              </div>
            </div>
            
            <!-- Tabla detallada -->
            <div class="table-container">
              <div class="card p-0">
                <div class="table-responsive">
                  <table class="table table-hover mb-0">
                    <thead>
                      <tr>
                        <th style="width: 18%;">Video</th>
                        <th style="width: 32%;">Pregunta</th>
                        <th style="width: 12%;">Tipo</th>
                        <th style="width: 20%;">Respuesta/Archivo</th>
                        <th style="width: 18%; text-align: center;">Estado/Acción</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($respuestas as $r): ?>
                        <?php if ($r['tipo_respuesta'] === 'cuestionario'): ?>
                          <?php $es_correcto = strtoupper($r['respuesta'] ?? '') === strtoupper($r['respuesta_correcta'] ?? ''); ?>
                          <tr>
                            <td><strong><i class="fa-solid fa-video" style="color: #B197FC;"></i> <?= htmlspecialchars($r['video']) ?></strong></td>
                            <td><?= htmlspecialchars($r['pregunta']) ?></td>
                            <td><span class="badge bg-primary">Cuestionario</span></td>
                            <td>
                              <span class="badge bg-secondary"><?= strtoupper($r['respuesta']) ?></span>
                              <br><small class="text-muted">Correcta: <?= strtoupper($r['respuesta_correcta'] ?? '') ?></small>
                            </td>
                            <td style="text-align: center;">
                              <span class="<?= $es_correcto ? 'correct' : 'incorrect' ?>">
                                <?= $es_correcto ? '<i class="fa-solid fa-circle-check" style="color: #02fd38ff;"></i>' : '<i class="fa-solid fa-circle-xmark" style="color: #ff0000;"></i>' ?>
                              </span>
                            </td>
                          </tr>
                        <?php else: ?>
                          <tr class="file-response-row">
                            <td><strong><i class="fa-solid fa-video" style="color: #B197FC;"></i> <?= htmlspecialchars($r['video']) ?></strong></td>
                            <td>
                              <?= htmlspecialchars($r['pregunta']) ?>
                              <?php if ($r['comentario_calificacion']): ?>
                                <div class="comentario-box">
                                  <strong><i class="fa-solid fa-comment" style="color: #B197FC;"></i> Comentario:</strong> <?= htmlspecialchars($r['comentario_calificacion']) ?>
                                </div>
                              <?php endif; ?>
                            </td>
                            <td><span class="badge bg-warning text-dark"><i class="fa-solid fa-paperclip" style="color: #B197FC;"></i> Archivo</span></td>
                            <td>
                              <a href="<?= htmlspecialchars($r['archivo']) ?>" target="_blank" class="btn-ver-archivo">
                                <i class="fa-solid fa-box-archive" style="color: #B197FC;"></i> Ver archivo
                              </a>
                              <?php if ($r['calificacion'] !== null): ?>
                                <br><small class="text-muted mt-1 d-block">
                                  Calificación: <strong><?= $r['calificacion'] ?>/10</strong>
                                </small>
                              <?php endif; ?>
                            </td>
                            <td style="text-align: center;">
                              <?php if ($r['calificacion'] === null): ?>
                                <span class="pending"><i class="fa-solid fa-hourglass-half" style="color: #B197FC;"></i> Pendiente</span>
                                <br>
                                <button class="btn btn-calificar mt-2" onclick="abrirModalCalificacion(<?= $r['id_respuesta_archivo'] ?>, '<?= htmlspecialchars($r['pregunta'], ENT_QUOTES) ?>')">
                                  Calificar
                                </button>
                              <?php else: ?>
                                <?php 
                                $aprobado = $r['calificacion'] >= 7;
                                $clase = $aprobado ? 'calificacion-aprobado' : 'calificacion-reprobado';
                                $icono = $aprobado ? '<i class="fa-solid fa-circle-check" style="color: #02fd38ff;"></i>' : '<i class="fa-solid fa-circle-xmark" style="color: #ff0000;"></i>';
                                ?>
                                <span class="calificacion-display <?= $clase ?>">
                                  <?= $icono ?> <?= $r['calificacion'] ?>/10
                                </span>
                                <br>
                                <button class="btn btn-calificar mt-2" onclick="abrirModalCalificacion(<?= $r['id_respuesta_archivo'] ?>, '<?= htmlspecialchars($r['pregunta'], ENT_QUOTES) ?>', <?= $r['calificacion'] ?>, '<?= htmlspecialchars($r['comentario_calificacion'] ?? '', ENT_QUOTES) ?>')">
                                  Recalificar
                                </button>
                              <?php endif; ?>
                            </td>
                          </tr>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
      <!-- ═══════════════════════════════════════════════════ -->
      <!-- Respuestas del CUESTIONARIO DEL MÓDULO             -->
      <!-- ═══════════════════════════════════════════════════ -->
      <?php if (!empty($respuestas_cuestionario_modulo)): ?>
        <div style="margin: 40px 0 16px;">
          <h4 style="color:#27ae60;font-weight:700;">
            <i class="fa-solid fa-layer-group"></i> Cuestionario del Módulo
          </h4>
          <p style="color:#999;font-size:0.9rem;">Respuestas del cuestionario general por módulo (separadas por intento)</p>
        </div>

        <?php foreach ($respuestas_cuestionario_modulo as $modNombre => $intentos): ?>
          <div class="module-section">
            <div class="module-header" style="background:linear-gradient(135deg,#27ae60,#2ecc71);">
              <h4><i class="fa-solid fa-layer-group"></i> <?= htmlspecialchars($modNombre) ?></h4>
              <div class="stats-badge"><?= count($intentos) ?> intento(s) registrado(s)</div>
            </div>

            <?php foreach ($intentos as $numIntento => $pregs): ?>
              <?php
                $correctas_int  = array_sum(array_column($pregs, 'correcta'));
                $total_int      = count($pregs);
                $porcentaje_int = $total_int > 0 ? round(($correctas_int / $total_int) * 100) : 0;
                $aprobado_int   = $porcentaje_int >= 70;
              ?>
              <div class="card p-0 mb-3">
                <div style="background:<?= $aprobado_int ? '#d4edda' : '#ffeaea' ?>;padding:12px 20px;border-radius:12px 12px 0 0;display:flex;justify-content:space-between;align-items:center;">
                  <strong style="color:<?= $aprobado_int ? '#155724' : '#c0392b' ?>;">
                    Intento <?= $numIntento ?>
                  </strong>
                  <span style="font-weight:700;color:<?= $aprobado_int ? '#155724' : '#c0392b' ?>;">
                    <?= $correctas_int ?>/<?= $total_int ?> correctas — <?= $porcentaje_int ?>%
                    <?= $aprobado_int ? '✓ APROBADO' : '✗ NO APROBADO' ?>
                  </span>
                </div>
                <div class="table-responsive">
                  <table class="table table-hover mb-0">
                    <thead>
                      <tr>
                        <th style="width:50%;">Pregunta</th>
                        <th style="width:15%;">Respuesta</th>
                        <th style="width:15%;">Correcta</th>
                        <th style="width:20%;text-align:center;">Estado</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($pregs as $rp): ?>
                        <?php $correcto = (bool)$rp['correcta']; ?>
                        <tr>
                          <td><?= htmlspecialchars($rp['pregunta']) ?></td>
                          <td><span class="badge bg-secondary"><?= strtoupper($rp['respuesta'] ?? '-') ?></span></td>
                          <td><span class="badge bg-success"><?= strtoupper($rp['respuesta_correcta'] ?? '-') ?></span></td>
                          <td style="text-align:center;">
                            <span class="<?= $correcto ? 'correct' : 'incorrect' ?>">
                              <?= $correcto
                                ? '<i class="fa-solid fa-circle-check" style="color:#02fd38ff;"></i>'
                                : '<i class="fa-solid fa-circle-xmark" style="color:#ff0000;"></i>' ?>
                            </span>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <!-- ═══════════════════════════════════════════════════ -->
      <!-- RESUMEN GENERAL POR MÓDULO                         -->
      <!-- ═══════════════════════════════════════════════════ -->
      <?php
        // Calcular resumen por módulo (videos)
        $resumen_modulos = [];
        foreach ($respuestas_por_modulo as $modNom => $respuestas) {
          $r_total = 0; $r_correctas = 0; $r_archivos = 0; $r_pendientes = 0;
          foreach ($respuestas as $r) {
            if ($r['tipo_respuesta'] === 'cuestionario') {
              $r_total++;
              if (strtoupper($r['respuesta'] ?? '') === strtoupper($r['respuesta_correcta'] ?? '')) $r_correctas++;
            } else {
              $r_archivos++;
              if ($r['calificacion'] === null) $r_pendientes++;
              elseif ($r['calificacion'] >= 7) $r_correctas++;
            }
          }
          $evaluables = $r_total + $r_archivos - $r_pendientes;
          $resumen_modulos[$modNom] = [
            'tipo'        => 'video',
            'total'       => $r_total + $r_archivos,
            'correctas'   => $r_correctas,
            'pendientes'  => $r_pendientes,
            'evaluables'  => $evaluables,
            'porcentaje'  => $evaluables > 0 ? round(($r_correctas / $evaluables) * 100) : 0,
            'intentos'    => null,
          ];
        }

        // Agregar resumen del cuestionario del módulo
        foreach ($respuestas_cuestionario_modulo as $modNom => $intentos) {
          // Usar el último intento para el resultado final
          $ultimo = max(array_keys($intentos));
          $pregs  = $intentos[$ultimo];
          $correctas_m = array_sum(array_column($pregs, 'correcta'));
          $total_m     = count($pregs);
          $key = $modNom . ' (Módulo)';
          $resumen_modulos[$key] = [
            'tipo'       => 'modulo',
            'total'      => $total_m,
            'correctas'  => $correctas_m,
            'pendientes' => 0,
            'evaluables' => $total_m,
            'porcentaje' => $total_m > 0 ? round(($correctas_m / $total_m) * 100) : 0,
            'intentos'   => $ultimo, // usar MAX(intento), no count
          ];
        }

        // Totales generales
        $total_general     = array_sum(array_column($resumen_modulos, 'total'));
        $correctas_general = array_sum(array_column($resumen_modulos, 'correctas'));
        $pendientes_general= array_sum(array_column($resumen_modulos, 'pendientes'));
        $evaluables_general= array_sum(array_column($resumen_modulos, 'evaluables'));
        $porcentaje_general= $evaluables_general > 0 ? round(($correctas_general / $evaluables_general) * 100) : 0;
        $aprobado_general  = $porcentaje_general >= 70;
      ?>

      <div class="card p-4 mt-4" style="border:2px solid #f0e4f3;">
        <h5 style="color:#9b7cb8;font-weight:700;margin-bottom:20px;">
          <i class="fa-solid fa-chart-line" style="color:#B197FC;"></i> Resumen General por Módulo
        </h5>

        <!-- Tarjetas de totales -->
        <div class="row text-center mb-4">
          <div class="col-6 col-md-3 mb-3">
            <div style="background:#f9f4ff;border-radius:14px;padding:18px 10px;">
              <div style="font-size:2rem;font-weight:800;color:#9b7cb8;"><?= $total_general ?></div>
              <div style="font-size:0.82rem;color:#888;font-weight:600;">Total respuestas</div>
            </div>
          </div>
          <div class="col-6 col-md-3 mb-3">
            <div style="background:#eafaf1;border-radius:14px;padding:18px 10px;">
              <div style="font-size:2rem;font-weight:800;color:#27ae60;"><?= $correctas_general ?></div>
              <div style="font-size:0.82rem;color:#888;font-weight:600;">Correctas</div>
            </div>
          </div>
          <div class="col-6 col-md-3 mb-3">
            <div style="background:#fff9e6;border-radius:14px;padding:18px 10px;">
              <div style="font-size:2rem;font-weight:800;color:#f39c12;"><?= $pendientes_general ?></div>
              <div style="font-size:0.82rem;color:#888;font-weight:600;">Pendientes</div>
            </div>
          </div>
          <div class="col-6 col-md-3 mb-3">
            <div style="background:<?= $aprobado_general ? '#eafaf1' : '#ffeaea' ?>;border-radius:14px;padding:18px 10px;">
              <div style="font-size:2rem;font-weight:800;color:<?= $aprobado_general ? '#27ae60' : '#e74c3c' ?>;"><?= $porcentaje_general ?>%</div>
              <div style="font-size:0.82rem;color:#888;font-weight:600;">Promedio general</div>
            </div>
          </div>
        </div>

        <!-- Tabla por módulo -->
        <div class="table-responsive">
          <table class="table mb-0" style="font-size:0.9rem;">
            <thead style="background:#f9f4ff;">
              <tr>
                <th style="color:#9b7cb8;padding:12px 16px;">Módulo</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Tipo</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Preguntas</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Correctas</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Pendientes</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Intentos</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Resultado</th>
                <th style="color:#9b7cb8;padding:12px 16px;text-align:center;">Estado</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($resumen_modulos as $nombre => $dat): ?>
                <?php $aprobado = $dat['porcentaje'] >= 70; ?>
                <tr style="border-bottom:1px solid #f0e4f3;">
                  <td style="padding:12px 16px;font-weight:600;color:#444;">
                    <?php if ($dat['tipo'] === 'modulo'): ?>
                      <i class="fa-solid fa-layer-group" style="color:#27ae60;margin-right:6px;"></i>
                    <?php else: ?>
                      <i class="fa-solid fa-video" style="color:#B197FC;margin-right:6px;"></i>
                    <?php endif; ?>
                    <?= htmlspecialchars($nombre) ?>
                  </td>
                  <td style="padding:12px 16px;text-align:center;">
                    <?php if ($dat['tipo'] === 'modulo'): ?>
                      <span style="background:#eafaf1;color:#27ae60;padding:3px 10px;border-radius:20px;font-size:0.78rem;font-weight:600;">Cuestionario módulo</span>
                    <?php else: ?>
                      <span style="background:#f0e4f3;color:#9b7cb8;padding:3px 10px;border-radius:20px;font-size:0.78rem;font-weight:600;">Videos</span>
                    <?php endif; ?>
                  </td>
                  <td style="padding:12px 16px;text-align:center;"><?= $dat['total'] ?></td>
                  <td style="padding:12px 16px;text-align:center;color:#27ae60;font-weight:700;"><?= $dat['correctas'] ?></td>
                  <td style="padding:12px 16px;text-align:center;color:<?= $dat['pendientes'] > 0 ? '#f39c12' : '#ccc' ?>;font-weight:700;"><?= $dat['pendientes'] ?></td>
                  <td style="padding:12px 16px;text-align:center;">
                    <?php if ($dat['intentos'] !== null): ?>
                      <span style="background:#f9f4ff;color:#9b7cb8;padding:3px 10px;border-radius:20px;font-size:0.82rem;font-weight:600;"><?= $dat['intentos'] ?>/3</span>
                    <?php else: ?>
                      <span style="color:#ccc;">—</span>
                    <?php endif; ?>
                  </td>
                  <td style="padding:12px 16px;text-align:center;">
                    <!-- Barra de progreso -->
                    <div style="background:#f0e4f3;border-radius:20px;height:10px;min-width:80px;position:relative;">
                      <div style="background:<?= $aprobado ? '#27ae60' : ($dat['porcentaje'] > 0 ? '#e74c3c' : '#ddd') ?>;width:<?= $dat['porcentaje'] ?>%;height:10px;border-radius:20px;transition:width 0.5s;"></div>
                    </div>
                    <small style="color:<?= $aprobado ? '#27ae60' : '#e74c3c' ?>;font-weight:700;"><?= $dat['porcentaje'] ?>%</small>
                  </td>
                  <td style="padding:12px 16px;text-align:center;">
                    <?php if ($dat['pendientes'] > 0): ?>
                      <span style="background:#fff3cd;color:#856404;padding:4px 12px;border-radius:20px;font-size:0.8rem;font-weight:600;">⏳ Pendiente</span>
                    <?php elseif ($dat['evaluables'] === 0): ?>
                      <span style="background:#f0f0f0;color:#999;padding:4px 12px;border-radius:20px;font-size:0.8rem;">Sin datos</span>
                    <?php elseif ($aprobado): ?>
                      <span style="background:#d4edda;color:#155724;padding:4px 12px;border-radius:20px;font-size:0.8rem;font-weight:600;">✓ Aprobado</span>
                    <?php else: ?>
                      <span style="background:#ffeaea;color:#c0392b;padding:4px 12px;border-radius:20px;font-size:0.8rem;font-weight:600;">✗ No aprobado</span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
            <!-- Fila de totales -->
            <tfoot>
              <tr style="background:#f9f4ff;font-weight:700;">
                <td colspan="2" style="padding:14px 16px;color:#9b7cb8;">TOTAL GENERAL</td>
                <td style="padding:14px 16px;text-align:center;color:#9b7cb8;"><?= $total_general ?></td>
                <td style="padding:14px 16px;text-align:center;color:#27ae60;"><?= $correctas_general ?></td>
                <td style="padding:14px 16px;text-align:center;color:#f39c12;"><?= $pendientes_general ?></td>
                <td style="padding:14px 16px;"></td>
                <td style="padding:14px 16px;text-align:center;">
                  <div style="background:#f0e4f3;border-radius:20px;height:10px;min-width:80px;position:relative;">
                    <div style="background:<?= $aprobado_general ? '#27ae60' : '#e74c3c' ?>;width:<?= $porcentaje_general ?>%;height:10px;border-radius:20px;"></div>
                  </div>
                  <small style="color:<?= $aprobado_general ? '#27ae60' : '#e74c3c' ?>;font-weight:700;"><?= $porcentaje_general ?>%</small>
                </td>
                <td style="padding:14px 16px;text-align:center;">
                  <span style="background:<?= $aprobado_general ? '#d4edda' : '#ffeaea' ?>;color:<?= $aprobado_general ? '#155724' : '#c0392b' ?>;padding:4px 14px;border-radius:20px;font-size:0.85rem;font-weight:700;">
                    <?= $aprobado_general ? '✓ APROBADO' : '✗ NO APROBADO' ?>
                  </span>
                </td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
    <?php else: ?>
      <div class="empty-state">
        <div class="icon"><i class="fa-solid fa-clipboard-list" style="color: #B197FC;"></i></div>
        <h4>No hay respuestas registradas</h4>
        <p class="text-muted">Este usuario aún no ha respondido ningún cuestionario</p>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<!-- Modal para calificar -->
<div class="modal fade" id="modalCalificar" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><i class="fa-solid fa-clipboard-list" style="color: #B197FC;"></i> Calificar Respuesta</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <form method="post">
        <div class="modal-body">
          <input type="hidden" name="calificar" value="1">
          <input type="hidden" name="id_respuesta_archivo" id="id_respuesta_archivo">
          
          <div class="mb-3">
            <label class="form-label fw-bold">Pregunta:</label>
            <p id="pregunta_texto" class="text-muted"></p>
          </div>
          
          <div class="mb-3">
            <label for="calificacion" class="form-label fw-bold">Calificación (0-10)</label>

            <!-- SELECT CORREGIDO -->
            <select class="form-select" id="calificacion" name="calificacion" required>
              <?php for ($i = 0; $i <= 10; $i += 0.5): ?>
                <option value="<?= $i ?>"><?= $i ?></option>
              <?php endfor; ?>
            </select>
            <!-- FIN CAMBIO -->
          </div>
          
          <div class="mb-3">
            <label for="comentario" class="form-label fw-bold">Comentario (opcional)</label>
            <textarea class="form-control" id="comentario" name="comentario" 
                      rows="3" placeholder="Agregar retroalimentación..."></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancelar</button>
          <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk" style="color: #B197FC;"></i> Guardar Calificación</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Habilitar selector de usuario cuando se selecciona área
document.getElementById('areaSelect').addEventListener('change', function() {
  const usuarioSelect = document.getElementById('usuarioSelect');
  if (this.value) {
    window.location.href = `?id_area=${this.value}`;
  } else {
    usuarioSelect.disabled = true;
    usuarioSelect.innerHTML = '<option value="">-- Seleccionar usuario --</option>';
  }
});

// Función para abrir modal de calificación
function abrirModalCalificacion(idRespuesta, pregunta, calificacionActual = null, comentarioActual = '') {
  document.getElementById('id_respuesta_archivo').value = idRespuesta;
  document.getElementById('pregunta_texto').textContent = pregunta;

  const select = document.getElementById('calificacion');
  if (calificacionActual !== null) {
    select.value = calificacionActual;
  } else {
    select.value = "";
  }

  document.getElementById('comentario').value = comentarioActual || '';
  
  const modal = new bootstrap.Modal(document.getElementById('modalCalificar'));
  modal.show();
}

// Crear gráficas para cada módulo
<?php if (!empty($datos_graficas)): ?>
  <?php 
  $chart_index = 0;
  foreach ($datos_graficas as $modulo => $datos): 
    $chart_index++;
    $total_datos = $datos['correctas'] + $datos['incorrectas'] + $datos['pendientes'];
  ?>
  (function() {
    const ctx = document.getElementById('chart<?= $chart_index ?>');
    if (ctx) {
      <?php if ($total_datos > 0): ?>
      new Chart(ctx, {
        type: 'pie',
        data: {
          labels: ['Correctas', 'Incorrectas', 'Pendientes'],
          datasets: [{
            data: [
              <?= $datos['correctas'] ?>,
              <?= $datos['incorrectas'] ?>,
              <?= $datos['pendientes'] ?>
            ],
            backgroundColor: [
              'rgba(40, 167, 69, 0.8)',
              'rgba(220, 53, 69, 0.8)',
              'rgba(255, 193, 7, 0.8)'
            ],
            borderColor: '#fff',
            borderWidth: 2
          }]
        },
        options: {
          responsive: true,
          maintainAspectRatio: true,
          plugins: {
            legend: { 
              position: 'bottom',
              labels: {
                padding: 15,
                font: { size: 12 },
                filter: function(item, chart) {
                  const data = chart.datasets[0].data;
                  const index = chart.labels.indexOf(item.text);
                  return data[index] > 0;
                }
              }
            },
            title: {
              display: true,
              text: 'Resultados del módulo',
              font: { size: 14 }
            },
            tooltip: {
              callbacks: {
                label: function(context) {
                  const label = context.label || '';
                  const value = context.parsed || 0;
                  const total = context.dataset.data.reduce((a, b) => a + b, 0);
                  const percentage = total > 0 ? Math.round((value / total) * 100) : 0;
                  return `${label}: ${value} (${percentage}%)`;
                }
              }
            }
          }
        }
      });
      <?php else: ?>
      const container = ctx.parentElement;
      container.innerHTML = '<div style="text-align: center; padding: 50px; color: #9b7cb8;"><p>No hay datos para mostrar</p></div>';
      <?php endif; ?>
    }
  })();
  <?php endforeach; ?>
<?php endif; ?>
</script>
</body>
</html>