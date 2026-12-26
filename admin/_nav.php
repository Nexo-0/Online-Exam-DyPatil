<?php
/**
 * Shared Teacher Admin sub-navigation bar.
 * Note: Super Admin Console is strictly separate and never linked here.
 */
$adminActive = $adminActive ?? '';
$items = [
    'dashboard'   => ['Overview',      'admin/dashboard.php',        'bi-speedometer2'],
    'subjects'    => ['Subjects',      'admin/subjects.php',         'bi-book'],
    'quizzes'     => ['Exams',         'admin/quizzes.php',          'bi-journal-text'],
    'master_bank' => ['Question Bank', 'admin/master-bank.php',      'bi-check2-square'],
    'import'      => ['CSV Import',    'admin/import-questions.php', 'bi-upload'],
    'users'       => ['Students',      'admin/users.php',            'bi-people'],
    'incidents'   => ['Incidents',     'admin/incidents.php',        'bi-eye'],
    'attempts'    => ['Results',       'admin/attempts.php',         'bi-clipboard-data'],
    'retakes'     => ['Retakes',       'admin/retakes.php',          'bi-arrow-repeat'],
    'analytics'   => ['Analytics',     'admin/analytics.php',        'bi-graph-up-arrow'],
];
?>
<nav class="dypp-subnav" aria-label="Teacher Admin navigation">
  <div class="container">
    <ul class="nav flex-nowrap overflow-auto">
      <?php foreach ($items as $k => [$label, $url, $icon]): ?>
        <li class="nav-item">
          <a class="nav-link <?= $adminActive === $k ? 'active' : '' ?>" href="<?= e(base_url($url)) ?>">
            <i class="bi <?= e($icon) ?> me-1"></i><?= e($label) ?>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</nav>
