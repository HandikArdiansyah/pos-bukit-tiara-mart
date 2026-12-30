<?php
require __DIR__ . '/src/bootstrap.php';

$u = \App\Core\Auth::user();
redirect($u ? \App\Core\Auth::home($u['role']) : 'login.php');
