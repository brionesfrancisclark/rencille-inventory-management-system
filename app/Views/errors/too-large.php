<?php /** An upload larger than PHP's limit; PHP drops the whole form. Expects: $limit (bytes). */ ?>
<h1 class="h4 mb-3"><i class="bi bi-file-earmark-x" aria-hidden="true"></i> This file is too large</h1>
<p>The upload form accepts files up to <strong><?= e(file_size($limit)) ?></strong>. <strong>Nothing was changed.</strong></p>
<p>For a larger backup, copy the file into the folder <code class="backup-path">storage\backups</code> of this system without changing its name. It then appears in the list of backups.</p>
<a class="btn btn-primary" href="<?= e(url('backup/index.php')) ?>">Back to Backup &amp; Restore</a>
