<?php

declare(strict_types=1);

$root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
$bootstrap = $root . '/includes/bootstrap.php';
$prototypeMode = !is_file($bootstrap);

if (!$prototypeMode) {
    require_once $bootstrap;

    // Las peticiones del formulario esperan JSON. Si la sesion del Portal
    // expira, no redirigir silenciosamente el fetch a login.php (HTML):
    // responder 401 para permitir recuperar la captura local sin perderla.
    $odcExpectsJson = isset($_GET['action'])
        || (
            ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && (
                str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
                || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            )
        );
    if ($odcExpectsJson && !portal_is_authenticated()) {
        $_SESSION['return_to'] = '/ordenes-compra/nueva.php';
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        http_response_code(401);
        echo json_encode([
            'ok' => false,
            'code' => 'SESSION_EXPIRED',
            'error' => 'La sesion del Portal expiro. Inicia sesion de nuevo y regresa a Ordenes de Compra. La captura se conserva localmente en este navegador.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    portal_require_authentication();
    require_once __DIR__ . '/includes/ordenes-access.php';
    ordenes_require_preview_access();
    $user = portal_user();
    if (empty($_SESSION['ordenes_csrf']) || !is_string($_SESSION['ordenes_csrf'])) {
        $_SESSION['ordenes_csrf'] = bin2hex(random_bytes(24));
    }
    if (empty($_SESSION['ordenes_mail_nonce']) || !is_string($_SESSION['ordenes_mail_nonce'])) {
        $_SESSION['ordenes_mail_nonce'] = bin2hex(random_bytes(24));
    }
    if (!isset($_SESSION['ordenes_mail_used']) || !is_array($_SESSION['ordenes_mail_used'])) {
        $_SESSION['ordenes_mail_used'] = [];
    }
} else {
    $user = [
        'name' => 'Gabriel Guerra',
        'email' => 'gabriel.guerra@juanpablo.com.mx',
    ];
}

$saveResult = null;
$saveError = '';
$mailResult = null;
$mailError = '';
$mailPayload = null;
$initialDraft = null;
$editMode = !$prototypeMode && isset($_GET['edit']);

if ($editMode) {
    try {
        $initialDraft = ordenes_load_user_draft((int)$_GET['edit'], $user, true);
    } catch (Throwable $error) {
        http_response_code(403);
        exit(htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8').' <a href="index.php">Regresar a Órdenes</a>');
    }
}

if (!$editMode && !$prototypeMode && isset($_GET['draft'])) {
    try {
        $draftId = (int)($_GET['draft'] ?? 0);
        if ($draftId > 0) $initialDraft = ordenes_load_user_draft($draftId, $user);
    } catch (Throwable $error) {
        $saveError = $error->getMessage();
    }
}

if (!$prototypeMode && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['form_action'] ?? '') === 'save_draft') {
    $saveWantsJson = str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json')
        || strtolower(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))) === 'xmlhttprequest';

    try {
        $expected = (string)($_SESSION['ordenes_csrf'] ?? '');
        $received = (string)($_POST['csrf_token'] ?? '');
        if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
            throw new RuntimeException('La sesion del formulario expiro. Actualiza la pagina e intentalo nuevamente.');
        }

        $encoded = trim((string)($_POST['draft_payload'] ?? ''));
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || $decoded === '') throw new RuntimeException('No fue posible leer los datos del borrador.');
        $input = json_decode($decoded, true);
        if (!is_array($input)) throw new RuntimeException('El borrador recibido no es valido.');

        $saveResult = ordenes_save_draft_payload($input, $user);
    } catch (Throwable $error) {
        $saveError = $error->getMessage();
    }

    // El formulario tradicional sigue funcionando como antes. Para las
    // solicitudes AJAX respondemos JSON sin cambiar la logica del guardado.
    if ($saveWantsJson) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if ($saveError !== '' || !is_array($saveResult)) {
            $requestId = bin2hex(random_bytes(4));
            error_log('ODC borrador ' . $requestId . ': ' . $saveError);
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'error' => $saveError !== '' ? $saveError : 'No fue posible guardar el borrador.',
                'requestId' => $requestId,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            echo json_encode($saveResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        exit;
    }
}

if (!$prototypeMode && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (string)($_POST['form_action'] ?? '') === 'send_email') {
    $sendWantsJson = strtolower(trim((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''))) === 'xmlhttprequest'
        || str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

    try {
        $expected = (string)($_SESSION['ordenes_csrf'] ?? '');
        $received = (string)($_POST['csrf_token'] ?? '');
        if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
            throw new RuntimeException('La sesion del formulario expiro. Actualiza la pagina e intentalo nuevamente.');
        }

        $mailNonce = trim((string)($_POST['mail_nonce'] ?? ''));
        $currentMailNonce = (string)($_SESSION['ordenes_mail_nonce'] ?? '');
        $usedMail = is_array($_SESSION['ordenes_mail_used'] ?? null) ? $_SESSION['ordenes_mail_used'] : [];

        if ($mailNonce !== '' && isset($usedMail[$mailNonce])) {
            $mailResult = [
                'ok' => true,
                'recipient' => 'finanzas@juanpablo.com.mx',
                'duplicate' => true,
            ];
        } else {
            if ($mailNonce === '' || $currentMailNonce === '' || !hash_equals($currentMailNonce, $mailNonce)) {
                throw new RuntimeException('La solicitud de correo ya expiro. Recarga la pagina antes de volver a enviarla.');
            }

            $encoded = trim((string)($_POST['draft_payload'] ?? ''));
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || $decoded === '') throw new RuntimeException('No fue posible leer los datos de la ODC.');
            $mailPayload = json_decode($decoded, true);
            if (!is_array($mailPayload)) throw new RuntimeException('Los datos recibidos no son validos.');

            // El nonce solo se consume despues de completar TODO el proceso.
            // Si SharePoint o el correo fallan, el usuario puede reintentar
            // sin recargar la pagina y sin perder los adjuntos seleccionados.
            $mailResult = ordenes_send_email(
                $mailPayload,
                $user,
                is_array($_FILES['attachments'] ?? null) ? $_FILES['attachments'] : []
            );

            $usedMail[$mailNonce] = time();
            if (count($usedMail) > 12) {
                asort($usedMail);
                $usedMail = array_slice($usedMail, -12, null, true);
            }
            $_SESSION['ordenes_mail_used'] = $usedMail;
            $_SESSION['ordenes_mail_nonce'] = bin2hex(random_bytes(24));
        }
    } catch (Throwable $error) {
        $mailError = $error->getMessage();
    }

    if ($sendWantsJson) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');

        $ok = is_array($mailResult) && !empty($mailResult['ok']) && $mailError === '';
        $sentFolio = trim((string)($mailResult['folio'] ?? ($mailPayload['folio'] ?? '')));
        $redirect = '/ordenes-compra/?view=pendientes';
        if ($sentFolio !== '') $redirect .= '&enviado=' . rawurlencode($sentFolio);
        if (!empty($mailResult['modified'])) $redirect .= '&modificado=1';

        if (!$ok) http_response_code(400);

        echo json_encode([
            'ok' => $ok,
            'error' => $mailError,
            'folio' => $sentFolio,
            'redirect' => $redirect,
            'mailNonce' => (string)($_SESSION['ordenes_mail_nonce'] ?? ''),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!$prototypeMode && is_array($mailResult) && !empty($mailResult['ok']) && $mailError === '') {
    $sentFolio = trim((string)($mailResult['folio'] ?? ($mailPayload['folio'] ?? '')));
    $target = '/ordenes-compra/?view=pendientes';
    if ($sentFolio !== '') $target .= '&enviado=' . rawurlencode($sentFolio);
    if (!empty($mailResult['modified'])) $target .= '&modificado=1';
    header('Location: ' . $target, true, 303);
    exit;
}

if (!$prototypeMode && isset($_GET['action'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');

    try {
        $action = trim((string)$_GET['action']);

        if ($action === 'diagnostico') {
            $missing = ordenes_missing_schema_fields();
            $missingRequired = array_values(array_intersect($missing, ordenes_required_schema_fields()));
            $missingOptional = array_values(array_diff($missing, $missingRequired));
            echo json_encode([
                'ok' => true,
                'list' => ORDENES_LIST_TITLE,
                'ready' => count($missingRequired) === 0,
                'missing' => $missing,
                'missingRequired' => $missingRequired,
                'missingOptional' => $missingOptional,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        if ($action === 'preparar') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                throw new RuntimeException('Metodo no permitido.');
            }
            $expected = (string)($_SESSION['ordenes_csrf'] ?? '');
            $received = trim((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
            if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
                throw new RuntimeException('La sesion de seguridad no es valida. Recarga la pagina.');
            }

            $result = ordenes_try_prepare_schema();
            echo json_encode([
                'ok' => count($result['missing']) === 0,
                'list' => ORDENES_LIST_TITLE,
                'created' => $result['created'],
                'errors' => $result['errors'],
                'missing' => $result['missing'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        if ($action === 'enviar') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                throw new RuntimeException('Metodo no permitido.');
            }

            $expected = (string)($_SESSION['ordenes_csrf'] ?? '');
            $received = trim((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '')));
            if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
                throw new RuntimeException('La sesion de seguridad no es valida. Recarga la pagina.');
            }

            $encoded = trim((string)($_POST['draft_payload'] ?? ''));
            $decoded = base64_decode($encoded, true);
            if ($decoded === false || $decoded === '') {
                throw new RuntimeException('No fue posible leer los datos de la ODC.');
            }

            $payload = json_decode($decoded, true);
            if (!is_array($payload)) {
                throw new RuntimeException('Los datos recibidos no son validos.');
            }

            $mailNonce = trim((string)($_POST['mail_nonce'] ?? ''));
            $currentMailNonce = (string)($_SESSION['ordenes_mail_nonce'] ?? '');
            $usedMail = is_array($_SESSION['ordenes_mail_used'] ?? null) ? $_SESSION['ordenes_mail_used'] : [];

            if ($mailNonce !== '' && isset($usedMail[$mailNonce])) {
                echo json_encode([
                    'ok' => true,
                    'duplicate' => true,
                    'folio' => (string)($payload['folio'] ?? ''),
                    'itemId' => (int)($payload['itemId'] ?? 0),
                    'redirect' => '/ordenes-compra/?view=pendientes&enviado=' . rawurlencode((string)($payload['folio'] ?? '')),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }

            if ($mailNonce === '' || $currentMailNonce === '' || !hash_equals($currentMailNonce, $mailNonce)) {
                throw new RuntimeException('La solicitud de envio expiro. Recarga la pagina antes de volver a enviarla.');
            }

            $result = ordenes_send_email(
                $payload,
                $user,
                is_array($_FILES['attachments'] ?? null) ? $_FILES['attachments'] : []
            );

            $usedMail[$mailNonce] = time();
            if (count($usedMail) > 12) {
                asort($usedMail);
                $usedMail = array_slice($usedMail, -12, null, true);
            }
            $_SESSION['ordenes_mail_used'] = $usedMail;
            $_SESSION['ordenes_mail_nonce'] = bin2hex(random_bytes(24));

            $folio = trim((string)($result['folio'] ?? ($payload['folio'] ?? '')));
            echo json_encode($result + [
                'itemId' => (int)($payload['itemId'] ?? 0),
                'redirect' => '/ordenes-compra/?view=pendientes&enviado=' . rawurlencode($folio),
                'nextNonce' => (string)$_SESSION['ordenes_mail_nonce'],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        if ($action === 'guardar') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                throw new RuntimeException('Metodo no permitido.');
            }

            $expected = (string)($_SESSION['ordenes_csrf'] ?? '');
            $received = trim((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
            if ($expected === '' || $received === '' || !hash_equals($expected, $received)) {
                throw new RuntimeException('La sesion de seguridad no es valida. Recarga la pagina.');
            }

            $raw = file_get_contents('php://input');
            $input = json_decode((string)$raw, true);
            if (!is_array($input)) throw new RuntimeException('El cuerpo JSON no es valido.');

            echo json_encode(
                ordenes_save_draft_payload($input, $user),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            exit;
        }

        throw new RuntimeException('Accion no reconocida.');
    } catch (Throwable $error) {
        $requestId = bin2hex(random_bytes(4));
        error_log('ODC solicitud ' . $requestId . ' accion=' . (string)($_GET['action'] ?? 'desconocida') . ': ' . $error->getMessage());
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => $error->getMessage(),
            'requestId' => $requestId,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

$name = htmlspecialchars(trim((string)($user['name'] ?? 'Usuario')), ENT_QUOTES, 'UTF-8');
$email = htmlspecialchars(strtolower(trim((string)($user['email'] ?? ''))), ENT_QUOTES, 'UTF-8');
$today = (new DateTimeImmutable('now', new DateTimeZone('America/Monterrey')))->format('Y-m-d');
$todayDisplay = (new DateTimeImmutable('now', new DateTimeZone('America/Monterrey')))->format('d/m/Y');
?><!doctype html>
<html lang="es-MX">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#ffffff">
  <title>Nueva Orden | Jardines de Juan Pablo</title>
  <link rel="stylesheet" href="styles.css?v=20261207-jdjp-ui-v2">
</head>
<body class="odc-new-page">
<header class="tool-header">
  <div class="shell tool-header-inner">
    <div class="tool-brand">
      <img class="tool-logo" src="/mapa/assets/logo.jpg" alt="Jardines de Juan Pablo" onerror="this.style.display='none'">
      <div class="tool-identity">
        <strong>Órdenes de Compra</strong>
        <span>Portal Interno JdJP · Jardines de Juan Pablo</span>
      </div>
    </div>

    <div class="tool-header-context">Captura y generación de órdenes de compra</div>

    <div class="tool-header-actions">
      <a class="header-action jdjp-portal-link" href="/" aria-label="Regresar al portal" title="Regresar al portal"><svg class="jdjp-portal-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 10.5 12 3l9 7.5M5.5 9.5V21h13V9.5M9.5 21v-7h5v7"></path></svg><span class="jdjp-portal-label" aria-hidden="true">Portal</span></a>
      <details class="account-menu">
        <summary class="account-trigger" aria-label="Abrir menú de usuario" title="<?= $name ?>">
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <circle cx="12" cy="8" r="4" fill="currentColor"/>
            <path d="M4 20c0-4.1 3.6-6 8-6s8 1.9 8 6v1H4z" fill="currentColor"/>
          </svg>
        </summary>
        <div class="account-menu-panel">
          <div class="account-menu-info">
            <strong><?= $name ?></strong>
            <span><?= $email ?></span>
          </div>
          <?php if (!$prototypeMode): ?>
          <a class="account-menu-logout" href="/logout.php">Cerrar sesión</a>
          <?php endif; ?>
        </div>
      </details>
    </div>
  </div>
</header>

<main class="shell main-content">
  <nav class="odc-return" aria-label="Navegación de la herramienta"><a class="header-action" href="/ordenes-compra/">← Regresar a Mis órdenes</a></nav>
  <section class="form-banner">
    <div>
      
      <p class="eyebrow"><?= $editMode?'Modificar orden pendiente · R'.(int)$initialDraft['revision']:'Nueva orden de compra' ?></p>
      <h1><?= $editMode?'Editar ODC':'Captura de ODC' ?></h1>
      <p>Completa la información del proveedor y de la compra. Los importes y totales se calculan automáticamente.</p>
    </div>
    <div class="banner-meta">
      <div><span>Folio</span><strong id="folioDisplay">PENDIENTE</strong></div>
      <div><span>Fecha</span><strong><?= htmlspecialchars((new DateTimeImmutable($today))->format('d/m/Y'), ENT_QUOTES, 'UTF-8') ?></strong></div>
    </div>
  </section>

  <div class="development-note">
    <div>
      <strong>Órdenes de Compra</strong>
      <span>Las órdenes se registran en BI_Ordenes_Compra y pasan por autorización de Finanzas antes de quedar aprobadas.</span>
      <span id="sharepointStatus" class="sharepoint-status">Verificando conexión con SharePoint…</span>
    </div>
    <button id="btnPrepareSharepoint" class="mini-button" type="button" hidden>Preparar lista SharePoint</button>
  </div>

  <?php if(is_array($initialDraft) && strtoupper((string)($initialDraft['estado']??''))==='RECHAZADA'): ?>
  <div class="rejection-notice">
    <strong>Esta orden fue rechazada y requiere corrección.</strong>
    <span><?= htmlspecialchars((string)($initialDraft['ultimoComentario']??'Sin comentario.'),ENT_QUOTES,'UTF-8') ?></span>
  </div>
  <?php endif; ?>

  <?php if ($editMode): ?>
  <div class="rejection-notice">
    <strong><?= !empty($initialDraft['correoPendiente'])?'Notificación pendiente de la revisión vigente.':'Estás editando una orden ya enviada.' ?></strong>
    <span>Conservarás el mismo folio. Al guardar y reenviar se notificará a Finanzas con el asunto MODIFICADO. Los adjuntos previos se conservan; agrega los corregidos si corresponde. Si el correo quedó pendiente, puedes reenviar sin cambiar los datos.</span>
  </div>
  <?php endif; ?>
  <form id="odcForm" class="odc-form" method="post" action="/ordenes-compra/nueva.php" enctype="multipart/form-data" novalidate>
    <input type="hidden" name="form_action" value="save_draft">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)($_SESSION['ordenes_csrf'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" id="draftPayload" name="draft_payload" value="">
    <input type="hidden" id="mailNonce" name="mail_nonce" value="<?= htmlspecialchars((string)($_SESSION['ordenes_mail_nonce'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">

    <?php if (!$editMode): ?>
    <section class="form-section" id="quoteScanSection" hidden>
      <div class="section-heading-row">
        <div class="section-title compact">
          <span aria-hidden="true">↗</span>
          <div><h2>Escanear cotización</h2><p>Importa un PDF o una imagen para sugerir los datos de la ODC. La lectura se realiza en tu navegador.</p></div>
        </div>
      </div>
      <label class="attachment-upload">
        <span>Cotización original (PDF, JPG, PNG, WEBP)</span>
        <input id="quoteScanFile" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp">
        <small>Máximo 10 MB y 10 páginas de PDF; hasta 3 páginas con OCR. No se envía a ningún servicio externo.</small>
      </label>
      <div class="form-actions" style="margin-top:12px;flex-wrap:wrap">
        <button id="quoteScanRead" class="primary-button" type="button">Escanear cotización</button>
        <button id="quoteScanReset" class="secondary-button" type="button">Limpiar lectura</button>
      </div>
      <p id="quoteScanStatus" role="status" aria-live="polite"></p>
      <div id="quoteScanReview" hidden>
        <div class="rejection-notice"><strong>Revisa las sugerencias contra el documento original.</strong><span>El reconocimiento puede equivocarse. No se importan datos bancarios ni se envía automáticamente una orden.</span></div>
        <div id="quoteScanFields"></div>
        <div id="quoteScanAmounts" style="margin:12px 0"></div>
        <div id="quoteScanWarnings" role="status"></div>
        <details style="margin:12px 0">
          <summary>Ver o corregir el texto extraído</summary>
          <label>Texto de la cotización
            <textarea id="quoteScanText" rows="9" maxlength="100000" spellcheck="false"></textarea>
          </label>
          <button id="quoteScanReparse" class="secondary-button" type="button">Volver a detectar datos</button>
        </details>
        <label class="quote-scan-confirm"><input id="quoteScanConfirm" class="quote-scan-checkbox" type="checkbox"><span>Verifiqué las sugerencias seleccionadas contra la cotización original.</span></label>
        <button id="quoteScanApply" class="primary-button" type="button" disabled>Completar ODC con datos seleccionados</button>
      </div>
    </section>
    <?php endif; ?>

    <section class="form-section">
      <div class="section-title">
        <span>1</span>
        <div>
          <h2>Datos generales</h2>
          <p>Empresa compradora, fecha y solicitante de la orden.</p>
        </div>
      </div>

      <div class="form-grid grid-4">
        <label class="span-2">Empresa compradora
          <select id="empresaCompradora" required>
            <option value="MEGUESA" selected>MEGUESA, S.A. de C.V.</option>
          </select>
        </label>
        <label>Fecha
          <div class="date-input-wrap">
            <input id="fechaDisplay" type="text" inputmode="numeric" maxlength="10" autocomplete="off" placeholder="dd/mm/aaaa" value="<?= htmlspecialchars($todayDisplay, ENT_QUOTES, 'UTF-8') ?>" required>
            <button id="fechaPickerButton" class="date-picker-button" type="button" aria-label="Abrir selector de fecha" title="Seleccionar fecha">
              <svg viewBox="0 0 24 24" aria-hidden="true">
                <path d="M7 2v3M17 2v3M3 9h18M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
              </svg>
            </button>
            <input id="fecha" class="date-native-picker" type="date" value="<?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?>" tabindex="-1" aria-hidden="true">
          </div>
        </label>
        <label>Folio
          <input type="text" value="Se genera automáticamente" readonly>
        </label>
      </div>

      <div class="company-summary">
        <div><span>RFC</span><strong>MEG-060608-LQ6</strong></div>
        <div class="company-address"><span>Domicilio</span><strong>Churubusco Norte No. 217, Col. Churubusco, Monterrey, N.L. C.P. 64590</strong></div>
      </div>
    </section>

    <section class="form-section">
      <div class="section-title">
        <span>2</span>
        <div>
          <h2>Datos del proveedor</h2>
          <p>Información fiscal y condiciones de la compra.</p>
        </div>
      </div>

      <div class="form-grid grid-4">
        <label class="span-2">Empresa / Razón social *
          <input id="proveedor" type="text" autocomplete="organization" required placeholder="Nombre o razón social del proveedor">
        </label>
        <label>RFC *
          <input id="rfc" type="text" maxlength="13" required placeholder="RFC del proveedor">
        </label>
        <label>Teléfono
          <input id="telefono" type="tel" placeholder="Teléfono">
        </label>

        <label class="span-2">Domicilio
          <input id="domicilio" type="text" placeholder="Calle, número, colonia">
        </label>
        <label class="span-2">Ciudad y estado
          <input id="ciudadEstado" type="text" placeholder="Ej. Monterrey, Nuevo León">
        </label>
        <label>Condición de pago *
          <input id="condicionPago" type="text" required placeholder="Ej. Pago total / Crédito 30 días">
        </label>
        <label>Modo de pago *
          <select id="modoPago" required>
            <option value="TRANSFERENCIA" selected>Transferencia bancaria</option>
            <option value="EFECTIVO">Efectivo</option>
          </select>
        </label>
        <label>Tiempo de entrega
          <input id="tiempoEntrega" type="text" placeholder="Ej. 5 días hábiles">
        </label>

        <label>Moneda *
          <select id="moneda" required>
            <option value="MXN" selected>MXN · Peso mexicano</option>
            <option value="USD">USD · Dólar estadounidense</option>
          </select>
        </label>
        <label>Tipo de cambio
          <input id="tipoCambio" type="number" min="0" step="0.0001" value="1.0000">
        </label>
      </div>
    </section>

    <section class="form-section">
      <div class="section-heading-row">
        <div class="section-title compact">
          <span>3</span>
          <div>
            <h2>Detalle de la compra</h2>
            <p>Agrega únicamente las partidas necesarias.</p>
          </div>
        </div>
        <button id="btnAddItem" class="secondary-button add-item" type="button">+ Agregar partida</button>
      </div>

      <div class="items-wrap">
        <div class="items-header" aria-hidden="true">
          <span>Cantidad</span><span>Descripción</span><span>Precio unitario</span><span>Importe</span><span></span>
        </div>
        <div id="itemsList" class="items-list"></div>
      </div>
    </section>

    <div class="two-column-layout">
      <section class="form-section banking-section">
        <div class="section-title">
          <span>4</span>
          <div>
            <h2>Datos de pago</h2>
            <p id="paymentDetailsHelp">Información bancaria para el pago al proveedor.</p>
          </div>
        </div>
        <div class="form-grid grid-2">
          <label>Banco
            <input id="banco" type="text" placeholder="Nombre del banco">
          </label>
          <label>No. de cuenta
            <input id="cuenta" type="text" inputmode="numeric" placeholder="Número de cuenta">
          </label>
          <label class="span-2">CLABE
            <input id="clabe" type="text" inputmode="numeric" maxlength="18" placeholder="18 dígitos">
          </label>
        </div>
      </section>

      <section class="form-section totals-section">
        <div class="section-title">
          <span>5</span>
          <div>
            <h2>Impuestos y total</h2>
            <p>Activa solamente los conceptos aplicables.</p>
          </div>
        </div>

        <div class="tax-controls">
          <label class="tax-row active-tax">
            <span><input id="aplicaIva" type="checkbox" checked> Aplicar IVA</span>
            <span class="percent-control"><input id="ivaPct" type="number" min="0" max="100" step="0.01" value="16">%</span>
          </label>
          <label class="tax-row">
            <span><input id="aplicaRetIsr" type="checkbox"> Retención ISR</span>
            <span class="percent-control"><input id="retIsrPct" type="number" min="0" max="100" step="0.01" value="0" disabled>%</span>
          </label>
          <label class="tax-row">
            <span><input id="aplicaRetIva" type="checkbox"> Retención IVA</span>
            <span class="percent-control"><input id="retIvaPct" type="number" min="0" max="100" step="0.01" value="0" disabled>%</span>
          </label>
          <label class="tax-row discount-tax-row">
            <span><input id="aplicaDescuento" type="checkbox"> Aplicar descuento</span>
            <span class="discount-control">
              <select id="descuentoTipo" disabled aria-label="Tipo de descuento">
                <option value="PORCENTAJE" selected>Porcentaje</option>
                <option value="MONTO">Monto fijo</option>
              </select>
              <input id="descuentoValor" type="number" min="0" step="0.01" value="0" disabled aria-label="Valor del descuento">
              <span id="descuentoUnidad">%</span>
            </span>
          </label>
        </div>

        <div class="totals-card">
          <div><span>Subtotal</span><strong id="subtotal">$0.00</strong></div>
          <div><span>IVA</span><strong id="iva">$0.00</strong></div>
          <div><span>Retención ISR</span><strong id="retIsr">$0.00</strong></div>
          <div><span>Retención IVA</span><strong id="retIva">$0.00</strong></div>
          <div><span id="descuentoResumenLabel">Descuento</span><strong id="descuento">$0.00</strong></div>
          <div class="grand-total"><span>TOTAL</span><strong id="total">$0.00</strong></div>
        </div>
      </section>
    </div>

    <section class="form-section requester-section">
      <div class="section-title">
        <span>6</span>
        <div>
          <h2>Solicitante</h2>
          <p>La información se toma automáticamente de la sesión activa del Portal.</p>
        </div>
      </div>
      <div class="requester-card">
        <div class="avatar"><?= htmlspecialchars(strtoupper(substr($name !== '' ? $name : 'U', 0, 1)), ENT_QUOTES, 'UTF-8') ?></div>
        <div>
          <strong><?= $name ?></strong>
          <span><?= $email ?></span>
        </div>
        <span class="locked-pill">Automático</span>
      </div>
    </section>

    <section class="form-section">
      <div class="section-title">
        <span>7</span>
        <div>
          <h2>Observaciones</h2>
          <p>Este texto se incluirá únicamente en el cuerpo del correo. No se guarda en SharePoint ni aparece en el PDF.</p>
        </div>
      </div>
      <label>Observaciones para Finanzas
        <textarea id="observaciones" rows="4" placeholder="Ej. Favor de programar el pago antes del viernes."></textarea>
      </label>
    </section>

    <section class="form-section">
      <div class="section-title">
        <span>8</span>
        <div>
          <h2>Adjuntos</h2>
          <p>Los archivos se guardarán con la ODC en SharePoint para que Finanzas pueda revisarlos durante la autorización.</p>
        </div>
      </div>
      <label class="attachment-upload">
        <span>Documentos e imágenes</span>
        <input id="attachments" name="attachments[]" type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.zip">
        <small>Hasta 5 archivos · máximo 10 MB por archivo.</small>
      </label>
      <div id="attachmentList" class="attachment-list">Sin archivos seleccionados.</div>
    </section>

    <section class="form-actions-panel">
      <div class="form-status">
        <strong>Orden de Compra</strong>
        <span id="formStatus">Captura una partida para calcular el total.</span>
      </div>
      <div class="form-actions">
        <button id="btnDraft" class="secondary-button" type="button" <?= $editMode?'hidden style="display:none"':'' ?>>Guardar borrador</button>
        <button id="btnPreview" class="secondary-button" type="button">Vista previa PDF</button>
        <button id="btnTestEmail" class="primary-button" type="button"><?= $editMode?'Guardar cambios y reenviar':(is_array($initialDraft) && strtoupper((string)($initialDraft['estado']??''))==='RECHAZADA'?'Reenviar a autorización':'Enviar a autorización') ?></button>
      </div>
    </section>
  </form>
</main>

<div id="previewModal" class="modal" hidden>
  <div class="modal-backdrop" data-close-modal></div>
  <section class="modal-card" role="dialog" aria-modal="true" aria-labelledby="previewTitle">
    <div class="modal-header">
      <div>
        <span class="status-pill">VISTA PREVIA</span>
        <h2 id="previewTitle">Orden de Compra</h2>
      </div>
      <button class="modal-close" type="button" aria-label="Cerrar" data-close-modal>×</button>
    </div>
    <div id="previewContent" class="pdf-preview"></div>
    <div class="modal-actions">
      <button class="secondary-button" type="button" data-close-modal>Cerrar</button>
    </div>
  </section>
</div>

<script>
window.ODC_CONTEXT = <?= json_encode([
    'user' => ['name' => html_entity_decode($name), 'email' => html_entity_decode($email)],
    'prototype' => $prototypeMode,
    'csrf' => $prototypeMode ? '' : (string)($_SESSION['ordenes_csrf'] ?? ''),
    'itemId' => is_array($saveResult) ? (int)($saveResult['itemId'] ?? 0) : 0,
    'folio' => is_array($saveResult) ? (string)($saveResult['folio'] ?? '') : '',
    'saveOk' => is_array($saveResult),
    'saveError' => $saveError,
    'mailOk' => is_array($mailResult),
    'mailError' => $mailError,
    'mailRecipient' => is_array($mailResult) ? (string)($mailResult['recipient'] ?? '') : '',
    'mailItemId' => is_array($mailPayload) ? (int)($mailPayload['itemId'] ?? 0) : 0,
    'mailFolio' => is_array($mailPayload) ? (string)($mailPayload['folio'] ?? '') : '',
    'initialDraft' => is_array($initialDraft) ? $initialDraft : null,
    'editMode' => $editMode,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script src="assets/js/quote-scan.js?v=20261127-4"></script>
<script src="assets/js/app.js?v=20261127-escaner-1"></script>
</body>
</html>
