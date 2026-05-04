<?php
    require_once(__DIR__ . "/../../config/config.php");

    // Destroy session completely
    $_SESSION = [];
    session_destroy();

    header("Location: " . BASE_URL . "pages/home.php");
    exit();