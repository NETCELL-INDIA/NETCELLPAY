<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pay ₹{{ $amount }}</title>
</head>
<body style="font-family: Arial, sans-serif; margin: 0; background: #f4f7fb; color: #10233f;">
    <div style="max-width: 420px; margin: 32px auto; background: #fff; border-radius: 16px; padding: 24px;">
        <h1 style="font-size: 22px; margin: 0 0 8px;">Pay ₹{{ $amount }}</h1>
        <p style="margin: 0 0 16px;">This amount is paid to <strong>{{ $upiId }}</strong>.</p>
        <p style="margin: 0 0 16px;">Order {{ $orderId }}</p>
        <a href="{{ $upiUrl }}" style="display: block; text-align: center; background: #0b5ed7; color: #fff; text-decoration: none; border-radius: 12px; padding: 14px; font-weight: bold;">Open UPI app</a>
        <p style="font-size: 13px; margin-top: 16px;">The wallet is credited only after this payment is confirmed.</p>
    </div>
    <script>
        window.location.href = @json($upiUrl);
    </script>
</body>
</html>
