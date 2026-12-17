<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Terlalu Banyak Permintaan — Kantin Online</title>
    <style>
        :root {
            color-scheme: light;
        }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: #f0fdf4;
            color: #1e293b;
            font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
            box-sizing: border-box;
        }

        .card {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            border: 1px solid #d1fae5;
            border-radius: 24px;
            padding: 32px 28px;
            box-shadow: 0 10px 30px rgba(15, 118, 110, 0.08);
            text-align: center;
        }

        .code {
            font-size: 48px;
            font-weight: 800;
            color: #059669;
            margin: 0;
            line-height: 1;
        }

        h1 {
            font-size: 20px;
            margin: 16px 0 8px;
        }

        p {
            font-size: 14px;
            line-height: 1.6;
            color: #64748b;
            margin: 0 0 24px;
        }

        a {
            display: inline-block;
            background: #059669;
            color: #ffffff;
            text-decoration: none;
            font-weight: 700;
            font-size: 14px;
            padding: 12px 24px;
            border-radius: 999px;
        }

        a:hover {
            background: #047857;
        }
    </style>
</head>

<body>
    <div class="card">
        <p class="code">429</p>
        <h1>Terlalu banyak permintaan</h1>
        <p>Anda mencoba terlalu sering dalam waktu singkat. Silakan tunggu sebentar, lalu coba lagi.</p>
        <a href="{{ url()->previous() !== url()->current() ? url()->previous() : url('/') }}">Kembali</a>
    </div>
</body>

</html>
