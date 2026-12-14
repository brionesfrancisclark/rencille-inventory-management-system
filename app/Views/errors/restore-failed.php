<?php /** A restore failed and the data from before could not be put back yet. Expects: $safety (file name). */ ?>
<h1 class="h4 mb-3"><i class="bi bi-database-x" aria-hidden="true"></i> The restore failed</h1>
<p>The backup could not be restored, and putting back the data from before did not work yet.</p>
<p><strong>Your data is not lost.</strong> It is complete in this file:<br>
    <code class="backup-path">storage\backups\<?= e($safety) ?></code></p>
<p>Check that MySQL is running in the XAMPP Control Panel and that the disk is not full, then press <strong>Try again</strong>: the system puts the data back by itself.
    If this page stays, copy the file above to a flash drive and ask for help. Do not delete anything.</p>
<a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Try again</a>
