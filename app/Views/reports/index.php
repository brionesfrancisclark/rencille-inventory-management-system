<?php
/** Reports (docs/PLAN.md Section 10): one card per report R1-R8 the account may open (update 0004). */
use App\Core\ReportPage;
?>
<div class="row g-3">
    <?php foreach (ReportPage::REPORTS as $key => [$no, $title, $path, $icon, $text]): ?>
        <?php if (!can(ReportPage::PERMISSIONS[$key])) { continue; } ?>
        <div class="col-12 col-md-6 col-xl-4">
            <div class="card h-100 report-card">
                <div class="card-body">
                    <h2 class="card-title"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i> <a class="stretched-link" href="<?= e(url($path)) ?>"><?= e($title) ?></a> <span class="cell-note d-inline"><?= e($no) ?></span></h2>
                    <p class="mb-0 text-body-secondary"><?= e($text) ?></p>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php if (can('reports.print')): ?>
<p class="small text-body-secondary mt-3 mb-0">Every report has a Print button. In the print window you can also choose “Save as PDF”.</p>
<?php endif; ?>
