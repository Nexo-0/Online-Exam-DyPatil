</main>
<?php if (empty($isExamFocus)): ?>
<footer class="dypp-footer mt-5 pt-4 pb-3">
  <div class="container">
    <div class="row g-3 align-items-center">
      <div class="col-md-7">
        <div class="d-flex flex-wrap align-items-center gap-3">
          <span class="dypp-logo-wrap">
            <img src="<?= e(base_url('assets/img/DYPatilLogo.jpeg')) ?>" alt="DY Patil Polytechnic, Ambi" class="dypp-logo-img" style="height:32px">
          </span>
          <div class="small text-muted-footer">
            <strong class="text-white">DY Patil Polytechnic, Ambi</strong><br>
            Online Examination Management System
          </div>
        </div>
      </div>
      <div class="col-md-5 text-md-end small text-muted-footer">
        Academic Year <?= e(APP_ACADEMIC_YEAR) ?> &middot; Supervised Laboratory Examination Portal
        <div class="mt-1">&copy; <?= date('Y') ?> DY Patil Polytechnic, Ambi &middot; Developed by <?= e(APP_DEVELOPER) ?></div>
      </div>
    </div>
  </div>
</footer>
<?php endif; ?>
<script src="<?= e(base_url('assets/js/app.js')) ?>"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" defer></script>
<?php if (!empty($loadChartJs) && empty($isExamFocus)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js" defer></script>
<?php endif; ?>
</body>
</html>
