<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . '/config.php';
require_roles(['admin', 'coach']);
header('Location: students.php');
exit;
