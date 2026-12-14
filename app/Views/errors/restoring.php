<?php /** A restore is running: no other page may work with the data until it has finished. */ ?>
<h1 class="h4 mb-3"><i class="bi bi-hourglass-split" aria-hidden="true"></i> A backup is being restored</h1>
<p>RENCILLE Inventory is replacing its data with a backup. This can take a few minutes. <strong>Do not turn off this computer.</strong></p>
<p>What you just did was not saved. Wait a moment, then try again.</p>
<a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Try again</a>
