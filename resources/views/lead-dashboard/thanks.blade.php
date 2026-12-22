{{-- Shown after a plain HTML landing page form posts to a lead dashboard (no redirect_to given) --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $error ? 'Please check your details' : 'Thank you' }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #F6F9FF; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; color: #2A3547; padding: 24px; box-sizing: border-box; }
        .card { background: #fff; border: 1px solid #EAEFF4; border-radius: 24px; padding: 40px 32px; max-width: 420px; width: 100%; text-align: center; box-shadow: 0 10px 30px rgba(42, 53, 71, .06); }
        .icon { width: 56px; height: 56px; border-radius: 16px; display: inline-flex; align-items: center; justify-content: center; margin-bottom: 20px; }
        .ok { background: #ECFDF5; color: #059669; } .bad { background: #FEF2F2; color: #DC2626; }
        h1 { font-size: 22px; margin: 0 0 8px; } p { margin: 0; color: #5A6A85; line-height: 1.5; }
        a { display: inline-block; margin-top: 24px; color: #5D87FF; font-weight: 600; text-decoration: none; }
    </style>
</head>
<body>
    <div class="card">
        @if ($error)
            <div class="icon bad"><svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" d="M12 8v4m0 4h.01"/></svg></div>
            <h1>Please check your details</h1>
            <p>{{ $error }}</p>
            <a href="javascript:history.back()">Go back</a>
        @else
            <div class="icon ok"><svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg></div>
            <h1>Thank you!</h1>
            <p>We have received your details and will be in touch shortly.</p>
            @if ($back)
                <a href="{{ $back }}">Back to the website</a>
            @endif
        @endif
    </div>
</body>
</html>
