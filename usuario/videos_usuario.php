<?php
session_start();
require_once("../conexion.php");

if(!isset($_SESSION['id_usuario'])){ 
    header("Location: ../index.php"); 
    exit; 
}

$id_usuario = $_SESSION['id_usuario'];
$nombre = $_SESSION['nombre'] ?? "Usuario";

// ── Leer el módulo (carpeta) desde GET; si no viene, usar la carpeta del área del usuario ──
$id_carpeta_usuario = isset($_GET['id_carpeta']) 
    ? (int)$_GET['id_carpeta'] 
    : ($_SESSION['id_carpeta'] ?? 0);

// ── Obtener tipo de carpeta (normal / libre / global) ──
$tipo_carpeta = 'normal';
if ($id_carpeta_usuario) {
    $stmtTipo = $pdo->prepare("SELECT tipo FROM carpetas WHERE id_carpeta = ?");
    $stmtTipo->execute([$id_carpeta_usuario]);
    $rowTipo = $stmtTipo->fetch(PDO::FETCH_ASSOC);
    $tipo_carpeta = $rowTipo['tipo'] ?? 'normal';
}

// ── Obtener videos según el tipo de carpeta ──
// - normal: videos del módulo y sus subcarpetas
// - libre:  igual que normal, pero el usuario puede rever libremente (sin bloqueo secuencial)
// - global: videos de TODAS las carpetas marcadas como 'global'
if ($tipo_carpeta === 'global') {
    $stmt = $pdo->prepare("
        SELECT v.*, c.nombre AS carpeta_nombre
        FROM videos v
        JOIN carpetas c ON v.id_carpeta = c.id_carpeta
        WHERE c.tipo = 'global'
        ORDER BY c.id_carpeta ASC, v.id_video ASC
    ");
    $stmt->execute();
} else {
    $stmt = $pdo->prepare("
        SELECT v.*, c.nombre AS carpeta_nombre 
        FROM videos v 
        JOIN carpetas c ON v.id_carpeta = c.id_carpeta 
        WHERE v.id_carpeta = ? 
           OR c.id_padre = ?
        ORDER BY v.id_video ASC
    ");
    $stmt->execute([$id_carpeta_usuario, $id_carpeta_usuario]);
}
$videos = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Determinar el video actual a mostrar ──
// Para carpetas 'libre' o 'global': mostrar el primero (el usuario puede navegar libremente)
// Para carpetas 'normal': mostrar el primer video no completado
$video_actual = null;

// Registrar videos vistos (tabla videos_vistos)
// Un video sin cuestionario se completa cuando el usuario hace clic en "Marcar como visto"
// Un video con cuestionario se completa cuando responde todas las preguntas

foreach($videos as $v) {
    // Contar preguntas totales del video
    $stmt2 = $pdo->prepare("SELECT 
                            SUM(CASE WHEN tipo_pregunta = 'incisos' THEN 1 ELSE 0 END) as total_incisos,
                            SUM(CASE WHEN tipo_pregunta = 'archivo' THEN 1 ELSE 0 END) as total_archivos,
                            COUNT(*) as total_preguntas
                            FROM cuestionarios WHERE id_video=?");
    $stmt2->execute([$v['id_video']]);
    $totales = $stmt2->fetch(PDO::FETCH_ASSOC);
    
    $total_incisos   = (int)($totales['total_incisos'] ?? 0);
    $total_archivos  = (int)($totales['total_archivos'] ?? 0);
    $total_preguntas = (int)($totales['total_preguntas'] ?? 0);

    if ($total_preguntas == 0) {
        // Sin cuestionario: completado solo si está en tabla videos_vistos
        $stmtVisto = $pdo->prepare("SELECT COUNT(*) FROM videos_vistos WHERE id_usuario = ? AND id_video = ?");
        $stmtVisto->execute([$id_usuario, $v['id_video']]);
        $visto = (int)$stmtVisto->fetchColumn() > 0;

        if (!$visto && $tipo_carpeta === 'normal') {
            // En carpeta normal: este video bloquea el avance hasta marcarlo como visto
            $video_actual = $v;
            $video_actual['total_preguntas']      = 0;
            $video_actual['respondidas_incisos']  = 0;
            $video_actual['respondidas_archivos'] = 0;
            $video_actual['total_incisos']        = 0;
            $video_actual['total_archivos']       = 0;
            $video_actual['sin_cuestionario']     = true;
            break;
        }
        // En carpeta libre/global: igual se muestra pero sin bloquear
        if ($tipo_carpeta !== 'normal' && !$video_actual) {
            $video_actual = $v;
            $video_actual['total_preguntas']      = 0;
            $video_actual['sin_cuestionario']     = true;
        }
        continue;
    }

    // Con cuestionario: verificar si ya respondió todo
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT ru.id_cuestionario) as cnt 
                           FROM respuestas_usuario ru 
                           JOIN cuestionarios q ON ru.id_cuestionario=q.id_cuestionario 
                           WHERE ru.id_usuario=? AND q.id_video=? AND q.tipo_pregunta='incisos'");
    $stmt->execute([$id_usuario, $v['id_video']]);
    $respondidas_incisos = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];
    
    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT ra.id_cuestionario) as cnt 
                           FROM respuestas_archivo ra 
                           JOIN cuestionarios q ON ra.id_cuestionario=q.id_cuestionario 
                           WHERE ra.id_usuario=? AND q.id_video=? AND q.tipo_pregunta='archivo'");
    $stmt->execute([$id_usuario, $v['id_video']]);
    $respondidas_archivos = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];
    
    $completo_incisos  = ($total_incisos  > 0) ? ($respondidas_incisos  >= $total_incisos)  : true;
    $completo_archivos = ($total_archivos > 0) ? ($respondidas_archivos >= $total_archivos) : true;
    $completo = $completo_incisos && $completo_archivos;
    
    if (!$completo) {
        $video_actual = $v;
        $video_actual['total_preguntas']      = $total_preguntas;
        $video_actual['respondidas_incisos']  = $respondidas_incisos;
        $video_actual['respondidas_archivos'] = $respondidas_archivos;
        $video_actual['total_incisos']        = $total_incisos;
        $video_actual['total_archivos']       = $total_archivos;
        $video_actual['sin_cuestionario']     = false;
        break;
    }
}

// ── Manejar acción "marcar como visto" (AJAX o POST) ──
if (isset($_POST['marcar_visto']) && isset($_POST['id_video'])) {
    $idV = (int)$_POST['id_video'];
    $stmtMV = $pdo->prepare("INSERT IGNORE INTO videos_vistos (id_usuario, id_video, fecha_visto) VALUES (?, ?, NOW())");
    $stmtMV->execute([$id_usuario, $idV]);
    header("Location: videos_usuario.php?id_carpeta=$id_carpeta_usuario");
    exit;
}

// Obtener TODAS las preguntas del video actual
$preguntas = [];
if ($video_actual) {
    $stmtQ = $pdo->prepare("SELECT * FROM cuestionarios WHERE id_video=? ORDER BY id_cuestionario ASC");
    $stmtQ->execute([$video_actual['id_video']]);
    $preguntas = $stmtQ->fetchAll(PDO::FETCH_ASSOC);
}

// Obtener presentaciones del módulo separadas por momento (antes / después del video)
// Estructura real: tabla 'presentaciones' (cabecera) + tabla 'presentacion_archivos' (archivos)
$diapositivas_antes   = [];
$diapositivas_despues = [];
if ($video_actual) {
    $stmtD = $pdo->prepare("SELECT * FROM presentaciones WHERE id_carpeta = ? ORDER BY orden ASC");
    $stmtD->execute([$id_carpeta_usuario]);
    $todas_presentaciones = $stmtD->fetchAll(PDO::FETCH_ASSOC);

    foreach ($todas_presentaciones as &$pres) {
        // Cargar los archivos de cada presentación
        $stmtA = $pdo->prepare("SELECT * FROM presentacion_archivos WHERE id_presentacion = ? ORDER BY orden ASC");
        $stmtA->execute([$pres['id_presentacion']]);
        $pres['archivos'] = $stmtA->fetchAll(PDO::FETCH_ASSOC);

        $momento = $pres['momento'] ?? 'antes';
        if ($momento === 'antes') {
            $diapositivas_antes[] = $pres;
        } else {
            $diapositivas_despues[] = $pres; // 'despues' y 'al_terminar'
        }
    }
    unset($pres);
}
$diapositivas = array_merge($diapositivas_antes, $diapositivas_despues); // compatibilidad
?>
<!DOCTYPE html>
<html lang="es">
<head>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Videos de Capacitación</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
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
  background: rgba(255, 255, 255, 0.2);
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
  background: rgba(255, 255, 255, 0.3);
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

.container {
  max-width: 1000px;
  padding: 20px 15px;
}

.card {
  border: none;
  border-radius: 20px;
  box-shadow: 0 5px 20px rgba(155, 124, 184, 0.2);
  background: white;
  margin-bottom: 30px;
}

video {
  border-radius: 15px;
  background: #000;
  width: 100%;
}

.video-header {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  color: white;
  padding: 20px;
  border-radius: 20px 20px 0 0;
}

.video-header h3 {
  margin: 0;
  font-weight: 600;
}

.video-header small {
  opacity: 0.9;
}

.btn-cuestionario {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  border: none;
  color: white;
  font-weight: 600;
  border-radius: 25px;
  padding: 15px 40px;
  font-size: 1.1rem;
  transition: 0.3s;
  display: none;
}

.btn-cuestionario:hover {
  background: linear-gradient(135deg, #9b7cb8, #f5a3c7);
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(155, 124, 184, 0.4);
}

.cuestionario-container {
  display: none;
  padding: 30px;
  background: #fff;
}

.cuestionario-header {
  text-align: center;
  margin-bottom: 30px;
  padding: 20px;
  background: linear-gradient(135deg, rgba(245, 163, 199, 0.2), rgba(155, 124, 184, 0.2));
  border-radius: 15px;
}

.cuestionario-header h4 {
  color: #9b7cb8;
  font-weight: 700;
  margin-bottom: 10px;
}

.cuestionario-header p {
  color: #666;
  margin: 0;
}

.pregunta-card {
  background: linear-gradient(135deg, rgba(245, 163, 199, 0.1), rgba(155, 124, 184, 0.1));
  border-radius: 15px;
  padding: 25px;
  margin-bottom: 25px;
  border-left: 5px solid #9b7cb8;
}

.pregunta-card h5 {
  color: #9b7cb8;
  font-weight: 600;
  margin-bottom: 20px;
  font-size: 1.1rem;
}

.form-check {
  padding: 12px;
  border-radius: 10px;
  transition: 0.3s;
  margin-bottom: 10px;
  background: white;
}

.form-check:hover {
  background: rgba(155, 124, 184, 0.1);
  transform: translateX(5px);
}

.form-check-input {
  cursor: pointer;
  width: 20px;
  height: 20px;
}

.form-check-label {
  cursor: pointer;
  margin-left: 10px;
  font-size: 1rem;
}

.form-check-input:checked {
  background-color: #9b7cb8;
  border-color: #9b7cb8;
}

.btn-enviar {
  background: linear-gradient(135deg, #28a745, #20c997);
  border: none;
  color: white;
  font-weight: 600;
  border-radius: 25px;
  padding: 15px 50px;
  font-size: 1.1rem;
  transition: 0.3s;
}

.btn-enviar:hover {
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(40, 167, 69, 0.4);
}

.btn-primary-custom {
  background: linear-gradient(135deg, #f5a3c7, #9b7cb8);
  border: none;
  color: white;
  font-weight: 600;
  border-radius: 25px;
  padding: 12px 40px;
  font-size: 1.1rem;
  transition: 0.3s;
  text-decoration: none;
  display: inline-block;
}

.btn-primary-custom:hover {
  transform: translateY(-2px);
  box-shadow: 0 5px 15px rgba(155, 124, 184, 0.4);
  color: white;
}

.completado-card {
  text-align: center;
  padding: 60px 20px;
}

.completado-card .icon {
  font-size: 100px;
  margin-bottom: 20px;
}

.completado-card h3 {
  color: #9b7cb8;
  font-weight: 700;
  margin-bottom: 15px;
}

.video-info {
  background: rgba(155, 124, 184, 0.1);
  border-radius: 15px;
  padding: 15px;
  margin-top: 20px;
  text-align: center;
}

.video-info p {
  margin: 5px 0;
  color: #9b7cb8;
  font-weight: 500;
}

.file-upload-container {
  background: white;
  padding: 20px;
  border-radius: 10px;
  margin-top: 15px;
}

.file-upload-container .form-control {
  cursor: pointer;
  transition: 0.3s;
}

.file-upload-container .form-control:hover {
  border-color: #f5a3c7;
  background: rgba(155, 124, 184, 0.05);
}

.file-upload-container .form-control:focus {
  border-color: #9b7cb8;
  box-shadow: 0 0 0 0.2rem rgba(155, 124, 184, 0.25);
}

.file-name-preview {
  margin-top: 10px;
  padding: 10px;
  background: rgba(155, 124, 184, 0.1);
  border-radius: 8px;
  border-left: 4px solid #9b7cb8;
  display: none;
}

.file-name-preview i {
  margin-right: 8px;
  color: #9b7cb8;
}

.file-name-preview.duplicate {
  background: rgba(255, 107, 107, 0.1);
  border-left-color: #ff6b6b;
}

.file-name-preview.duplicate i {
  color: #ff6b6b;
}

.swal2-popup {
  border-radius: 20px !important;
  font-family: 'Poppins', sans-serif !important;
  padding: 30px !important;
  background: #ffffff !important;
  box-shadow: 0 10px 40px rgba(0, 0, 0, 0.2) !important;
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

.swal2-cancel {
  background: white !important;
  border: 2px solid #9b7cb8 !important;
  border-radius: 25px !important;
  padding: 12px 35px !important;
  color: #9b7cb8 !important;
  font-weight: 600 !important;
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
  
  .btn-volver, .user-toggle {
    padding: 6px 15px;
    font-size: 0.9rem;
  }
  
  .pregunta-card h5 {
    font-size: 1rem;
  }
  
  .pregunta-card {
    padding: 15px;
  }
}
/* ========== RESPONSIVO ========== */

/* Tablets y dispositivos medianos */
@media (max-width: 992px) {
  .top-header h2 {
    font-size: 1.3rem;
  }
  
  .btn-volver,
  .user-toggle {
    padding: 6px 15px;
    font-size: 0.9rem;
  }
  
  .header-right {
    gap: 12px;
  }
  
  video,
  iframe {
    height: 400px !important;
  }
  
  .pregunta-card {
    padding: 20px;
  }
  
  .pregunta-card h5 {
    font-size: 1.05rem;
  }
  
  .form-check-label {
    font-size: 0.95rem;
  }
  
  .btn-cuestionario,
  .btn-enviar,
  .btn-primary-custom {
    padding: 12px 35px;
    font-size: 1rem;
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
    gap: 10px;
  }
  
  .top-header h2 {
    font-size: 1.1rem;
    position: static;
    transform: none;
    text-align: center;
    width: 100%;
  }
  
  .top-header h2 i {
    font-size: 1rem;
  }
  
  .header-right {
    justify-content: center;
    width: 100%;
    margin-left: 0;
    gap: 10px;
  }
  
  .btn-volver,
  .user-toggle {
    padding: 6px 12px;
    font-size: 0.8rem;
  }
  
  .user-dropdown {
    right: auto;
    left: 50%;
    transform: translateX(-50%);
    min-width: 180px;
  }
  
  .user-dropdown-item {
    padding: 10px 15px;
    font-size: 0.85rem;
  }
  
  .container {
    padding: 15px 10px;
  }
  
  /* Card */
  .card {
    border-radius: 15px;
    margin-bottom: 20px;
  }
  
  /* Video header */
  .video-header {
    padding: 15px;
    border-radius: 15px 15px 0 0;
  }
  
  .video-header h3 {
    font-size: 1.1rem;
  }
  
  .video-header small {
    font-size: 0.85rem;
  }
  
  /* Video player */
  video,
  iframe {
    height: 300px !important;
    border-radius: 12px;
  }
  
  /* Video info */
  .video-info {
    padding: 12px;
    margin-top: 15px;
  }
  
  .video-info p {
    font-size: 0.85rem;
    margin: 3px 0;
  }
  
  /* Cuestionario container */
  .cuestionario-container {
    padding: 20px 15px;
  }
  
  .cuestionario-header {
    padding: 15px;
    margin-bottom: 20px;
  }
  
  .cuestionario-header h4 {
    font-size: 1.2rem;
    margin-bottom: 8px;
  }
  
  .cuestionario-header p {
    font-size: 0.9rem;
  }
  
  /* Pregunta card */
  .pregunta-card {
    padding: 18px 12px;
    margin-bottom: 20px;
    border-radius: 12px;
  }
  
  .pregunta-card h5 {
    font-size: 1rem;
    margin-bottom: 15px;
  }
  
  .pregunta-card h5 span {
    padding: 4px 10px;
    font-size: 0.9rem;
    margin-right: 8px;
  }
  
  /* Form checks */
  .form-check {
    padding: 10px;
    margin-bottom: 8px;
  }
  
  .form-check-input {
    width: 18px;
    height: 18px;
  }
  
  .form-check-label {
    font-size: 0.9rem;
    margin-left: 8px;
  }
  
  .form-check-label strong {
    font-size: 0.95rem;
  }
  
  /* File upload */
  .file-upload-container {
    padding: 15px;
  }
  
  .file-upload-container .form-label {
    font-size: 0.9rem;
  }
  
  .file-upload-container .form-control {
    padding: 8px;
    font-size: 0.85rem;
  }
  
  .file-upload-container small {
    font-size: 0.75rem;
  }
  
  .file-name-preview {
    padding: 8px;
    font-size: 0.85rem;
  }
  
  /* Alert */
  .alert {
    padding: 12px;
    font-size: 0.85rem;
    margin-bottom: 15px;
  }
  
  /* Botones */
  .btn-cuestionario,
  .btn-enviar,
  .btn-primary-custom {
    padding: 10px 30px;
    font-size: 0.95rem;
    border-radius: 20px;
  }
  
  /* Completado card */
  .completado-card {
    padding: 40px 15px;
  }
  
  .completado-card .icon {
    font-size: 80px;
    margin-bottom: 15px;
  }
  
  .completado-card h3 {
    font-size: 1.4rem;
    margin-bottom: 12px;
  }
  
  .completado-card p {
    font-size: 1rem;
  }
}

/* Móviles pequeños */
@media (max-width: 576px) {
  body {
    padding-top: 150px;
    padding-bottom: 30px;
  }
  
  .top-header h2 {
    font-size: 1rem;
  }
  
  .btn-volver,
  .user-toggle {
    font-size: 0.75rem;
    padding: 5px 10px;
  }
  
  .user-toggle span:last-child {
    font-size: 0.7em !important;
  }
  
  .user-dropdown {
    min-width: 160px;
  }
  
  .user-dropdown-item {
    padding: 8px 12px;
    font-size: 0.8rem;
  }
  
  /* Video header compacto */
  .video-header {
    padding: 12px;
  }
  
  .video-header h3 {
    font-size: 1rem;
  }
  
  .video-header small {
    font-size: 0.8rem;
  }
  
  /* Video player más pequeño */
  video,
  iframe {
    height: 250px !important;
    border-radius: 10px;
  }
  
  /* Video info compacto */
  .video-info {
    padding: 10px;
    margin-top: 12px;
  }
  
  .video-info p {
    font-size: 0.8rem;
  }
  
  /* Cuestionario */
  .cuestionario-container {
    padding: 15px 10px;
  }
  
  .cuestionario-header {
    padding: 12px;
    margin-bottom: 15px;
  }
  
  .cuestionario-header h4 {
    font-size: 1.1rem;
  }
  
  .cuestionario-header p {
    font-size: 0.85rem;
  }
  
  /* Pregunta card compacto */
  .pregunta-card {
    padding: 15px 10px;
    margin-bottom: 15px;
  }
  
  .pregunta-card h5 {
    font-size: 0.95rem;
    margin-bottom: 12px;
  }
  
  .pregunta-card h5 span {
    padding: 3px 8px;
    font-size: 0.85rem;
    margin-right: 6px;
  }
  
  /* Form checks más compactos */
  .form-check {
    padding: 8px;
    margin-bottom: 6px;
  }
  
  .form-check-input {
    width: 16px;
    height: 16px;
  }
  
  .form-check-label {
    font-size: 0.85rem;
    margin-left: 6px;
  }
  
  .form-check-label strong {
    font-size: 0.9rem;
  }
  
  /* File upload compacto */
  .file-upload-container {
    padding: 12px;
  }
  
  .file-upload-container .form-label {
    font-size: 0.85rem;
  }
  
  .file-upload-container .form-control {
    padding: 6px;
    font-size: 0.8rem;
  }
  
  .file-upload-container small {
    font-size: 0.7rem;
  }
  
  .file-name-preview {
    padding: 6px;
    font-size: 0.8rem;
  }
  
  /* Alert compacto */
  .alert {
    padding: 10px;
    font-size: 0.8rem;
  }
  
  .alert strong {
    font-size: 0.85rem;
  }
  
  /* Botones compactos */
  .btn-cuestionario,
  .btn-enviar,
  .btn-primary-custom {
    padding: 9px 25px;
    font-size: 0.9rem;
  }
  
  .btn-cuestionario i,
  .btn-enviar i,
  .btn-primary-custom i {
    font-size: 0.9rem;
  }
  
  /* Completado card compacto */
  .completado-card {
    padding: 35px 12px;
  }
  
  .completado-card .icon {
    font-size: 70px;
    margin-bottom: 12px;
  }
  
  .completado-card h3 {
    font-size: 1.3rem;
  }
  
  .completado-card p {
    font-size: 0.95rem;
  }
}

/* Móviles muy pequeños (320px) */
@media (max-width: 400px) {
  body {
    padding-top: 160px;
  }
  
  .top-header {
    margin: 8px;
  }
  
  .top-header h2 {
    font-size: 0.95rem;
  }
  
  .btn-volver,
  .user-toggle {
    font-size: 0.7rem;
    padding: 5px 8px;
  }
  
  .video-header h3 {
    font-size: 0.95rem;
  }
  
  video,
  iframe {
    height: 220px !important;
  }
  
  .video-info p {
    font-size: 0.75rem;
  }
  
  .pregunta-card {
    padding: 12px 8px;
  }
  
  .pregunta-card h5 {
    font-size: 0.9rem;
  }
  
  .form-check {
    padding: 6px;
  }
  
  .form-check-label {
    font-size: 0.8rem;
  }
  
  .btn-cuestionario,
  .btn-enviar,
  .btn-primary-custom {
    padding: 8px 20px;
    font-size: 0.85rem;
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
    justify-content: space-between;
  }
  
  .top-header h2 {
    font-size: 1rem;
    position: absolute;
    left: 50%;
    transform: translateX(-50%);
    width: auto;
  }
  
  .header-right {
    position: static;
    width: auto;
    margin-left: auto;
  }
  
  .user-dropdown {
    right: 0;
    left: auto;
    transform: none;
  }
  
  video,
  iframe {
    height: 350px !important;
  }
  
  .pregunta-card h5 {
    font-size: 0.95rem;
  }
  
  .form-check-label {
    font-size: 0.85rem;
  }
}

/* Accesibilidad táctil */
@media (hover: none) and (pointer: coarse) {
  .btn-volver,
  .user-toggle,
  .user-dropdown-item,
  .btn-cuestionario,
  .btn-enviar,
  .btn-primary-custom,
  .form-check {
    min-height: 44px;
    min-width: 44px;
  }
  
  .form-check-input {
    width: 20px;
    height: 20px;
  }
}

/* Mejora de hover solo en desktop */
@media (hover: hover) and (pointer: fine) {
  .btn-volver:hover {
    transform: translateY(-2px);
    box-shadow: 0 5px 15px rgba(0,0,0,0.2);
  }
  
  .user-toggle:hover {
    background: rgba(255, 255, 255, 0.3);
  }
  
  .user-dropdown-item:hover {
    background: #f8f9fa;
  }
  
  .form-check:hover {
    background: rgba(155, 124, 184, 0.1);
    transform: translateX(5px);
  }
  
  .btn-cuestionario:hover,
  .btn-primary-custom:hover {
    background: linear-gradient(135deg, #9b7cb8, #f5a3c7);
    transform: translateY(-2px);
    box-shadow: 0 5px 15px rgba(155, 124, 184, 0.4);
  }
  
  .btn-enviar:hover {
    transform: translateY(-2px);
    box-shadow: 0 5px 15px rgba(40, 167, 69, 0.4);
  }
}

/* Ajustes para pantallas muy anchas */
@media (min-width: 1400px) {
  .container {
    max-width: 1200px;
  }
  
  video,
  iframe {
    height: 600px !important;
  }
  
  .video-header h3 {
    font-size: 1.7rem;
  }
  
  .pregunta-card h5 {
    font-size: 1.2rem;
  }
  
  .form-check-label {
    font-size: 1.05rem;
  }
}

/* ── Pestañas de navegación ── */
.tabs-nav {
  display: flex;
  gap: 0;
  border-bottom: 2px solid #f0e4f3;
  margin-bottom: 0;
  padding: 0 25px;
  background: #fdf8ff;
  border-radius: 0;
}
.tab-btn {
  padding: 14px 24px;
  border: none;
  background: none;
  color: #9b7cb8;
  font-weight: 600;
  font-size: 0.95rem;
  cursor: pointer;
  border-bottom: 3px solid transparent;
  transition: all 0.2s;
  margin-bottom: -2px;
}
.tab-btn:hover:not(:disabled) {
  color: #7c5a9e;
  background: rgba(155,124,184,0.07);
}
.tab-btn.active {
  color: #7c5a9e;
  border-bottom: 3px solid #B197FC;
  background: white;
}
.tab-btn:disabled {
  color: #ccc;
  cursor: not-allowed;
}
.tab-content {
  animation: fadeTab 0.25s ease;
}
@keyframes fadeTab {
  from { opacity: 0; transform: translateY(6px); }
  to   { opacity: 1; transform: translateY(0); }
}
.btn-volver-tab {
  background: none;
  border: 2px solid #9b7cb8;
  color: #9b7cb8;
  padding: 10px 22px;
  border-radius: 25px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s;
}
.btn-volver-tab:hover {
  background: #9b7cb8;
  color: white;
}
  </style>
</head>
<body>
  
<div class="top-header">
  <div class="container-fluid">
    <h2><i class="fa-solid fa-video"></i> Videos de Capacitación</h2>
    <div class="header-right">
      <div class="user-section">
        <button class="user-toggle" id="userToggle">
          <i class="fa-solid fa-user"></i> <?= htmlspecialchars($nombre) ?> <span style="font-size: 0.8em;"><i class="fa-solid fa-caret-down"></i></span>
        </button>
        <div class="user-dropdown" id="userDropdown">
          <a href="../logout.php" class="user-dropdown-item logout">
            <i class="fa-solid fa-door-open"></i> Cerrar sesión
          </a>
        </div>
      </div>
      <a href="carpetas.php" class="btn-volver"><i class="fa-solid fa-angle-left"></i> Volver</a>
    </div>
  </div>
</div>

<div class="container">
  <?php if ($video_actual): ?>
    <div class="card">
      <div class="video-header">
        <h3><?= htmlspecialchars($video_actual['titulo']) ?></h3>
        <small><i class="fa-solid fa-book"></i> <?= htmlspecialchars($video_actual['carpeta_nombre']) ?></small>
      </div>
      
      <?php
        $tab_inicial = !empty($diapositivas_antes) ? 'presentacion-antes' : 'video';
      ?>

      <!-- ── PESTAÑAS ── -->
      <div class="tabs-nav">
        <?php if (!empty($diapositivas_antes)): ?>
          <button class="tab-btn <?= $tab_inicial === 'presentacion-antes' ? 'active' : '' ?>" data-tab="presentacion-antes">
            <i class="fa-solid fa-file-powerpoint"></i> Presentación
          </button>
        <?php endif; ?>

        <button class="tab-btn <?= $tab_inicial === 'video' ? 'active' : '' ?>" 
                id="tabBtnVideo"
                <?= !empty($diapositivas_antes) ? 'disabled' : '' ?>>
          <i class="fa-solid fa-play"></i> Video
        </button>

        <?php if (!empty($diapositivas_despues)): ?>
          <button class="tab-btn" id="tabBtnMaterial" disabled>
            <i class="fa-solid fa-book-open"></i> Material de apoyo
          </button>
        <?php endif; ?>

        <?php if (count($preguntas) > 0): ?>
          <a href="cuestionario_video.php?id_video=<?= $video_actual['id_video'] ?>&id_carpeta=<?= $id_carpeta_usuario ?>"
             class="tab-btn" id="tabBtnCuestionario" style="pointer-events:none;opacity:0.4;text-decoration:none;">
            <i class="fa-solid fa-pen-to-square"></i> Cuestionario
          </a>
        <?php endif; ?>
      </div>

      <!-- ── PESTAÑA: Presentación ANTES ── -->
      <?php if (!empty($diapositivas_antes)): ?>
      <div class="tab-content" id="tab-presentacion-antes" style="display:<?= $tab_inicial === 'presentacion-antes' ? 'block' : 'none' ?>;">
        <div class="card-body">
          <h5 style="color:#9b7cb8;font-weight:600;margin-bottom:20px;">
            <i class="fa-solid fa-file-powerpoint" style="color:#B197FC;"></i> Material de introducción
          </h5>
          <?php foreach ($diapositivas_antes as $pres): ?>
            <?php if (!empty($pres['titulo'])): ?>
              <p style="font-weight:600;color:#555;margin-bottom:10px;"><?= htmlspecialchars($pres['titulo']) ?></p>
            <?php endif; ?>
            <?php foreach ($pres['archivos'] as $archivo): ?>
              <?php if ($archivo['tipo'] === 'pdf'): ?>
                <div class="mb-4">
                  <iframe src="../<?= htmlspecialchars($archivo['ruta']) ?>" width="100%" height="600"
                    style="border-radius:15px;border:2px solid #f0e4f3;"></iframe>
                  <div class="text-center mt-2">
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>" target="_blank"
                       class="btn btn-sm" style="background:#9b7cb8;color:white;border-radius:10px;padding:8px 20px;">
                      <i class="fa-solid fa-arrow-up-right-from-square"></i> Abrir PDF
                    </a>
                  </div>
                </div>
              <?php elseif ($archivo['tipo'] === 'pptx'): ?>
                <div class="mb-4 text-center">
                  <div style="background:linear-gradient(135deg,rgba(245,163,199,0.1),rgba(155,124,184,0.1));border:2px solid #f0e4f3;border-radius:15px;padding:30px;">
                    <i class="fa-solid fa-file-powerpoint" style="font-size:3rem;color:#B197FC;"></i>
                    <p class="mt-3" style="color:#9b7cb8;font-weight:600;"><?= htmlspecialchars($archivo['nombre_original'] ?? 'Presentación PowerPoint') ?></p>
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>" download class="btn"
                       style="background:#9b7cb8;color:white;border-radius:10px;padding:10px 25px;">
                      <i class="fa-solid fa-download"></i> Descargar
                    </a>
                  </div>
                </div>
              <?php elseif ($archivo['tipo'] === 'imagen'): ?>
                <div class="mb-3 text-center">
                  <img src="../<?= htmlspecialchars($archivo['ruta']) ?>"
                       alt="<?= htmlspecialchars($archivo['nombre_original'] ?? 'Imagen') ?>"
                       class="img-fluid" style="max-height:500px;border-radius:15px;border:2px solid #f0e4f3;">
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          <?php endforeach; ?>
          <div class="text-center mt-4">
            <button class="btn btn-cuestionario" onclick="irATab('video')">
              <i class="fa-solid fa-play"></i> Ir al Video
            </button>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- ── PESTAÑA: Video ── -->
      <div class="tab-content" id="tab-video" style="display:<?= $tab_inicial === 'video' ? 'block' : 'none' ?>;">
        <div class="card-body" id="videoContainer">

          <?php if ($video_actual['tipo_video'] === 'youtube' || strpos($video_actual['ruta'], 'youtube.com') !== false): ?>
            <iframe id="videoPlayer"
                    src="<?= htmlspecialchars($video_actual['ruta']) ?>"
                    width="100%" height="500"
                    style="border-radius:15px;border:none;"
                    frameborder="0"
                    allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                    allowfullscreen>
            </iframe>
          <?php else: ?>
            <video id="videoPlayer" controls controlsList="nodownload" preload="metadata">
              <source src="../<?= htmlspecialchars($video_actual['ruta']) ?>" type="video/mp4">
              Tu navegador no soporta el elemento de video.
            </video>
          <?php endif; ?>

          <div class="video-info">
            <p><i class="fa-solid fa-stopwatch"></i> <strong>Instrucción:</strong> Debes ver el video completo para poder continuar</p>
          </div>

          <!-- Botones de acción SIEMPRE VISIBLES -->
          <div class="text-center mt-4" id="botonesAccion">
            <?php if (!empty($diapositivas_despues)): ?>
              <button class="btn btn-cuestionario" onclick="irATab('material-despues')">
                <i class="fa-solid fa-book-open"></i> Ver material de apoyo
              </button>
            <?php elseif (!empty($video_actual['sin_cuestionario'])): ?>
              <form method="post" action="videos_usuario.php?id_carpeta=<?= $id_carpeta_usuario ?>">
                <input type="hidden" name="marcar_visto" value="1">
                <input type="hidden" name="id_video" value="<?= $video_actual['id_video'] ?>">
                <button type="submit" class="btn btn-cuestionario">
                  <i class="fa-solid fa-circle-check"></i> Marcar como visto y continuar
                </button>
              </form>
            <?php elseif (count($preguntas) > 0): ?>
              <a href="cuestionario_video.php?id_video=<?= $video_actual['id_video'] ?>&id_carpeta=<?= $id_carpeta_usuario ?>" class="btn btn-cuestionario">
                <i class="fa-solid fa-pen-to-square"></i> Ir al Cuestionario
              </a>
            <?php endif; ?>
          </div>

          <?php if (!empty($diapositivas_antes)): ?>
            <div class="text-center mt-2">
              <button class="btn-volver-tab" onclick="irATab('presentacion-antes')">
                <i class="fa-solid fa-angle-left"></i> Volver a la presentación
              </button>
            </div>
          <?php endif; ?>

        </div>
      </div>

      <!-- ── PESTAÑA: Material de apoyo DESPUÉS ── -->
      <?php if (!empty($diapositivas_despues)): ?>
      <div class="tab-content" id="tab-material-despues" style="display:none;">
        <div class="card-body">
          <h5 style="color:#9b7cb8;font-weight:600;margin-bottom:20px;">
            <i class="fa-solid fa-book-open" style="color:#B197FC;"></i> Material de apoyo
          </h5>
          <?php foreach ($diapositivas_despues as $pres): ?>
            <?php if (!empty($pres['titulo'])): ?>
              <p style="font-weight:600;color:#555;margin-bottom:10px;"><?= htmlspecialchars($pres['titulo']) ?></p>
            <?php endif; ?>
            <?php foreach ($pres['archivos'] as $archivo): ?>
              <?php if ($archivo['tipo'] === 'pdf'): ?>
                <div class="mb-4">
                  <iframe src="../<?= htmlspecialchars($archivo['ruta']) ?>" width="100%" height="600"
                    style="border-radius:15px;border:2px solid #f0e4f3;"></iframe>
                  <div class="text-center mt-2">
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>" target="_blank"
                       class="btn btn-sm" style="background:#9b7cb8;color:white;border-radius:10px;padding:8px 20px;">
                      <i class="fa-solid fa-arrow-up-right-from-square"></i> Abrir PDF
                    </a>
                  </div>
                </div>
              <?php elseif ($archivo['tipo'] === 'pptx'): ?>
                <div class="mb-4 text-center">
                  <div style="background:linear-gradient(135deg,rgba(245,163,199,0.1),rgba(155,124,184,0.1));border:2px solid #f0e4f3;border-radius:15px;padding:30px;">
                    <i class="fa-solid fa-file-powerpoint" style="font-size:3rem;color:#B197FC;"></i>
                    <p class="mt-3" style="color:#9b7cb8;font-weight:600;"><?= htmlspecialchars($archivo['nombre_original'] ?? 'Presentación PowerPoint') ?></p>
                    <a href="../<?= htmlspecialchars($archivo['ruta']) ?>" download class="btn"
                       style="background:#9b7cb8;color:white;border-radius:10px;padding:10px 25px;">
                      <i class="fa-solid fa-download"></i> Descargar
                    </a>
                  </div>
                </div>
              <?php elseif ($archivo['tipo'] === 'imagen'): ?>
                <div class="mb-3 text-center">
                  <img src="../<?= htmlspecialchars($archivo['ruta']) ?>"
                       alt="<?= htmlspecialchars($archivo['nombre_original'] ?? 'Imagen') ?>"
                       class="img-fluid" style="max-height:500px;border-radius:15px;border:2px solid #f0e4f3;">
                </div>
              <?php endif; ?>
            <?php endforeach; ?>
          <?php endforeach; ?>

          <div class="text-center mt-4 d-flex gap-3 justify-content-center flex-wrap">
            <button class="btn-volver-tab" onclick="irATab('video')">
              <i class="fa-solid fa-angle-left"></i> Volver al video
            </button>
            <?php if (!empty($video_actual['sin_cuestionario'])): ?>
              <form method="post" action="videos_usuario.php?id_carpeta=<?= $id_carpeta_usuario ?>">
                <input type="hidden" name="marcar_visto" value="1">
                <input type="hidden" name="id_video" value="<?= $video_actual['id_video'] ?>">
                <button type="submit" class="btn btn-cuestionario">
                  <i class="fa-solid fa-circle-check"></i> Marcar como visto y continuar
                </button>
              </form>
            <?php elseif (count($preguntas) > 0): ?>
              <a href="cuestionario_video.php?id_video=<?= $video_actual['id_video'] ?>&id_carpeta=<?= $id_carpeta_usuario ?>" class="btn btn-cuestionario">
                <i class="fa-solid fa-pen-to-square"></i> Ir al Cuestionario
              </a>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <!-- ── FIN PESTAÑAS ── -->
      </div><!-- cierre card -->
    </div><!-- cierre main-container -->
  <?php else: ?>
    <?php
    // Verificar si este módulo tiene cuestionario propio
    $tiene_cuestionario_modulo = false;
    if ($id_carpeta_usuario) {
        $stmtCM = $pdo->prepare("SELECT COUNT(*) FROM cuestionario_modulo WHERE id_carpeta = ?");
        $stmtCM->execute([$id_carpeta_usuario]);
        $tiene_cuestionario_modulo = ((int)$stmtCM->fetchColumn()) > 0;
    }
    ?>
    <div class="card">
      <div class="card-body completado-card">
        <div class="icon">🎉</div>
        <h3>¡Videos completados!</h3>
        <p class="text-muted">Has completado todos los videos y cuestionarios de este módulo.</p>

        <?php if ($tiene_cuestionario_modulo): ?>
          <a href="cuestionario_modulo_usuario.php?id=<?= $id_carpeta_usuario ?>" class="btn btn-primary-custom mt-3">
            <i class="fa-solid fa-clipboard-question" style="color:#B197FC;"></i> Contestar Cuestionario del Módulo
          </a>
          <br><br>
        <?php endif; ?>

        <a href="carpetas.php" class="btn btn-primary-custom mt-2">
          <i class="fa-solid fa-angle-left" style="color: #B197FC;"></i> Volver a Módulos
        </a>
      </div>
    </div>
  <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const archivosSeleccionados = new Map();

document.querySelectorAll('.file-input').forEach(input => {
  input.addEventListener('change', function(e) {
    const file = e.target.files[0];
    const cuestionarioId = this.getAttribute('data-cuestionario-id');
    const preview = document.getElementById('preview_' + cuestionarioId);
    
    if (!file) {
      preview.style.display = 'none';
      archivosSeleccionados.delete(cuestionarioId);
      return;
    }
    
    const fileName = file.name;
    const fileSize = (file.size / 1024 / 1024).toFixed(2);
    
    let isDuplicate = false;
    for (let [id, name] of archivosSeleccionados) {
      if (id !== cuestionarioId && name === fileName) {
        isDuplicate = true;
        break;
      }
    }
    
    preview.style.display = 'block';
    preview.querySelector('.filename-text').textContent = `${fileName} (${fileSize} MB)`;
    
    if (isDuplicate) {
      preview.classList.add('duplicate');
      preview.querySelector('.filename-text').innerHTML = `<strong>ADVERTENCIA:</strong> Ya seleccionaste un archivo con este nombre en otra pregunta<br>${fileName} (${fileSize} MB)`;
      
      Swal.fire({
        title: ' Archivo Duplicado',
        html: `Ya has seleccionado un archivo con el nombre:<br><br><strong>${fileName}</strong><br><br>¿Estás seguro de que quieres usar el mismo archivo dos veces?<br><br><small style="color: #666;">Si fue un error, por favor selecciona un archivo diferente.</small>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, usar este archivo',
        cancelButtonText: 'Cambiar archivo',
        confirmButtonColor: '#ff9800',
        cancelButtonColor: '#9b7cb8'
      }).then((result) => {
        if (!result.isConfirmed) {
          e.target.value = '';
          preview.style.display = 'none';
          archivosSeleccionados.delete(cuestionarioId);
        } else {
          archivosSeleccionados.set(cuestionarioId, fileName);
        }
      });
    } else {
      preview.classList.remove('duplicate');
      archivosSeleccionados.set(cuestionarioId, fileName);
    }
  });
});

<?php if (isset($_SESSION['resultado_cuestionario'])): ?>
  const resultado = <?= json_encode($_SESSION['resultado_cuestionario']) ?>;
  
  if (resultado.tipo === 'archivo') {
    Swal.fire({
      title: 'Respuestas Enviadas',
      html: `
        <div style="text-align: center; padding: 20px;">
          <div style="font-size: 4rem; margin: 20px 0;"><i class="fa-solid fa-clipboard-list"></i></div>
          <h3 style="color: #9b7cb8; margin-bottom: 20px;">Tu calificación será revisada</h3>
          <p style="color: #666; font-size: 1.1rem;">
            Tus respuestas han sido enviadas correctamente.<br>
            Un administrador revisará tus archivos y asignará tu calificación.
          </p>
        </div>
      `,
      icon: 'info',
      confirmButtonText: 'Entendido',
      allowOutsideClick: false,
      customClass: {
        confirmButton: 'btn-enviar'
      }
    });
  } else {
    const aprobado = resultado.porcentaje >= 70;
    const color = aprobado ? '#28a745' : '#ff6b6b';
    
    Swal.fire({
      title: aprobado ? '¡Felicidades!' : 'Resultado <i class="fa-solid fa-clipboard-list" style="color: #B197FC;"></i>',
      html: `
        <div style="text-align: center; padding: 20px;">
          <h3 style="color: #9b7cb8; margin-bottom: 20px;">Resultados del Cuestionario</h3>
          
          <div style="font-size: 4rem; margin: 20px 0; color: ${color}; font-weight: bold;">
            ${resultado.porcentaje}%
          </div>
          
          <div style="margin-top: 30px; padding: 20px; background: ${aprobado ? 'rgba(40, 167, 69, 0.1)' : 'rgba(255, 107, 107, 0.1)'}; border-radius: 10px; border-left: 4px solid ${color};">
            <strong style="font-size: 1.2rem; color: ${color};">
              ${aprobado ? '¡APROBADO!' : 'NO APROBADO'}
            </strong>
            <p style="margin-top: 10px; color: #666;">
              ${aprobado ? 'Has superado el 70% mínimo requerido' : 'Necesitas al menos 70% para aprobar'}
            </p>
          </div>
        </div>
      `,
      icon: aprobado ? 'success' : 'warning',
      confirmButtonText: 'Continuar',
      allowOutsideClick: false,
      customClass: {
        confirmButton: 'btn-enviar'
      }
    });
  }
  
  <?php unset($_SESSION['resultado_cuestionario']); ?>
<?php endif; ?>

<?php if (isset($_GET['modulo_completado'])): ?>
  Swal.fire({
    title: '🎉 ¡Módulo Completado!',
    text: 'Has finalizado todos los videos de este módulo.',
    icon: 'success',
    confirmButtonText: 'Continuar'
  });
<?php endif; ?>

// Declarar variables GLOBALES para que YouTube API pueda accederlas
window.videoCompletado = false;
window.tienePreguntas = <?= count($preguntas) > 0 ? 'true' : 'false' ?>;
const totalPreguntas = <?= count($preguntas) ?>;
const esYoutube = <?= isset($video_actual) && ($video_actual['tipo_video'] === 'youtube' || strpos($video_actual['ruta'], 'youtube.com') !== false) ? 'true' : 'false' ?>;
const sinCuestionario    = <?= !empty($video_actual['sin_cuestionario']) ? 'true' : 'false' ?>;
const hayMaterialDespues = <?= !empty($diapositivas_despues) ? 'true' : 'false' ?>;
const tipoCarpeta        = '<?= $tipo_carpeta ?>';

console.log('Total de preguntas cargadas:', totalPreguntas);
console.log('Es video de YouTube:', esYoutube);

const videoPlayer = document.getElementById('videoPlayer');
const videoContainer = document.getElementById('videoContainer');
const cuestionarioContainer = document.getElementById('cuestionarioContainer');

// Guardar referencia al botón GLOBALMENTE
window.btnCuestionario = document.getElementById('btnMostrarCuestionario');
console.log('Botón encontrado:', window.btnCuestionario);

if (videoPlayer) {
  if (esYoutube) {
    console.log('=== INICIALIZANDO VIDEO DE YOUTUBE ===');
    
    // Cargar YouTube IFrame API
    if (typeof YT === 'undefined' || typeof YT.Player === 'undefined') {
      const tag = document.createElement('script');
      tag.src = "https://www.youtube.com/iframe_api";
      const firstScriptTag = document.getElementsByTagName('script')[0];
      firstScriptTag.parentNode.insertBefore(tag, firstScriptTag);
    }

    window.onYouTubeIframeAPIReady = function() {
      console.log('YouTube API cargada');
      console.log('Botón disponible en callback:', window.btnCuestionario);
      
      const iframeSrc = videoPlayer.src;
      const videoId = iframeSrc.split('/embed/')[1].split('?')[0];
      console.log('Video ID:', videoId);
      
      const playerDiv = document.createElement('div');
      playerDiv.id = 'ytplayer';
      videoPlayer.parentNode.replaceChild(playerDiv, videoPlayer);
      
      const player = new YT.Player('ytplayer', {
        height: '500',
        width: '100%',
        videoId: videoId,
        playerVars: {
          'playsinline': 1,
          'rel': 0,
          'modestbranding': 1
        },
        events: {
          'onStateChange': function(event) {
            console.log('Estado:', event.data);
            
            if (event.data === 0) { // Video terminado
              console.log('¡VIDEO TERMINADO!');
              window.videoCompletado = true;
              alTerminarVideo();
            }
          }
        }
      });
    };
    
  } else {
    // Videos locales
    const btnMostrarCuestionario = window.btnCuestionario;
    
    videoPlayer.addEventListener('ended', function() {
      window.videoCompletado = true;
      alTerminarVideo();
    });

    videoPlayer.addEventListener('timeupdate', function() {
      if (!window.videoCompletado) {
        const porcentaje = (videoPlayer.currentTime / videoPlayer.duration) * 100;
        if (porcentaje >= 95) {
          window.videoCompletado = true;
          alTerminarVideo();
        }
      }
    });
  }
}

// ── Navegación entre pestañas ──
function irATab(tabId) {
  // Ocultar todos los contenidos
  document.querySelectorAll('.tab-content').forEach(t => t.style.display = 'none');
  // Desactivar todos los botones
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));

  // Mostrar el tab seleccionado
  const contenido = document.getElementById('tab-' + tabId);
  if (contenido) {
    contenido.style.display = 'block';
    window.scrollTo({ top: 0, behavior: 'smooth' });
  }

  // Activar el botón correspondiente
  const mapaBotones = {
    'video':              'tabBtnVideo',
    'presentacion-antes': null,
    'material-despues':   'tabBtnMaterial',
    'cuestionario':       'tabBtnCuestionario',
  };
  const btnId = mapaBotones[tabId];
  if (btnId) {
    const btn = document.getElementById(btnId);
    if (btn) { btn.classList.add('active'); btn.disabled = false; }
  } else {
    const btn = document.querySelector(`.tab-btn[data-tab="${tabId}"]`);
    if (btn) btn.classList.add('active');
  }
}

// Conectar botones de pestaña con data-tab
document.querySelectorAll('.tab-btn[data-tab]').forEach(btn => {
  btn.addEventListener('click', () => { if (!btn.disabled) irATab(btn.dataset.tab); });
});
const tabBtnVideo = document.getElementById('tabBtnVideo');
if (tabBtnVideo) tabBtnVideo.addEventListener('click', () => { if (!tabBtnVideo.disabled) irATab('video'); });
const tabBtnMaterial = document.getElementById('tabBtnMaterial');
if (tabBtnMaterial) tabBtnMaterial.addEventListener('click', () => { if (!tabBtnMaterial.disabled) irATab('material-despues'); });
const tabBtnCuestionario = document.getElementById('tabBtnCuestionario');
if (tabBtnCuestionario) tabBtnCuestionario.addEventListener('click', () => { if (!tabBtnCuestionario.disabled) irATab('cuestionario'); });

// ── Función compartida: qué hacer cuando el video termina ──

function alTerminarVideo() {
  const tabMaterial     = document.getElementById('tabBtnMaterial');
  const tabCuestionario = document.getElementById('tabBtnCuestionario');
  const esLibreOGlobal  = (tipoCarpeta === 'libre' || tipoCarpeta === 'global');

  if (tabCuestionario) {
    tabCuestionario.style.pointerEvents = 'auto';
    tabCuestionario.style.opacity = '1';
  }

  const mostrarSwal = (titulo, texto, btnTexto, callback) => {
    if (esLibreOGlobal) {
      if (callback) callback();
    } else {
      Swal.fire({ title: titulo, text: texto, icon: 'success', confirmButtonText: btnTexto })
        .then(() => { if (callback) callback(); });
    }
  };

  if (hayMaterialDespues) {
    if (tabMaterial) tabMaterial.disabled = false;
    mostrarSwal('¡Video Completado!', 'Revisa el material de apoyo antes de continuar.', 'Ver material',
      () => irATab('material-despues'));

  } else if (sinCuestionario) {
    const formVisto = document.getElementById('formMarcarVisto');
    if (formVisto) formVisto.style.display = 'block';
    mostrarSwal('¡Video Completado!', 'Haz clic para continuar.', 'Entendido', null);

  } else if (window.tienePreguntas) {
    const urlCuestionario = 'cuestionario_video.php?id_video=<?= $video_actual['id_video'] ?>&id_carpeta=<?= $id_carpeta_usuario ?>';
    mostrarSwal('¡Video Completado!', 'Ahora contesta el cuestionario.', 'Ir al cuestionario',
      () => { window.location.href = urlCuestionario; });
  }
}


// HACER CLICKEABLE TODA LA OPCIÓN
document.querySelectorAll('.form-check').forEach(function(formCheck) {
  const radioInput = formCheck.querySelector('input[type="radio"]');
  
  if (!radioInput) return;
  
  formCheck.addEventListener('click', function(e) {
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'LABEL') {
      return;
    }
    
    radioInput.checked = true;
    const event = new Event('change', { bubbles: true });
    radioInput.dispatchEvent(event);
  });
  
  radioInput.addEventListener('change', function() {
    if (this.checked) {
      const contenedor = formCheck.closest('.opciones-container');
      if (contenedor) {
        contenedor.querySelectorAll('.form-check').forEach(opcion => {
          opcion.classList.remove('selected');
        });
      }
      formCheck.classList.add('selected');
    }
  });
});

const formCuestionario = document.getElementById('formCuestionario');
let formularioEnviando = false;

if (formCuestionario) {
  formCuestionario.addEventListener('submit', function(e) {
    if (formularioEnviando) {
      return true;
    }
    
    e.preventDefault();
    
    const preguntasCards = formCuestionario.querySelectorAll('.pregunta-card');
    let preguntasSinResponder = [];
    let hayDuplicados = false;
    
    const nombresArchivos = [];
    document.querySelectorAll('.file-input').forEach(input => {
      if (input.files && input.files[0]) {
        const fileName = input.files[0].name;
        if (nombresArchivos.includes(fileName)) {
          hayDuplicados = true;
        }
        nombresArchivos.push(fileName);
      }
    });
    
    preguntasCards.forEach((card, index) => {
      const tipoPregunta = card.getAttribute('data-tipo');
      
      if (tipoPregunta === 'archivo') {
        const fileInput = card.querySelector('input[type="file"]');
        if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
          preguntasSinResponder.push(index + 1);
        }
      } else {
        const radioChecked = card.querySelector('input[type="radio"]:checked');
        if (!radioChecked) {
          preguntasSinResponder.push(index + 1);
        }
      }
    });
    
    if (preguntasSinResponder.length > 0) {
      Swal.fire({
        title: 'Preguntas sin responder',
        html: 'Te falta responder ' + preguntasSinResponder.length + ' pregunta' + (preguntasSinResponder.length > 1 ? 's' : '') + '.<br><br>Pregunta' + (preguntasSinResponder.length > 1 ? 's' : '') + ': <strong>' + preguntasSinResponder.join(', ') + '</strong>',
        icon: 'warning',
        confirmButtonText: 'Entendido'
      });
      
      const primeraSinResponder = formCuestionario.querySelector('.pregunta-card[data-pregunta="' + preguntasSinResponder[0] + '"]');
      if (primeraSinResponder) {
        primeraSinResponder.scrollIntoView({ behavior: 'smooth', block: 'center' });
        primeraSinResponder.style.border = '3px solid #ff6b6b';
        setTimeout(() => {
          primeraSinResponder.style.border = '';
        }, 2000);
      }
      return false;
    }
    
    if (hayDuplicados) {
      Swal.fire({
        title: '<i class="fa-solid fa-triangle-exclamation" style="color: #FFD43B;"></i> Archivos Duplicados Detectados',
        html: 'Has seleccionado archivos con el mismo nombre en diferentes preguntas.<br><br><strong>¿Estás seguro de continuar?</strong><br><br><small>Verifica que hayas seleccionado los archivos correctos para cada pregunta.</small>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Sí, enviar',
        cancelButtonText: 'Revisar archivos',
        confirmButtonColor: '#ff9800',
        cancelButtonColor: '#9b7cb8'
      }).then((result) => {
        if (result.isConfirmed) {
          enviarFormulario();
        }
      });
      return false;
    }
    
    Swal.fire({
      title: '¿Enviar respuestas?',
      html: 'Una vez enviadas no podrás modificarlas.',
      icon: 'question',
      showCancelButton: true,
      confirmButtonText: 'Sí, enviar',
      cancelButtonText: 'Revisar de nuevo'
    }).then((result) => {
      if (result.isConfirmed) {
        enviarFormulario();
      }
    });
    
    return false;
  });
}

function enviarFormulario() {
  permitirSalida = true;
  
  Swal.fire({
    title: 'Enviando...',
    text: 'Por favor espera',
    allowOutsideClick: false,
    allowEscapeKey: false,
    showConfirmButton: false,
    didOpen: () => {
      Swal.showLoading();
    }
  });
  
  formularioEnviando = true;
  
  // DEBUG: Verificar qué se está enviando
  console.log('=== ENVIANDO FORMULARIO ===');
  const formData = new FormData(formCuestionario);
  for (let pair of formData.entries()) {
    console.log(pair[0] + ': ' + pair[1]);
  }
  console.log('=========================');
  
  formCuestionario.submit();
}
// Usar la variable global para el botón
if (window.btnCuestionario) {
  window.btnCuestionario.addEventListener('click', function() {
    if (!window.videoCompletado) {
      Swal.fire({
        title: 'Video Incompleto',
        text: 'Debes ver el video completo antes de acceder al cuestionario.',
        icon: 'warning',
        confirmButtonText: 'Entendido'
      });
      return;
    }

    cuestionarioContainer.style.display = 'block';
    setTimeout(() => {
      cuestionarioContainer.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 100);

    Swal.fire({
      title: 'Cuestionario',
      html: 'Responde todas las preguntas antes de enviar',
      icon: 'info',
      timer: 3000,
      showConfirmButton: false
    });
  });
}
const userToggle = document.getElementById('userToggle');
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

let permitirSalida = false;

window.addEventListener('beforeunload', function(e) {
  if (cuestionarioContainer && cuestionarioContainer.style.display === 'block' && !permitirSalida) {
    e.preventDefault();
    e.returnValue = '';
  }
});
</script>
</body>
</html>