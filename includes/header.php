<?php
require_once __DIR__ . '/auth.php';
$current = current_user();
$pageTitle = $pageTitle ?? APP_PLATFORM;
$activeNav = $activeNav ?? '';
$isSuperAdminView = !empty($isSuperAdminView);
$isExamFocus = !empty($isExamFocus);
?><!doctype html>
<html lang="en" data-bs-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="description" content="<?= e(APP_TAGLINE) ?>">
<meta name="author" content="<?= e(APP_DEVELOPER) ?>">
<meta name="theme-color" content="#8B1020">
<title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
<link rel="icon" type="image/jpeg" href="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<link href="<?= e(base_url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="<?= $isExamFocus ? 'exam-focus-mode' : '' ?>">
<a href="#mainContent" class="skip-link">Skip to main content</a>

<?php if ($isSuperAdminView): ?>
<header class="dypp-sa-topbar sticky-top">
  <div class="container py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
    <div class="d-flex align-items-center gap-3">
      <a href="<?= e(base_url('superadmin/dashboard.php')) ?>" class="dypp-logo-wrap text-decoration-none">
        <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:36px">
      </a>
      <span class="dypp-sa-badge"><i class="bi bi-shield-lock-fill"></i> Super Admin Console</span>
    </div>
    <div class="d-flex align-items-center gap-2">
      <button class="btn btn-outline-light btn-sm" id="themeToggle" type="button" title="Toggle theme"><i class="bi bi-moon-stars"></i></button>
      <?php if ($current): ?>
        <span class="small text-white-50 d-none d-md-inline"><?= e($current['email'] ?: $current['name']) ?></span>
        <a class="btn btn-gold btn-sm" href="<?= e(base_url('logout.php')) ?>"><i class="bi bi-box-arrow-right"></i> Sign out</a>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php elseif ($isExamFocus): ?>
<div class="dypp-topbar" aria-hidden="true"></div>
<header class="dypp-navbar">
  <div class="container d-flex justify-content-between align-items-center gap-2">
    <div class="d-flex align-items-center gap-2">
      <span class="dypp-logo-wrap">
        <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:34px">
      </span>
      <span class="d-none d-md-inline small text-muted border-start ps-2 ms-1">
        <?= e($pageTitle) ?>
      </span>
    </div>
    <div class="small text-muted">
      <?php if ($current): ?>
        <strong class="text-body"><?= e($current['name']) ?></strong>
        <?php if (!empty($current['roll_no'])): ?> &middot; Roll: <strong class="text-body tabular-nums"><?= e($current['roll_no']) ?></strong><?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
</header>
<?php else: ?>
<div class="dypp-topbar" aria-hidden="true"></div>
<nav class="navbar navbar-expand-lg sticky-top dypp-navbar" aria-label="Main navigation">
  <div class="container">
    <a class="navbar-brand d-flex align-items-center gap-2 py-0" href="<?= e(base_url($current ? ($current['role'] === 'student' ? 'dashboard.php' : 'admin/dashboard.php') : 'index.php')) ?>">
      <span class="dypp-logo-wrap">
        <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img">
      </span>
      <span class="d-none d-xl-inline-block border-start ps-2 ms-1 text-dark small fw-semibold" style="line-height:1.2">
        DY Patil Polytechnic<br><span class="text-muted fw-normal" style="font-size:0.75rem">Online Examination System</span>
      </span>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navMain" aria-controls="navMain" aria-expanded="false" aria-label="Toggle navigation">
      <span class="navbar-toggler-icon"></span>
    </button>
    <div class="collapse navbar-collapse" id="navMain">
      <ul class="navbar-nav ms-auto align-items-lg-center gap-lg-1">
        <?php if ($current && $current['role'] === 'student'): ?>
          <li class="nav-item"><a class="nav-link <?= $activeNav==='dashboard'?'active':'' ?>" href="<?= e(base_url('dashboard.php')) ?>"><i class="bi bi-grid me-1"></i>Dashboard</a></li>
          <li class="nav-item"><a class="nav-link <?= $activeNav==='exams'?'active':'' ?>" href="<?= e(base_url('exams.php')) ?>"><i class="bi bi-journal-text me-1"></i>Examination</a></li>
          <li class="nav-item"><a class="nav-link <?= $activeNav==='account'?'active':'' ?>" href="<?= e(base_url('profile.php')) ?>"><i class="bi bi-person-gear me-1"></i>Account Management</a></li>
          <li class="nav-item ms-lg-2"><a class="btn btn-outline-danger btn-sm" href="<?= e(base_url('logout.php')) ?>"><i class="bi bi-box-arrow-right me-1"></i>Sign out</a></li>
        <?php elseif ($current && is_teacher_role($current['role'])): ?>
          <li class="nav-item"><a class="nav-link active" href="<?= e(base_url('admin/dashboard.php')) ?>"><i class="bi bi-easel2 me-1"></i>Teacher Admin</a></li>
          <li class="nav-item ms-lg-2"><a class="btn btn-outline-danger btn-sm" href="<?= e(base_url('logout.php')) ?>"><i class="bi bi-box-arrow-right me-1"></i>Sign out</a></li>
        <?php else: ?>
          <li class="nav-item"><a class="nav-link" href="<?= e(base_url('index.php#guidelines')) ?>">Instructions</a></li>
          <li class="nav-item ms-lg-2"><a class="btn btn-outline-primary btn-sm" href="<?= e(base_url('login.php')) ?>">Student Sign In</a></li>
          <?php if (is_registration_open()): ?>
            <li class="nav-item ms-lg-1"><a class="btn btn-primary btn-sm" href="<?= e(base_url('register.php')) ?>">Register</a></li>
          <?php endif; ?>
        <?php endif; ?>
      </ul>
    </div>
  </div>
</nav>
<?php endif; ?>

<main id="mainContent" class="dypp-main">
<?php if ($msg = flash('success')): ?>
  <div class="container mt-3">
    <div class="alert alert-success alert-dismissible fade show d-flex align-items-center gap-2 anim-pop" role="alert">
      <i class="bi bi-check-circle-fill"></i>
      <div><?= e($msg) ?></div>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  </div>
<?php endif; ?>
<?php if ($msg = flash('error')): ?>
  <div class="container mt-3">
    <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center gap-2 anim-pop" role="alert">
      <i class="bi bi-exclamation-triangle-fill"></i>
      <div><?= e($msg) ?></div>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  </div>
<?php endif; ?>
<?php if ($msg = flash('warning')): ?>
  <div class="container mt-3">
    <div class="alert alert-warning alert-dismissible fade show d-flex align-items-center gap-2" role="alert">
      <i class="bi bi-shield-exclamation"></i>
      <div><?= e($msg) ?></div>
      <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
  </div>
<?php endif; ?>
