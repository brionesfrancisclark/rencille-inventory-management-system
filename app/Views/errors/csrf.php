<?php /** A POST without a valid CSRF token (an old form, or a request from another site): refused, nothing changed. */ ?>
<h1 class="h4 mb-3"><i class="bi bi-shield-exclamation" aria-hidden="true"></i> This form has expired</h1>
<p>The form was open too long, or it was not sent from this system. <strong>Nothing was changed.</strong></p>
<a class="btn btn-primary" href="<?= e(url('index.php')) ?>">Go back to RENCILLE</a>
