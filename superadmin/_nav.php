<?php
/**
 * Shared Super Admin Console navigation (completely separate from Teacher Admin).
 */
$saActive = $saActive ?? '';
$items = [
    'dashboard'   => ['Overview',          'superadmin/dashboard.php',   'bi-speedometer2'],
    'corrections' => ['Answer Corrections','superadmin/corrections.php', 'bi-pencil-square'],
    'retakes'     => ['Retake Overrides',  'superadmin/retakes.php',     'bi-arrow-repeat'],
    'test_lab'    => ['Test Lab',          'superadmin/test-lab.php',    'bi-flask'],
    'settings'    => ['Exam Settings',     'superadmin/settings.php',    'bi-sliders'],
    'teachers'    => ['Teacher Accounts',  'superadmin/teachers.php',    'bi-person-badge'],
    'audit'       => ['Audit & Security',  'superadmin/audit-logs.php',  'bi-journal-lock'],
    'mfa'         => ['MFA Security',      'superadmin/mfa.php',         'bi-shield-check'],
];
?>
<nav class="dypp-sa-subnav" aria-label="Super Admin navigation">
  <div class="container">
    <ul class="nav flex-nowrap overflow-auto">
      <?php foreach ($items as $k => [$label, $url, $icon]): ?>
        <li class="nav-item">
          <a class="nav-link <?= $saActive === $k ? 'active' : '' ?>" href="<?= e(base_url($url)) ?>">
            <i class="bi <?= e($icon) ?> me-1"></i><?= e($label) ?>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</nav>
