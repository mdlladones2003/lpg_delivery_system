<?php
function sendMail($to, $subject, $message) {
    mail($to, $subject, $message);
}