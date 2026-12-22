<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verify SafeBite reminders</title>
</head>
<body>
    <main>
        <h1>Verify SafeBite reminders</h1>
        <p>Press the button to verify this email address. This step prevents email link scanners from activating reminders.</p>
        <form method="POST" action="{{ route('reminders.email-verification.confirm') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit">Verify email address</button>
        </form>
    </main>
</body>
</html>
