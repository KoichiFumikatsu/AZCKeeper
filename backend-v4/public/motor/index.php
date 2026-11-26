<?php
declare(strict_types=1);
// Motor (docs/superpowers/specs/2026-11-25-keeper-motor-design.md): entrada única del panel nuevo. La pantalla la abre
// assets/motor/ruta.js según la dirección (#/personas, #/p/empresa/persona). Misma sesión y misma API del panel actual.
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
$assets = dirname(__DIR__) . '/assets';
$imports = [];
foreach ([...glob($assets . '/*.js'), ...glob($assets . '/motor/*.js')] as $file) {
    $path = '/assets/' . substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $assets)) + 1);
    $imports[$path] = $path . '?v=' . filemtime($file);
}
$importMap = json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES);
$importHash = base64_encode(hash('sha256', $importMap, true));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'sha256-$importHash'; style-src 'self'; img-src 'self' https:; connect-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
require_once dirname(__DIR__) . '/partials/brand.php';
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<title>Personas, <?= $e($brand['name']) ?></title>
<link rel="icon" href="/assets/brand/favicon.ico">
<link rel="stylesheet" href="/assets/motor/motor.css?v=<?= filemtime($assets . '/motor/motor.css') ?>">
<script type="importmap"><?= $importMap ?></script>
<script type="module" src="<?= $e($imports['/assets/motor/ruta.js']) ?>"></script>
</head>
<body data-page="motor" data-marca="<?= $e($brand['name']) ?>">
<a class="skip" href="#main">Saltar al contenido</a>
<header>
  <img src="<?= $e($brand['logo'] ?? '/assets/brand/logo-main.png') ?>" alt="<?= $e($brand['name']) ?>">
  <nav aria-label="Principal"><a id="nav-personas" href="#/personas">Personas</a><a id="nav-equipos" href="#/equipos">Equipos</a><a id="nav-modulos" href="#/modulos">Módulos</a></nav>
  <label class="empresa" id="caja-empresa" hidden>Empresa <select id="empresa"></select></label>
  <label class="empresa" id="caja-firma" hidden>Firma <select id="firma"></select></label>
  <a class="tucuenta" href="/">Panel actual</a>
  <button class="tucuenta" id="salir" type="button">Salir</button>
</header>
<main id="main" tabindex="-1"><p class="cargando" role="status">Cargando…</p></main>
<noscript><p>Activa JavaScript para usar Keeper.</p></noscript>
</body>
</html>
