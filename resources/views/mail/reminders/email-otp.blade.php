<!doctype html>
<html lang="en">
<body>
    <p>Your SafeBite email verification code is:</p>
    <p style="font-size: 1.75rem; font-weight: bold; letter-spacing: 0.2rem;">{{ $otp }}</p>
    <p>This code expires in {{ (int) ceil($expiresInSeconds / 60) }} minutes. You can use it only once.</p>
    <p>If you did not request SafeBite reminders, you can ignore this message.</p>
</body>
</html>
