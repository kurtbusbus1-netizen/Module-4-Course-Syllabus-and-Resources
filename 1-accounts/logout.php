<?php
// What this file does: Safely logs out the signed-in user via POST with CSRF check and redirects to Login.
// Who can use it: Any signed-in user.
// What it uses: shared/bootstrap.php, verify_csrf(), and logout_user().
require __DIR__ . '/../shared/bootstrap.php';

if (is_post()) {
    verify_csrf();
    logout_user();
    session_start();
    flash('ok', 'You have been signed out safely.');
}

redirect('1-accounts/login.php');
