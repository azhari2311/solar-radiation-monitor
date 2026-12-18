<?php
require_once __DIR__ . '/auth_utama.php';
keluarSesi();
header('Location: login.php');
exit;
