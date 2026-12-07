<?php
declare(strict_types=1);
$root=rtrim((string)($_SERVER['DOCUMENT_ROOT']??''),'/');
require_once $root.'/includes/bootstrap.php';
portal_require_authentication();
require_once __DIR__.'/includes/ordenes-access.php';
ordenes_require_preview_access();

$user=portal_user();
$name=htmlspecialchars(trim((string)($user['name']??'Usuario')),ENT_QUOTES,'UTF-8');
$email=htmlspecialchars(strtolower(trim((string)($user['email']??''))),ENT_QUOTES,'UTF-8');
$records=[];$error='';
try{
    $records=array_merge(
        ordenes_list_user_records($user,'PENDIENTE_AUTORIZACION'),
        ordenes_list_user_records($user,'APROBADA'),
        ordenes_list_user_records($user,'ENVIADA')
    );
    usort($records,static fn(array $a,array $b):int=>((int)($b['id']??0))<=>((int)($a['id']??0)));
}catch(Throwable $e){$error=$e->getMessage();}
function odc_list_date(mixed $v): string {
    $s=substr(trim((string)$v),0,10);
    $d=DateTimeImmutable::createFromFormat('Y-m-d',$s);
    return $d?$d->format('d/m/Y'):$s;
}
?><!doctype html>
<html lang="es-MX">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Órdenes | Jardines de Juan Pablo</title>
<link rel="stylesheet" href="styles.css?v=20261207-jdjp-ui-v2">
</head>
<body>
<header class="tool-header">
  <div class="shell tool-header-inner">
    <div class="tool-brand"><img class="tool-logo" src="/mapa/assets/logo.jpg" alt="Jardines de Juan Pablo"><div class="tool-identity"><strong>Órdenes de Compra</strong><span>Portal Interno JdJP · Jardines de Juan Pablo</span></div></div>
    <div class="tool-header-context">Consulta de órdenes enviadas</div>
    <div class="tool-header-actions"><a class="header-action jdjp-portal-link" href="/" aria-label="Regresar al portal" title="Regresar al portal"><svg class="jdjp-portal-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 10.5 12 3l9 7.5M5.5 9.5V21h13V9.5M9.5 21v-7h5v7"></path></svg><span class="jdjp-portal-label" aria-hidden="true">Portal</span></a><details class="account-menu"><summary class="account-trigger" aria-label="Abrir menú de usuario" title="<?= $name ?>"><svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4" fill="currentColor"/><path d="M4 20c0-4.1 3.6-6 8-6s8 1.9 8 6v1H4z" fill="currentColor"/></svg></summary><div class="account-menu-panel"><div class="account-menu-info"><strong><?= $name ?></strong><span><?= $email ?></span></div><a class="account-menu-logout" href="/logout.php">Cerrar sesión</a></div></details></div>
  </div>
</header>
<main class="shell main-content records-home">
  <nav class="odc-return" aria-label="Navegación de la herramienta"><a class="header-action" href="/ordenes-compra/">← Regresar a Mis órdenes</a></nav>
  <section class="form-banner">
    <div><p class="eyebrow">Historial</p><h1>Órdenes</h1><p>Consulta el estado de tus órdenes de compra.</p></div>
    <a class="primary-button button-link" href="nueva.php?nuevo=1">＋ Nueva Orden</a>
  </section>
  <section class="record-menu-grid">
    <a class="record-menu-card" href="borradores.php"><span>✎</span><div><strong>Borradores</strong><small>Continuar órdenes pendientes</small></div></a>
    <div class="record-menu-card active"><span>✓</span><div><strong>Órdenes</strong><small><?= count($records) ?> enviada(s)</small></div></div>
  </section>
  <?php if($error!==''): ?><div class="records-message error"><?= htmlspecialchars($error,ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
  <section class="records-panel">
    <div class="records-panel-heading"><div><h2>Órdenes enviadas y autorizaciones</h2><p>Registros asociados a tu cuenta.</p></div><a class="secondary-button button-link" href="ordenes.php">Actualizar</a></div>
    <?php if(!$records): ?>
      <div class="records-empty">No tienes órdenes enviadas todavía.</div>
    <?php else: ?>
      <div class="records-list">
      <?php foreach($records as $r): ?>
        <article class="record-card has-action">
          <div class="record-field"><span>Folio</span><strong><?= htmlspecialchars((string)($r['Folio']??''),ENT_QUOTES,'UTF-8') ?></strong></div>
          <div class="record-field record-provider"><span>Proveedor</span><strong><?= htmlspecialchars((string)($r['Proveedor']??''),ENT_QUOTES,'UTF-8') ?></strong></div>
          <div class="record-field"><span>Fecha</span><strong><?= htmlspecialchars(odc_list_date($r['Fecha']??''),ENT_QUOTES,'UTF-8') ?></strong></div>
          <div class="record-field"><span>Total</span><strong>$<?= number_format((float)($r['Total']??0),2,'.',',') ?></strong></div>
          <?php $state=strtoupper((string)($r['Estado']??'ENVIADA')); ?>
          <div class="record-field"><span>Estado</span><strong class="record-badge <?= $state==='APROBADA'||$state==='ENVIADA'?'sent':'pending' ?>"><?= $state==='PENDIENTE_AUTORIZACION'?'Pendiente autorización':($state==='APROBADA'?'Aprobada':'Enviada') ?></strong></div>
          <div class="record-actions"><?php if($state==='PENDIENTE_AUTORIZACION' && strtolower((string)($r['SolicitanteCorreo']??''))===strtolower((string)($user['email']??''))): ?><a class="secondary-button button-link" href="nueva.php?edit=<?= (int)($r['id']??0) ?>">Editar</a><?php endif; ?><a class="secondary-button button-link" target="_blank" href="pdf.php?id=<?= (int)($r['id']??0) ?>">Ver PDF</a></div>
        </article>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</main>
</body></html>