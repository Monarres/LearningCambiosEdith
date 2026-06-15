<?php
session_start();
require_once("../conexion.php");

if (!isset($_SESSION['id_usuario']) || $_SESSION['rol'] !== 'admin') {
    header("Location: ../index.php");
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Gestión de Intentos — Cuestionarios de Módulo</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    body { background: #f5f0fa; font-family: 'Poppins', sans-serif; padding: 30px 20px; }
    .page-title { color: #7c5a9e; font-weight: 700; margin-bottom: 24px; }
    .card { background: white; border-radius: 16px; padding: 24px; box-shadow: 0 2px 16px rgba(155,124,184,0.12); margin-bottom: 20px; }
    .badge-intentos {
      padding: 4px 12px; border-radius: 20px; font-size: 0.8rem; font-weight: 600;
    }
    .badge-bloqueado { background: #ffeaea; color: #c0392b; }
    .badge-advertencia { background: #fff3cd; color: #856404; }
    .badge-ok { background: #d4edda; color: #155724; }
    .btn-reset {
      background: linear-gradient(135deg, #9b7cb8, #B197FC);
      color: white; border: none; padding: 7px 18px; border-radius: 10px;
      font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: all 0.2s;
    }
    .btn-reset:hover { transform: translateY(-1px); box-shadow: 0 3px 12px rgba(155,124,184,0.3); }
    .porcentaje { font-weight: 700; }
    .aprobado   { color: #27ae60; }
    .reprobado  { color: #e74c3c; }
    .filtros { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
    .filtro-btn {
      padding: 8px 18px; border-radius: 20px; border: 2px solid #f0e4f3;
      background: white; color: #9b7cb8; font-weight: 600; cursor: pointer; font-size: 0.85rem;
    }
    .filtro-btn.active { background: #9b7cb8; color: white; border-color: #9b7cb8; }
    table { width: 100%; border-collapse: collapse; }
    th { background: #f9f4ff; color: #7c5a9e; font-weight: 600; padding: 12px 14px; text-align: left; font-size: 0.88rem; }
    td { padding: 12px 14px; border-bottom: 1px solid #f0e4f3; font-size: 0.9rem; color: #444; vertical-align: middle; }
    tr:hover td { background: #fdf8ff; }
    .empty { text-align: center; color: #bbb; padding: 40px; font-size: 1rem; }
    .search-box {
      border: 2px solid #f0e4f3; border-radius: 12px; padding: 10px 16px;
      font-size: 0.9rem; width: 260px;
    }
    .search-box:focus { border-color: #9b7cb8; outline: none; }
  </style>
</head>
<body>

<div style="max-width:1100px;margin:0 auto;">
  <div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
    <div>
      <h3 class="page-title mb-1"><i class="fa-solid fa-rotate-right" style="color:#B197FC;"></i> Intentos — Cuestionarios de Módulo</h3>
      <p style="color:#999;font-size:0.88rem;">Los usuarios tienen <strong>3 intentos</strong> para completar cada cuestionario de módulo. Aquí puedes resetearlos manualmente.</p>
    </div>
    <a href="dashboard.php" style="color:#9b7cb8;font-weight:600;text-decoration:none;font-size:0.9rem;">
      <i class="fa-solid fa-angle-left"></i> Volver al panel
    </a>
  </div>

  <div class="card">
    <div class="d-flex align-items-center gap-3 flex-wrap mb-3">
      <input type="text" id="buscador" class="search-box" placeholder="🔍 Buscar usuario o módulo...">
      <div class="filtros">
        <button class="filtro-btn active" data-filtro="todos">Todos</button>
        <button class="filtro-btn" data-filtro="bloqueado">🔒 Bloqueados (3/3)</button>
        <button class="filtro-btn" data-filtro="advertencia">⚠️ En riesgo (2/3)</button>
      </div>
    </div>

    <div id="tablaContainer">
      <div class="empty"><i class="fa-solid fa-spinner fa-spin"></i> Cargando...</div>
    </div>
  </div>
</div>

<script>
let todos = [];

async function cargarDatos() {
  const res  = await fetch('api/reset_intentos_modulo.php?action=listar');
  const data = await res.json();
  todos = data.data || [];
  renderizar(todos);
}

function renderizar(lista) {
  const container = document.getElementById('tablaContainer');
  if (!lista.length) {
    container.innerHTML = '<div class="empty"><i class="fa-solid fa-circle-check" style="color:#27ae60;font-size:2rem;"></i><br><br>No hay registros de intentos aún.</div>';
    return;
  }

  let html = `<table>
    <thead><tr>
      <th>Usuario</th>
      <th>Módulo</th>
      <th>Intentos</th>
      <th>Último resultado</th>
      <th>Acción</th>
    </tr></thead><tbody>`;

  lista.forEach(row => {
    const intentos   = parseInt(row.intentos);
    const correctas  = parseInt(row.correctas);
    const total      = parseInt(row.total_preguntas);
    const porcentaje = total > 0 ? Math.round((correctas / total) * 100) : null;
    const aprobado   = porcentaje !== null && porcentaje >= 70;

    let badgeClass = 'badge-ok', badgeTexto = `${intentos}/3`;
    if (intentos >= 3)      { badgeClass = 'badge-bloqueado';   badgeTexto = '🔒 ' + badgeTexto; }
    else if (intentos >= 2) { badgeClass = 'badge-advertencia'; badgeTexto = '⚠️ ' + badgeTexto; }

    const resultadoHTML = porcentaje !== null
      ? `<span class="porcentaje ${aprobado ? 'aprobado' : 'reprobado'}">${porcentaje}%</span>
         <small style="color:#999;"> (${correctas}/${total})</small>`
      : '<span style="color:#999;">Solo archivos</span>';

    const esVideo    = row.tipo === 'video';
    const etiqueta   = esVideo ? `🎬 ${row.video_nombre}` : `📁 ${row.modulo_nombre}`;
    const resetParam = esVideo
      ? `${row.id_usuario}, 0, ${row.id_video}, '${row.nombre}', '${row.video_nombre}'`
      : `${row.id_usuario}, ${row.id_carpeta}, 0, '${row.nombre}', '${row.modulo_nombre}'`;

    html += `<tr data-intentos="${intentos}"
                 data-nombre="${row.nombre.toLowerCase()}"
                 data-modulo="${(row.video_nombre || row.modulo_nombre || '').toLowerCase()}">
      <td>
        <strong>${row.nombre}</strong><br>
        <small style="color:#999;">${row.email}</small>
      </td>
      <td>
        <small style="color:#bbb;">${esVideo ? 'Video' : 'Módulo'}</small><br>
        ${etiqueta}
      </td>
      <td><span class="badge-intentos ${badgeClass}">${badgeTexto}</span></td>
      <td>${resultadoHTML}</td>
      <td>
        <button class="btn-reset" onclick="resetear(${resetParam})">
          <i class="fa-solid fa-rotate-right"></i> Resetear
        </button>
      </td>
    </tr>`;
  });

  html += '</tbody></table>';
  container.innerHTML = html;
}

async function resetear(idUsuario, idCarpeta, idVideo, nombre, item) {
  const confirm = await Swal.fire({
    title: '¿Resetear intentos?',
    html: `Se borrarán todos los intentos de <strong>${nombre}</strong> en <strong>${item}</strong>.<br><br>El usuario podrá volver a intentarlo desde cero.`,
    icon: 'warning',
    showCancelButton: true,
    confirmButtonText: 'Sí, resetear',
    cancelButtonText: 'Cancelar',
    confirmButtonColor: '#9b7cb8'
  });

  if (!confirm.isConfirmed) return;

  const params = { action: 'reset_intentos', id_usuario: idUsuario };
  if (idVideo) params.id_video = idVideo;
  else params.id_carpeta = idCarpeta;

  const res  = await fetch('api/reset_intentos_modulo.php', {
    method: 'POST',
    body: new URLSearchParams(params)
  });
  const data = await res.json();

  if (data.success) {
    Swal.fire({ title: '¡Listo!', text: 'Intentos reseteados correctamente.', icon: 'success', confirmButtonText: 'OK' })
      .then(() => cargarDatos());
  } else {
    Swal.fire({ title: 'Error', text: data.message, icon: 'error' });
  }
}

// Filtros
document.querySelectorAll('.filtro-btn').forEach(btn => {
  btn.addEventListener('click', function() {
    document.querySelectorAll('.filtro-btn').forEach(b => b.classList.remove('active'));
    this.classList.add('active');
    const filtro = this.dataset.filtro;
    let lista = todos;
    if (filtro === 'bloqueado')    lista = todos.filter(r => parseInt(r.intentos) >= 3);
    if (filtro === 'advertencia')  lista = todos.filter(r => parseInt(r.intentos) === 2);
    renderizar(lista);
  });
});

// Buscador
document.getElementById('buscador').addEventListener('input', function() {
  const q = this.value.toLowerCase();
  renderizar(todos.filter(r => r.nombre.toLowerCase().includes(q) || r.modulo.toLowerCase().includes(q)));
});

cargarDatos();
</script>
</body>
</html>
