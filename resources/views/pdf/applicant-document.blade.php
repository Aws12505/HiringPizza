<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #111; line-height: 1.5; }
        h1 { font-size: 18px; margin: 0 0 14px; }
        h2 { font-size: 14px; } h3 { font-size: 12px; } h4 { font-size: 11px; }
        table { border-collapse: collapse; } td, th { border: 1px solid #999; padding: 3px 6px; }
        .field { border-bottom: 1px solid #333; padding: 0 4px; }
        .field-checkbox { border: 0; font-size: 14px; }
        img.signature { height: 48px; } img.initials { height: 28px; }
        .audit { margin-top: 28px; padding-top: 8px; border-top: 1px solid #999; font-size: 8px; color: #444; }
        .audit td { border: 0; padding: 1px 8px 1px 0; vertical-align: top; }
    </style>
</head>
<body>
    <h1>{{ $title }}</h1>

    <div class="content">{!! $body !!}</div>

    <div class="audit">
        <strong>Signing record</strong>
        <table>
            <tr><td>Document</td><td>#{{ $documentId }}</td></tr>
            <tr><td>Signer</td><td>{{ $signerName }} &lt;{{ $signerEmail }}&gt;</td></tr>
            <tr><td>Completed</td><td>{{ $completedAt }}</td></tr>
            <tr><td>IP address</td><td>{{ $ip }}</td></tr>
            <tr><td>Device</td><td>{{ $userAgent }}</td></tr>
            <tr><td>Content hash</td><td>{{ $contentHash }}</td></tr>
        </table>
    </div>
</body>
</html>
