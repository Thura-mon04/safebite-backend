<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Turn off SafeBite reminders</title>
</head>
<body>
    <main>
        <h1>Turn off SafeBite email reminders</h1>
        <p>Confirm to disable this email destination and stop future reminder messages.</p>
        <form method="POST" action="{{ route('reminders.email-unsubscribe.confirm') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit">Turn off reminders</button>
        </form>
    </main>
</body>
</html>
