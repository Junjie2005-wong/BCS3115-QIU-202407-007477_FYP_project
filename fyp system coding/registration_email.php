<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

function send_registration_pending_email(string $recipientEmail, string $recipientName): void
{
    $senderEmail = getenv('TAEKWONDO_SMTP_USER');
    $senderPassword = getenv('TAEKWONDO_SMTP_PASSWORD');
    if (!$senderEmail || !$senderPassword) {
        throw new RuntimeException('Gmail SMTP credentials are not configured.');
    }

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Email dependencies are missing. Run composer install.');
    }
    require_once $autoload;

    $mailer = new PHPMailer(true);
    $mailer->isSMTP();
    $mailer->Host = 'smtp.gmail.com';
    $mailer->SMTPAuth = true;
    $mailer->Username = $senderEmail;
    $mailer->Password = $senderPassword;
    $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = 587;
    $mailer->CharSet = 'UTF-8';
    $mailer->setFrom($senderEmail, 'Taekwondo Management');
    $mailer->addAddress($recipientEmail, $recipientName);
    $mailer->Subject = 'Student registration received';
    $mailer->Body = "Hello {$recipientName},\n\n"
        . "Your student registration has been received and is waiting for staff approval. "
        . "You will be able to sign in after your account is approved.\n\n"
        . "If you did not submit this registration, please contact the academy.";
    $mailer->send();
}
