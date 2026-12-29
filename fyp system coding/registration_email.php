<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/config.php';

function build_gmail_mailer(): PHPMailer
{
    $smtp = smtp_mail_config();
    if (!$smtp['configured']) {
        throw new RuntimeException('Gmail SMTP credentials are not configured. Set them in Account Settings (Admin) or smtp.local.ini.');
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
    $mailer->Username = $smtp['user'];
    $mailer->Password = $smtp['password'];
    $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mailer->Port = 587;
    $mailer->Timeout = 15;
    $mailer->CharSet = 'UTF-8';

    $caCandidates = [
        trim((string) ini_get('curl.cainfo')),
        trim((string) ini_get('openssl.cafile')),
        'C:\\xampp\\apache\\bin\\curl-ca-bundle.crt',
        'C:\\xampp\\php\\extras\\ssl\\cacert.pem',
    ];
    foreach ($caCandidates as $caPath) {
        if ($caPath !== '' && is_file($caPath) && is_readable($caPath)) {
            $mailer->SMTPOptions = [
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'cafile' => $caPath,
                ],
            ];
            break;
        }
    }

    $mailer->setFrom($smtp['user'], 'Taekwondo Management System');
    return $mailer;
}

function render_portal_email_html(string $badge, string $title, string $bodyHtml, string $accentColor = '#b88919'): string
{
    $safeBadge = htmlspecialchars($badge, ENT_QUOTES, 'UTF-8');
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html><body style="margin:0;padding:24px;background:#f5f4f0;font-family:Segoe UI,Arial,sans-serif;color:#1f2430">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e2d9;border-top:5px solid ' . $accentColor . ';border-radius:14px;overflow:hidden">'
        . '<tr><td style="padding:26px 28px 18px;background:#16171b;color:#f4f2ec">'
        . '<div style="font-size:11px;letter-spacing:1.8px;font-weight:800;color:#e0bf69;text-transform:uppercase">' . $safeBadge . '</div>'
        . '<div style="margin-top:6px;font-size:20px;font-weight:800;color:#ffffff">' . $safeTitle . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:24px 28px;font-size:14px;line-height:1.65;color:#1f2430">'
        . $bodyHtml
        . '<hr style="margin:22px 0 14px;border:0;border-top:1px solid #e5e2d9">'
        . '<div style="font-size:12px;color:#666e7d">Taekwondo Student Management System · Academy Security Notification</div>'
        . '</td></tr></table></body></html>';
}

function send_registration_pending_email(string $recipientEmail, string $recipientName): void
{
    $mailer = build_gmail_mailer();
    $mailer->addAddress($recipientEmail, $recipientName);
    $mailer->Subject = 'Student registration received';
    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $mailer->isHTML(true);
    $mailer->Body = render_portal_email_html(
        'STUDENT REGISTRATION',
        'Registration Received',
        "<p>Hello <strong>{$safeName}</strong>,</p>"
        . '<p>Your student registration has been received and is waiting for academy staff approval. You will be able to sign in once your account is approved.</p>'
        . '<p style="color:#666e7d;font-size:13px">If you did not submit this registration, please contact the academy.</p>'
    );
    $mailer->AltBody = "Hello {$recipientName},\n\n"
        . "Your student registration has been received and is waiting for staff approval. "
        . "You will be able to sign in after your account is approved.\n\n"
        . "If you did not submit this registration, please contact the academy.";
    $mailer->send();
}

function send_password_reset_otp_email(string $recipientEmail, string $recipientName, string $otp, int $expiresMinutes = OTP_EXPIRY_MINUTES): void
{
    $mailer = build_gmail_mailer();
    $mailer->addAddress($recipientEmail, $recipientName);
    $mailer->Subject = 'Your Password Reset Verification Code (OTP)';
    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $spacedOtp = htmlspecialchars(implode(' ', str_split($otp)), ENT_QUOTES, 'UTF-8');
    $mailer->isHTML(true);
    $mailer->Body = render_portal_email_html(
        'IDENTITY VERIFICATION',
        'Password Reset OTP Code',
        "<p>Hello <strong>{$safeName}</strong>,</p>"
        . '<p>We received a request to reset the password for your Taekwondo Student Management System account. Please verify your identity using the one-time code below:</p>'
        . '<div style="margin:20px 0;padding:18px;text-align:center;background:#fbf6e8;border:2px dashed #b88919;border-radius:12px">'
        . '<div style="font-size:11px;font-weight:800;letter-spacing:1.4px;color:#8e6710;text-transform:uppercase">ONE-TIME VERIFICATION CODE</div>'
        . "<div style=\"margin-top:6px;font-size:32px;font-weight:900;letter-spacing:6px;color:#15161a;font-family:Consolas,monospace\">{$spacedOtp}</div>"
        . "<div style=\"margin-top:6px;font-size:12px;color:#666e7d\">Valid for {$expiresMinutes} minutes</div>"
        . '</div>'
        . '<p style="color:#666e7d;font-size:13px">If you did not request this code, please ignore this email and keep your account password secure. Never share your OTP with anyone.</p>'
    );
    $mailer->AltBody = "Hello {$recipientName},\n\n"
        . "Your Taekwondo Student Management System password reset verification code (OTP) is: {$otp}\n"
        . "This code expires in {$expiresMinutes} minutes.\n\n"
        . "If you did not request a password reset, please ignore this email and do not share this code.";
    $mailer->send();
}

function send_account_blocked_warning_email(
    string $recipientEmail,
    string $recipientName,
    string $username,
    string $ipAddress,
    string $blockedAt
): void {
    $mailer = build_gmail_mailer();
    $mailer->addAddress($recipientEmail, $recipientName);
    $mailer->Subject = 'Security Warning: Your Taekwondo Portal Account Has Been Blocked';
    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeIp = htmlspecialchars($ipAddress, ENT_QUOTES, 'UTF-8');
    $safeTime = htmlspecialchars($blockedAt, ENT_QUOTES, 'UTF-8');
    $mailer->isHTML(true);
    $mailer->Body = render_portal_email_html(
        'SECURITY ALERT',
        'Account Blocked After 5 Failed Logins',
        "<p>Hello <strong>{$safeName}</strong>,</p>"
        . '<div style="margin:14px 0;padding:14px 16px;background:#fff2ef;border:1px solid #edc3bc;border-left:4px solid #c53030;border-radius:10px;color:#7f1d1d">'
        . '<strong>Warning:</strong> Your account (<code>' . $safeUser . '</code>) has been <strong>blocked</strong> after <strong>5 consecutive incorrect password attempts</strong>.'
        . '</div>'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="6" style="margin:14px 0;background:#faf9f6;border:1px solid #e5e2d9;border-radius:8px;font-size:13px">'
        . "<tr><td style=\"color:#666e7d;width:130px\">Account</td><td><strong>{$safeUser}</strong></td></tr>"
        . "<tr><td style=\"color:#666e7d\">Blocked At</td><td>{$safeTime}</td></tr>"
        . "<tr><td style=\"color:#666e7d\">IP Address</td><td>{$safeIp}</td></tr>"
        . '</table>'
        . '<p><strong>What to do next:</strong></p>'
        . '<ul style="margin:6px 0 14px 18px;padding:0">'
        . '<li>If this was you, use <strong>Forgot Password</strong> on the login page to verify your identity with a Gmail OTP and set a new password, or ask academy staff to unblock your account.</li>'
        . '<li>If this was <strong>not</strong> you, someone tried to access your account. Please reset your password immediately and inform an administrator.</li>'
        . '</ul>',
        '#c53030'
    );
    $mailer->AltBody = "SECURITY WARNING\n\n"
        . "Hello {$recipientName},\n\n"
        . "Your Taekwondo Student Management System account ({$username}) has been BLOCKED after 5 consecutive incorrect password attempts.\n"
        . "Time: {$blockedAt}\n"
        . "IP Address: {$ipAddress}\n\n"
        . "If this was you, verify your identity using Forgot Password (Gmail OTP) on the login page or contact academy staff to unblock your account.\n"
        . "If this was not you, reset your password immediately and notify an administrator.";
    $mailer->send();
}

function send_password_changed_email(string $recipientEmail, string $recipientName): void
{
    $mailer = build_gmail_mailer();
    $mailer->addAddress($recipientEmail, $recipientName);
    $mailer->Subject = 'Your Taekwondo Portal Password Was Updated';
    $safeName = htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8');
    $changedAt = htmlspecialchars(date('Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8');
    $mailer->isHTML(true);
    $mailer->Body = render_portal_email_html(
        'ACCOUNT SECURITY',
        'Password Reset Successful',
        "<p>Hello <strong>{$safeName}</strong>,</p>"
        . "<p>Your password was successfully updated on <strong>{$changedAt}</strong> after Gmail OTP verification. Your account is ready for sign-in.</p>"
        . '<p style="color:#666e7d;font-size:13px">If you did not perform this change, contact an academy administrator immediately.</p>',
        '#1f6434'
    );
    $mailer->AltBody = "Hello {$recipientName},\n\n"
        . "Your Taekwondo Student Management System password was successfully updated on {$changedAt}.\n"
        . "If you did not perform this change, please contact an academy administrator immediately.";
    $mailer->send();
}

function send_smtp_test_email(string $recipientEmail): void
{
    $mailer = build_gmail_mailer();
    $mailer->addAddress($recipientEmail);
    $mailer->Subject = 'Taekwondo Portal Gmail SMTP Test Successful';
    $mailer->isHTML(true);
    $mailer->Body = render_portal_email_html(
        'SMTP VERIFICATION',
        'Gmail Delivery Is Ready',
        '<p>This test confirms that your Taekwondo Student Management System can deliver <strong>Forgot Password OTP codes</strong> and <strong>5-attempt security block warnings</strong> via Gmail SMTP.</p>',
        '#1f6434'
    );
    $mailer->AltBody = 'Gmail SMTP test successful. OTP codes and security warning emails are ready.';
    $mailer->send();
}
