<?php
/**
 * Super Admin — System Safety Limits & Authorised Policy Override Workflow.
 *
 * Policies are configured independently per examination by Teacher Admin during
 * creation. Global settings here hold HARD SAFETY LIMITS only and never silently
 * override an individual examination's configured policies.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/functions.php';

$sa = require_super_admin();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'update_quiz_threshold') {
        $quizId   = (int) ($_POST['quiz_id'] ?? 0);
        $newPass  = max(0, min(100, (int) ($_POST['passing_percent'] ?? 50)));
        $newMaxSw = max(0, min(50, (int) ($_POST['max_tab_switches'] ?? 3)));
        $newMaxAt = max(0, min(50, (int) ($_POST['max_attempts'] ?? 1)));
        $policy   = in_array($_POST['integrity_policy'] ?? '', ['log', 'warn', 'flag', 'auto_submit'], true) ? $_POST['integrity_policy'] : 'warn';
        $allowRR  = isset($_POST['allow_retake_requests']) ? 1 : 0;
        $reason   = clean_string($_POST['reason'] ?? 'Super Admin authorised override', 255);

        $old = $pdo->prepare('SELECT * FROM quizzes WHERE id = ? LIMIT 1');
        $old->execute([$quizId]);
        $row = $old->fetch();
        if ($row) {
            $pdo->prepare('UPDATE quizzes SET passing_percent = ?, max_tab_switches = ?, max_attempts = ?, integrity_policy = ?, allow_retake_requests = ? WHERE id = ?')
                ->execute([$newPass, $newMaxSw, $newMaxAt, $policy, $allowRR, $quizId]);

            if (db_has_table('quiz_config_history')) {
                $track = [
                    'passing_percent'       => [(string) $row['passing_percent'], (string) $newPass],
                    'max_tab_switches'      => [(string) ($row['max_tab_switches'] ?? 3), (string) $newMaxSw],
                    'max_attempts'          => [(string) ($row['max_attempts'] ?? 1), (string) $newMaxAt],
                    'integrity_policy'      => [(string) ($row['integrity_policy'] ?? 'warn'), $policy],
                    'allow_retake_requests' => [(string) ($row['allow_retake_requests'] ?? 1), (string) $allowRR],
                ];
                $hIns = $pdo->prepare('INSERT INTO quiz_config_history (quiz_id, field_name, old_value, new_value, reason, changed_by) VALUES (?,?,?,?,?,?)');
                foreach ($track as $fn => [$ov, $nv]) {
                    if ($ov !== $nv) {
                        $hIns->execute([$quizId, $fn, $ov, $nv, $reason, $sa['id']]);
                    }
                }
            }
            audit_log($sa, 'quiz_policy_override', 'quiz', $quizId,
                ['passing_percent' => $row['passing_percent'], 'max_attempts' => $row['max_attempts'] ?? 1, 'max_tab_switches' => $row['max_tab_switches'] ?? 3, 'policy' => $row['integrity_policy'] ?? 'warn', 'allow_retake_requests' => $row['allow_retake_requests'] ?? 1],
                ['passing_percent' => $newPass, 'max_attempts' => $newMaxAt, 'max_tab_switches' => $newMaxSw, 'policy' => $policy, 'allow_retake_requests' => $allowRR],
                $reason
            );
            flash('success', 'Authorised policy override saved and logged.');
        }
        redirect('superadmin/settings.php');
    }

    if ($action === 'update_globals') {
        $minDur = max(1, min(300, (int) ($_POST['min_duration_minutes'] ?? 1)));
        $maxDur = max($minDur, min(480, (int) ($_POST['max_duration_minutes'] ?? 480)));
        set_setting('min_duration_minutes', (string) $minDur, (int) $sa['id']);
        set_setting('max_duration_minutes', (string) $maxDur, (int) $sa['id']);
        audit_log($sa, 'safety_limits_updated', 'settings', null, null, ['min_duration_minutes' => $minDur, 'max_duration_minutes' => $maxDur]);
        flash('success', 'System hard safety limits updated.');
        redirect('superadmin/settings.php');
    }
}

$quizzes = $pdo->query('SELECT * FROM quizzes ORDER BY is_archived ASC, title ASC')->fetchAll();
$hist = db_has_table('quiz_config_history')
    ? $pdo->query('SELECT h.*, q.title, u.name AS actor_name FROM quiz_config_history h JOIN quizzes q ON q.id = h.quiz_id LEFT JOIN users u ON u.id = h.changed_by ORDER BY h.created_at DESC LIMIT 20')->fetchAll()
    : [];

$isSuperAdminView = true;
$pageTitle = 'Super Admin · Policy Overrides';
include __DIR__ . '/../includes/header.php';
$saActive = 'settings';
include __DIR__ . '/_nav.php';
?>
<div class="container">
  <div class="page-header">
    <div>
      <div class="dypp-eyebrow mb-1">Governance &amp; Safety Bounds</div>
      <h2 class="mb-0">Exam Policy Overrides &amp; Safety Limits</h2>
      <p class="text-muted small mb-0">Individual exam policies are configured on each exam during creation. Global settings only define hard safety limits and never silently override exams.</p>
    </div>
  </div>

  <div class="card p-4 mb-4">
    <h5 class="fw-bold mb-3">System Hard Safety Limits (Duration Bounds)</h5>
    <form method="post" class="row g-3 align-items-end">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_globals">
      <div class="col-md-3">
        <label class="form-label">Min Allowed Duration (min)</label>
        <input type="number" class="form-control" name="min_duration_minutes" min="1" max="300" value="<?= e(get_setting('min_duration_minutes', '1')) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label">Max Allowed Duration (min)</label>
        <input type="number" class="form-control" name="max_duration_minutes" min="10" max="480" value="<?= e(get_setting('max_duration_minutes', '480')) ?>">
      </div>
      <div class="col-md-3">
        <button type="submit" class="btn btn-charcoal w-100">Save Safety Limits</button>
      </div>
    </form>
  </div>

  <div class="card overflow-hidden mb-4">
    <div class="card-header fw-bold">Authorised Per-Examination Policy Overrides</div>
    <div class="table-responsive">
      <table class="table align-middle mb-0">
        <thead><tr><th>Examination</th><th>Pass %</th><th>Max Att.</th><th>Warn</th><th>Policy</th><th class="text-center">Retakes</th><th>Audit Note</th><th></th></tr></thead>
        <tbody>
          <?php foreach ($quizzes as $q): ?>
            <tr>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_quiz_threshold">
                <input type="hidden" name="quiz_id" value="<?= (int) $q['id'] ?>">
                <td class="fw-semibold">
                  <?= e($q['title']) ?>
                  <?php if (!empty($q['is_archived'])): ?><span class="badge bg-dark ms-1">Archived</span><?php endif; ?>
                </td>
                <td style="width:88px"><input type="number" class="form-control form-control-sm" name="passing_percent" min="0" max="100" value="<?= (int) $q['passing_percent'] ?>"></td>
                <td style="width:88px"><input type="number" class="form-control form-control-sm" name="max_attempts" min="0" max="50" value="<?= (int) ($q['max_attempts'] ?? 1) ?>" title="0 = unlimited"></td>
                <td style="width:82px"><input type="number" class="form-control form-control-sm" name="max_tab_switches" min="0" max="50" value="<?= (int) ($q['max_tab_switches'] ?? 3) ?>"></td>
                <td style="width:145px">
                  <select class="form-select form-select-sm" name="integrity_policy">
                    <?php foreach (['log' => 'Log only', 'warn' => 'Warn', 'flag' => 'Warn & Flag', 'auto_submit' => 'Auto-submit'] as $k => $l): ?>
                      <option value="<?= $k ?>" <?= ($q['integrity_policy'] ?? 'warn') === $k ? 'selected' : '' ?>><?= $l ?></option>
                    <?php endforeach; ?>
                  </select>
                </td>
                <td class="text-center"><input type="checkbox" class="form-check-input" name="allow_retake_requests" value="1" <?= !isset($q['allow_retake_requests']) || !empty($q['allow_retake_requests']) ? 'checked' : '' ?>></td>
                <td><input class="form-control form-control-sm" name="reason" placeholder="Override note"></td>
                <td><button type="submit" class="btn btn-sm btn-primary">Override</button></td>
              </form>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <?php if ($hist): ?>
    <div class="card overflow-hidden">
      <div class="card-header fw-bold">Policy Override History</div>
      <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
          <thead><tr><th>When</th><th>Exam</th><th>Field</th><th>Change</th><th>Actor</th><th>Note</th></tr></thead>
          <tbody>
            <?php foreach ($hist as $h): ?>
              <tr>
                <td class="small text-muted tabular-nums"><?= e(date('d M Y, H:i', strtotime($h['created_at']))) ?></td>
                <td class="small"><?= e($h['title']) ?></td>
                <td class="small"><code><?= e($h['field_name']) ?></code></td>
                <td class="small"><?= e($h['old_value']) ?> &rarr; <strong><?= e($h['new_value']) ?></strong></td>
                <td class="small"><?= e($h['actor_name'] ?: '—') ?></td>
                <td class="small"><?= e($h['reason'] ?: '—') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
