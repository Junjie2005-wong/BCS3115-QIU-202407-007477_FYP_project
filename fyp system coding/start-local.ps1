$ErrorActionPreference = 'Stop'
$php = 'C:\xampp\php\php.exe'

if (-not (Test-Path $php)) {
    throw "PHP was not found at $php. Update the PHP path in start-local.ps1."
}
if (-not (Test-Path (Join-Path $PSScriptRoot 'vendor\autoload.php'))) {
    throw 'Email dependencies are missing. Run composer install in this folder first.'
}

$hasGoogleIni = Test-Path (Join-Path $PSScriptRoot 'google.local.ini')
$googlePrompt = if ($hasGoogleIni) {
    'Google OAuth client ID (Enter to use saved google.local.ini / DB settings)'
} else {
    'Google OAuth client ID (Enter to use saved DB settings or skip)'
}

$googleClientId = (Read-Host $googlePrompt).Trim()
$secureGoogleSecret = $null
if ($googleClientId) {
    $secureGoogleSecret = Read-Host 'Google OAuth client secret (input is hidden)' -AsSecureString
}
$smtpSenderEmail = (Read-Host 'Optional Gmail sender address for registration emails (Enter to skip)').Trim()
$secureSmtpPassword = $null
if ($smtpSenderEmail) {
    $secureSmtpPassword = Read-Host 'Gmail App Password (input is hidden)' -AsSecureString
}
$googleSecretPointer = [IntPtr]::Zero
$smtpPasswordPointer = [IntPtr]::Zero

try {
    if ($googleClientId) {
        if ($null -eq $secureGoogleSecret -or $secureGoogleSecret.Length -eq 0) {
            throw 'Enter the Google OAuth client secret or leave the client ID blank to use saved settings.'
        }
        $googleSecretPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureGoogleSecret)
        $env:TAEKWONDO_GOOGLE_CLIENT_ID = $googleClientId
        $env:TAEKWONDO_GOOGLE_CLIENT_SECRET = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($googleSecretPointer)
        $env:TAEKWONDO_GOOGLE_REDIRECT_URI = 'http://localhost:8000/google_callback.php'
    } else {
        Remove-Item Env:TAEKWONDO_GOOGLE_CLIENT_ID -ErrorAction SilentlyContinue
        Remove-Item Env:TAEKWONDO_GOOGLE_CLIENT_SECRET -ErrorAction SilentlyContinue
        Remove-Item Env:TAEKWONDO_GOOGLE_REDIRECT_URI -ErrorAction SilentlyContinue
        if ($hasGoogleIni) {
            Write-Host 'Using Google OAuth settings from google.local.ini (or Admin Account Settings).'
        } else {
            Write-Host 'Using Google OAuth settings from Admin Account Settings if configured.'
        }
    }

    if ($smtpSenderEmail) {
        if ($null -eq $secureSmtpPassword -or $secureSmtpPassword.Length -eq 0) {
            throw 'Gmail App Password is required when a registration email sender is provided.'
        }
        $smtpPasswordPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureSmtpPassword)
        $env:TAEKWONDO_SMTP_USER = $smtpSenderEmail
        $plainSmtpPassword = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($smtpPasswordPointer)
        $env:TAEKWONDO_SMTP_PASSWORD = $plainSmtpPassword -replace '\s', ''
    }

    Set-Location $PSScriptRoot
    Write-Host ''
    Write-Host 'Taekwondo Student Management System running at: http://localhost:8000/Login.php'
    Write-Host 'Press Ctrl+C to stop the server.'
    Write-Host ''
    & $php -S localhost:8000 -t .
} finally {
    Remove-Item Env:TAEKWONDO_GOOGLE_CLIENT_ID -ErrorAction SilentlyContinue
    Remove-Item Env:TAEKWONDO_GOOGLE_CLIENT_SECRET -ErrorAction SilentlyContinue
    Remove-Item Env:TAEKWONDO_GOOGLE_REDIRECT_URI -ErrorAction SilentlyContinue
    Remove-Item Env:TAEKWONDO_SMTP_USER -ErrorAction SilentlyContinue
    Remove-Item Env:TAEKWONDO_SMTP_PASSWORD -ErrorAction SilentlyContinue
    $googleClientId = $null
    $smtpSenderEmail = $null
    $plainSmtpPassword = $null
    $secureGoogleSecret = $null
    $secureSmtpPassword = $null
    if ($googleSecretPointer -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($googleSecretPointer)
    }
    if ($smtpPasswordPointer -ne [IntPtr]::Zero) {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($smtpPasswordPointer)
    }
}
