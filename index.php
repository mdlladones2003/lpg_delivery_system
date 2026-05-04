<?php
require_once "config/config.php";
require_once "includes/functions.php";

$page = $_GET['page'] ?? 'home';

switch ($page) {
    case 'login_as':
        include "pages/auth/login_as.php";
        break;
    default:
        include "pages/home.php";
        break;
}
